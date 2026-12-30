<?php

namespace App\Controller\Admin;

use App\Admin\BatchSelection;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Dto\BatchActionDto;
use App\Admin\CsvExporter;
use App\Controller\Admin\Batch\BmcBatchActionsTrait;
use App\Entity\User;
use App\Enum\Country;
use App\Form\Type\AppearanceType;
use App\Admin\FacetCounter;
use App\Filter\Admin\AccountTypeFilter;
use App\Filter\Admin\ActivityFilter;
use App\Filter\Admin\ClubsOwnedFilter;
use App\Filter\Admin\SyncCountFilter;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use App\Entity\Club;
use App\Repository\Club\ClubSaleRepository;
use App\Repository\ClubRepository;
use App\Repository\SyncRecordRepository;
use App\Repository\UserLedgerRepository;
use App\Service\Club\ClubSaleValuationService;
use App\Service\SessionRevocationService;
use App\Service\AccountDeletionService;
use App\Service\Account\AccountDeletionGuard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\EmailField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\HttpFoundation\Response;

class UserCrudController extends AbstractCrudController
{
    use BmcBatchActionsTrait;

    public function __construct(
        private readonly SyncRecordRepository $syncRecordRepository,
        private readonly UserLedgerRepository $userLedgerRepository,
        private readonly SessionRevocationService $sessionRevocation,
        private readonly ClubSaleValuationService $saleValuation,
        private readonly ClubSaleRepository $saleRepository,
        private readonly ClubRepository $clubRepository,
        private readonly FacetCounter $facets,
        private readonly BatchSelection $batchSelection,
        private readonly CsvExporter $csvExporter,
        private readonly \Doctrine\ORM\EntityManagerInterface $em,
        private readonly \App\Service\Notification\OwnerNoticeService $ownerNotices,
        private readonly \App\Service\StartingGrantService $startingGrant,
        private readonly AccountDeletionService $accountDeletion,
        private readonly AccountDeletionGuard $deletionGuard,
        private readonly \Psr\Log\LoggerInterface $logger,
        private readonly \App\Service\Club\ClubSaleAuthoriser $saleAuthoriser,
        private readonly \Symfony\Component\Messenger\MessageBusInterface $bus,
    ) {}

    public static function getEntityFqcn(): string
    {
        return User::class;
    }

    public function configureActions(Actions $actions): Actions
    {
        $deleteAction = Action::new('confirmDeleteUser', 'Delete', 'fa fa-user-slash')
            ->linkToUrl(fn(User $entity) => $this->generateUrl('admin_user_delete_info', ['id' => $entity->getId()]))
            ->setHtmlAttributes(['data-delete-trigger' => '1', 'data-delete-mode' => 'user'])
            ->setCssClass('btn btn-sm btn-outline-danger');

        // Icon-only buttons on the index (bmc-iconbtn switches
        // crud/action.html.twig onto the Lucide branch); the detail page is not
        // redesigned and keeps the labelled Font Awesome button.
        $deleteIndex = Action::new('confirmDeleteUser', 'Delete user + clubs', 'user-x')
            ->linkToUrl(fn (User $entity) => $this->generateUrl('admin_user_delete_info', ['id' => $entity->getId()]))
            ->setHtmlAttributes([
                'title'               => 'Delete user + clubs',
                'aria-label'          => 'Delete user and their clubs',
                'data-delete-trigger' => '1',
                'data-delete-mode'    => 'user',
            ])
            ->setCssClass('bmc-iconbtn bmc-iconbtn--danger');

        return $actions
            // NEW/DELETE stay disabled — accounts are created via registration
            // and removed via the account-deletion flow, not admin.
            ->disable(Action::NEW, Action::DELETE)
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->update(Crud::PAGE_INDEX, Action::DETAIL, fn (Action $a) => $a
                ->setLabel('View user')->setIcon('eye')
                ->setHtmlAttributes(['title' => 'View user', 'aria-label' => 'View user'])
                ->setCssClass('bmc-iconbtn'))
            ->update(Crud::PAGE_INDEX, Action::EDIT, fn (Action $a) => $a
                ->setLabel('Edit user')->setIcon('pencil')
                ->setHtmlAttributes(['title' => 'Edit user', 'aria-label' => 'Edit user'])
                ->setCssClass('bmc-iconbtn'))
            ->add(Crud::PAGE_INDEX, $deleteIndex)
            ->add(Crud::PAGE_DETAIL, $deleteAction)
            ->addBatchAction(self::exportCsvAction())
            ->addBatchAction(Action::new('killSessions', 'Kill sessions')
                ->linkToCrudAction('killSessions')
                ->createAsBatchAction())
            ->addBatchAction(Action::new('debugPanelOn', 'Debug panel on')
                ->linkToCrudAction('debugPanelOn')
                ->createAsBatchAction())
            // Goes to a preview page with a typed confirmation, not a window.confirm():
            // data-bmc-preview tells the selection bar to skip its own prompt.
            // Preview page with per-club amounts and a typed confirmation (data-bmc-preview).
            ->addBatchAction(Action::new('sellClubsNotify', 'Sell clubs + notify')
                ->linkToCrudAction('sellClubsNotify')
                ->setHtmlAttributes(['data-bmc-preview' => '1'])
                ->createAsBatchAction())
            ->addBatchAction(Action::new('deleteUsers', 'Delete users + clubs')
                ->linkToCrudAction('deleteUsers')
                ->setHtmlAttributes(['data-bmc-preview' => '1'])
                ->createAsBatchAction());
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('User')
            ->setEntityLabelInPlural('Users')
            // A–Z by owner name, not newest-first: this is the page you arrive
            // at knowing who you are looking for.
            ->setDefaultSort(['name' => 'ASC'])
            ->setPaginatorPageSize(25)
            ->showEntityActionsInlined()
            ->setSearchFields(['email', 'name', 'clubs.name'])
            ->addFormTheme('admin/form/appearance_theme.html.twig')
            ->overrideTemplate('crud/index', 'admin/crud/bmc_index.html.twig')
            ->overrideTemplate('crud/edit', 'admin/user_edit.html.twig');
    }

