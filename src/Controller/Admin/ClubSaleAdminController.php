<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Admin;
use App\Entity\Club;
use App\Entity\Club\ClubSale;
use App\Entity\User;
use App\Message\Club\SellClubMessage;
use App\Repository\Club\ClubSaleRepository;
use App\Repository\ClubRepository;
use App\Service\Admin\MoneyInput;
use App\Service\Club\ClubSaleValuationService;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The operator's side of a club buyout: see the figure, adjust it, authorise it.
 *
 * TWO ROUTES AND NO WORK DONE IN EITHER. The quote is a read; the POST writes one `club_sale`
 * row and dispatches one message. Nothing is credited and nothing is deleted inside a web
 * request — the handler does that off the `clubsale` queue. That is not only about latency: a
 * request that both pays money and deletes a club has no safe retry, and a browser will retry.
 *
 * `#[IsGranted('ROLE_ADMIN')]` on the class, on top of the `^/admin` firewall rule in
 * security.yaml. Both, deliberately: the firewall is the gate and the attribute is the statement,
 * matching DeleteAdminController and UserSessionController. Note the admin principal is
 * `App\Entity\Admin`, a different provider from `App\Entity\User` — the account being paid is
 * never the one authorising it.
 *
 * NEITHER ROUTE RENDERS AN @EasyAdmin TEMPLATE — one returns JSON, the other only ever redirects
 * — so both may use plain route names, the exemption src/Controller/Admin/CLAUDE.md describes and
 * that `admin_user_kill_session` already relies on. The redirect still goes through
 * AdminUrlGenerator so the page it lands on has its `ea` context.
 */
#[IsGranted('ROLE_ADMIN')]
class ClubSaleAdminController extends AbstractController
{
    public function __construct(
        private readonly ClubSaleValuationService  $valuation,
        private readonly ClubSaleRepository        $saleRepository,
        private readonly EntityManagerInterface    $em,
        private readonly MessageBusInterface       $bus,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly AdminUrlGenerator         $adminUrlGenerator,
        private readonly ClubRepository            $clubRepository,
    ) {}

    /**
     * What we would offer for this club, and the whole working behind it.
     *
     * Fetched by the overlay rather than rendered into the page, for the reason the delete modal
     * is built the same way: the user page lists every club a user owns, and inlining a full
     * breakdown per club would put a dozen of them in the HTML to show one.
     */
    #[Route('/admin/clubs/{id}/sale-quote', name: 'admin_club_sale_quote', methods: ['GET'])]
    public function quote(Club $club): Response
    {
        $existing = $this->saleRepository->findLiveForClub((string) $club->getId());
        $user     = $club->getUser();

        return $this->json([
            'clubId'    => (string) $club->getId(),
            'clubName'  => $club->getName(),
            'userEmail' => $user->getUserIdentifier(),
            'otherClubs' => $user->getClubs()
                ->filter(fn (Club $c): bool => $c->getId()->toBinary() !== $club->getId()->toBinary())
                ->map(fn (Club $c): string => $c->getName())
                ->getValues(),
            'breakdown' => $this->valuation->breakdown($club),
            // Non-null means the sell button should never have been offered — the overlay
            // refuses rather than trusting the page it was opened from, which may be stale.
            'existingSale' => $existing === null ? null : [
                'id'     => (string) $existing->getId(),
                'status' => $existing->getStatus()->value,
                'label'  => $existing->getStatus()->label(),
            ],
            'csrfToken' => $this->csrf->getToken('sell_club_' . $club->getId())->getValue(),
        ]);
    }

    /**
     * Authorise the buyout: record it, queue it, return.
     *
     * THE ROW IS WRITTEN BEFORE THE MESSAGE IS DISPATCHED, and that ordering is the point of the
     * row existing. The message carries nothing but an id, so the figure and the note must
     * already be durable when it goes out; an operator's authorisation of a payout cannot live
     * inside a Messenger envelope. It also means a dispatch that fails leaves a PENDING row an
     * operator can see and re-queue, rather than a decision that evaporated.
     */
    #[Route('/admin/clubs/{id}/sale', name: 'admin_club_sale', methods: ['POST'])]
    public function sell(Request $request, Club $club): Response
    {
        $user = $club->getUser();

        $backToUser = $this->redirect(
            $this->adminUrlGenerator
                ->setController(UserCrudController::class)
                ->setAction(Action::DETAIL)
                ->setEntityId($user->getId())
                ->generateUrl(),
        );

        if (!$this->isCsrfTokenValid('sell_club_' . $club->getId(), (string) $request->request->get('_token'))) {
            // Every flash on this page renders as an upper-cased toast with its TYPE DISCARDED,
            // so `danger` looks exactly like `success` — see layout.html.twig. The wording has
            // to carry the outcome on its own.
            $this->addFlash('danger', 'Invalid CSRF token — nothing was sold and nobody was paid.');

            return $backToUser;
        }

        if ($this->saleRepository->findLiveForClub((string) $club->getId()) !== null) {
            // The partial unique index would refuse the insert anyway, but a flush violation
            // closes the EntityManager and turns an ordinary double-click into a 500. Checked
            // first for the same reason UserLedgerService::append() pre-checks its source ref.
            $this->addFlash('warning', sprintf(
                'A sale for %s already exists — nothing was queued a second time.',
                $club->getName(),
            ));

            return $backToUser;
        }

        // The figure the operator typed is the only part of the form we accept; the working is
        // recomputed in recordSale(), so the stored audit is the model's own output and not
        // something a crafted POST could put there.
        $agreed = MoneyInput::toPence($request->request->getString('agreedAmount'));

        if ($agreed === null) {
            // MoneyInput returns null for blank AND for unparseable, and both mean the same
            // thing here: no figure was authorised. It deliberately does not fall back to 0 —
            // a payout of nothing arrived at by mistyping is not a payout anyone approved.
            $this->addFlash('danger', sprintf(
                'Could not read an amount for %s — nothing was queued. Enter a figure in pounds.',
                $club->getName(),
            ));

            return $backToUser;
        }

        if ($agreed < 0) {
            $this->addFlash('danger', 'A buyout can only credit an account — nothing was queued.');

            return $backToUser;
        }

        $sale = $this->recordSale($club, $agreed, $request->request->getString('ledgerNote') ?: null);
        $this->em->flush();

        $this->bus->dispatch(new SellClubMessage((string) $sale->getId()));

        $this->addFlash('success', sprintf(
            'Queued the sale of %s for £%s. The club is deleted when the worker runs.',
            $club->getName(),
            number_format($agreed / 100, 2),
        ));

        return $backToUser;
    }

