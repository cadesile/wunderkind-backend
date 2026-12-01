<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Location\CountryProfile;
use App\Enum\Country;
use App\Enum\EconomyLadderAnchoring;
use App\Repository\CurrencyRepository;
use App\Repository\Location\CountryProfileRepository;
use App\Service\Ai\AiUnavailableException;
use App\Service\Appearance\SkinWeightProvider;
use App\Service\CountryContent\CountryNamingContentProvider;
use App\Service\CountryContent\NamePoolService;
use App\Service\CountryContent\NamePoolValidator;
use App\Service\CountryContent\NamingContentService;
use App\Service\CountryContent\Suggestion\NamePoolUnavailableException;
use App\Service\CountryContent\Suggestion\NamingContentUnavailableException;
use App\Service\Location\CountryEnrichment\CountryEnrichmentUnavailableException;
use App\Service\Location\CountryEnrichment\CountryProfileEnrichmentService;
use App\Service\Location\CountrySetup\CountrySetupSuggester;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Locations > Create Country (Courtney, 2026-12-01): a quick-create form that asks the AI for a
 * new country's setup, lets the operator review and adjust every value, and only then creates
 * an ordinary CountryProfile (status Draft), editable afterwards on the country edit page and
 * the Locations dashboard like any other.
 *
 * REUSES THE DASHBOARD'S OWN MACHINERY rather than a second copy of it:
 *  - club-naming content: NamingContentService::preview() (the SUGGEST WITH AI call, minus the
 *    write) to prefill, NamingContentService::save() (the SAVE CONTENT validator) to store;
 *  - person names: NamePoolService::previewTopUp() (TOP UP WITH AI, minus the write) and
 *    NamePoolService::save();
 *  - reference facts (bounding box, land band, ISO-3, timezone…): the existing
 *    CountryProfileEnrichmentService, run once after create, fill-gaps only;
 *  - currency: an enabled Currency row, the same rule as the dashboard's CURRENCY card.
 * The only new AI call is CountrySetupSuggester (tiers, economy scale, ladder anchoring,
 * currency), which nothing else asked for before.
 *
 * SUGGESTIONS ARE JSON, ONE PART PER REQUEST, so each stays a single provider call inside the
 * proxy's patience, the same reason the name top-up runs one list per request.
 *
 * Reached through /admin?routeName=…, per src/Controller/Admin/CLAUDE.md.
 */
#[IsGranted('ROLE_ADMIN')]
class CountryCreateController extends AbstractController
{
    private const SUGGEST_TOKEN = 'locations_country_create_suggest';
    private const CREATE_TOKEN  = 'locations_country_create';

    public function __construct(
        private readonly CountryProfileRepository $countryProfileRepository,
        private readonly CurrencyRepository $currencyRepository,
        private readonly CountrySetupSuggester $setupSuggester,
        private readonly NamingContentService $namingContentService,
        private readonly NamePoolService $namePools,
        private readonly CountryProfileEnrichmentService $enrichment,
        private readonly EntityManagerInterface $em,
        private readonly \App\Service\CountryContent\NamingContentValidator $namingValidator,
        private readonly NamePoolValidator $namePoolValidator,
    ) {}

    #[Route('/admin/locations/country/new', name: 'admin_locations_country_new', methods: ['GET'])]
    public function new(Request $request): Response
    {
        $code = strtoupper(trim((string) ($request->query->get('code') ?? ($request->query->all('routeParams')['code'] ?? ''))));

        return $this->renderForm(['code' => $code]);
    }

    /**
     * One AI suggestion for the form, as JSON. `part` is setup | naming | firstNames | lastNames.
     * POST + CSRF like every other spending trigger, so a crawler or prefetch spends nothing.
     */
    #[Route('/admin/locations/country/new/suggest', name: 'admin_locations_country_suggest', methods: ['POST'])]
    public function suggest(Request $request): JsonResponse
    {
        if (!$this->isCsrfTokenValid(self::SUGGEST_TOKEN, $request->request->get('_token'))) {
            return $this->json(['success' => false, 'message' => 'Invalid CSRF token, nothing was asked for.'], 403);
        }

        $country = Country::tryFrom(strtoupper(trim((string) $request->request->get('country', ''))));
        if ($country === null) {
            return $this->json(['success' => false, 'message' => 'Pick a country first.'], 400);
        }

        $name    = trim((string) $request->request->get('name', '')) ?: $country->label();
        $draft   = new CountryProfile($country->value, $name); // never persisted: the suggesters read name + code
        $draft->setDefaultLocale($country->locale());

        try {
            return match ((string) $request->request->get('part', '')) {
                'setup'      => $this->suggestSetup($country, $name),
                'naming'     => $this->suggestNaming($draft),
                'firstNames' => $this->suggestNames($draft, 'firstNames'),
                'lastNames'  => $this->suggestNames($draft, 'lastNames'),
                default      => $this->json(['success' => false, 'message' => 'Unknown suggestion.'], 400),
            };
        } catch (AiUnavailableException|NamingContentUnavailableException|NamePoolUnavailableException $e) {
            return $this->json(['success' => false, 'message' => $e->getMessage()], 502);
        }
    }

