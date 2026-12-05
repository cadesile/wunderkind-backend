<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Club;
use App\Entity\Agent;
use App\Entity\Guardian;
use App\Entity\Investor;
use App\Entity\Player;
use App\Entity\Scout;
use App\Entity\Sponsor;
use App\Entity\Staff;
use App\Enum\CompanySize;
use App\Enum\Country;
use App\Enum\PlayerPosition;
use App\Enum\PlayerStatus;
use App\Enum\RecruitmentSource;
use App\Enum\StaffRole;
use App\Entity\PoolConfig;
use App\Service\CountryContent\CountryContentRegistry;
use App\Repository\AgentRepository;
use App\Repository\InvestorRepository;
use App\Repository\PlayerRepository;
use App\Repository\PoolConfigRepository;
use App\Repository\ScoutRepository;
use App\Repository\SponsorRepository;
use App\Repository\StaffRepository;
use Doctrine\ORM\EntityManagerInterface;

class MarketPoolService
{
    /**
     * How many draws generatePlayersInBand() will spend trying to land ONE player inside a
     * tier's band before giving up on him. Generation is pure CPU with no database round
     * trip, so a discarded draw costs almost nothing. The measured per-draw hit rate ranges
     * from 16% (defenders against tier 1's 40-90 band) to 85% (tier 8's 2-7 band), and 25
     * draws turns even the worst of those into roughly a 1% chance of failing to place a
     * player. Raising it would hide a band nobody can hit — if a band needs more tries than
     * this, the band is wrong, and the caller reporting a short result is how that becomes
     * visible rather than being absorbed as a slower warm.
     */
    public const IN_BAND_ATTEMPTS_PER_PLAYER = 25;

    // ── Nationality → regional cluster ──────────────────────────────────────
    // Used to add regional flavour to SMALL and MEDIUM business names. The mapping itself
    // lives in CountryContentRegistry::businessCluster(), keyed by Country — 'Polish' is the
    // one demonym with no Country case (see Country::fromNationality()'s docblock), so it
    // keeps this tiny standalone fallback instead.
    private const LEGACY_NATIONALITY_MAP = [
        'Polish' => 'eastern_europe',
    ];

    // ── Business cluster location words (MEDIUM business names) ─────────────
    private const BUSINESS_CLUSTERS = [
        'british_isles'  => ['Northern', 'Yorkshire', 'Midlands', 'Westfield', 'Broadshire', 'Crestwood', 'Pennine', 'Lakeland'],
        'central_europe' => ['Rhine', 'Alpine', 'Westmark', 'Nordhaven', 'Mittelfeld', 'Silesian', 'Bavarian', 'Thuringian'],
        'eastern_europe' => ['Vistula', 'Amber', 'Baltica', 'Carpathian', 'Masovian', 'Silesian', 'Pomeranian', 'Podolian'],
        'western_europe' => ['Normandy', 'Atlantic', 'Vendôme', 'Breton', 'Burgundy', 'Aquitaine', 'Provençal', 'Alsatian'],
        'southern_europe' => ['Mediterranean', 'Adriatic', 'Iberian', 'Tuscan', 'Andaluz', 'Ligurian', 'Sardinian', 'Valencian'],
        'south_america'  => ['Pampas', 'Andean', 'Cerrado', 'Plata', 'Gaucho', 'Patagonian', 'Rioplatense', 'Amazonian'],
        'scandinavia'    => ['Nordic', 'Viking', 'Baltic', 'Fjord', 'Boreal', 'Midnight', 'Lapland', 'Archipelago'],
        'west_africa'    => ['Sahel', 'Coastal', 'Savanna', 'Harmattan', 'Gulf', 'Tropical', 'Atlantic', 'Lagoon'],
        'east_asia'      => ['Pacific', 'Sunrise', 'Tokai', 'Hokkai', 'Yangtze', 'Pearl River', 'Mekong', 'Eastern'],
        'north_america'  => ['Heartland', 'Pioneer', 'Liberty', 'Maple', 'Rockies', 'Great Lakes', 'Frontier', 'Interstate'],
        'latin_america'  => ['Azteca', 'Andina', 'Pacífico', 'Caribe', 'Cordillera', 'Sierra Madre', 'Magdalena', 'Altiplano'],
        'middle_east'    => ['Levant', 'Gulf', 'Anatolia', 'Bosphorus', 'Desert Rose', 'Oasis', 'Marmara', 'Red Sea'],
        'south_asia'     => ['Deccan', 'Himalaya', 'Ganges', 'Konkan', 'Malabar', 'Punjab', 'Bengal', 'Coromandel'],
        'north_africa'   => ['Maghreb', 'Nile', 'Sahara', 'Atlas', 'Cyrenaica', 'Carthage', 'Delta', 'Barbary'],
        'southern_africa' => ['Highveld', 'Cape', 'Karoo', 'Drakensberg', 'Zulu Coast', 'Limpopo', 'Bushveld', 'Garden Route'],
        'oceania'        => ['Southern Cross', 'Outback', 'Coral', 'Tasman', 'Harbour', 'Bush', 'Goldfields', 'Sunshine Coast'],
        '_fallback'      => ['Global', 'International', 'Central', 'Northern', 'Eastern', 'Western', 'Continental', 'Universal'],
    ];

