<?php

namespace App\Controller\Admin;

use App\Entity\Competition\ActiveCompetition;
use App\Entity\Competition\CompetitionFixture;
use App\Entity\Competition\CompetitionRound;
use App\Enum\Competition\ActiveCompetitionStatus;
use App\Enum\Competition\CompetitionDuration;
use App\Repository\Competition\CompetitionEntrantRepository;
use App\Repository\Competition\CompetitionFixtureRepository;
use App\Repository\Competition\CompetitionResultAuditRepository;
use App\Repository\Competition\CompetitionResultRepository;
use App\Repository\Competition\CompetitionRoundRepository;
use App\Service\Competition\CompetitionDrawService;
use App\Service\Competition\CompetitionHealthService;
use App\Service\Competition\CompetitionResultsService;
use App\Service\Competition\CompetitionSpoofEntrantService;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Read-only "monitor active running competitions" view — NEW/EDIT stay disabled
 * (instances are created by the provisioning cron and progressed by the round
 * processor, never hand-edited), but DELETE/batch-delete are deliberately left enabled
 * (see below) as an admin test-data cleanup tool.
 *
 * detail() is overridden (same pattern as ClubCrudController::detail()) to render the
 * full bracket — rounds, each round's fixtures, and each fixture's result — inline on
 * one page, rather than building standalone CompetitionFixture/CompetitionResult CRUD
 * controllers (CompetitionRoundCrudController's docblock already flags that as
 * deliberately avoided, to not over-build admin surface for entities that are never
 * hand-edited).
 *
 * Deleting an ActiveCompetition (single row, batch-selected, or "Clear All") relies
 * entirely on the real DB-level ON DELETE CASCADE chain set up in the Phase 1 migration:
 * active_competition -> competition_round -> competition_fixture -> competition_result,
 * and active_competition -> competition_entrant -> entrant_reward_claim. No manual FK
 * cleanup is needed (contrast ClubCrudController::deleteEntity(), which needs one because
 * some of Club's relations aren't cascade-configured). The one thing this does NOT clean
 * up: spoof Club/User rows created for this competition's entrants —
 * competition_entrant.club_id -> club.id CASCADEs the other way (deleting a Club deletes
 * its entrants, not the reverse), so those are orphaned here by design and would need
 * separate cleanup if that matters.
 *
 * Five deliberate exceptions to "never hand-edited", all admin test tools:
 *
 * - "Generate Spoof Entrants" clones an existing real entrant's snapshot into N new spoof
 *   entrants in the same competition (see
 *   CompetitionSpoofEntrantService::generateSpoofEntrantsForCompetition()). Only offered
 *   while REGISTERING and once at least one real entrant already exists to use as a basis.
 * - "Spoof All Entrants" is the zero-setup version: fills the competition to capacity in
 *   one click, bootstrapping a fully-synthetic entrant first if none exist yet (see
 *   CompetitionSpoofEntrantService::spoofAllEntrants()) — for standing up an entire test
 *   competition (registration through to result generation) without any real club ever
 *   registering.
 * - "Force Draw" (per round row on the detail page) draws a single DRAW_PENDING round
 *   immediately, bypassing its scheduledAt wait — since round 1 no longer draws
 *   synchronously at lock time, this is what lets an admin move a freshly-locked test
 *   competition (e.g. from "Spoof All Entrants" above) straight to its first fixtures
 *   without waiting out the real lead time. See CompetitionDrawService::forceDrawRound().
 * - "Generate Result" (per fixture row on the detail page) forces a single PENDING
 *   fixture to resolve immediately, bypassing its round's matchesResolveAt wait — for
 *   exercising round-by-round processing locally without waiting out real durations. See
 *   CompetitionResultsService::forceResolveFixture().
 * - "Clear All" deletes every ActiveCompetition row in one confirmed action — the bulk
 *   equivalent of selecting every row and using batch-delete, for wiping all local test
 *   competitions in one go.
 */
class ActiveCompetitionCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly CompetitionRoundRepository $roundRepository,
        private readonly CompetitionFixtureRepository $fixtureRepository,
        private readonly CompetitionResultRepository $resultRepository,
        private readonly CompetitionResultAuditRepository $resultAuditRepository,
        private readonly CompetitionEntrantRepository $entrantRepository,
        private readonly CompetitionHealthService $healthService,
        private readonly EntityManagerInterface $em,
    ) {}

    public static function getEntityFqcn(): string
    {
        return ActiveCompetition::class;
    }

    /**
     * A dashboard instead of a list, with the list still one click away.
     *
     * WHY OVERRIDE RATHER THAN RESTYLE. The other redesigned screens are lists of rows and
     * bmc_index.html.twig fits them. This one is not: what an operator wants on arriving is
     * whether the pipeline is healthy, what is running, what is still filling up and what
     * is due next — four questions a sorted table of every competition ever created answers
     * badly. The table is still the right tool for finding one specific competition, so it
     * stays reachable at ?view=list rather than being replaced.
     *
     * `view=list` falls straight through to EasyAdmin, so filters, sorting, paging, batch
     * actions and the global Clear All keep working exactly as configured above.
     */
    public function index(AdminContext $context): KeyValueStore|Response
    {
        // KeyValueStore|Response, matching the parent: EasyAdmin's index() hands back a
        // KeyValueStore for the framework to render rather than a built Response, so a
        // narrower return type here breaks the list view the moment it is asked for.
        if ($context->getRequest()->query->get('view') === 'list') {
            return parent::index($context);
        }

        $all = $this->em->getRepository(ActiveCompetition::class)
            ->findBy([], ['createdAt' => 'DESC']);

        $urls = $this->container->get(AdminUrlGenerator::class);

        $byStatus   = [];
        $entrants   = [];
        $rounds     = [];
        $detailUrls = [];

        foreach ($all as $competition) {
            $byStatus[$competition->getStatus()->value][] = $competition;
            $id = (string) $competition->getId();

            $entrants[$id] = $this->entrantRepository->countForCompetition($competition);

            // Built here rather than in Twig: detail is EasyAdmin's own pretty route and wants
            // an entityId, which path('admin', …) cannot supply on its own.
            $detailUrls[$id] = $urls->setController(self::class)->setAction(Action::DETAIL)
                ->setEntityId($id)->unset('view')->generateUrl();

            // Only for the ones a round is meaningful for — the archive does not show it, and
            // this is a query per competition.
            if (\in_array($competition->getStatus(), [ActiveCompetitionStatus::RUNNING, ActiveCompetitionStatus::SCHEDULED], true)) {
                $rounds[$id] = $this->roundRepository->findCurrentRound($competition);
            }
        }

        return $this->render('admin/competition/active_competitions_dashboard.html.twig', [
            // Never been on a screen before — its only consumer was CompetitionHealthCommand.
            'health'      => $this->healthService->snapshot(),
            'byStatus'    => $byStatus,
            'entrants'    => $entrants,
            'rounds'      => $rounds,
            'total'       => \count($all),
            'detailUrls'  => $detailUrls,
            'listUrl'     => $urls->setController(self::class)->setAction(Action::INDEX)
                ->setEntityId(null)->set('view', 'list')->generateUrl(),
            'clearAllUrl' => $this->generateUrl('admin', ['routeName' => 'admin_active_competitions_clear_all']),
            'bmcGroup'    => 'Seasons & competitions',
            'bmcTitle'    => 'Active competitions',
        ]);
    }

    public function detail(AdminContext $context): Response
    {
        /** @var ActiveCompetition $competition */
        $competition = $context->getEntity()->getInstance();

        $rounds            = $this->roundRepository->findByCompetitionOrderedByIndex($competition);
        $fixturesByRoundId = [];
        $allFixtureIds     = [];

        foreach ($rounds as $round) {
            $fixtures                                        = $this->fixtureRepository->findByRoundOrderedBySlot($round);
            $fixturesByRoundId[$round->getId()->toRfc4122()] = $fixtures;
            foreach ($fixtures as $fixture) {
                $allFixtureIds[] = $fixture->getId();
            }
        }

        $resultsByFixtureId = $this->resultRepository->findByFixtureIds($allFixtureIds);

        // Audits for the whole bracket in one query. They live in their own table now
        // (admin-only forensics, off every public read path), and this screen shows every
        // result at once — so fetching them per result would swap the hydration cost the
        // split removed for an N+1 of exactly the same size.
        $auditsByResultId = $this->resultAuditRepository->findByResults(array_values($resultsByFixtureId));

        $canGenerateSpoof = $competition->getStatus() === ActiveCompetitionStatus::REGISTERING
            && $this->entrantRepository->countForCompetition($competition) > 0;
        $canSpoofAll = $competition->getStatus() === ActiveCompetitionStatus::REGISTERING
            && $this->entrantRepository->countForCompetition($competition) < $competition->getEntrantCapacity();

        $generateResultUrlByFixtureId = [];
        foreach ($allFixtureIds as $fixtureId) {
            $generateResultUrlByFixtureId[$fixtureId->toRfc4122()] = $this->generateUrl('admin_active_competition_fixture_generate_result', ['fixture' => (string) $fixtureId]);
        }

        $forceDrawUrlByRoundId = [];
        foreach ($rounds as $round) {
            $forceDrawUrlByRoundId[$round->getId()->toRfc4122()] = $this->generateUrl('admin_active_competition_round_force_draw', ['round' => (string) $round->getId()]);
        }

        return $this->render('admin/competition/active_competition_detail.html.twig', [
            // The strip's crumb and title. bmc_page is the dashboard's slug, not one of this
            // page's own: a competition detail has no menu item, so without it the layout
            // derives nothing and the pin silently does nothing — and pointing it at the
            // dashboard keeps the highlighted sidebar row agreeing with where you came from.
            'bmcGroup'                      => 'Seasons & competitions',
            'bmcTitle'                      => $competition->getTemplate()->getName(),
            'bmc_page'                      => 'active-competitions',
            'competition'                   => $competition,
            'rounds'                        => $rounds,
            'fixturesByRoundId'             => $fixturesByRoundId,
            'resultsByFixtureId'            => $resultsByFixtureId,
            'auditsByResultId'              => $auditsByResultId,
            'canGenerateSpoof'              => $canGenerateSpoof,
            'generateSpoofUrl'              => $this->generateUrl('admin', [
                'routeName'   => 'admin_active_competition_generate_spoof',
                'routeParams' => ['activeCompetition' => (string) $competition->getId()],
            ]),
            'canSpoofAll'                   => $canSpoofAll,
            'spoofAllUrl'                   => $this->generateUrl('admin', [
                'routeName'   => 'admin_active_competition_spoof_all',
                'routeParams' => ['activeCompetition' => (string) $competition->getId()],
            ]),
            'generateResultUrlByFixtureId' => $generateResultUrlByFixtureId,
            'forceDrawUrlByRoundId'        => $forceDrawUrlByRoundId,
        ]);
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud->setDefaultSort(['createdAt' => 'DESC']);
    }

    public function configureActions(Actions $actions): Actions
    {
        $generateSpoof = Action::new('generateSpoof', 'Generate Spoof Entrants', 'fa fa-clone')
            ->linkToUrl(fn (ActiveCompetition $competition) => $this->generateUrl('admin', [
                'routeName'   => 'admin_active_competition_generate_spoof',
                'routeParams' => ['activeCompetition' => (string) $competition->getId()],
            ]))
            ->displayIf(fn (ActiveCompetition $competition) => $competition->getStatus() === ActiveCompetitionStatus::REGISTERING
                && $this->entrantRepository->countForCompetition($competition) > 0);

        $spoofAll = Action::new('spoofAll', 'Spoof All Entrants', 'fa fa-users')
            ->linkToUrl(fn (ActiveCompetition $competition) => $this->generateUrl('admin', [
                'routeName'   => 'admin_active_competition_spoof_all',
                'routeParams' => ['activeCompetition' => (string) $competition->getId()],
            ]))
            ->displayIf(fn (ActiveCompetition $competition) => $competition->getStatus() === ActiveCompetitionStatus::REGISTERING
                && $this->entrantRepository->countForCompetition($competition) < $competition->getEntrantCapacity());

        $clearAll = Action::new('clearAll', 'Clear All', 'fa fa-trash')
            ->createAsGlobalAction()
            ->linkToUrl(fn () => $this->generateUrl('admin', ['routeName' => 'admin_active_competitions_clear_all']))
            ->setCssClass('btn btn-danger');

        // EDIT/NEW stay disabled — DELETE (and the batch-delete it implies) is left
        // enabled deliberately, see class docblock. EDIT being disabled means EasyAdmin's
        // default row-click fallback ([EDIT, DETAIL]) needs DETAIL explicitly present in
        // the index actions to click through to it.
        return $actions
            ->disable(Action::NEW, Action::EDIT)
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_INDEX, $generateSpoof)
            ->add(Crud::PAGE_DETAIL, $generateSpoof)
            ->add(Crud::PAGE_INDEX, $spoofAll)
            ->add(Crud::PAGE_DETAIL, $spoofAll)
            ->add(Crud::PAGE_INDEX, $clearAll);
    }

    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id')->hideOnForm();
        yield AssociationField::new('template');

        yield ChoiceField::new('status')
            ->setFormType(EnumType::class)
            ->setFormTypeOptions(['class' => ActiveCompetitionStatus::class]);

        yield IntegerField::new('entrantCapacity');
        yield ChoiceField::new('durationOption', 'Duration')
            ->setFormType(EnumType::class)
            ->setFormTypeOptions(['class' => CompetitionDuration::class]);

        yield DateTimeField::new('registrationOpenedAt');
        yield DateTimeField::new('lockedAt')->hideOnIndex();
        yield DateTimeField::new('startsAt');
        yield DateTimeField::new('endsAt');
        yield DateTimeField::new('completedAt');
        yield DateTimeField::new('cancelledAt')->hideOnIndex();
        yield TextField::new('cancellationReason')->hideOnIndex();
        yield DateTimeField::new('createdAt')->hideOnForm();
    }

    #[Route('/admin/active-competition/{activeCompetition}/generate-spoof', name: 'admin_active_competition_generate_spoof', methods: ['GET', 'POST'])]
    public function generateSpoofEntrants(ActiveCompetition $activeCompetition, Request $request, CompetitionSpoofEntrantService $service): Response
    {
        // admin_active_competition_detail is one of EasyAdmin's own pretty CRUD routes
        // (already wired to build the full crud/entity context on a direct match) — unlike
        // this action's own route, it must NOT go through the /admin?routeName=... forwarding
        // trick, which is only for routes EasyAdmin doesn't already know how to contextualise.
        $detailUrl = $this->generateUrl('admin_active_competition_detail', ['entityId' => (string) $activeCompetition->getId()]);

        if ($activeCompetition->getStatus() !== ActiveCompetitionStatus::REGISTERING) {
            $this->addFlash('danger', 'This competition is no longer accepting registrations.');
            return $this->redirect($detailUrl);
        }

        if ($this->entrantRepository->countForCompetition($activeCompetition) === 0) {
            $this->addFlash('danger', 'This competition has no registered entrants yet to use as a spoof basis.');
            return $this->redirect($detailUrl);
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('generate_spoof_entrants', $request->request->get('_token'))) {
                $this->addFlash('danger', 'Invalid CSRF token.');
                return $this->redirect($detailUrl);
            }

            $count  = max(1, (int) $request->request->get('count', 1));
            $result = $service->generateSpoofEntrantsForCompetition($activeCompetition, $count);
            $made   = count($result['created']);

            if ($made < $result['requested']) {
                $this->addFlash('warning', sprintf(
                    'Created %d of %d spoof entrants — competition filled and locked.',
                    $made,
                    $result['requested'],
                ));
            } else {
                $this->addFlash('success', sprintf('Created %d spoof entrant%s.', $made, $made === 1 ? '' : 's'));
            }

            return $this->redirect($detailUrl);
        }

        $remaining = $activeCompetition->getEntrantCapacity() - $this->entrantRepository->countForCompetition($activeCompetition);
        $actionUrl = $this->generateUrl('admin', [
            'routeName'   => 'admin_active_competition_generate_spoof',
            'routeParams' => ['activeCompetition' => (string) $activeCompetition->getId()],
        ]);

        return $this->render('admin/competition/generate_spoof_entrants.html.twig', [
            'competition' => $activeCompetition,
            'remaining'   => max(0, $remaining),
            'actionUrl'   => $actionUrl,
            'detailUrl'   => $detailUrl,
        ]);
    }

    #[Route('/admin/active-competition/{activeCompetition}/spoof-all', name: 'admin_active_competition_spoof_all', methods: ['GET', 'POST'])]
    public function spoofAllEntrants(ActiveCompetition $activeCompetition, Request $request, CompetitionSpoofEntrantService $service): Response
    {
        $detailUrl = $this->generateUrl('admin_active_competition_detail', ['entityId' => (string) $activeCompetition->getId()]);

        if ($activeCompetition->getStatus() !== ActiveCompetitionStatus::REGISTERING) {
            $this->addFlash('danger', 'This competition is no longer accepting registrations.');
            return $this->redirect($detailUrl);
        }

        $remaining = $activeCompetition->getEntrantCapacity() - $this->entrantRepository->countForCompetition($activeCompetition);
        if ($remaining <= 0) {
            $this->addFlash('danger', 'This competition is already full.');
            return $this->redirect($detailUrl);
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('spoof_all_entrants', $request->request->get('_token'))) {
                $this->addFlash('danger', 'Invalid CSRF token.');
                return $this->redirect($detailUrl);
            }

            $result = $service->spoofAllEntrants($activeCompetition);
            $made   = count($result['created']);

            if ($made < $result['requested']) {
                $this->addFlash('warning', sprintf('Created %d of %d spoof entrants.', $made, $result['requested']));
            } else {
                $this->addFlash('success', sprintf('Spoofed %d entrant%s — competition filled and locked.', $made, $made === 1 ? '' : 's'));
            }

            return $this->redirect($detailUrl);
        }

        $actionUrl = $this->generateUrl('admin', [
            'routeName'   => 'admin_active_competition_spoof_all',
            'routeParams' => ['activeCompetition' => (string) $activeCompetition->getId()],
        ]);

        return $this->render('admin/competition/spoof_all_entrants.html.twig', [
            'competition' => $activeCompetition,
            'remaining'   => $remaining,
            'actionUrl'   => $actionUrl,
            'detailUrl'   => $detailUrl,
        ]);
    }

    /**
     * POST-only, no confirmation page — this never renders an EasyAdmin-layout template
     * (only flashes + redirects), so unlike the GET/POST actions above it doesn't need the
     * /admin?routeName=... forwarding trick; a plain direct route works fine here.
     */
    #[Route('/admin/active-competition/fixture/{fixture}/generate-result', name: 'admin_active_competition_fixture_generate_result', methods: ['POST'])]
    public function generateFixtureResult(CompetitionFixture $fixture, Request $request, CompetitionResultsService $resultsService): Response
    {
        $activeCompetition = $fixture->getRound()->getActiveCompetition();
        $detailUrl         = $this->generateUrl('admin_active_competition_detail', ['entityId' => (string) $activeCompetition->getId()]);

        if (!$this->isCsrfTokenValid('generate_fixture_result', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($detailUrl);
        }

        try {
            $result = $resultsService->forceResolveFixture($fixture);
            $this->addFlash('success', $result === null
                ? sprintf('Walkover: %s go through (the other club no longer exists).', $fixture->getWinnerEntrant()?->getDisplayName() ?? 'the remaining club')
                : sprintf('Generated result: %d – %d.', $result->getHomeScore(), $result->getAwayScore()));
        } catch (\RuntimeException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirect($detailUrl);
    }

    /**
     * POST-only, no confirmation page — same shape as generateFixtureResult() above.
     * Draws a single DRAW_PENDING round immediately, bypassing its scheduledAt wait — see
     * class docblock's "Force Draw" entry.
     */
    #[Route('/admin/active-competition/round/{round}/force-draw', name: 'admin_active_competition_round_force_draw', methods: ['POST'])]
    public function forceDrawRound(CompetitionRound $round, Request $request, CompetitionDrawService $drawService): Response
    {
        $activeCompetition = $round->getActiveCompetition();
        $detailUrl         = $this->generateUrl('admin_active_competition_detail', ['entityId' => (string) $activeCompetition->getId()]);

        if (!$this->isCsrfTokenValid('force_draw_round', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirect($detailUrl);
        }

        try {
            $drawService->forceDrawRound($round);
            $this->addFlash('success', sprintf('Drew %s.', $round->getLabel()));
        } catch (\RuntimeException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirect($detailUrl);
    }

    /**
     * Deletes every ActiveCompetition row — the bulk equivalent of selecting every row on
     * the index and using batch-delete. Relies entirely on the DB-level ON DELETE CASCADE
     * chain (see class docblock); a DQL bulk DELETE still fires those constraints exactly
     * like any other DELETE, so no manual round/fixture/result/entrant cleanup is needed
     * here. Named "active-competitions" (plural) — a one-segment path under the singular
     * CRUD prefix would collide with EasyAdmin's own pretty-URL detail route.
     */
    #[Route('/admin/active-competitions/clear-all', name: 'admin_active_competitions_clear_all', methods: ['GET', 'POST'])]
    public function clearAll(Request $request): Response
    {
        $indexUrl = $this->generateUrl('admin_active_competition_index');
        $count    = (int) $this->em->createQuery('SELECT COUNT(a.id) FROM App\Entity\Competition\ActiveCompetition a')->getSingleScalarResult();

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('clear_all_active_competitions', $request->request->get('_token'))) {
                $this->addFlash('danger', 'Invalid CSRF token.');
                return $this->redirect($indexUrl);
            }

            $deleted = $this->em->createQuery('DELETE FROM App\Entity\Competition\ActiveCompetition a')->execute();
            $this->addFlash('success', sprintf('Cleared %d competition%s (rounds, fixtures, results, and entrants included).', $deleted, $deleted === 1 ? '' : 's'));

            return $this->redirect($indexUrl);
        }

        $actionUrl = $this->generateUrl('admin', ['routeName' => 'admin_active_competitions_clear_all']);

        return $this->render('admin/competition/clear_all_active_competitions.html.twig', [
            'count'     => $count,
            'actionUrl' => $actionUrl,
            'indexUrl'  => $indexUrl,
        ]);
    }
}
