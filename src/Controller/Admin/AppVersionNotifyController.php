<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Admin;
use App\Enum\MessageDisplayType;
use App\Message\Notice\NotifyUserMessage;
use App\Service\AppVersion;
use App\Service\Notification\OwnerNoticeService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Comms › Notify by app version (Courtney, 2026-12-18): message every account on a given app
 * release, e.g. "you are on 1.3.1, please download 1.3.2".
 *
 * The cohort comes from User::$lastAppVersion, which AppVersionRecorderSubscriber keeps from the
 * `X-App-Version` header. Releases before 1.3.2 send no version, so they form one "Not reported"
 * bucket; it also holds accounts that have not opened the app since the header shipped.
 *
 * Channels are the user-page Notify form's (OwnerNoticeService): email, a DIRECT_USER device
 * message, optional push. Each recipient is one NotifyUserMessage on the async queue, so a send
 * to a thousand accounts returns at once. A real send needs "NOTIFY <n>" typed, where n is the
 * recipient count recomputed on that same request. "Send test to me" emails only the signed-in
 * admin and queues nothing.
 *
 * Reached through /admin?routeName=admin_notify_by_version (see src/Controller/Admin/CLAUDE.md).
 */
#[IsGranted('ROLE_ADMIN')]
class AppVersionNotifyController extends AbstractController
{
    public const NONE = '__none__';

    private const ACTIVE_DAYS = [0, 7, 30, 90];

    public function __construct(
        private readonly Connection $connection,
        private readonly OwnerNoticeService $notices,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
    ) {}

    #[Route('/admin/notify-by-version', name: 'admin_notify_by_version', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $activeDays = (int) $request->request->get('active_days', $request->query->get('active_days', 0));
        $activeDays = in_array($activeDays, self::ACTIVE_DAYS, true) ? $activeDays : 0;

        $buckets = $this->buckets($activeDays);
        $latest  = $this->latestVersion($buckets) ?? '1.3.2';