    // ── SMALL business name components ───────────────────────────────────────
    private const SMALL_GIVEN_NAMES = [
        'Dave', 'Ricky', 'Terry', 'Gary', 'Mick', 'Pete', 'Tony', 'Billy', 'Bobby',
        'Ian', 'Steve', 'Andy', 'Kev', 'Stu', 'Daz', 'Baz', 'Mo', 'Sal', 'Reg', 'Lenny',
        'Vince', 'Ray', 'Roy', 'Sid', 'Clive', 'Barry', 'Des', 'Neil', 'Alan', 'Phil',
        'Geoff', 'Cliff', 'Den', 'Vic', 'Len', 'Alf', 'Ron', 'Stan', 'Bert', 'Walt',
    ];

    private const SMALL_TRADES = [
        'Plastering', 'Roofing', 'Motors', 'Bakery', 'Butchers', 'Hardware', 'Electrics',
        'Plumbing', 'Carpentry', 'Fencing', 'Groundworks', 'Landscaping', 'Tyres', 'Autos',
        'Print Shop', 'Removals', 'Cleaning', 'Security', 'Catering', 'Flooring',
        'Decorating', 'Signage', 'Welding', 'Drainage', 'Pest Control', 'Locksmithing',
        'Upholstery', 'Glazing', 'Tiling', 'Scaffolding', 'Tree Surgery',
    ];

    private const SMALL_ADJECTIVES = [
        'Village', 'Local', 'Family', 'County', 'High Street', 'Corner', 'Market', 'Friendly',
        'Community', 'Trusty', 'Traditional', 'Heritage', 'Classic', 'Reliable', 'Old Town',
        'Neighbourhood', 'Independent', 'Honest', 'Homegrown', 'Artisan',
    ];

    private const SMALL_PLACE_NOUNS = [
        'Bakery', 'Cafe', 'Garage', 'Workshop', 'Kitchen', 'Diner', 'Stores', 'Services',
        'Supplies', 'Centre', 'Shop', 'Traders', 'Works', 'Yard',
    ];

    // ── MEDIUM business name components ──────────────────────────────────────
    private const MEDIUM_INDUSTRIES = [
        'Logistics', 'Engineering', 'Manufacturing', 'Technology', 'Construction', 'Media',
        'Finance', 'Solutions', 'Consultancy', 'Services', 'Supplies', 'Distribution',
        'Development', 'Recruitment', 'Communications', 'Transport', 'Energy',
        'Healthcare', 'Education', 'Marketing', 'Analytics', 'Procurement', 'Trading',
    ];

    private const MEDIUM_QUALIFIERS = ['Group', 'Ltd', 'Co.', 'Partners', 'Associates', 'Alliance'];

    // ── LARGE (corporate) business name components ────────────────────────────
    private const LARGE_PREFIXES = [
        'Omni', 'Apex', 'Velt', 'Nex', 'Quant', 'Syn', 'Kor', 'Striv', 'Alt', 'Prox',
        'Zenith', 'Axiom', 'Verex', 'Kalis', 'Novus', 'Priva', 'Solus', 'Auro', 'Crest',
        'Davan', 'Elara', 'Forta', 'Helix', 'Inver', 'Karya', 'Macro', 'Norva', 'Orbis',
        'Paragon', 'Quorum', 'Strix', 'Talvex', 'Umbra', 'Vantage', 'Wyrd', 'Xeno',
        'Yotta', 'Zephyr', 'Castor', 'Draken', 'Evren',
    ];

