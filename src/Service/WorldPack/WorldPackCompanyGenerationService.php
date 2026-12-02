<?php

namespace App\Service\WorldPack;

use App\Enum\CompanySize;
use App\Repository\LeagueRepository;
use App\Service\ClubInitializationService;
use App\Service\MarketPoolService;
use App\Service\SponsorLogoFactory;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\UuidV7;

/**
 * A world pack's own sponsor and investor companies (Courtney, 2026-12-02).
 *
 * Generated per pack, so every world has its own varied set, and served once to the device,
 * which keeps them in its local sponsors and investors tables. From then on the user's club and
 * every NPC club draw their sponsors and investors from those tables; nothing is fetched again.
 * One company may sponsor or back several clubs at once (Courtney, 2026-12-02 11:19); the pool is
 * sized so that is rare, and is a constant to raise if it is not.
 *
 * Nothing is persisted as a Sponsor or Investor row: these companies live in the pack, then on
 * the device. The market pool (`/api/market/data`) is a separate, older population kept for app
 * builds that still read it.
 *
 * Shapes match the market payload, so the app reads both with one transform:
 *   sponsors:  {id, company, size, nationality, logo}
 *   investors: {id, company, size, nationality, expectedReturnPercentage}
 */
class WorldPackCompanyGenerationService
{
    /** Sponsors per league tier, clamped. ~20 clubs a tier with up to ~3 deals each, shared. */
    public const SPONSORS_PER_TIER = 40;
    public const SPONSORS_MIN      = 60;
    public const SPONSORS_MAX      = 400;

    /** Investors per league tier, clamped. Few clubs take more than one. */
    public const INVESTORS_PER_TIER = 15;
    public const INVESTORS_MIN      = 30;
    public const INVESTORS_MAX      = 150;

    /**
     * Size mix, percent. Heavier on MEDIUM/LARGE than the market pool's 70/20/10, because every
     * top-division club in the world signs from this pool and the top tiers only take LARGE.
     */
    private const SIZE_WEIGHTS = ['small' => 45, 'medium' => 35, 'large' => 20];

    public function __construct(
        private readonly MarketPoolService $marketPool,
        private readonly LeagueRepository $leagueRepository,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @return array{sponsors: list<array<string, mixed>>, investors: list<array<string, mixed>>}
     */
    public function generateForPack(string $country): array
    {
        $tiers = max(1, count($this->leagueRepository->findByCountry($country)));

        $result = $this->generate(
            $country,
            self::clamp($tiers * self::SPONSORS_PER_TIER, self::SPONSORS_MIN, self::SPONSORS_MAX),
            self::clamp($tiers * self::INVESTORS_PER_TIER, self::INVESTORS_MIN, self::INVESTORS_MAX),
        );

        $this->logger->info('world_pack.companies.generated', [
            'country'   => $country,
            'tiers'     => $tiers,
            'sponsors'  => count($result['sponsors']),
            'investors' => count($result['investors']),
        ]);

        return $result;
    }

    /**
     * @return array{sponsors: list<array<string, mixed>>, investors: list<array<string, mixed>>}
     */
    public function generate(string $country, int $sponsorCount, int $investorCount): array
    {
        $nationality = ClubInitializationService::countryToNationality($country) ?? $country;

        $sponsors = [];
        $names    = [];
        foreach (self::sizes(max(0, $sponsorCount)) as $size) {
            $id      = (new UuidV7())->toRfc4122();
            $company = $this->uniqueName($size, $nationality, $names);
            $sponsors[] = [
                'id'          => $id,
                'company'     => $company,
                'size'        => $size->value,
                'nationality' => $nationality,
                'logo'        => SponsorLogoFactory::generate($id, $company),
            ];
        }

        $investors = [];
        $names     = [];
        foreach (self::sizes(max(0, $investorCount)) as $size) {
            $investors[] = [
                'id'                       => (new UuidV7())->toRfc4122(),
                'company'                  => $this->uniqueName($size, $nationality, $names),
                'size'                     => $size->value,
                'nationality'              => $nationality,
                // The stake each size takes, as Investor::getExpectedReturnPercentage().
                'expectedReturnPercentage' => match ($size) {
                    CompanySize::SMALL  => 5,
                    CompanySize::MEDIUM => 10,
                    CompanySize::LARGE  => 20,
                },
            ];
        }

        return ['sponsors' => $sponsors, 'investors' => $investors];
    }

    /**
     * A name not yet used in this list. The generators draw from finite word lists, so after a
     * few tries a repeat is accepted with a numeral rather than looping.
     *
     * @param array<string, true> $used
     */
    private function uniqueName(CompanySize $size, string $nationality, array &$used): string
    {
        for ($try = 0; $try < 8; $try++) {
            $name = $this->marketPool->generateCompanyName($size, $nationality);
            if (!isset($used[$name])) {
                $used[$name] = true;

                return $name;
            }
        }
        $n = 2;
        while (isset($used["{$name} {$n}"])) {
            $n++;
        }
        $used["{$name} {$n}"] = true;

        return "{$name} {$n}";
    }

    /**
     * Exactly $count sizes in the SIZE_WEIGHTS mix (largest remainder), shuffled.
     *
     * @return list<CompanySize>
     */
    public static function sizes(int $count): array
    {
        $out   = [];
        $total = array_sum(self::SIZE_WEIGHTS);
        $given = 0;
        foreach (self::SIZE_WEIGHTS as $value => $weight) {
            $n = (int) floor($count * $weight / $total);
            $given += $n;
            for ($i = 0; $i < $n; $i++) {
                $out[] = CompanySize::from($value);
            }
        }
        // Remainders go to the smallest sizes first.
        $values = array_keys(self::SIZE_WEIGHTS);
        for ($i = 0; $given < $count; $i++, $given++) {
            $out[] = CompanySize::from($values[$i % count($values)]);
        }
        shuffle($out);

        return $out;
    }

    private static function clamp(int $v, int $min, int $max): int
    {
        return max($min, min($max, $v));
    }
}