        $form = [
            'versions'    => [],
            'platform'    => '',
            'activeDays'  => $activeDays,
            'subject'     => self::defaultSubject($latest),
            'body'        => self::defaultBody($latest),
            'pushBody'    => self::defaultPush($latest),
            'sendEmail'   => true,
            'sendDevice'  => true,
            'sendPush'    => true,
            'displayType' => MessageDisplayType::MODAL_BLOCKING->value,
        ];
        $error      = null;
        $recipients = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('notify_by_version', (string) $request->request->get('_token'))) {
                $this->addFlash('danger', 'Invalid CSRF token. Nothing was sent.');

                return $this->back($activeDays);
            }

            $platform = AppVersion::normalisePlatform((string) $request->request->get('platform')) ?? '';
            $versions = array_values(array_filter(
                array_map('strval', $request->request->all('versions')),
                static fn (string $v): bool => $v === self::NONE || AppVersion::normalise($v) !== null,
            ));

            $form = [
                'versions'    => $versions,
                'platform'    => $platform,
                'activeDays'  => $activeDays,
                'subject'     => trim((string) $request->request->get('subject')),
                'body'        => trim((string) $request->request->get('body')),
                'pushBody'    => trim((string) $request->request->get('push_body')),
                'sendEmail'   => $request->request->getBoolean('send_email'),
                'sendDevice'  => $request->request->getBoolean('send_device'),
                'sendPush'    => $request->request->getBoolean('send_device') && $request->request->getBoolean('send_push'),
                'displayType' => (MessageDisplayType::tryFrom((string) $request->request->get('display_type')) ?? MessageDisplayType::MODAL_BLOCKING)->value,
            ];

            $ids        = $versions === [] ? [] : $this->recipientIds($versions, $platform, $activeDays);
            $recipients = count($ids);
            $mode       = (string) $request->request->get('mode');

            if ($mode === 'test' || $mode === 'send') {
                $error = $this->validate($form, $mode);
            }

            if ($error === null && $mode === 'test') {
                $admin = $this->getUser();
                if (!$admin instanceof Admin) {
                    $error = 'Could not work out your admin email for the test.';
                } else {
                    $to = $this->notices->sendEmailTo(
                        $admin->getEmail(),
                        '[TEST] ' . str_replace('[OWNER_NAME]', 'Chairman', $form['subject']),
                        str_replace('[OWNER_NAME]', 'Chairman', $form['body']),
                    );
                    $this->addFlash('success', sprintf('Test email sent to %s. Nothing was sent to players.', $to));
                }
            }

            if ($error === null && $mode === 'send') {
                if ($ids === []) {
                    $error = 'No accounts match the ticked versions.';
                } elseif (trim((string) $request->request->get('confirmPhrase')) !== self::phrase($recipients)) {
                    $error = sprintf('Type %s exactly to confirm (the count is recomputed on every send).', self::phrase($recipients));
                } else {
                    $admin   = $this->getUser();
                    $adminId = $admin instanceof Admin ? (string) $admin->getId() : null;

                    foreach ($ids as $id) {
                        $this->bus->dispatch(new NotifyUserMessage(
                            $id, $form['subject'], $form['body'], $form['pushBody'],
                            $form['sendEmail'], $form['sendDevice'], $form['sendPush'],
                            $form['displayType'], $adminId,
                        ));
                    }

                    $this->logger->notice('Admin notice queued by app version', [
                        'versions'   => $versions,
                        'platform'   => $platform,
                        'activeDays' => $activeDays,
                        'recipients' => $recipients,
                        'admin'      => $admin instanceof Admin ? $admin->getEmail() : null,
                    ]);

                    $this->addFlash('success', sprintf(
                        'Queued for %d account%s (%s). They go out as the queue worker runs.',
                        $recipients,
                        $recipients === 1 ? '' : 's',
                        implode(', ', array_filter([
                            $form['sendEmail'] ? 'email, except guest accounts' : null,
                            $form['sendDevice'] ? 'device message' : null,
                            $form['sendPush'] ? 'push' : null,
                        ])),
                    ));

                    return $this->back($activeDays);
                }
            }
        }

        return $this->render('admin/notify_by_version.html.twig', [
            'bmcGroup'   => 'Comms',
            'bmcTitle'   => 'Notify by app version',
            'buckets'    => $buckets,
            'form'       => $form,
            'error'      => $error,
            'recipients' => $recipients,
            'phrase'     => $recipients !== null ? self::phrase($recipients) : null,
            'none'       => self::NONE,
            'activeDaysOptions' => self::ACTIVE_DAYS,
        ]);
    }

    public static function phrase(int $recipients): string
    {
        return 'NOTIFY ' . $recipients;
    }

    /** @param array<string, mixed> $form */
    private function validate(array $form, string $mode): ?string
    {
        if ($form['subject'] === '' || $form['body'] === '') {
            return 'Subject and message are both required.';
        }
        if ($mode === 'send' && !$form['sendEmail'] && !$form['sendDevice']) {
            return 'Tick at least one channel.';
        }
        if ($form['sendPush'] && $form['pushBody'] === '') {
            return 'Push is on but the push text is empty.';
        }

        $unfilled = array_values(array_diff(
            $this->notices->unfilledPlaceholders($form['subject'], $form['body'], $form['sendPush'] ? $form['pushBody'] : ''),
            ['[OWNER_NAME]'],
        ));

        return $unfilled === [] ? null : sprintf('Only [OWNER_NAME] is filled per player. Remove %s.', implode(', ', $unfilled));
    }

    /**
     * Accounts per reported version and platform, newest version first, "Not reported" last.
     *
     * @return list<array{version: string, label: string, ios: int, android: int, other: int, total: int, lastSeen: ?string}>
     */
    private function buckets(int $activeDays): array
    {
        [$where, $params] = $this->activeClause($activeDays);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT last_app_version AS v, last_app_platform AS p, COUNT(*) AS n, MAX(last_app_version_at) AS seen
               FROM "user" WHERE ' . $where . ' GROUP BY last_app_version, last_app_platform',
            $params,
        );

        $out = [];
        foreach ($rows as $r) {
            $key = $r['v'] ?? self::NONE;
            $out[$key] ??= [
                'version'  => $key,
                'label'    => $key === self::NONE ? 'Not reported (before 1.3.2, or not opened since)' : $key,
                'ios'      => 0,
                'android'  => 0,
                'other'    => 0,
                'total'    => 0,
                'lastSeen' => null,
            ];
            $n    = (int) $r['n'];
            $slot = in_array($r['p'], ['ios', 'android'], true) ? $r['p'] : 'other';
            $out[$key][$slot]  += $n;
            $out[$key]['total'] += $n;
            if ($r['seen'] !== null && ($out[$key]['lastSeen'] === null || $r['seen'] > $out[$key]['lastSeen'])) {
                $out[$key]['lastSeen'] = (string) $r['seen'];
            }
        }

        $out = array_values($out);
        usort($out, static function (array $a, array $b): int {
            if ($a['version'] === self::NONE || $b['version'] === self::NONE) {
                return ($a['version'] === self::NONE) <=> ($b['version'] === self::NONE);
            }

            return AppVersion::compare($b['version'], $a['version']);
        });

        return $out;
    }

    /** @param list<array{version: string}> $buckets */
    private function latestVersion(array $buckets): ?string
    {
        foreach ($buckets as $b) {
            if ($b['version'] !== self::NONE) {
                return $b['version'];
            }
        }

        return null;
    }

    /**
     * @param list<string> $versions reported versions, and/or NONE for "not reported"
     * @return list<string> user ids
     */
    private function recipientIds(array $versions, string $platform, int $activeDays): array
    {
        [$where, $params, $types] = $this->activeClause($activeDays) + [2 => []];

        $reported = array_values(array_filter($versions, static fn (string $v): bool => $v !== self::NONE));
        $parts    = [];
        if ($reported !== []) {
            $parts[]            = 'last_app_version IN (:versions)';
            $params['versions'] = $reported;
            $types['versions']  = ArrayParameterType::STRING;
        }
        if (in_array(self::NONE, $versions, true)) {
            $parts[] = 'last_app_version IS NULL';
        }
        $where .= ' AND (' . implode(' OR ', $parts) . ')';

        if ($platform !== '') {
            $where             .= ' AND last_app_platform = :platform';
            $params['platform'] = $platform;
        }

        return array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT id FROM "user" WHERE ' . $where . ' ORDER BY id',
            $params,
            $types,
        ));
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function activeClause(int $activeDays): array
    {
        if ($activeDays <= 0) {
            return ['1 = 1', []];
        }

        // Last login or last app call, whichever is later: the version header only exists
        // from 1.3.2, so "Not reported" accounts have only their login date to go on.
        return [
            "GREATEST(COALESCE(last_login_at, 'epoch'), COALESCE(last_app_version_at, 'epoch')) >= :since",
            ['since' => (new \DateTimeImmutable(sprintf('-%d days', $activeDays)))->format('Y-m-d H:i:sP')],
        ];
    }

    private function back(int $activeDays): Response
    {
        return $this->redirect($this->generateUrl('admin', array_filter([
            'routeName'   => 'admin_notify_by_version',
            'active_days' => $activeDays ?: null,
        ])));
    }

    private static function defaultSubject(string $latest): string
    {
        return sprintf('Build My Club %s is out', $latest);
    }

    private static function defaultPush(string $latest): string
    {
        return sprintf('Chairman [OWNER_NAME], version %s is ready. Update from your app store to keep playing.', $latest);
    }

    private static function defaultBody(string $latest): string
    {
        return <<<TXT
Chairman [OWNER_NAME],

A new version of Build My Club ({$latest}) is now available.

Please update from Google Play or the App Store to keep playing. Your owner account, avatar and clubs are safe.

See you in the dugout!
TXT;
    }
}