    private const LARGE_COINED_SUFFIXES = [
        'Corp', 'io', 'ra', 'ex', 'ive', 'us', 'a', 'ix', 'on', 'al', 'yx', 'en', 'ar',
    ];

    private const LARGE_CORP_TERMS = [
        'Group', 'Capital', 'Holdings', 'Partners', 'Ventures', 'Global', 'International',
        'Alliance', 'Network', 'Industries', 'Dynamics', 'Systems', 'Collective', 'Advisors',
    ];

    // ── Player attribute configuration ───────────────────────────────────────
    private const ATTRIBUTE_KEYS = ['pace', 'technical', 'vision', 'power', 'stamina', 'heart'];

    private const POSITION_ATTRIBUTES = [
        'DEF' => ['stamina' => [10, 30], 'heart' => [10, 30], 'power' => [10, 30], 'pace' => [5, 20], 'technical' => [5, 20], 'vision' => [5, 20]],
        'GK'  => ['stamina' => [10, 30], 'heart' => [10, 30], 'power' => [10, 30], 'pace' => [5, 20], 'technical' => [5, 20], 'vision' => [5, 20]],
        'MID' => ['vision' => [10, 30], 'technical' => [8, 25], 'stamina' => [8, 25], 'pace' => [5, 20], 'power' => [5, 20], 'heart' => [5, 20]],
        'ATT' => ['pace' => [10, 30], 'technical' => [10, 30], 'power' => [8, 25], 'vision' => [5, 20], 'stamina' => [5, 20], 'heart' => [5, 20]],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PlayerRepository       $playerRepo,
        private readonly StaffRepository        $staffRepo,
        private readonly ScoutRepository        $scoutRepo,
        private readonly AgentRepository        $agentRepo,
        private readonly SponsorRepository      $sponsorRepo,
        private readonly InvestorRepository     $investorRepo,
        private readonly NameGeneratorService   $nameGenerator,
        private readonly PoolConfigRepository   $poolConfigRepo,
        private readonly PlayerGenerationService $playerGen,
        private readonly WorldPackSnapshotBuilder $snapshotBuilder,
        private readonly StaffGenerationService $staffGen,
        private readonly ScoutGenerationService $scoutGen,
        private readonly \App\Service\Economy\WageModelResolver $wageModel,
    ) {}

    // ── Generate ─────────────────────────────────────────────────────────────

    /** @return Player[] */
    public function generatePlayers(int $count, RecruitmentSource $source = RecruitmentSource::YOUTH_INTAKE, ?string $nationality = null): array
    {
        $cfg     = $this->poolConfigRepo->getConfig();
        $agents  = $this->agentRepo->findAll();
        $players = [];

        for ($i = 0; $i < $count; $i++) {
            $position = $this->weightedPosition($cfg);
            $player   = $this->playerGen->generate($position, $source, $nationality);

            $this->finishPoolPlayer($player, $agents, $cfg);
            $players[] = $player;

            if ($i > 0 && $i % 50 === 0) {
                $this->em->flush();
                $this->em->clear(Player::class);
                $agents = $this->agentRepo->findAll();
            }
        }

        $this->em->flush();
        return $players;
    }

    /**
     * Everything that makes a generated Player a POOL row: active status, the legacy
     * country-less wage, an agent roll, guardians. Extracted so the flat warm and the
     * tier-targeted warm below cannot drift apart — the only difference between them is
     * what gets asked of PlayerGenerationService, never what happens to the result.
     *
     * @param Agent[] $agents
     */
    private function finishPoolPlayer(Player $player, array $agents, PoolConfig $cfg): void
    {
        $player->setStatus(PlayerStatus::ACTIVE);

        // THROUGH THE RESOLVER, AND DELIBERATELY WITH NO COUNTRY OR TIER. A pool player is
        // ONE row served to every country at every tier, so there is nothing to price it
        // against at generation time — the figure stored here is always the legacy one, and
        // the turnover model prices a pool player AT SERVE TIME from the requesting club's
        // country and tier (PlayerBrowseSerializer). Flipping the model therefore changes
        // nothing stored about the pool, and flipping back is instant. See
        // WageModelResolver's note on the two populations.
        $player->setContractValue($this->wageModel->playerWeeklyPence($player->getCurrentAbility()));

        $addAgent = false;

        if (!empty($agents)) {
            if($player->getAge() > 18){
                $addAgent = true;
            }
            else if (random_int(1, 100) <= $cfg->getPlayerAgentChancePercent()) {
                $addAgent = true;
            }
        }

        if($addAgent){
            $player->setAgent($agents[array_rand($agents)]);
        }

        // Guardian generation
        $lastName = $player->getLastName();
        $nat      = $player->getNationality();

        $roll = random_int(1, 100);
        if ($roll <= 80) {
            $genderPair = ['male', 'female'];
        } elseif ($roll <= 90) {
            $genderPair = [random_int(0, 1) === 0 ? 'male' : 'female'];
        } else {
            $sameGender = random_int(0, 1) === 0 ? 'male' : 'female';
            $genderPair = [$sameGender, $sameGender];
        }

        $guardianLastName = $lastName !== ''
            ? $lastName
            : $this->nameGenerator->generateLastName($nat);

        foreach ($genderPair as $guardianGender) {
            $guardianFirstName = $this->nameGenerator->generateFirstName($nat);
            $guardian          = new Guardian($guardianFirstName, $guardianLastName, $player, $guardianGender);
            $guardian->setDateOfBirth($this->dobFromAge(random_int(30, 55)));
            $guardian->setDemandLevel(random_int(1, 10));
            $guardian->setLoyaltyToClub(random_int(30, 80));
            $this->em->persist($guardian);
        }

        $this->em->persist($player);
    }