    /**
     * Sell every club on an account in one authorisation, each at its own operator-set figure.
     *
     * THE SAME WORK ORDER AS sell(), ONE PER CLUB. Each included club gets its own `club_sale`
     * row and its own SellClubMessage, so the worker, the ledger entry ("Club sale — name",
     * idempotent on the sale id) and the scrub are exactly the per-row path's. Nothing is paid or
     * deleted inside this request.
     *
     * ALL OR NOTHING ON THE FIGURES. Every included amount is parsed before any row is written,
     * so one mistyped figure queues nothing rather than half the account. Clubs that already have
     * a live sale are skipped (and named in the flash) rather than failing the whole batch: the
     * page may simply be stale.
     *
     * Only clubs this account owns are considered. The form is keyed by club id, and a crafted
     * POST naming somebody else's club is ignored because the loop runs over the owner's clubs,
     * not over the submitted keys.
     */
    #[Route('/admin/users/{id}/sell-all', name: 'admin_user_sell_all_clubs', methods: ['POST'])]
    public function sellAll(Request $request, User $user): Response
    {
        $backToUser = $this->redirect(
            $this->adminUrlGenerator
                ->setController(UserCrudController::class)
                ->setAction(Action::DETAIL)
                ->setEntityId($user->getId())
                ->generateUrl(),
        );

        if (!$this->isCsrfTokenValid('sell_all_clubs_' . $user->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token — nothing was sold and nobody was paid.');

            return $backToUser;
        }

        /** @var array<string, array{include?: string, amount?: string}> $submitted */
        $submitted = $request->request->all('clubs');

        $clubs = $this->clubRepository->findAllByUser($user);
        $live  = $this->saleRepository->findLiveForClubs(
            array_map(static fn (Club $c): string => (string) $c->getId(), $clubs),
        );

        $toSell  = [];
        $skipped = [];
        $errors  = [];

        foreach ($clubs as $club) {
            $id  = (string) $club->getId();
            $row = $submitted[$id] ?? null;

            if (!is_array($row) || empty($row['include'])) {
                continue;
            }

            if (isset($live[$id])) {
                $skipped[] = $club->getName();
                continue;
            }

            $agreed = MoneyInput::toPence(is_string($row['amount'] ?? null) ? $row['amount'] : null);

            if ($agreed === null) {
                $errors[] = sprintf('could not read the amount for %s', $club->getName());
                continue;
            }

            if ($agreed < 0) {
                $errors[] = sprintf('the amount for %s is negative', $club->getName());
                continue;
            }

            $toSell[] = [$club, $agreed];
        }

        if ($errors !== []) {
            $this->addFlash('danger', 'Nothing was queued: ' . implode('; ', $errors) . '.');

            return $backToUser;
        }

        if ($toSell === []) {
            $this->addFlash('warning', $skipped === []
                ? 'No clubs were ticked — nothing was queued.'
                : sprintf('Nothing was queued: %s already have a sale.', implode(', ', $skipped)));

            return $backToUser;
        }

        $sales = [];
        $total = 0;

        foreach ($toSell as [$club, $agreed]) {
            $sales[] = $this->recordSale($club, $agreed, null);
            $total  += $agreed;
        }

        // One flush for every row, so the batch is durable as a whole before any message goes.
        $this->em->flush();

        foreach ($sales as $sale) {
            $this->bus->dispatch(new SellClubMessage((string) $sale->getId()));
        }

        $this->addFlash('success', sprintf(
            'Queued %d club sale%s for £%s in total. Clubs are deleted when the worker runs.%s',
            count($sales),
            count($sales) === 1 ? '' : 's',
            number_format($total / 100, 2),
            $skipped === [] ? '' : ' Skipped (already sold or queued): ' . implode(', ', $skipped) . '.',
        ));

        return $backToUser;
    }

    /**
     * Persist (not flush) one authorised sale. The working is recomputed here, never taken from
     * the form — see sell().
     */
    private function recordSale(Club $club, int $agreedPence, ?string $ledgerNote): ClubSale
    {
        $breakdown = $this->valuation->breakdown($club);
        $admin     = $this->getUser();

        $sale = new ClubSale(
            $club->getUser(),
            (string) $club->getId(),
            $club->getName(),
            (int) $breakdown['estimatePence'],
            $agreedPence,
            $breakdown,
            $ledgerNote,
            $admin instanceof Admin ? (string) $admin->getId() : null,
            $admin instanceof Admin ? $admin->getEmail() : null,
        );

        $this->em->persist($sale);

        return $sale;
    }
}
