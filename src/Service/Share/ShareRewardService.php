<?php

declare(strict_types=1);

namespace App\Service\Share;

use App\Entity\Club;
use App\Entity\Share\ShareLink;
use App\Entity\Share\ShareVisit;
use App\Entity\User;
use App\Enum\UserLedgerEntryType;
use App\Repository\GameConfigRepository;
use App\Repository\Share\ShareLinkRepository;
use App\Repository\Share\ShareVisitRepository;
use App\Service\UserLedgerService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Share rewards (Courtney, 2026-12-18, phase 2 of "Build owner profiles and club sharing").
 *
 * Two rewards, both paid into the owner ledger, both admin values in Game Config:
 *
 *   1. SHARE_REWARD, flat, when the owner shares from the app, at most once per
 *      `shareRewardCooldownHours`. A share inside the cooldown still gets a link; it just
 *      pays nothing.
 *   2. SHARE_VISIT_REWARD, per unique visitor who opens the link's page, up to
 *      `shareVisitRewardsPerLink` per link and `shareVisitRewardsPerDay` per owner per UTC day.
 *
 * WHY VISITS AND NOT "POSTED": the app can't confirm a post was made (Android's share sheet
 * reports nothing, iOS only that a target was picked), and paying for the tap alone is what
 * the flat reward's cooldown is for. A visit is the one thing the server can see.
 *
 * A visit is only counted from the page's own script (directory.js sends it after the page
 * has been open a couple of seconds), so link-preview fetchers, which read the HTML and run no
 * script, never count. Known bot browser strings are refused as a second line.
 *
 * The backend writes these ledger rows itself, like the starting grant: they are owner money
 * earned on the website, not club money, so the "all finance on device" rule is untouched and
 * nothing here reaches a club balance.
 */
class ShareRewardService
{
    private const CODE_ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
    private const CODE_LENGTH = 8;

    /** Browser strings that are never a person: link unfurlers, crawlers, scripts, headless. */
    private const BOT_PATTERN = '/bot|crawl|spider|slurp|preview|facebookexternalhit|facebot|embedly|whatsapp|telegram|discord|slack|skype|vkshare|pinterest|linkedin|quora|tumblr|bitly|curl|wget|python|httpclient|okhttp|go-http|java\/|headless|lighthouse|phantom|puppeteer|playwright|selenium/i';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ShareLinkRepository $links,
        private readonly ShareVisitRepository $visits,
        private readonly GameConfigRepository $gameConfig,
        private readonly UserLedgerService $ledger,
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
    ) {}

    /**
     * Record a share and pay the flat reward if the cooldown allows.
     *
     * @return array{link: ShareLink, paidPence: int, nextRewardAt: ?\DateTimeImmutable}
     */
    public function share(User $user, string $kind, ?Club $club, string $moment, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $rewardPence = $this->gameConfig->getConfig()->getShareRewardPounds() * 100;
        $payNow = $rewardPence > 0 && $this->cooldownEndsAt($user, $now) === null;

        $link = new ShareLink($this->newCode(), $user, $club, $kind, $moment, $now);
        $this->em->persist($link);
        $this->em->flush();

        $paid = 0;
        if ($payNow) {
            $this->ledger->append(
                $user,
                $link->getClub(),
                UserLedgerEntryType::SHARE_REWARD,
                $rewardPence,
                'share_link',
                $link->getCode(),
                $link->getClub() !== null ? 'Shared ' . $link->getClub()->getName() : 'Shared your owner profile',
                $now,
            );
            $link->setRewardPence($rewardPence);
            $this->em->flush();
            $paid = $rewardPence;
        }

        return ['link' => $link, 'paidPence' => $paid, 'nextRewardAt' => $this->cooldownEndsAt($user, $now)];
    }

    /** When sharing next pays the flat reward, or null if the next share would pay. */
    public function cooldownEndsAt(User $user, ?\DateTimeImmutable $now = null): ?\DateTimeImmutable
    {
        $now ??= new \DateTimeImmutable();
        $hours = $this->gameConfig->getConfig()->getShareRewardCooldownHours();
        if ($hours <= 0) {
            return null;
        }
        $last = $this->links->findLatestRewarded($user);
        if ($last === null) {
            return null;
        }
        $ends = $last->getCreatedAt()->modify('+' . $hours . ' hours');

        return $ends > $now ? $ends : null;
    }

    /**
     * Count one visit to a shared page and pay for it if it is new and within the caps.
     *
     * Returns what happened, for tests and logs. The public endpoint answers 204 whatever it
     * is, so a visitor learns nothing about the owner's rewards.
     *
     * @return 'unknown'|'bot'|'repeat'|'counted'|'paid'
     */
    public function recordVisit(string $code, string $ip, string $userAgent, ?\DateTimeImmutable $now = null): string
    {
        $now ??= new \DateTimeImmutable();
        $link = self::isValidCode($code) ? $this->links->findOneByCode($code) : null;
        if ($link === null) {
            return 'unknown';
        }
        if (trim($userAgent) === '' || preg_match(self::BOT_PATTERN, $userAgent) === 1) {
            return 'bot';
        }

        $config = $this->gameConfig->getConfig();
        $owner = $link->getUser();
        $visitPence = $config->getShareVisitRewardPounds() * 100;
        $visit = new ShareVisit($link, $this->visitorHash($ip, $userAgent), $now);

        // The unique (link, visitor) index is the dedupe: a repeat fails here and pays nothing.
        // Plain DBAL so a duplicate doesn't close the entity manager.
        try {
            $this->em->getConnection()->insert('share_visit', [
                'id'            => (string) $visit->getId(),
                'share_link_id' => (string) $link->getId(),
                'owner_id'      => (string) $owner->getId(),
                'visitor_hash'  => $visit->getVisitorHash(),
                'reward_pence'  => 0,
                'created_at'    => $now->format('Y-m-d H:i:s'),
            ]);
        } catch (UniqueConstraintViolationException) {
            return 'repeat';
        }

        $pay = $visitPence > 0
            && $link->getPaidVisitCount() < $config->getShareVisitRewardsPerLink()
            && $this->visits->countPaidForOwnerSince($owner, $now->setTime(0, 0)) < $config->getShareVisitRewardsPerDay();

        if ($pay) {
            $this->ledger->append(
                $owner,
                $link->getClub(),
                UserLedgerEntryType::SHARE_VISIT_REWARD,
                $visitPence,
                'share_visit',
                (string) $visit->getId(),
                'Someone opened your shared link',
                $now,
            );
            $this->em->getConnection()->update('share_visit', ['reward_pence' => $visitPence], ['id' => (string) $visit->getId()]);
        }

        $link->countVisit($pay ? $visitPence : 0);
        $this->em->flush();

        return $pay ? 'paid' : 'counted';
    }

    public static function isValidCode(string $code): bool
    {
        return preg_match('/^[1-9A-HJ-NP-Za-km-z]{' . self::CODE_LENGTH . '}$/', $code) === 1;
    }

    private function visitorHash(string $ip, string $userAgent): string
    {
        return hash_hmac('sha256', $ip . '|' . $userAgent, $this->secret);
    }

    private function newCode(): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = '';
            for ($i = 0; $i < self::CODE_LENGTH; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
            if ($this->links->findOneByCode($code) === null) {
                return $code;
            }
        }

        throw new \RuntimeException('Could not find a free share code.');
    }
}