    /**
     * THE SAME GENERATION CALL THE WORLD PACK MAKES, for the pool.
     *
     * WorldPackClubGenerationService generates an NPC side for a known (country, tier): it
     * passes that tier's ability band as the potential range and PoolConfig::firstTeamAgeRange()
     * as the age range, so a tier-1 club is genuinely stronger than a tier-8 one. The flat
     * generatePlayers() above passes neither, because a pool row is served to every country at
     * every tier and has no tier to be generated for.
     *
     * That is fine for browsing and youth, and fatal for the starter pack, which draws from the
     * pool with `currentAbility BETWEEN tier_min AND tier_max`. Nothing in the flat distribution
     * aims at a band, so topping the pool up could never fill one that was empty — more of the
     * same distribution is still none of the band. This method closes that gap by asking
     * PlayerGenerationService for exactly what the world pack asks it for.
     *
     * THE BAND IS A POTENTIAL RANGE, NOT A RESULT. Realised ability is a fraction of potential
     * (PlayerGenerationService::buildAbilityTarget(), age-dependent and youth-capped), so a
     * single draw against a band lands inside it only 29-85% of the time depending on the tier,
     * and when it misses it always misses LOW. Since the starter draw filters on the result,
     * an out-of-band row is worthless to it, so draws are retried and only in-band players are
     * kept. Retries are discarded before persist() — nothing out-of-band reaches the database.
     *
     * @param array{min: int, max: int} $abilityRange the tier band, as resolveAbilityRange() returns it
     * @param array{min: int, max: int} $ageRange     normally PoolConfig::firstTeamAgeRange()
     *
     * @return array{players: Player[], attempts: int} players is at most $count long; short means
     *         the band could not be hit within the attempt budget, which the caller should report
     *         rather than hide
     */
    public function generatePlayersInBand(
        int $count,
        PlayerPosition $position,
        ?string $nationality,
        array $abilityRange,
        array $ageRange,
        RecruitmentSource $source = RecruitmentSource::YOUTH_INTAKE,
        int $attemptsPerPlayer = self::IN_BAND_ATTEMPTS_PER_PLAYER,
    ): array {
        $cfg     = $this->poolConfigRepo->getConfig();
        $agents  = $this->agentRepo->findAll();
        $min     = $abilityRange['min'];
        $max     = max($min, $abilityRange['max']);
        $players = [];
        $attempts = 0;

        for ($i = 0; $i < $count; $i++) {
            $kept = null;

            for ($try = 0; $try < $attemptsPerPlayer; $try++) {
                $attempts++;
                $candidate = $this->playerGen->generate($position, $source, $nationality, $abilityRange, $ageRange);
                $ability   = $candidate->getCurrentAbility();

                if ($ability >= $min && $ability <= $max) {
                    $kept = $candidate;
                    break;
                }
            }

            if ($kept === null) {
                continue;
            }

            $this->finishPoolPlayer($kept, $agents, $cfg);
            $players[] = $kept;

            if ($i > 0 && $i % 50 === 0) {
                $this->em->flush();
                $this->em->clear(Player::class);
                $agents = $this->agentRepo->findAll();
            }
        }

        $this->em->flush();

        return ['players' => $players, 'attempts' => $attempts];
    }