    #[Route('/admin/locations/country/create', name: 'admin_locations_country_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $values = $this->formValues($request);

        if (!$this->isCsrfTokenValid(self::CREATE_TOKEN, $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token. Nothing was created.');

            return $this->renderForm($values);
        }

        $country = Country::tryFrom($values['code']);
        $errors  = [];

        if ($country === null) {
            $errors[] = 'Pick a country.';
        } elseif ($this->countryProfileRepository->findByCode($country->value) !== null) {
            $errors[] = sprintf('%s already has a country profile. Edit it from the Locations dashboard instead.', $country->label());
        }
        if ($values['name'] === '') {
            $errors[] = 'Give the country a name.';
        }
        if ($values['tiers'] < 1 || $values['tiers'] > EconomyLadderAnchoring::LADDER_ROWS) {
            $errors[] = 'League tiers must be 1 to 8.';
        }
        if ($values['scale'] <= 0) {
            $errors[] = 'The economy scale must be above zero.';
        }
        $anchoring = EconomyLadderAnchoring::tryFrom($values['anchoring']);
        if ($anchoring === null) {
            $errors[] = 'Pick an economy ladder anchoring.';
        }
        $skinWeights = null;
        try {
            $skinWeights = $country === null
                ? CountryProfile::normaliseSkinWeights($values['skin'])
                : SkinWeightProvider::forStorage($values['skin'], $country);
        } catch (\InvalidArgumentException $e) {
            $errors[] = 'Skin-tone mix: ' . $e->getMessage();
        }
        $currency = $values['currency'] === '' ? null : $this->currencyRepository->findByCode($values['currency']);
        if ($values['currency'] !== '' && ($currency === null || !$currency->isEnabled())) {
            $errors[] = sprintf('%s is not an enabled currency. Add it under Currencies first, or pick another.', $values['currency']);
        }

        // The lists are checked BEFORE anything is created, with the same validators the save
        // paths use, so a bad stadium template sends the form back with the text still in it
        // rather than creating a country the operator then has to fix somewhere else.
        $content = array_filter($values['content'], static fn (array $l): bool => $l !== []);
        foreach ($content === [] ? [] : $this->namingValidator->validate($content)->rejected as $category => $why) {
            $errors[] = sprintf('%s: %s', $category, $why);
        }
        $names = array_filter($values['names'], static fn (array $l): bool => $l !== []);
        foreach ($names === [] ? [] : $this->namePoolValidator->validate($names)->rejected as $list => $why) {
            $errors[] = sprintf('%s: %s', $list, $why);
        }

        if ($errors !== [] || $country === null || $anchoring === null) {
            foreach ($errors as $error) {
                $this->addFlash('danger', $error);
            }

            return $this->renderForm($values);
        }

        $baselineBp = $this->countryProfileRepository->findEconomyBaseline()?->getEconomyFactorBp() ?? 10000;

        $profile = new CountryProfile($country->value, $values['name']);
        $profile->setDefaultLocale($country->locale());
        $profile->setLeagueTierCount($values['tiers']);
        $profile->setEconomyFactorBp((int) round($values['scale'] * $baselineBp));
        $profile->setEconomyLadderAnchoring($anchoring);
        $profile->setEconomyLadderRows($anchoring === EconomyLadderAnchoring::CUSTOM && $values['ladderRows'] !== ''
            ? array_map('trim', explode(',', $values['ladderRows']))
            : null);
        $profile->setCurrencyCode($currency?->getCode());
        $profile->setSkinWeights($skinWeights);

        $this->em->persist($profile);
        $this->em->flush();

        $this->addFlash('success', sprintf(
            'Created %s (%s) as a Draft: %d tier(s), economy scale %.2f (%d bp), ladder %s, currency %s, skin tones %s.',
            $profile->getName(),
            $profile->getCode(),
            $profile->getLeagueTierCount(),
            $values['scale'],
            $profile->getEconomyFactorBp(),
            $anchoring->label(),
            $profile->getCurrencyCode() ?? 'not set',
            $skinWeights === null ? 'built in' : implode('/', $skinWeights),
        ));

        // Content and names through the dashboard's own save paths. A blank field is left
        // alone (the country keeps its built-in list, if it has one).
        if ($content !== []) {
            $this->report('Club-naming content', $this->namingContentService->save($profile, $content));
        }
        if ($names !== []) {
            $this->report('Names', $this->namePools->save($profile, $names));
        }

        if ($values['enrich']) {
            try {
                $verdict = $this->enrichment->enrich($profile);
                $this->addFlash('info', $verdict->accepted === []
                    ? 'Reference facts: the model offered nothing usable; fill them in on the edit page.'
                    : sprintf('Reference facts filled: %s.', implode(', ', array_keys($verdict->accepted))));
                foreach ($verdict->rejected as $field => $why) {
                    $this->addFlash('warning', sprintf('Reference fact %s was refused: %s', $field, $why));
                }
            } catch (CountryEnrichmentUnavailableException $e) {
                $this->addFlash('warning', 'Reference facts were not filled: ' . $e->getMessage());
            }
        }

        $this->addFlash('info', sprintf(
            'Next for %s: pull and enrich towns, generate its %d-tier league pyramid, seed ability bands, then go Live from this dashboard.',
            $profile->getName(),
            $profile->getLeagueTierCount(),
        ));

        return $this->redirect($this->generateUrl('admin', [
            'routeName'   => 'admin_locations_dashboard',
            'routeParams' => ['country' => $profile->getCode()],
        ]));
    }