    /**
     * Injects the clubs/earnings panel shown above the edit form — see
     * templates/admin/user_edit.html.twig, which overrides content_header_wrapper (rendered
     * before the form, not part of it) so the form itself is untouched and still submits
     * normally. Same "override one block of a standard CRUD template" pattern as
     * PlayerCrudController::index()'s playerSummary panel.
     */
    public function edit(AdminContext $context): KeyValueStore|Response
    {
        $responseParameters = parent::edit($context);
        if ($responseParameters instanceof KeyValueStore) {
            /** @var User $user */
            $user = $context->getEntity()->getInstance();

            $responseParameters->set('clubsSummary', $this->buildClubsSummary($user));
            $responseParameters->set('clubKitConfigs', $this->buildClubKitConfigs($user));
            $responseParameters->set('overallBalancePence', $this->userLedgerRepository->getCurrentBalance($user));
            // The edit page's header panel carries the same Kill Session control
            // as the detail page; both need `user` and `activeSessions` in scope
            // for admin/_kill_session_button.html.twig.
            $responseParameters->set('user', $user);
            $responseParameters->set('activeSessions', $this->sessionRevocation->countActiveSessions($user));
        }

        return $responseParameters;
    }

    /**
     * @return array<int, array{club: \App\Entity\Club, latestSync: ?\App\Entity\SyncRecord, dividendsPence: int}>
     */
    private function buildClubsSummary(User $user): array
    {
        $summary = [];
        foreach ($user->getClubs() as $club) {
            $summary[] = [
                'club'           => $club,
                'latestSync'     => $this->syncRecordRepository->findLatestValid($club),
                'dividendsPence' => $this->userLedgerRepository->getTotalDividendsByClub($club),
            ];
        }

        return $summary;
    }

    /**
     * Plain-scalar shape for the kit-compositor.js inline script in user_edit.html.twig — built
     * in PHP rather than with a Twig map()/arrow-function one-liner so the id is a predictable
     * string, not a Twig-version-dependent cast of a UuidV7 object.
     *
     * @return array<int, array{id: string, home: ?array, away: ?array, badge: ?array}>
     */
    private function buildClubKitConfigs(User $user): array
    {
        $configs = [];
        foreach ($user->getClubs() as $club) {
            $configs[] = [
                'id'    => (string) $club->getId(),
                'home'  => $club->getHomeKitConfig(),
                'away'  => $club->getAwayKitConfig(),
                'badge' => $club->getBadgeConfig(),
            ];
        }

        return $configs;
    }

    /**
     * Four columns: who they are, what they own, what kind of account, verified.
     *
     * "Owner" leads with the person's name and drops the email to the sub-line,
     * because an unnamed guest account reads as a wall of UUID otherwise.
     */
    private function indexFields(): iterable
    {
        yield TextField::new('name', 'Owner')
            ->setTemplatePath('admin/field/bmc_cell.html.twig')
            ->formatValue(fn ($v, User $u) => [
                // User::$nationality holds a demonym ("English"), not a code,
                // so it has to be resolved before it can name a flag file.
                // Country::fromNationality() is the existing reverse lookup.
                'flag' => $u->getNationality()
                    ? Country::fromNationality($u->getNationality())?->value
                    : null,
                'text' => $u->getName() ?: 'Unnamed',
                'tone' => $u->getName() ? null : 'dim',
                'sub'  => self::accountLabel($u),
            ]);

        // Up to three badges then "+N" — enough to recognise the account at a
        // glance without the column setting the row height.
        yield IntegerField::new('clubs.count', 'Clubs')
            ->setTemplatePath('admin/field/bmc_cell.html.twig')
            ->setSortable(false)
            ->formatValue(function ($v, User $u): ?array {
                $clubs = $u->getClubs();
                if (0 === $clubs->count()) {
                    return ['text' => 'No clubs', 'tone' => 'dim'];
                }

                $shown = [];
                foreach ($clubs->slice(0, 3) as $club) {
                    $shown[] = ['kit' => $club->getBadgeConfig(), 'title' => $club->getName()];
                }

                return [
                    'imgs' => $shown,
                    'more' => $clubs->count() > 3 ? '+' . ($clubs->count() - 3) : null,
                ];
            });

        yield TextField::new('email', 'Account')
            ->setTemplatePath('admin/field/bmc_cell.html.twig')
            ->formatValue(fn ($v, User $u) => ['chip' => match (true) {
                User::isGuestEmail($u->getEmail()) => ['label' => 'GUEST', 'color' => 'subtle'],
                User::isSpoofEmail($u->getEmail()) => ['label' => 'SPOOF', 'color' => 'warning'],
                default                            => ['label' => 'REAL', 'color' => null],
            }]);

        yield BooleanField::new('isVerified', 'Verified')
            ->setTemplatePath('admin/field/bmc_cell.html.twig')
            ->setTextAlign('center')
            ->formatValue(fn ($v, User $u) => $u->isVerified()
                ? ['text' => '✓', 'tone' => 'positive']
                : ['text' => '—', 'tone' => 'dim']);

        // Latest app release this account called the API from (X-App-Version, 1.3.2 onwards).
        yield TextField::new('lastAppVersion', 'App')
            ->setTemplatePath('admin/field/bmc_cell.html.twig')
            ->formatValue(fn ($v, User $u) => $u->getLastAppVersion() === null
                ? ['text' => '—', 'tone' => 'dim']
                : ['text' => $u->getLastAppVersion(), 'sub' => $u->getLastAppPlatform()]);

        // Unmapped: weeks synced across the user's clubs, read per row (25 small SUMs a page).
        // Sortable through createIndexQueryBuilder() below, since EasyAdmin itself
        // only sorts by mapped properties and silently drops sort[syncs].
        yield IntegerField::new(SyncCountFilter::PROPERTY, 'Weeks synced')
            ->setTemplatePath('admin/field/bmc_cell.html.twig')
            ->setSortable(true)
            ->setTextAlign('right')
            ->formatValue(function ($v, User $u): array {
                $n = $this->syncCountFor($u);

                return ['text' => number_format($n), 'tone' => 0 === $n ? 'dim' : null];
            });
    }