    /** @return Staff[] */
    public function generateStaffForRole(StaffRole $role, int $count, ?string $nationality = null): array
    {
        $staff = [];

        for ($i = 0; $i < $count; $i++) {
            $member = $this->staffGen->build($role, $nationality);

            $this->em->persist($member);
            $staff[] = $member;

            if ($i > 0 && $i % 50 === 0) {
                $this->em->flush();
                $this->em->clear(Staff::class);
            }
        }

        $this->em->flush();
        return $staff;
    }

    /** @return Scout[] */
    public function generateScouts(int $count, ?string $nationality = null): array
    {
        $scouts = [];

        for ($i = 0; $i < $count; $i++) {
            $scout = $this->scoutGen->build($nationality);

            $this->em->persist($scout);
            $scouts[] = $scout;
        }

        $this->em->flush();
        return $scouts;
    }

    /** @return Agent[] */
    public function generateAgents(int $count): array
    {
        $cfg    = $this->poolConfigRepo->getConfig();
        $agents = [];

        for ($i = 0; $i < $count; $i++) {
            $reputation = random_int($cfg->getAgentReputationMin(), $cfg->getAgentReputationMax());
            $rating     = max(1, min(100, $reputation + random_int(-10, 10)));
            $experience = max(5, $reputation - random_int(5, 15));
            $age        = random_int($cfg->getAgentAgeMin(), $cfg->getAgentAgeMax());
            $agentNat   = $this->nameGenerator->getRandomNationality();
            $agentName  = $this->nameGenerator->generateName($agentNat);

            $commissionBase = (int) (800 + ($reputation / 100) * 700);
            $commissionRate = number_format(random_int($commissionBase, $commissionBase + 400) / 100, 2);

            $agent = new Agent($agentName);
            $agent->setReputation($reputation);
            $agent->setRating($rating);
            $agent->setExperience($experience);
            $agent->setCommissionRate($commissionRate);
            $agent->setDob($this->dobFromAge($age));
            $agent->setNationality($agentNat);
            $agent->setJudgements([
                'potential'   => random_int(40, 85),
                'current'     => random_int(40, 85),
                'personality' => random_int(40, 85),
                'technical'   => random_int(40, 85),
                'physical'    => random_int(40, 85),
            ]);

            $this->em->persist($agent);
            $agents[] = $agent;
        }

        $this->em->flush();
        return $agents;
    }

    /** @return Sponsor[] */
    public function generateSponsors(int $count): array
    {
        $sponsors = [];

        for ($i = 0; $i < $count; $i++) {
            $nationality = $this->nameGenerator->getRandomNationality();
            $size        = $this->weightedCompanySize();
            $name        = $this->generateCompanyName($size, $nationality);

            $sponsor = new Sponsor($name);
            $sponsor->setNationality($nationality);
            $sponsor->setSize($size);
            $sponsor->setIsActive(true);

            $this->em->persist($sponsor);
            $sponsors[] = $sponsor;
        }

        $this->em->flush();
        return $sponsors;
    }

    /** @return Investor[] */
    public function generateInvestors(int $count): array
    {
        $investors = [];

        for ($i = 0; $i < $count; $i++) {
            $nationality = $this->nameGenerator->getRandomNationality();
            $size        = $this->weightedCompanySize();
            $name        = $this->generateCompanyName($size, $nationality);

            $investor = new Investor($name);
            $investor->setNationality($nationality);
            $investor->setSize($size);
            $investor->setIsActive(true);

            $this->em->persist($investor);
            $investors[] = $investor;
        }

        $this->em->flush();
        return $investors;
    }

    // ── Fetch ─────────────────────────────────────────────────────────────────

    /** @return Player[] All unassigned pool players, optionally filtered by nationality / ability */
    public function getAvailablePlayers(int $limit = 100, ?string $nationality = null, ?int $abilityMin = null, ?int $abilityMax = null): array
    {
        return $this->playerRepo->findInPool($limit, $nationality, $abilityMin, $abilityMax);
    }