    private function suggestSetup(Country $country, string $name): JsonResponse
    {
        $s        = $this->setupSuggester->suggest($country->value, $name);
        $currency = $s['currencyCode'] === null ? null : $this->currencyRepository->findByCode($s['currencyCode']);

        return $this->json([
            'success'         => true,
            'tiers'           => $s['tiers'],
            'scale'           => $s['scale'],
            'anchoring'       => $s['anchoring'],
            'currency'        => $s['currencyCode'],
            'currencyEnabled' => $currency !== null && $currency->isEnabled(),
            'skinWeights'     => $s['skinWeights'],
            'rationale'       => $s['rationale'],
            'message'         => 'Suggested',
        ]);
    }

    private function suggestNaming(CountryProfile $draft): JsonResponse
    {
        $verdict = $this->namingContentService->preview($draft)['verdict'];

        return $this->json([
            'success'  => !$verdict->isEmpty(),
            'lists'    => $verdict->accepted,
            'rejected' => $verdict->rejected,
            'message'  => $verdict->isEmpty()
                ? 'Nothing usable came back' . ($verdict->rejected === [] ? '' : ': ' . implode('; ', $verdict->rejected))
                : sprintf('%d list(s)', \count($verdict->accepted)),
        ]);
    }

    /** @param 'firstNames'|'lastNames' $list */
    private function suggestNames(CountryProfile $draft, string $list): JsonResponse
    {
        $r = $this->namePools->previewTopUp($draft, $list, NamePoolValidator::TARGET_PER_LIST);

        if ($r['rejected'] !== null) {
            return $this->json(['success' => false, 'message' => $r['rejected']], 502);
        }

        return $this->json([
            'success' => true,
            'names'   => $r['names'],
            'message' => $r['added'] > 0
                ? sprintf('%d names (%d built in + %d new)', \count($r['names']), $r['held'], $r['added'])
                : sprintf('%d built in, already at target', $r['held']),
        ]);
    }

    /** @param \App\Service\CountryContent\ValidatedNamingContent|\App\Service\CountryContent\ValidatedNamePool $verdict */
    private function report(string $what, object $verdict): void
    {
        if (!$verdict->isEmpty()) {
            $this->addFlash('success', sprintf('%s saved: %s.', $what, implode(', ', array_keys($verdict->accepted))));
        }
        foreach ($verdict->rejected as $key => $why) {
            $this->addFlash('warning', sprintf('%s: %s was not saved: %s', $what, $key, $why));
        }
        foreach ($verdict->flatNotes() as $note) {
            $this->addFlash('info', $note);
        }
    }

