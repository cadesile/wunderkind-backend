<?php

namespace App\Entity;

use App\Entity\Location\Location;
use App\Enum\Formation;
use App\Repository\ClubRepository;
use App\Service\ClubNameNormalizer;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7;

#[ORM\Entity(repositoryClass: ClubRepository::class)]
#[ORM\Index(name: 'idx_club_created_at', columns: ['created_at'])]
// Declared rather than left to Doctrine's auto-named join-column index, so the
// migration's CREATE INDEX and the mapping agree and schema:update stays clean.
#[ORM\Index(name: 'idx_club_world_pack_set', columns: ['world_pack_set_id'])]
// One club of a given name per town.
//
// PARTIAL, and it has to be: home_location_id is NULL for every club founded before the land
// economy existed and for every spoof clone, and PostgreSQL treats NULLs as distinct — so a
// plain unique on these two columns would look enforced while permitting unlimited duplicates
// among exactly the rows that have them. The predicate is spelled as pg_get_expr(indpred,
// indrelid) reports it, per CLAUDE.md; SchemaIsInSyncTest is what catches a mis-spelling.
//
// PER LOCATION, NOT PER COUNTRY, because the name IS the town plus an affix: two "Burnley FC"s
// only collide when both sit at Burnley. Keying it per country would refuse a legitimate second
// club across forty other towns.
#[ORM\UniqueConstraint(
    name: 'uq_club_name_per_location',
    columns: ['home_location_id', 'name_normalised'],
    options: ['where' => '(home_location_id IS NOT NULL)'],
)]
class Club
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private UuidV7 $id;

    #[ORM\Column(length: 100)]
    private string $name;

    /**
     * Canonical comparison form of $name, maintained by setName() and the constructor.
     *
     * Exists so uq_club_name_per_location can be a real database constraint rather than an
     * application convention: "Brescia AS", "brescia as" and "Bréscia  AS" all render as the
     * same name in game, and only a normalised column can express that to an index.
     *
     * ClubNameNormalizer is the single source of those rules and the CLIENT MIRRORS THEM in
     * src/utils/clubName.ts — so the rules must not change here alone.
     */
    #[ORM\Column(length: 100)]
    private string $nameNormalised;

    /**
     * The location this club plays at — the plot its owner claimed when founding it.
     *
     * NULLABLE, and expected to stay so for a long time. Every club founded before the land
     * economy has no plot, and backfilling one would mean inventing a town for a live save. New
     * clubs founded through the land flow set it; the older ones keep NULL and carry on, which
     * is also what keeps uq_club_name_per_location from retroactively rejecting existing names.
     *
     * ON DELETE SET NULL rather than RESTRICT: a location is retired, not deleted (see
     * Location's docblock), so this only fires in the admin-surgery case, where losing the link
     * is much better than blocking the operation.
     */
    #[ORM\ManyToOne(targetEntity: Location::class)]
    #[ORM\JoinColumn(name: 'home_location_id', nullable: true, onDelete: 'SET NULL')]
    private ?Location $homeLocation = null;

    /** Club Reputation score — drives Youth Requests recruitment pipeline */
    #[ORM\Column(type: 'bigint', options: ['unsigned' => true, 'default' => 0])]
    private int $reputation = 0;

    /**
     * Lifetime earnings in pence/cents (integer avoids float precision issues).
     *
     * @deprecated Being phased out in favour of `UserLedger` — see `docs/api/user-ledger.md`.
     * This is a client-supplied running total of every income the club has ever had, which
     * is a different and much looser thing than money the owner actually drew out. Nothing
     * server-side ranks or reports on it any more: the `career_earnings` leaderboard and the
     * landing page's Rich List both read summed `UserLedger` dividend draws instead.
     *
     * Still written on every sync and still emitted by `GET /api/club/status` and the sync
     * response, because the shipped client reads it — removing the field is a later step
     * that needs a coordinated wunderkind-app release. Do not add new readers.
     *
     * Nothing server-side writes it except the sync. The server-side year-end investor payout
     * and dividend that used to read and add to it were removed 2026-11-25 (owner ruling: the
     * device does all financial calculation; only the owner's dividend reaches the server, as
     * a UserLedger DIVIDEND_DRAW).
     */
    #[ORM\Column(type: 'bigint', options: ['unsigned' => true, 'default' => 0])]
    private int $totalCareerEarnings = 0;

    /** Hall of Fame points accumulated across all careers */
    #[ORM\Column(type: 'bigint', options: ['unsigned' => true, 'default' => 0])]
    private int $hallOfFamePoints = 0;

    /** Week number of the most recent valid sync (for anti-cheat) */
    #[ORM\Column(type: 'integer', options: ['unsigned' => true, 'default' => 0])]
    private int $lastSyncedWeek = 0;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSyncedAt = null;

    /**
     * Game week of the newest dividend draw paid to the owner from this club (0 = none yet).
     *
     * Only ever moves forward. A player can go back to an older save (REVERT, or a cloud save)
     * and play the same season end again, and the owner's balance lives here, not in the save,
     * so without this the same season paid out twice. See UserLedgerService.
     */
    #[ORM\Column(type: 'integer', options: ['unsigned' => true, 'default' => 0])]
    private int $lastDividendWeek = 0;

    /**
     * How far dormancy-based reputation decay has already been applied for this club.
     *
     * Exists purely to make app:reputation:decay idempotent and catch-up-safe: the
     * command charges whole days since max(lastSyncedAt, this, createdAt), so running
     * it twice in a day costs nothing and a week of missed cron runs is settled in one
     * pass. Null until the club's first decay — before that, dormancy is measured from
     * lastSyncedAt (or createdAt for a club that has never synced).
     *
     * Deliberately NOT reset on sync: setLastSyncedAt() moves the anchor forward past
     * it anyway, so a syncing club is never charged for days it was active.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $reputationDecayedAt = null;

    /** Target market-pool size for dynamic replenishment (future use) */
    #[ORM\Column(type: 'integer', options: ['unsigned' => true, 'default' => 20])]
    private int $marketPoolSize = 20;

    /** Month number (1–12) at which the financial year starts. Default 4 = April (UK tax year). */
    #[ORM\Column(type: 'smallint', options: ['unsigned' => true, 'default' => 4])]
    private int $financialYearStart = 4;

    /** ISO 3166-1 alpha-2 style country code for the club's home nation (e.g. 'EN', 'IT') */
    #[ORM\Column(length: 2, nullable: true)]
    private ?string $country = null;

    /** Short club abbreviation, up to 5 characters (e.g. 'MAN', 'BARCA') */
    #[ORM\Column(length: 5, nullable: true)]
    private ?string $abbreviation = null;

    /** Set once when POST /api/initialize succeeds. Guards re-initialization (409). */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $worldInitializedAt = null;

    /** Set once when POST /api/initialize/starter succeeds. Guards re-initialization. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $starterInitializedAt = null;

    /**
     * The exact `ampStarter` payload POST /api/initialize/starter answered with the first
     * time it ran, so a retry can be served instead of rejected.
     *
     * This is the only copy. Starter players and staff are pool entities: they are
     * snapshotted and then **deleted** from the database (see Pool Lifecycle in CLAUDE.md),
     * so once the response is built there is nothing left to rebuild it from. Before this
     * column existed, a starter response lost in transit — a cancelled request, a
     * backgrounded app, Sentry `155675759`'s native crash mid-"Assembling your squad…" —
     * left the player permanently stuck: the squad was consumed, and every retry answered
     * 409 "Starter already initialized."
     *
     * Null only for clubs initialized before this shipped; those still get the 409.
     *
     * @var array{players: array, staff: array, scouts: array}|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $starterPackJson = null;

    /**
     * The WorldPackSet this club was served — its starter squad and every league tier
     * came from this one generation, and no other club can be given it.
     *
     * Claimed in the same flush as $starterPackJson at POST /api/initialize/starter, and
     * read by POST /api/initialize/league/{tier} to decide which payload to serve. That
     * is what makes a retried tier call return the same world: without it the tier
     * endpoint would have to pick from the country's buffer again and could hand the
     * second attempt a different one, mixing fixtures and NPC ids across two worlds.
     *
     * Null for clubs initialised before sets existed, and for one served by the live
     * fallback draw when its country had no ready set — both fall back to building the
     * tier inline, uncached. SET NULL on the far side, so pruning a long-claimed set's
     * audit row could never delete a club.
     */
    #[ORM\ManyToOne(targetEntity: \App\Entity\WorldPack\WorldPackSet::class)]
    #[ORM\JoinColumn(name: 'world_pack_set_id', nullable: true, onDelete: 'SET NULL')]
    private ?\App\Entity\WorldPack\WorldPackSet $worldPackSet = null;

    /**
     * Set once when the client completes new-game SETUP. Survives reinstalls.
     *
     * The name is historical. Until 2026-09-29 it meant "the first-launch
     * walkthrough stopped running", written by that tour's own skip handler; the
     * client deleted the walkthrough and, with it, the only thing that ever sent
     * this field — so the column stayed null for every club created between then
     * and 2026-11-02, and the `tutorialCompleted` audience criterion
     * (AudienceCriteriaEvaluator) was silently false for all of them.
     *
     * The client sends it again as of 2026-11-02, with the only completion event
     * still available: setup finished. That is narrower but not vacuous — the club
     * row is created at FOUND CLUB, while setup continues through badge, kits,
     * stadium, eight hire/role steps and the overview, so a club can exist whose
     * setup was abandoned partway. Those are the clubs this column distinguishes.
     *
     * Still owed: a one-off backfill for the clubs created in the gap. They
     * completed setup, but nothing client-side records when, and the client
     * deliberately does not invent a value. `lastSyncedWeek >= 1` is the sound
     * test — it only advances through a sync, which cannot happen until setup has
     * completed. See docs/api/setup-tutorial.md.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $tutorialCompletedAt = null;

    /** Player Agent / PA name assigned at club creation */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $paName = null;

    /**
     * Home kit config — {kit, primary, secondary, shorts, socks}, same shape/enums
     * as NpcClub::$identity's per-variant KitVariant (see CLAUDE.md's Kit & Badge
     * Identity section) and the player/staff appearance system's KitStyle/KitColor/
     * KitPart. Client-supplied and stored verbatim — the app's own kit builder is
     * the source of truth, no server-side per-field validation, same trust model as
     * User::$appearance. Null until the owner customizes it; renders as
     * kit-compositor.js's DEFAULT_KIT_CONFIG until then.
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $homeKitConfig = null;

    /** Away kit config — same shape as $homeKitConfig. */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $awayKitConfig = null;

    /**
     * Badge config — {badgeShape, badgePattern, badgeCentre, initials, badgeFill,
     * badgeTrim, badgeSymbol}, same shape as NpcClub::$identity's flat badge* keys.
     * Client-supplied, stored verbatim — see $homeKitConfig.
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $badgeConfig = null;

    /** Manager personality trait: how hot or cold-tempered the manager is (0–100) */
    #[ORM\Column(type: 'smallint', options: ['unsigned' => true, 'default' => 50])]
    private int $managerTemperament = 50;

    /** Manager personality trait: strictness in enforcing rules and standards (0–100) */
    #[ORM\Column(type: 'smallint', options: ['unsigned' => true, 'default' => 50])]
    private int $managerDiscipline = 50;

    /** Manager personality trait: drive to win trophies and push players hard (0–100) */
    #[ORM\Column(type: 'smallint', options: ['unsigned' => true, 'default' => 50])]
    private int $managerAmbition = 50;

    /** Club cash balance in pence/cents */
    #[ORM\Column(type: 'bigint')]
    private int $balance = 0;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\ManyToOne(inversedBy: 'clubs')]
    #[ORM\JoinColumn(nullable: false)]
    private User $user;

    #[ORM\OneToMany(mappedBy: 'club', targetEntity: Transfer::class)]
    private Collection $transfers;

    #[ORM\OneToMany(mappedBy: 'club', targetEntity: SyncRecord::class, cascade: ['persist', 'remove'])]
    private Collection $syncRecords;

    #[ORM\OneToMany(mappedBy: 'club', targetEntity: LeaderboardEntry::class, cascade: ['persist', 'remove'])]
    private Collection $leaderboardEntries;

    #[ORM\OneToMany(mappedBy: 'club', targetEntity: Investor::class)]
    private Collection $investors;

    #[ORM\OneToMany(mappedBy: 'club', targetEntity: Sponsor::class)]
    private Collection $sponsors;

    #[ORM\OneToMany(mappedBy: 'club', targetEntity: InboxMessage::class, cascade: ['persist', 'remove'])]
    private Collection $inboxMessages;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    private ?League $currentLeague = null;

    #[ORM\Column(type: 'smallint', options: ['default' => 1])]
    private int $currentSeason = 1;

    #[ORM\Column(enumType: Formation::class, options: ['default' => '4-4-2'])]
    private Formation $formation = Formation::F_442;

    /** Latest fan base size snapshot from sync attendance data */
    #[ORM\Column(type: 'integer', options: ['unsigned' => true, 'default' => 0])]
    private int $fanCount = 0;

    /** Latest fan sentiment snapshot (signed range, e.g. -100..100) */
    #[ORM\Column(type: 'smallint', options: ['default' => 0])]
    private int $fanSentiment = 0;

    /** Latest fan morale snapshot (0-100) */
    #[ORM\Column(type: 'smallint', options: ['unsigned' => true, 'default' => 0])]
    private int $fanMorale = 0;

    /** A fan event is booked for the next home game, so the website draws the ground dressed for a carnival. */
    #[ORM\Column(options: ['default' => false])]
    private bool $fanEventBooked = false;

    /** Most recent non-null weekly attendance figure reported by the client */
    #[ORM\Column(type: 'integer', options: ['unsigned' => true, 'default' => 0])]
    private int $lastWeeklyAttendance = 0;

    /** Running accumulator of weekly attendance across the season — source for the 'fanatics' leaderboard */
    #[ORM\Column(type: 'bigint', options: ['unsigned' => true, 'default' => 0])]
    private int $totalSeasonAttendance = 0;

    /** True for admin-generated spoof clubs (see CompetitionSpoofEntrantService) — never set by real client flows. */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $isSpoof = false;

    /**
     * When the club was liquidated at game over (the owner could not save it). Null = trading.
     *
     * A liquidated club no longer stands on its plot: ClubLiquidationService detaches the claim,
     * so the plot stays with the OWNER and a new club can be founded on it. The row itself is
     * kept until `deleteAfter`, then app:clubs:purge-liquidated scrubs it.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $liquidatedAt = null;

    /** When app:clubs:purge-liquidated may delete this club. Set with `liquidatedAt`. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $deleteAfter = null;

    public function __construct(string $name, User $user)
    {
        $this->id                 = new UuidV7();
        $this->name               = $name;
        $this->nameNormalised     = ClubNameNormalizer::normalize($name);
        $this->user               = $user;
        $this->createdAt          = new \DateTimeImmutable();
        $this->transfers          = new ArrayCollection();
        $this->syncRecords        = new ArrayCollection();
        $this->leaderboardEntries = new ArrayCollection();
        $this->investors          = new ArrayCollection();
        $this->sponsors           = new ArrayCollection();
        $this->inboxMessages      = new ArrayCollection();
    }

    public function __toString(): string { return $this->name; }

    public function getId(): UuidV7 { return $this->id; }

    public function getName(): string { return $this->name; }
    /** Keeps name_normalised in step; the unique index depends on it being maintained here. */
    public function setName(string $name): void
    {
        $this->name           = $name;
        $this->nameNormalised = ClubNameNormalizer::normalize($name);
    }

    public function getNameNormalised(): string { return $this->nameNormalised; }

    public function getHomeLocation(): ?Location { return $this->homeLocation; }

    public function setHomeLocation(?Location $location): void
    {
        $this->homeLocation = $location;
    }

    public function getReputation(): int { return $this->reputation; }
    public function setReputation(int $reputation): void { $this->reputation = $reputation; }

    public function getTotalCareerEarnings(): int { return $this->totalCareerEarnings; }
    public function setTotalCareerEarnings(int $amount): void { $this->totalCareerEarnings = $amount; }

    public function getHallOfFamePoints(): int { return $this->hallOfFamePoints; }
    public function setHallOfFamePoints(int $points): void { $this->hallOfFamePoints = $points; }

    public function getLastSyncedWeek(): int { return $this->lastSyncedWeek; }
    public function setLastSyncedWeek(int $week): void { $this->lastSyncedWeek = $week; }

    public function getLastDividendWeek(): int { return $this->lastDividendWeek; }
    public function setLastDividendWeek(int $week): void { $this->lastDividendWeek = max($this->lastDividendWeek, $week); }

    public function getLastSyncedAt(): ?\DateTimeImmutable { return $this->lastSyncedAt; }

    public function getReputationDecayedAt(): ?\DateTimeImmutable { return $this->reputationDecayedAt; }
    public function setReputationDecayedAt(?\DateTimeImmutable $at): void { $this->reputationDecayedAt = $at; }
    public function setLastSyncedAt(?\DateTimeImmutable $at): void { $this->lastSyncedAt = $at; }

    public function getMarketPoolSize(): int { return $this->marketPoolSize; }
    public function setMarketPoolSize(int $size): void { $this->marketPoolSize = $size; }

    public function getFinancialYearStart(): int { return $this->financialYearStart; }
    public function setFinancialYearStart(int $month): void { $this->financialYearStart = $month; }

    public function getCountry(): ?string { return $this->country; }
    public function setCountry(?string $country): void { $this->country = $country; }

    public function getAbbreviation(): ?string { return $this->abbreviation; }
    public function setAbbreviation(?string $abbreviation): void { $this->abbreviation = $abbreviation; }

    public function getWorldInitializedAt(): ?\DateTimeImmutable { return $this->worldInitializedAt; }
    public function setWorldInitializedAt(?\DateTimeImmutable $v): static { $this->worldInitializedAt = $v; return $this; }
    public function isWorldInitialized(): bool { return $this->worldInitializedAt !== null; }

    public function getStarterInitializedAt(): ?\DateTimeImmutable { return $this->starterInitializedAt; }
    public function setStarterInitializedAt(?\DateTimeImmutable $v): static { $this->starterInitializedAt = $v; return $this; }
    public function isStarterInitialized(): bool { return $this->starterInitializedAt !== null; }

    /** @return array{players: array, staff: array, scouts: array}|null */
    public function getStarterPackJson(): ?array { return $this->starterPackJson; }

    public function getWorldPackSet(): ?\App\Entity\WorldPack\WorldPackSet { return $this->worldPackSet; }
    public function setWorldPackSet(?\App\Entity\WorldPack\WorldPackSet $set): static { $this->worldPackSet = $set; return $this; }

    /** @param array{players: array, staff: array, scouts: array}|null $pack */
    public function setStarterPackJson(?array $pack): static { $this->starterPackJson = $pack; return $this; }

    public function getTutorialCompletedAt(): ?\DateTimeImmutable { return $this->tutorialCompletedAt; }
    public function setTutorialCompletedAt(?\DateTimeImmutable $v): static { $this->tutorialCompletedAt = $v; return $this; }
    public function isTutorialCompleted(): bool { return $this->tutorialCompletedAt !== null; }

    public function getPaName(): ?string { return $this->paName; }
    public function setPaName(?string $paName): void { $this->paName = $paName; }

    public function getHomeKitConfig(): ?array { return $this->homeKitConfig; }
    public function setHomeKitConfig(?array $v): void { $this->homeKitConfig = $v; }

    public function getAwayKitConfig(): ?array { return $this->awayKitConfig; }
    public function setAwayKitConfig(?array $v): void { $this->awayKitConfig = $v; }

    public function getBadgeConfig(): ?array { return $this->badgeConfig; }
    public function setBadgeConfig(?array $v): void { $this->badgeConfig = $v; }

    public function getManagerTemperament(): int { return $this->managerTemperament; }
    public function setManagerTemperament(int $v): void { $this->managerTemperament = max(0, min(100, $v)); }

    public function getManagerDiscipline(): int { return $this->managerDiscipline; }
    public function setManagerDiscipline(int $v): void { $this->managerDiscipline = max(0, min(100, $v)); }

    public function getManagerAmbition(): int { return $this->managerAmbition; }
    public function setManagerAmbition(int $v): void { $this->managerAmbition = max(0, min(100, $v)); }

    public function getBalance(): int { return $this->balance; }
    public function setBalance(int $balance): void { $this->balance = $balance; }

    public function addFunds(int $amount): void { $this->balance += $amount; }

    public function deductFunds(int $amount): bool
    {
        if ($this->balance < $amount) {
            return false;
        }
        $this->balance -= $amount;
        return true;
    }

    public function hasDebt(): bool { return $this->balance < 0; }
    public function getDebtAmount(): int { return max(0, -$this->balance); }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function getUser(): User { return $this->user; }

    public function isSpoof(): bool { return $this->isSpoof; }
    public function setSpoof(bool $isSpoof): void { $this->isSpoof = $isSpoof; }

    public function getLiquidatedAt(): ?\DateTimeImmutable { return $this->liquidatedAt; }
    public function getDeleteAfter(): ?\DateTimeImmutable { return $this->deleteAfter; }
    public function isLiquidated(): bool { return $this->liquidatedAt !== null; }

    /** Mark the club liquidated. Idempotent: a second call keeps the first dates. */
    public function markLiquidated(\DateTimeImmutable $at, \DateTimeImmutable $deleteAfter): void
    {
        if ($this->liquidatedAt !== null) {
            return;
        }
        $this->liquidatedAt = $at;
        $this->deleteAfter  = $deleteAfter;
    }

    public function getTransfers(): Collection { return $this->transfers; }
    public function getSyncRecords(): Collection { return $this->syncRecords; }
    public function getLeaderboardEntries(): Collection { return $this->leaderboardEntries; }
    public function getInvestors(): Collection { return $this->investors; }
    public function getSponsors(): Collection { return $this->sponsors; }
    public function getInboxMessages(): Collection { return $this->inboxMessages; }

    public function canAcceptInvestor(float $percentage): bool
    {
        $totalOwned = array_sum(
            $this->investors->map(fn (Investor $i) => $i->getPercentageOwned())->toArray()
        );
        return ($totalOwned + $percentage) < 50.0;
    }

    public function getActiveSponsors(): Collection
    {
        return $this->sponsors->filter(
            fn (Sponsor $s) => $s->getStatus() === \App\Enum\SponsorStatus::ACTIVE
        );
    }

    public function getMonthlyRevenue(): int
    {
        return array_sum(
            $this->getActiveSponsors()->map(fn (Sponsor $s) => $s->getMonthlyPayment())->toArray()
        );
    }



    public function getCurrentLeague(): ?League { return $this->currentLeague; }
    public function setCurrentLeague(?League $v): static { $this->currentLeague = $v; return $this; }

    public function getCurrentSeason(): int { return $this->currentSeason; }
    public function setCurrentSeason(int $v): static { $this->currentSeason = $v; return $this; }

    public function getFormation(): Formation { return $this->formation; }
    public function setFormation(Formation $v): static { $this->formation = $v; return $this; }

    public function getFanCount(): int { return $this->fanCount; }
    public function getFanSentiment(): int { return $this->fanSentiment; }
    public function getFanMorale(): int { return $this->fanMorale; }
    public function isFanEventBooked(): bool { return $this->fanEventBooked; }
    public function getLastWeeklyAttendance(): int { return $this->lastWeeklyAttendance; }
    public function getTotalSeasonAttendance(): int { return $this->totalSeasonAttendance; }

    /**
     * Applies the latest attendance/fan snapshot from a sync payload.
     * fanCount/fanSentiment/fanMorale are authoritative snapshots (latest wins, like reputation/balance).
     * weeklyAttendance, when present, also accumulates into the season total that backs the 'fanatics' leaderboard.
     *
     * @param array{fanCount?: int, fanSentiment?: int, fanMorale?: int, weeklyAttendance?: int|null, fanEventBooked?: bool} $attendance
     */
    public function applyAttendanceSnapshot(array $attendance): void
    {
        $this->fanCount     = (int) ($attendance['fanCount'] ?? $this->fanCount);
        $this->fanSentiment = (int) ($attendance['fanSentiment'] ?? $this->fanSentiment);
        $this->fanMorale    = (int) ($attendance['fanMorale'] ?? $this->fanMorale);
        $this->fanEventBooked = (bool) ($attendance['fanEventBooked'] ?? $this->fanEventBooked);

        $weeklyAttendance = $attendance['weeklyAttendance'] ?? null;
        if ($weeklyAttendance !== null) {
            $this->lastWeeklyAttendance = (int) $weeklyAttendance;
            $this->totalSeasonAttendance += (int) $weeklyAttendance;
        }
    }
}