    /** @return Staff[] */
    public function getAvailableCoaches(int $limit = 20, ?int $abilityMin = null, ?int $abilityMax = null): array
    {
        return array_merge(
            $this->staffRepo->findInPool(StaffRole::COACH, $limit, $abilityMin, $abilityMax),
            $this->staffRepo->findInPool(StaffRole::MANAGER, $limit, $abilityMin, $abilityMax),
            $this->staffRepo->findInPool(StaffRole::CHAIRMAN, $limit, $abilityMin, $abilityMax),
            $this->staffRepo->findInPool(StaffRole::FACILITY_MANAGER, $limit, $abilityMin, $abilityMax),
            $this->staffRepo->findInPool(StaffRole::DIRECTOR_OF_FOOTBALL, $limit, $abilityMin, $abilityMax),
        );
    }

    /** @return Scout[] */
    public function getAvailableScouts(int $limit = 10, ?int $experienceMin = null, ?int $experienceMax = null): array
    {
        return $this->scoutRepo->findInPool($limit, $experienceMin, $experienceMax);
    }

    /** @return Agent[] */
    public function getAgents(int $limit = 20, ?int $ratingMin = null, ?int $ratingMax = null): array
    {
        return $this->agentRepo->findInPool($limit, $ratingMin, $ratingMax);
    }

    /** @return Sponsor[] */
    public function getAvailableSponsorPool(int $limit = 20): array
    {
        return $this->sponsorRepo->findInPool($limit);
    }

    /** @return Investor[] */
    public function getAvailableInvestorPool(int $limit = 10): array
    {
        return $this->investorRepo->findInPool($limit);
    }

    // ── Assign ────────────────────────────────────────────────────────────────

    /**
     * Assign a pool entity to a club.
     *
     * Player and Staff: builds a snapshot, deletes the entity from the pool, and returns the snapshot.
     * Scout: no-op (global reference pool, frontend tracks locally). Returns null.
     * Sponsor/Investor: sets club FK and assignedAt. Returns null.
     *
     * @return array|null Snapshot for Player/Staff; null for all other types.
     * @throws \RuntimeException if a Sponsor/Investor is already assigned
     */
    public function assignToClub(mixed $entity, Club $club): array|null
    {
        $now = new \DateTimeImmutable();

        if ($entity instanceof Player) {
            $snapshot = $this->snapshotBuilder->buildPlayerSnapshot($entity);
            $this->em->remove($entity);
            $this->em->flush();
            return $snapshot;
        }

        if ($entity instanceof Staff) {
            $snapshot = $this->snapshotBuilder->buildStaffSnapshot($entity);
            $this->em->remove($entity);
            $this->em->flush();
            return $snapshot;
        }

        if ($entity instanceof Scout) {
            // Scout is a global reference pool entity with no club assignment.
            // The frontend tracks hired scouts locally; no server-side state change needed.
            return null;
        }

        if ($entity instanceof Sponsor) {
            if (!$entity->isInMarketPool()) {
                throw new \RuntimeException('Sponsor is already assigned to a club.');
            }
            $entity->setClub($club);
            $entity->setAssignedAt($now);
            $this->em->flush();
            return null;
        }

        if ($entity instanceof Investor) {
            if (!$entity->isInMarketPool()) {
                throw new \RuntimeException('Investor is already assigned to a club.');
            }
            $entity->setClub($club);
            $entity->setAssignedAt($now);
            $this->em->flush();
            return null;
        }

        throw new \InvalidArgumentException('Unknown entity type for assignment.');
    }

    // ── Replenishment ─────────────────────────────────────────────────────────

    /**
     * Fills each pool up to its configured target.
     * Only generates entities for pools currently below their target.
     *
     * @return string[] Human-readable summary of what was generated.
     */
    public function replenishPool(): array
    {
        $cfg       = $this->poolConfigRepo->getConfig();
        $generated = [];

        if ($this->playerRepo->countInPool() < $cfg->getPlayerPoolTarget()) {
            $this->generatePlayers($cfg->getPlayerPoolTarget());
            $generated[] = $cfg->getPlayerPoolTarget() . ' players';
        }

        foreach ($this->staffRoleTargetMap($cfg) as [$role, $target]) {
            $current = $this->staffRepo->countInPool($role);
            if ($current < $target) {
                $needed = $target - $current;
                $this->generateStaffForRole($role, $needed);
                $generated[] = $needed . ' ' . $role->value . 's';
            }
        }

        if ($this->scoutRepo->count([]) < $cfg->getScoutPoolTarget()) {
            $this->generateScouts($cfg->getScoutPoolTarget());
            $generated[] = $cfg->getScoutPoolTarget() . ' scouts';
        }

        if ($this->sponsorRepo->countInPool() < $cfg->getSponsorPoolTarget()) {
            $this->generateSponsors($cfg->getSponsorPoolTarget());
            $generated[] = $cfg->getSponsorPoolTarget() . ' sponsors';
        }

        if ($this->investorRepo->countInPool() < $cfg->getInvestorPoolTarget()) {
            $this->generateInvestors($cfg->getInvestorPoolTarget());
            $generated[] = $cfg->getInvestorPoolTarget() . ' investors';
        }

        if ($this->agentRepo->count([]) < $cfg->getAgentPoolTarget()) {
            $this->generateAgents($cfg->getAgentPoolTarget());
            $generated[] = $cfg->getAgentPoolTarget() . ' agents';
        }

        return $generated;
    }