    private function syncCountFor(User $user): int
    {
        return (int) $this->em->createQuery(
            'SELECT COALESCE(SUM(c.lastSyncedWeek), 0) FROM App\Entity\Club c WHERE c.user = :user'
        )->setParameter('user', $user)->getSingleScalarResult();
    }

    /**
     * Adds the one sort EasyAdmin cannot do: by sync count ("most active first").
     *
     * EasyAdmin validates sort[...] against mapped properties and drops anything
     * else, so sort[syncs] reaches here unapplied; the count goes in as a HIDDEN
     * select (entities still come back alone) and replaces the default name order.
     * Every other caller of this method (facet counts, batch "all matching") resets
     * or replaces the select and order, so the extra column never leaks into them.
     */
    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        $qb  = parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters);
        $dir = strtoupper((string) ($searchDto->getCustomSort()[SyncCountFilter::PROPERTY] ?? ''));

        if ('ASC' === $dir || 'DESC' === $dir) {
            $qb->addSelect(\sprintf('(%s) AS HIDDEN bmc_sync_sort', SyncCountFilter::countSubquery($qb, 'entity', 'bmc_sync_sort_q')))
                ->orderBy('bmc_sync_sort', $dir)
                ->addOrderBy('entity.name', 'ASC');
        }

        return $qb;
    }

    /** Email, or a readable stand-in for the machine-generated ones. */
    private static function accountLabel(User $user): string
    {
        $email = $user->getEmail();

        if (User::isGuestEmail($email)) {
            return strstr($email, '@', true) . ' · guest';
        }

        return $email;
    }

    /**
     * Sign the selected users out everywhere.
     *
     * Reuses SessionRevocationService rather than deleting refresh tokens
     * here: revoking a session is two things, not one — the refresh-token rows
     * go, and User::bumpTokenVersion() retires the stateless JWTs already in
     * the wild, which JwtTokenVersionSubscriber checks on every request. Doing
     * only the first would leave a signed-out user signed in until their
     * access token happened to expire.
     */
    #[AdminRoute(path: '/batch/kill-sessions', name: 'batch_kill_sessions', options: ['methods' => ['POST']])]
    public function killSessions(BatchActionDto $batch, AdminContext $context): Response
    {
        $this->assertBatchToken($batch);

        $users = 0;
        $sessions = 0;
        foreach ($this->batchSelection->chunks($batch, $context->getRequest(), $this->matchingQuery($context)) as $chunk) {
            foreach ($chunk as $user) {
                $sessions += $this->sessionRevocation->revokeAllSessions($user);
                ++$users;
            }
        }

        return $this->backToReferrer($context, 'success', \sprintf(
            'Signed out %d %s (%d %s revoked).',
            $users, 1 === $users ? 'user' : 'users',
            $sessions, 1 === $sessions ? 'session' : 'sessions',
        ));
    }

    /**
     * Turn the per-user debug panel on for the selection.
     *
     * One-way by design, matching DebugLoggingResolver: the per-user flag is
     * additive over the global one and can never switch the panel off, so
     * there is no "debug panel off" counterpart that would do what its label
     * promises while the global switch is on.
     */
    #[AdminRoute(path: '/batch/debug-panel-on', name: 'batch_debug_panel_on', options: ['methods' => ['POST']])]
    public function debugPanelOn(BatchActionDto $batch, AdminContext $context): Response
    {
        $this->assertBatchToken($batch);

        $changed = 0;
        foreach ($this->batchSelection->chunks($batch, $context->getRequest(), $this->matchingQuery($context)) as $chunk) {
            foreach ($chunk as $user) {
                if (!$user->isDebugLoggingEnabled()) {
                    $user->setDebugLoggingEnabled(true);
                    ++$changed;
                }
            }
            $this->em->flush();
        }

        return $this->backToReferrer($context, 'success', \sprintf(
            'Debug panel on for %d %s.', $changed, 1 === $changed ? 'user' : 'users',
        ));
    }

    /**
     * Batch "Delete users + clubs" (Courtney, 2026-11-27, go-live cleanup).
     *
     * Two POSTs to the same action. The first, from the selection bar, renders a preview:
     * how many users and clubs will go, and which selected accounts are PROTECTED and kept
     * (AccountDeletionGuard: owner ledger history, plots, admin role, test accounts). The
     * preview's form posts the same batch fields back with a typed phrase ("DELETE 37") and
     * the count the operator saw; only then is anything deleted, and only if the server
     * still finds exactly that many deletable accounts, so a selection that shifted between
     * preview and confirm (a "select all matching" re-runs the filter) is shown again
     * instead of being acted on.
     *
     * Deletion goes through AccountDeletionService::deleteAccountsBulk(), the same set-based
     * path the spoof purge uses.
     */
    #[AdminRoute(path: '/batch/delete-users', name: 'batch_delete_users', options: ['methods' => ['POST']])]
    public function deleteUsers(BatchActionDto $batch, AdminContext $context): Response
    {
        $this->assertBatchToken($batch);
        $request = $context->getRequest();

        $selected = [];
        foreach ($this->batchSelection->chunks($batch, $request, $this->matchingQuery($context)) as $chunk) {
            foreach ($chunk as $user) {
                $selected[] = $user;
            }
        }

        ['deletable' => $deletable, 'protected' => $protected] = $this->deletionGuard->partition($selected);
        $phrase = self::deletePhrase(\count($deletable));

        $typed    = $request->request->get('confirmPhrase');
        $expected = $request->request->get('expectedCount');
        $stale    = null;
        $wrong    = false;

        if (null !== $typed) {
            if ((int) $expected !== \count($deletable)) {
                $stale = (int) $expected;
            } elseif (trim((string) $typed) !== $phrase) {
                $wrong = true;
            } elseif ([] !== $deletable) {
                $result = $this->accountDeletion->deleteAccountsBulk($deletable);

                $this->logger->notice('Admin batch user delete', [
                    'admin'     => $this->getUser()?->getUserIdentifier(),
                    'users'     => $result['users'],
                    'clubs'     => $result['clubs'],
                    'protected' => \count($protected),
                ]);

                return $this->backToReferrer($context, 'success', \sprintf(
                    'Deleted %d %s and %d %s. %d protected %s kept.',
                    $result['users'], 1 === $result['users'] ? 'user' : 'users',
                    $result['clubs'], 1 === $result['clubs'] ? 'club' : 'clubs',
                    \count($protected), 1 === \count($protected) ? 'account' : 'accounts',
                ));
            }
        }

        $byType = ['real' => 0, 'guest' => 0, 'spoof' => 0];
        foreach ($deletable as $user) {
            $email = $user->getEmail();
            ++$byType[User::isSpoofEmail($email) ? 'spoof' : (User::isGuestEmail($email) ? 'guest' : 'real')];
        }

        $reasonCounts = [];
        foreach ($protected as $row) {
            foreach ($row['reasons'] as $reason) {
                $reasonCounts[$reason] = ($reasonCounts[$reason] ?? 0) + 1;
            }
        }

        $clubsByUser = [];
        foreach (array_chunk($deletable, 1000) as $chunk) {
            $rows = $this->em->createQuery(
                'SELECT IDENTITY(c.user) AS uid, COUNT(c.id) AS n FROM App\Entity\Club c WHERE c.user IN (:users) GROUP BY c.user'
            )->setParameter('users', $chunk)->getArrayResult();
            foreach ($rows as $row) {
                $clubsByUser[(string) $row['uid']] = (int) $row['n'];
            }
        }

        $referrer = (string) $request->request->get('referrer', '');

        return $this->render('admin/user_batch_delete.html.twig', [
            'bmcGroup'     => 'Accounts',
            'bmcDomain'    => 'people',
            'selected'     => \count($selected),
            'deletable'    => $deletable,
            'protected'    => $protected,
            'byType'       => $byType,
            'clubCount'    => array_sum($clubsByUser),
            'clubsByUser'  => $clubsByUser,
            'reasonCounts' => $reasonCounts,
            'reasonLabels' => AccountDeletionGuard::LABELS,
            'reasonShort'  => [
                AccountDeletionGuard::LEDGER => 'Owner ledger',
                AccountDeletionGuard::PLOT   => 'Plot',
                AccountDeletionGuard::ADMIN  => 'Admin',
                AccountDeletionGuard::TEST   => 'Test account',
            ],
            'phrase'       => $phrase,
            'stale'        => $stale,
            'wrongPhrase'  => $wrong,
            'listLimit'    => 100,
            'actionUrl'    => $request->getRequestUri(),
            'backUrl'      => '' !== $referrer ? $referrer : $this->container
                ->get(\EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface::class)
                ->setAction(Action::INDEX)->generateUrl(),
            // Re-posted verbatim so the confirm step resolves the same selection the same
            // way (ids, or allMatching + referrer re-running the filter server-side).
            'batchFields'  => [
                'batchActionName'      => $batch->getName(),
                'entityFqcn'           => $batch->getEntityFqcn(),
                'batchActionCsrfToken' => $batch->getCsrfToken(),
                'batchActionUrl'       => (string) $request->request->get('batchActionUrl', ''),
                'allMatching'          => $this->batchSelection->isAllMatching($request) ? '1' : '0',
                'referrer'             => $referrer,
            ],
            'entityIds'    => $batch->getEntityIds(),
        ]);
    }

    /**
     * Batch "Sell clubs + notify" (Courtney, 2026-11-30, post-go-live buyouts).
     *
     * First POST (from the selection bar) renders a preview: every selected owner with their
     * clubs at the current estimate, each amount editable (or set for all at once as a % of
     * estimate), plus the go-live notice with its [PLACEHOLDERS] and channel ticks. Owners who
     * were already sent a device message with the same subject start unticked.
     *
     * The preview posts the same batch fields back with `plan` (JSON: userId => {clubId: amount})
     * and a typed phrase. Then, all or nothing on the figures:
     *   - one club_sale row per ticked club (ClubSaleAuthoriser, same as per-row Sell), one flush,
     *     then one SellClubMessage each — the worker pays "Club sale — name" and scrubs the club;
     *   - one NotifyOwnerAfterSalesMessage per ticked owner, behind their sales on the same queue.
     *     It waits for every sale of theirs (new and already queued) to complete, then fills the
     *     template from the ledger and sends.
     * An owner with nothing to sell, nothing queued and no club-sale credit is skipped, since
     * [LIST_CLUB_SALE_LEDGER_ITEMS] could not be filled for them.
     */
    #[AdminRoute(path: '/batch/sell-clubs-notify', name: 'batch_sell_clubs_notify', options: ['methods' => ['POST']])]
    public function sellClubsNotify(BatchActionDto $batch, AdminContext $context): Response
    {
        $this->assertBatchToken($batch);
        $request = $context->getRequest();

        /** @var array<string, User> $selected */
        $selected = [];
        foreach ($this->batchSelection->chunks($batch, $request, $this->matchingQuery($context)) as $chunk) {
            foreach ($chunk as $user) {
                $selected[$user->getId()->toRfc4122()] = $user;
            }
        }

        $template = \App\Service\Notification\OwnerNoticeService::goLiveTemplate();

        // Clubs of every selected owner, in one query per 1,000 owners.
        /** @var array<string, list<Club>> $clubsByUser */
        $clubsByUser = [];
        $allClubIds  = [];
        foreach (array_chunk(array_values($selected), 1000) as $chunk) {
            $clubs = $this->em->createQuery('SELECT c FROM App\Entity\Club c WHERE c.user IN (:users) ORDER BY c.createdAt ASC')
                ->setParameter('users', $chunk)->getResult();
            foreach ($clubs as $club) {
                $clubsByUser[$club->getUser()->getId()->toRfc4122()][] = $club;
                $allClubIds[] = (string) $club->getId();
            }
        }

        $liveSales = [];
        foreach (array_chunk($allClubIds, 1000) as $ids) {
            $liveSales += $this->saleRepository->findLiveForClubs($ids);
        }

        // Pending sales queued earlier (e.g. by hand): the notice must wait for those too.
        $pendingByUser  = [];
        $hasCreditUsers = [];
        $notifiedUsers  = [];
        foreach (array_chunk(array_values($selected), 1000) as $chunk) {
            foreach ($this->em->createQuery('SELECT s FROM App\Entity\Club\ClubSale s WHERE s.user IN (:users) AND s.status = :pending')
                ->setParameter('users', $chunk)->setParameter('pending', \App\Enum\Club\ClubSaleStatus::PENDING)->getResult() as $sale) {
                $pendingByUser[$sale->getUser()->getId()->toRfc4122()][] = (string) $sale->getId();
            }
            foreach ($this->em->createQuery('SELECT DISTINCT IDENTITY(l.user) AS uid FROM App\Entity\UserLedger l WHERE l.user IN (:users) AND l.type = :t')
                ->setParameter('users', $chunk)->setParameter('t', \App\Enum\UserLedgerEntryType::CLUB_SALE)->getArrayResult() as $row) {
                $hasCreditUsers[(string) $row['uid']] = true;
            }
            foreach ($this->em->createQuery("SELECT DISTINCT IDENTITY(l.user) AS uid FROM App\\Entity\\UserLedger l WHERE l.user IN (:users) AND l.type = :t AND l.description LIKE '%(gift)'")
                ->setParameter('users', $chunk)->setParameter('t', \App\Enum\UserLedgerEntryType::STARTING_GRANT)->getArrayResult() as $row) {
                $hasCreditUsers[(string) $row['uid']] = true;
            }
            foreach ($this->em->createQuery('SELECT DISTINCT IDENTITY(m.targetUser) AS uid FROM App\Entity\AdminMessage m WHERE m.targetUser IN (:users) AND m.title = :title')
                ->setParameter('users', $chunk)->setParameter('title', mb_substr($template['subject'], 0, 150))->getArrayResult() as $row) {
                $notifiedUsers[(string) $row['uid']] = true;
            }
        }

        $error = null;
        $plan  = null;

        /** @var array<string, int> $giftByUser what "Gift starter balance" would pay each owner now */
        $giftByUser = [];
        foreach ($selected as $uid => $user) {
            $giftByUser[$uid] = $this->startingGrant->giftPreview($user)['giftPence'];
        }

        if (null !== $request->request->get('confirmPhrase')) {
            $plan = json_decode((string) $request->request->get('plan', ''), true);
            $subject  = trim((string) $request->request->get('subject'));
            $body     = trim((string) $request->request->get('body'));
            $pushBody = trim((string) $request->request->get('push_body'));
            $sendEmail  = $request->request->getBoolean('send_email');
            $sendDevice = $request->request->getBoolean('send_device');
            $sendPush   = $sendDevice && $request->request->getBoolean('send_push');

            $toSell   = [];
            $toNotify = [];
            $skipped  = [];
            $problems = [];

            if (!\is_array($plan) || [] === $plan) {
                $problems[] = 'no owners were ticked';
            }
            if ('' === $subject || '' === $body) {
                $problems[] = 'subject and message are both required';
            }
            if (!$sendEmail && !$sendDevice) {
                $problems[] = 'tick email or device message';
            }
            if ($sendPush && '' === $pushBody) {
                $problems[] = 'push is on but the push text is empty';
            }

            foreach (\is_array($plan) ? $plan : [] as $uid => $ownerPlan) {
                $user = $selected[(string) $uid] ?? null;
                $clubAmounts = \is_array($ownerPlan) ? ($ownerPlan['clubs'] ?? []) : null;
                $gift = \is_array($ownerPlan) && !empty($ownerPlan['gift']) ? ($giftByUser[(string) $uid] ?? 0) : 0;
                if (null === $user || !\is_array($clubAmounts)) {
                    $problems[] = 'the selection changed since the preview (reload it)';
                    break;
                }
                $owned = [];
                foreach ($clubsByUser[(string) $uid] ?? [] as $club) {
                    $owned[(string) $club->getId()] = $club;
                }
                $sales = [];
                foreach ($clubAmounts as $clubId => $amount) {
                    $club = $owned[(string) $clubId] ?? null;
                    if (null === $club) {
                        $problems[] = sprintf('a club for %s is no longer on the account (reload)', $user->getEmail());
                        continue;
                    }
                    if (isset($liveSales[(string) $clubId])) {
                        continue; // already queued or sold; its pending id is waited on below
                    }
                    $pence = \App\Service\Admin\MoneyInput::toPence(\is_scalar($amount) ? (string) $amount : null);
                    if (null === $pence || $pence < 0) {
                        $problems[] = sprintf('could not read the amount for %s', $club->getName());
                        continue;
                    }
                    $sales[] = [$club, $pence];
                }

                $willHaveCredit = isset($hasCreditUsers[(string) $uid])
                    || [] !== ($pendingByUser[(string) $uid] ?? [])
                    || $gift > 0
                    || [] !== array_filter($sales, static fn (array $s): bool => $s[1] > 0);

                if (!$willHaveCredit) {
                    $skipped[] = $user->getEmail();
                    continue;
                }

                array_push($toSell, ...$sales);
                $toNotify[(string) $uid] = [$user, $sales, $gift > 0];
            }

            if ([] === $problems && trim((string) $request->request->get('confirmPhrase')) !== self::sellNotifyPhrase(\count($toNotify))) {
                $problems[] = sprintf('type %s exactly to confirm', self::sellNotifyPhrase(\count($toNotify)));
            }

            if ([] === $problems && [] === $toNotify) {
                $problems[] = 'no ticked owner has anything to be paid or notified about';
            }

            if ([] === $problems) {
                $admin   = $this->getUser();
                $admin   = $admin instanceof \App\Entity\Admin ? $admin : null;
                $saleIds = [];
                $total   = 0;

                foreach ($toNotify as $uid => [$user, $sales, $_gift]) {
                    foreach ($sales as [$club, $pence]) {
                        $sale = $this->saleAuthoriser->authorise($club, $pence, null, $admin);
                        $saleIds[$uid][] = $sale;
                        $total += $pence;
                    }
                }

                $this->em->flush();

                // Starter gifts are written now, before any notice is queued, so they are already
                // in the ledger when the notice fills [LIST_CLUB_SALE_LEDGER_ITEMS] and
                // [BALANCE_AMOUNT]. giftToMax() is idempotent per account.
                $gifted = 0;
                $giftPence = 0;
                foreach ($toNotify as $uid => [$user, $_sales, $wantsGift]) {
                    if ($wantsGift) {
                        $entry = $this->startingGrant->giftToMax($user);
                        if (null !== $entry) {
                            ++$gifted;
                            $giftPence += $entry->getAmountPence();
                        }
                    }
                }

                $sold = 0;
                foreach ($toNotify as $uid => $_) {
                    $ids = $pendingByUser[$uid] ?? [];
                    foreach ($saleIds[$uid] ?? [] as $sale) {
                        $this->bus->dispatch(new \App\Message\Club\SellClubMessage((string) $sale->getId()));
                        $ids[] = (string) $sale->getId();
                        ++$sold;
                    }
                    $this->bus->dispatch(new \App\Message\Club\NotifyOwnerAfterSalesMessage(
                        $uid, $ids, $subject, $body, $pushBody, $sendEmail, $sendDevice, $sendPush,
                        \App\Enum\MessageDisplayType::MODAL_BLOCKING->value,
                        $admin !== null ? (string) $admin->getId() : null,
                    ));
                }

                $this->logger->notice('Admin batch sell clubs + notify', [
                    'admin'  => $admin?->getEmail(),
                    'owners' => \count($toNotify),
                    'sales'  => $sold,
                    'pence'  => $total,
                    'gifts'  => $gifted,
                    'giftPence' => $giftPence,
                ]);

                return $this->backToReferrer($context, 'success', sprintf(
                    'Queued %d club %s (£%s) and %d %s. Clubs are paid and deleted as the worker runs; each notice goes once that owner\'s sales are done.%s',
                    $sold, 1 === $sold ? 'sale' : 'sales', number_format($total / 100, 2),
                    \count($toNotify), (1 === \count($toNotify) ? 'notice' : 'notices') . ($gifted > 0 ? sprintf(', gifted £%s starter balance to %d %s', number_format($giftPence / 100, 2), $gifted, 1 === $gifted ? 'owner' : 'owners') : ''),
                    [] === $skipped ? '' : ' Skipped (nothing to pay or notify): ' . implode(', ', \array_slice($skipped, 0, 20)) . (\count($skipped) > 20 ? '…' : '') . '.',
                ));
            }

            $error = 'Nothing was queued: ' . implode('; ', array_unique($problems)) . '.';
            $template = ['subject' => $subject, 'body' => $body, 'pushBody' => $pushBody];
        }

        $rows = [];
        foreach ($selected as $uid => $user) {
            $clubRows = [];
            foreach ($clubsByUser[$uid] ?? [] as $club) {
                $cid  = (string) $club->getId();
                $sale = $liveSales[$cid] ?? null;
                $clubRows[] = [
                    'id'       => $cid,
                    'name'     => $club->getName(),
                    'estimate' => null === $sale ? (int) $this->saleValuation->breakdown($club)['estimatePence'] : null,
                    'sale'     => $sale,
                ];
            }
            $sellable = array_filter($clubRows, static fn (array $c): bool => null === $c['sale']);
            $rows[] = [
                'id'        => $uid,
                'user'      => $user,
                'clubs'     => $clubRows,
                'pending'   => \count($pendingByUser[$uid] ?? []),
                'credited'  => isset($hasCreditUsers[$uid]),
                'notified'  => isset($notifiedUsers[$uid]),
                'gift'      => $giftByUser[$uid] ?? 0,
                'eligible'  => [] !== $sellable || isset($hasCreditUsers[$uid]) || [] !== ($pendingByUser[$uid] ?? []) || ($giftByUser[$uid] ?? 0) > 0,
            ];
        }

        $referrer = (string) $request->request->get('referrer', '');

        return $this->render('admin/user_batch_sell_notify.html.twig', [
            'bmcGroup'    => 'Accounts',
            'bmcDomain'   => 'people',
            'rows'        => $rows,
            'template'    => $template,
            'error'       => $error,
            // On a refused confirm, the operator's own ticks and figures are put back.
            'plan'        => \is_array($plan) ? $plan : null,
            'actionUrl'   => $request->getRequestUri(),
            'backUrl'     => '' !== $referrer ? $referrer : $this->container
                ->get(\EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface::class)
                ->setAction(Action::INDEX)->generateUrl(),
            'batchFields' => [
                'batchActionName'      => $batch->getName(),
                'entityFqcn'           => $batch->getEntityFqcn(),
                'batchActionCsrfToken' => $batch->getCsrfToken(),
                'batchActionUrl'       => (string) $request->request->get('batchActionUrl', ''),
                'allMatching'          => $this->batchSelection->isAllMatching($request) ? '1' : '0',
                'referrer'             => $referrer,
            ],
            'entityIds'   => $batch->getEntityIds(),
        ]);
    }

    /** What the operator types to confirm the bulk sale, e.g. "NOTIFY 37". */
    public static function sellNotifyPhrase(int $owners): string
    {
        return 'NOTIFY ' . $owners;
    }

    /** What the operator types to confirm, e.g. "DELETE 37". */
    public static function deletePhrase(int $count): string
    {
        return 'DELETE ' . $count;
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(AccountTypeFilter::new())
            ->add(BooleanFilter::new('isVerified', 'Verified'))
            ->add(ClubsOwnedFilter::new())
            ->add(SyncCountFilter::new())
            ->add(ActivityFilter::new('lastLoginAt', 'Last login', [
                'Active' => ActivityFilter::ACTIVE,
                'Lapsed' => ActivityFilter::DORMANT,
                'Never'  => ActivityFilter::NEVER,
            ]))
            ->add(DateTimeFilter::new('createdAt', 'Created'))
            ->add(TextFilter::new('lastAppVersion', 'App version'));
    }

    public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
    {
        if (Crud::PAGE_INDEX !== $responseParameters->get('pageName')) {
            return $responseParameters;
        }

        $context = $this->getContext();
        $qb      = $this->em->createQueryBuilder();

        $responseParameters->set('bmcGroup', 'Accounts');
        $responseParameters->set('bmcDomain', 'people');
        $responseParameters->set('bmcTotal', $this->em->getRepository(User::class)->count([]));
        $responseParameters->set('bmcSearchPlaceholder', 'Email, owner, club');
        $responseParameters->set('bmcSegmentLabels', ['isVerified' => ['0' => 'NO', '1' => 'YES']]);
        $responseParameters->set('bmcHints', [
            'lastLoginAt' => [ActivityFilter::ACTIVE => '≤ 7d', ActivityFilter::DORMANT => '> 7d'],
            'email'       => [AccountTypeFilter::GUEST => 'device-bound', AccountTypeFilter::SPOOF => 'admin-made'],
        ]);
        $responseParameters->set('bmcWidths', ['clubs.count' => 160, 'email' => 112, 'isVerified' => 96, SyncCountFilter::PROPERTY => 96]);

        $responseParameters->set('bmcFacets', $this->facets->count(
            $this,
            $context,
            new FieldCollection(iterator_to_array($this->indexFields())),
            $responseParameters->get('filters'),
            [
                'email'        => AccountTypeFilter::countExpression(),
                'isVerified'   => 'entity.isVerified',
                'id'           => ClubsOwnedFilter::countExpression($qb),
                SyncCountFilter::PROPERTY => SyncCountFilter::countExpression($qb),
                'lastLoginAt'  => ActivityFilter::countExpression('entity.lastLoginAt'),
            ],
            ['bmc_activity_cutoff' => new \DateTimeImmutable('-' . ActivityFilter::CUTOFF_DAYS . ' days')],
        ));

        return $responseParameters;
    }

    public function configureFields(string $pageName): iterable
    {
        if (Crud::PAGE_INDEX === $pageName) {
            yield from $this->indexFields();

            return;
        }

        yield IdField::new('id')->hideOnForm();
        yield EmailField::new('email');
        yield IntegerField::new('clubs.count', 'Clubs')
            ->formatValue(fn($v, User $u) => $u->getClubs()->count())
            ->setSortable(false)
            ->hideOnForm();
        // Both are system-managed timestamps (createdAt has no setter at all) —
        // read-only everywhere now that EDIT is enabled, not just displayed.
        yield DateTimeField::new('lastLoginAt', 'Last Login')
            ->setFormat('yyyy-MM-dd HH:mm')
            ->hideOnForm();
        yield DateTimeField::new('createdAt', 'Created')
            ->setFormat('yyyy-MM-dd HH:mm')
            ->hideOnForm();
        yield TextField::new('lastAppVersion', 'App version')->hideOnForm()->hideOnIndex();
        yield TextField::new('lastAppPlatform', 'App platform')->hideOnForm()->hideOnIndex();
        yield DateTimeField::new('lastAppVersionAt', 'App version seen')
            ->setFormat('yyyy-MM-dd HH:mm')
            ->hideOnForm()->hideOnIndex();

        // ── Panel: Owner Identity ────────────────────────────────────────────
        yield FormField::addFieldset('Owner Identity', 'fa fa-user-circle')->hideOnIndex();

        yield TextField::new('name')->setRequired(false);
        yield TextField::new('nationality')->setRequired(false);
        yield ChoiceField::new('gender')
            ->setChoices(['Male' => 'male', 'Female' => 'female'])
            ->setRequired(false);
        yield DateField::new('dob')->setLabel('Date of Birth')->setRequired(false);

        yield Field::new('appearance')
            ->setFormType(AppearanceType::class)
            ->setFormTypeOptions(['person_type' => 'staff'])
            ->onlyOnForms();

        // ── Panel: Cloud saves ───────────────────────────────────────────────
        yield FormField::addFieldset('Cloud saves', 'fa fa-cloud')->hideOnIndex();
        yield BooleanField::new('cloudSavesEnabled', 'Cloud saves')
            ->renderAsSwitch(false)
            ->hideOnIndex()
            ->setHelp(
                'Lets this account push its clubs to the cloud and pull them onto another phone. '
                . 'Turning it off stops new pushes only: clubs already in the cloud can still be pulled.'
            );
        yield DateTimeField::new('cloudSavesUntil', 'Cloud saves until')
            ->setRequired(false)
            ->hideOnIndex()
            ->setHelp('When pushing stops. Leave empty for no end date.');

        // ── Panel: Developer / Debug ─────────────────────────────────────────
        yield FormField::addFieldset('Developer / Debug', 'fa fa-bug')->hideOnIndex();

        // Rendered as a plain yes/no on the index rather than EasyAdmin's inline AJAX
        // switch (renderAsSwitch(false)): this exposes a panel that logs every API request
        // and response for the account, so it should take opening the edit form, not a
        // stray click while scanning a user list.
        yield BooleanField::new('debugLoggingEnabled', 'Debug panel')
            ->renderAsSwitch(false)
            ->setHelp(
                'Shows the <strong>cog icon</strong> in this account\'s bottom navigation, opening the '
                . 'in-app debug log panel that records all API requests and responses. Use this to debug '
                . 'one player without exposing the panel to everyone. '
                . 'Additive only: the global switch (Game Config &rarr; Developer / Debug) already turns '
                . 'the panel on for every account, so this flag only has an effect while that one is off, '
                . 'and can never turn the panel off for this account. '
                . 'Takes effect on the account\'s next authenticated <code>GET /api/game-config</code>.'
            );
    }

    /**
     * The account overview, including what each of its clubs is worth.
     *
     * VALUATIONS ARE COMPUTED PER CLUB ON EVERY RENDER, not stored. The figure depends on the
     * club's last-synced balance and reputation and on the CURRENT price of the land under it,
     * all three of which move without this page being involved — a cached estimate would be a
     * stale number presented as an offer. Each one is a handful of indexed reads (the club's
     * facility rows, its active claim or its town), and a user owns a few clubs, not thousands.
     *
     * The live sales are fetched in ONE query for all of the user's clubs rather than per row,
     * which is what ClubSaleRepository::findLiveForClubs() exists for.
     */
    public function detail(AdminContext $context): Response
    {
        /** @var User $user */
        $user = $context->getEntity()->getInstance();

        // QUERIED, NOT READ OFF $user->getClubs(). The inverse side is not synced when a Club is
        // constructed, so a User already in the identity map can hand back an empty collection
        // that never lazy-loads — AccountDeletionService avoids the same collection for the same
        // reason, and here it would silently render an account as having no clubs to sell.
        $clubs = $this->clubRepository->findAllByUser($user);

        $valuations = [];

        foreach ($clubs as $club) {
            $valuations[(string) $club->getId()] = $this->saleValuation->breakdown($club);
        }

        return $this->render('admin/user_profile.html.twig', [
            'user'           => $user,
            'clubs'          => $clubs,
            'activeSessions' => $this->sessionRevocation->countActiveSessions($user),
            'valuations'     => $valuations,
            'sales'          => $this->saleRepository->findLiveForClubs(
                array_map(static fn (Club $c): string => (string) $c->getId(), $clubs),
            ),
            // "Gift starter balance" (UserStarterGiftController): what a gift would pay now.
            'starterGift'    => $this->startingGrant->giftPreview($user),
            // The Notify form (UserNotifyController): go-live template prefilled from this
            // account, how many devices a push would reach, and notices already sent.
            'notify'         => [
                'defaults'    => $this->ownerNotices->defaultsFor($user, $clubs),
                'pushDevices' => $this->ownerNotices->countPushDevices($user),
                'previous'    => $this->ownerNotices->previousNotices($user),
            ],
        ]);
    }
}