    /**
     * @return array{code: string, name: string, tiers: int, scale: float, anchoring: string, ladderRows: string,
     *     currency: string, content: array<string, list<string>>, names: array<string, list<string>>, enrich: bool, skin: list<string>,
     *     rationale: string}
     */
    private function formValues(Request $request): array
    {
        $r = $request->request;

        $content = [];
        foreach (CountryNamingContentProvider::CATEGORIES as $category) {
            $content[$category] = self::splitLines((string) $r->get($category, ''));
        }
        $names = [];
        foreach (NamePoolService::LISTS as $list) {
            $names[$list] = self::splitLines((string) $r->get($list, ''));
        }

        return [
            'code'       => strtoupper(trim((string) $r->get('country', ''))),
            'name'       => trim((string) $r->get('name', '')),
            'tiers'      => (int) $r->get('tiers', 8),
            'scale'      => (float) str_replace(',', '.', (string) $r->get('scale', '1')),
            'anchoring'  => (string) $r->get('anchoring', EconomyLadderAnchoring::TOP->value),
            'ladderRows' => trim((string) $r->get('ladderRows', '')),
            'currency'   => strtoupper(trim((string) $r->get('currency', ''))),
            'content'    => $content,
            'names'      => $names,
            'enrich'     => $r->getBoolean('enrich'),
            'skin'       => array_values(array_map('strval', $r->all('skin'))),
            'rationale'  => trim((string) $r->get('rationale', '')),
        ];
    }

    /** @param array<string, mixed> $values */
    private function renderForm(array $values): Response
    {
        $taken     = array_flip(array_map(static fn (CountryProfile $p): string => $p->getCode(), $this->countryProfileRepository->findAllOrderedByName()));
        $available = [];
        foreach (Country::cases() as $c) {
            if (!isset($taken[$c->value])) {
                $available[$c->value] = $c->label();
            }
        }
        asort($available);

        $baseline   = $this->countryProfileRepository->findEconomyBaseline();
        $baselineBp = max(1, $baseline?->getEconomyFactorBp() ?? 10000);

        $existing = array_map(static fn (CountryProfile $p): array => [
            'code'      => $p->getCode(),
            'name'      => $p->getName(),
            'tiers'     => $p->getLeagueTierCount(),
            'scale'     => $p->getEconomyFactorBp() / $baselineBp,
            'anchoring' => $p->getEconomyLadderAnchoring()->label(),
            'currency'  => $p->getCurrencyCode(),
            'baseline'  => $p->isEconomyBaseline(),
        ], $this->countryProfileRepository->findAllOrderedByName());

        return $this->render('admin/country_create.html.twig', [
            'available'    => $available,
            'existing'     => $existing,
            'baselineName' => $baseline?->getName() ?? 'England',
            'currencies'   => $this->currencyRepository->findEnabled(),
            'anchorings'   => EconomyLadderAnchoring::cases(),
            'aiReady'      => $this->setupSuggester->isConfigured(),
            'namePoolTarget' => NamePoolValidator::TARGET_PER_LIST,
            'v'            => $values + [
                'code' => '', 'name' => '', 'tiers' => 8, 'scale' => 1.0, 'anchoring' => 'top', 'ladderRows' => '',
                'currency' => '', 'content' => [], 'names' => [], 'enrich' => true, 'rationale' => '', 'skin' => [],
            ],
            'skinTones'    => LocationDashboardController::skinTones(),
            'skinDefault'  => ($c = Country::tryFrom((string) ($values['code'] ?? ''))) === null ? null : SkinWeightProvider::defaultFor($c),
            'skinBuiltInByCode' => $this->builtInSkinByCode($available),
            'suggestToken' => self::SUGGEST_TOKEN,
            'createToken'  => self::CREATE_TOKEN,
            'bmcGroup'     => 'Locations & land',
            'bmcTitle'     => 'Create country',
        ]);
    }

    /**
     * Default skin weights per selectable country, so the form fills the six fields the moment
     * a country is picked, before any AI call.
     *
     * @param  array<string, string> $available code => label
     * @return array<string, list<int>>
     */
    private function builtInSkinByCode(array $available): array
    {
        $out = [];
        foreach (array_keys($available) as $code) {
            $out[$code] = SkinWeightProvider::defaultFor(Country::from($code));
        }

        return $out;
    }

    /** One per line, as on the dashboard: suffixes and names can contain commas and apostrophes. */
    private static function splitLines(string $raw): array
    {
        $lines = preg_split('/\R/u', $raw, -1, PREG_SPLIT_NO_EMPTY);

        return $lines === false ? [] : array_values(array_filter(array_map('trim', $lines), static fn (string $l): bool => $l !== ''));
    }
}