    /**
     * Unconditionally generates the target batch count for each entity type,
     * regardless of current pool size.
     *
     * @return string[] Human-readable summary of what was generated.
     */
    public function forceGeneratePool(?string $nationality = null): array
    {
        $cfg       = $this->poolConfigRepo->getConfig();
        $generated = [];

        $this->generatePlayers($cfg->getPlayerPoolTarget(), RecruitmentSource::YOUTH_INTAKE, $nationality);
        $generated[] = $cfg->getPlayerPoolTarget() . ' players';

        foreach ($this->staffRoleTargetMap($cfg) as [$role, $target]) {
            $this->generateStaffForRole($role, $target);
            $generated[] = $target . ' ' . $role->value . 's';
        }

        $this->generateScouts($cfg->getScoutPoolTarget());
        $generated[] = $cfg->getScoutPoolTarget() . ' scouts';

        $this->generateSponsors($cfg->getSponsorPoolTarget());
        $generated[] = $cfg->getSponsorPoolTarget() . ' sponsors';

        $this->generateInvestors($cfg->getInvestorPoolTarget());
        $generated[] = $cfg->getInvestorPoolTarget() . ' investors';

        $this->generateAgents($cfg->getAgentPoolTarget());
        $generated[] = $cfg->getAgentPoolTarget() . ' agents';

        return $generated;
    }

    /**
     * Returns a list of [StaffRole, target] pairs for all 6 non-Scout roles.
     *
     * @return array<array{StaffRole, int}>
     */
    private function staffRoleTargetMap(PoolConfig $cfg): array
    {
        return [
            [StaffRole::COACH,                $cfg->getCoachPoolTarget()],
            [StaffRole::MANAGER,              $cfg->getManagerPoolTarget()],
            [StaffRole::DIRECTOR_OF_FOOTBALL, $cfg->getDirectorOfFootballPoolTarget()],
            [StaffRole::FACILITY_MANAGER,     $cfg->getFacilityManagerPoolTarget()],
            [StaffRole::CHAIRMAN,             $cfg->getChairmanPoolTarget()],
        ];
    }

    // ── Business name generation ──────────────────────────────────────────────

    /** A company name in the style of its size (and, for MEDIUM, its nationality's business towns). */
    public function generateCompanyName(CompanySize $size, string $nationality): string
    {
        return match ($size) {
            CompanySize::SMALL  => $this->generateSmallCompanyName(),
            CompanySize::MEDIUM => $this->generateMediumCompanyName($nationality),
            CompanySize::LARGE  => $this->generateLargeCompanyName(),
        };
    }

    /**
     * SMALL — local, personal, trade-focused.
     * Patterns: "[Name]'s [Trade]" | "The [Adj] [PlaceNoun]" | "[Adj] [Trade]"
     */
    private function generateSmallCompanyName(): string
    {
        return match (random_int(1, 3)) {
            1 => $this->pick(self::SMALL_GIVEN_NAMES) . "'s " . $this->pick(self::SMALL_TRADES),
            2 => 'The ' . $this->pick(self::SMALL_ADJECTIVES) . ' ' . $this->pick(self::SMALL_PLACE_NOUNS),
            3 => $this->pick(self::SMALL_ADJECTIVES) . ' ' . $this->pick(self::SMALL_TRADES),
        };
    }

    /**
     * MEDIUM — regional, professional.
     * Pattern: "[ClusterLocation] [Industry]" with an optional qualifier.
     */
    private function generateMediumCompanyName(string $nationality): string
    {
        $country   = Country::fromNationality($nationality);
        $cluster   = ($country !== null ? CountryContentRegistry::businessCluster($country) : null)
            ?? self::LEGACY_NATIONALITY_MAP[$nationality]
            ?? '_fallback';
        $locations = self::BUSINESS_CLUSTERS[$cluster] ?? self::BUSINESS_CLUSTERS['_fallback'];
        $location  = $this->pick($locations);
        $industry  = $this->pick(self::MEDIUM_INDUSTRIES);

        if (random_int(1, 10) <= 3) {
            return "{$location} {$industry} " . $this->pick(self::MEDIUM_QUALIFIERS);
        }

        return "{$location} {$industry}";
    }

    /**
     * LARGE — abstract/corporate.
     * Patterns:
     *   1. Coined word:  [Prefix][Suffix]                (e.g., "OmniCorp", "Veltra")
     *   2. Named entity: [Prefix][Suffix] [CorpTerm]     (e.g., "Apexio Holdings")
     *   3. Phrase:       [Prefix] [CorpTerm]             (e.g., "Zenith Capital")
     */
    private function generateLargeCompanyName(): string
    {
        return match (random_int(1, 3)) {
            1 => $this->pick(self::LARGE_PREFIXES) . $this->pick(self::LARGE_COINED_SUFFIXES),
            2 => $this->pick(self::LARGE_PREFIXES) . $this->pick(self::LARGE_COINED_SUFFIXES) . ' ' . $this->pick(self::LARGE_CORP_TERMS),
            3 => $this->pick(self::LARGE_PREFIXES) . ' ' . $this->pick(self::LARGE_CORP_TERMS),
        };
    }

    /**
     * Size weighting: 70% Small · 20% Medium · 10% Large.
     */
    private function weightedCompanySize(): CompanySize
    {
        $r = random_int(1, 100);
        return match (true) {
            $r <= 70 => CompanySize::SMALL,
            $r <= 90 => CompanySize::MEDIUM,
            default  => CompanySize::LARGE,
        };
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function pick(array $items): mixed
    {
        return $items[array_rand($items)];
    }

    private function dobFromAge(int $age): \DateTimeImmutable
    {
        $year  = (int) date('Y') - $age;
        $month = random_int(1, 12);
        $day   = random_int(1, 28);
        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }

    /**
     * Bell-curve integer: average of two rand calls approximates a normal distribution.
     */
    private function bellCurveInt(int $min, int $max, int $mean): int
    {
        $a   = random_int($min, $max);
        $b   = random_int($min, $max);
        $raw = (int) round(($a + $b) / 2);
        return (int) round(($raw + $mean) / 2);
    }

    private function weightedPosition(PoolConfig $cfg): PlayerPosition
    {
        $total = $cfg->getPositionWeightGk() + $cfg->getPositionWeightDef()
               + $cfg->getPositionWeightMid() + $cfg->getPositionWeightAtt();
        $r   = random_int(1, max(1, $total));
        $gk  = $cfg->getPositionWeightGk();
        $def = $gk  + $cfg->getPositionWeightDef();
        $mid = $def + $cfg->getPositionWeightMid();
        return match (true) {
            $r <= $gk  => PlayerPosition::GOALKEEPER,
            $r <= $def => PlayerPosition::DEFENDER,
            $r <= $mid => PlayerPosition::MIDFIELDER,
            default    => PlayerPosition::ATTACKER,
        };
    }

    /**
     * Distribute a total attribute budget across the 6 attributes, weighted by position.
     *
     * @return array{pace: int, technical: int, vision: int, power: int, stamina: int, heart: int}
     */
    private function distributeAttributes(PlayerPosition $position, int $total): array
    {
        $posKey = $position->value;
        $ranges = self::POSITION_ATTRIBUTES[$posKey] ?? self::POSITION_ATTRIBUTES['MID'];

        $weights     = [];
        $totalWeight = 0.0;
        foreach (self::ATTRIBUTE_KEYS as $key) {
            $w             = ($ranges[$key][0] + $ranges[$key][1]) / 2.0;
            $weights[$key] = $w;
            $totalWeight  += $w;
        }

        $attrs     = [];
        $allocated = 0;
        $keys      = self::ATTRIBUTE_KEYS;

        foreach ($keys as $idx => $key) {
            if ($idx === count($keys) - 1) {
                $attrs[$key] = max(0, $total - $allocated);
            } else {
                $share       = (int) round($total * $weights[$key] / $totalWeight);
                $share       = min($share, $total - $allocated);
                $attrs[$key] = max(0, $share);
                $allocated  += $attrs[$key];
            }
        }

        return $attrs;
    }
}
