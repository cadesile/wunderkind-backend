<?php

declare(strict_types=1);

namespace App\Service\PublicDirectory;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The link-preview pictures for club pages and owner profiles (Courtney, 2026-12-28 and
 * 2026-12-30, thread "Create club share images"): 1200x630 PNGs that look like the page.
 *
 * Drawn by resources/share-image/render.mjs under Node, because the badge, kit, avatar and
 * stadium sprites only exist as JavaScript; running the page's own compositors keeps the picture
 * and the page the same. A drawing takes about a second, so each page keeps its last picture
 * until something shown on it changes.
 *
 * Only what the public pages already show goes in: never a balance or wages.
 */
class ShareImageService
{
    public const CLUB  = 'club';
    public const OWNER = 'owner';

    /** Bump after changing the picture's layout, so saved pictures are drawn again. */
    public const DESIGN_VERSION = 1;

    private const KEEP_SECONDS   = 604800;
    private const RENDER_TIMEOUT = 10;

    /** How long a request waits for another drawing to finish before giving up. */
    private const QUEUE_SECONDS = 5;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
        #[Autowire('%kernel.project_dir%/resources/share-image/render.mjs')]
        private readonly string $script,
        private readonly string $nodeBinary = 'node',
    ) {}

    /**
     * Changes whenever anything on the picture does.
     *
     * @param self::CLUB|self::OWNER $kind
     * @param array<string, mixed>   $page PublicDirectoryService::getClub() or getOwner()
     */
    public function version(string $kind, array $page): string
    {
        return substr(hash('sha256', self::DESIGN_VERSION . self::payload($kind, $page)), 0, 12);
    }

    /**
     * The PNG, or null when it could not be drawn (the caller falls back to the game's crest).
     *
     * @param self::CLUB|self::OWNER $kind
     * @param array<string, mixed>   $page PublicDirectoryService::getClub() or getOwner()
     */
    public function png(string $kind, array $page): ?string
    {
        $version = $this->version($kind, $page);
        $draw    = function (ItemInterface $item, bool &$save) use ($kind, $page, $version): ?array {
            $item->expiresAfter(self::KEEP_SECONDS);
            $png  = $this->render(self::payload($kind, $page));
            $save = $png !== null;

            return $png !== null ? ['version' => $version, 'png' => $png] : null;
        };

        // One entry per page, replaced when out of date, so the cache can't grow with every sync.
        $key   = 'share_image_' . $kind . '_' . $page['id'];
        $saved = $this->cache->get($key, $draw);
        if ($saved !== null && $saved['version'] !== $version) {
            // If the new one can't be drawn, last week's picture still beats the crest.
            $saved = $this->cache->get($key, $draw, INF) ?? $saved;
        }

        return $saved['png'] ?? null;
    }

    /** @param array<string, mixed> $page */
    private static function payload(string $kind, array $page): string
    {
        $fields = $kind === self::OWNER ? self::ownerFields($page) : self::clubFields($page);

        return json_encode(['kind' => $kind] + $fields, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @param array<string, mixed> $owner
     *
     * @return array<string, mixed>
     */
    private static function ownerFields(array $owner): array
    {
        $clubs = array_map(static fn (array $c): array => [
            'name'    => $c['name'],
            'league'  => $c['league'],
            'fans'    => $c['fans'],
            'homeKit' => $c['homeKitConfig'],
            'badge'   => $c['badgeConfig'],
        ], $owner['clubs']);
        // Stable sort, so the first is the club whose ground getOwner() returns.
        usort($clubs, static fn (array $a, array $b): int => $b['fans'] <=> $a['fans']);

        return [
            'name'        => $owner['name'],
            'nationality' => $owner['nationality'],
            'since'       => $owner['since']->format('F Y'),
            'drawnPence'  => $owner['drawnPence'],
            'clubs'       => $clubs,
            'plots'       => count($owner['plots']),
            'trophies'    => $owner['trophyCount'],
            'cards'       => $owner['cardCount'],
            'appearance'  => $owner['appearance'],
            'stadium'     => $owner['stadiumConfig'],
        ];
    }

    /**
     * @param array<string, mixed> $club
     *
     * @return array<string, mixed>
     */
    private static function clubFields(array $club): array
    {
        return [
            'name'       => $club['name'],
            'country'    => $club['countryLabel'],
            'tier'       => $club['tier'],
            'season'     => $club['season'],
            'owner'      => $club['owner']['name'],
            'town'       => $club['town'],
            'region'     => $club['region'],
            'league'     => $club['league'],
            'fans'       => $club['fans'],
            'lastCrowd'  => $club['lastCrowd'],
            'trophies'   => $club['trophyCount'],
            'facilities' => $club['facilityCount']['built'],
            'homeKit'    => $club['homeKitConfig'],
            'awayKit'    => $club['awayKitConfig'],
            'badge'      => $club['badgeConfig'],
            'stadium'    => $club['stadiumConfig'],
        ];
    }

    private function render(string $payload): ?string
    {
        // One drawing at a time across all requests: this is a public address that starts a
        // process, and a crawler walking every club must not start a dozen at once.
        $lock = @fopen(sys_get_temp_dir() . '/bmc-share-image.lock', 'c');
        if ($lock === false || !self::acquire($lock)) {
            $this->logger->info('Share image skipped: the renderer is busy.');

            return null;
        }

        try {
            $process = new Process([$this->nodeBinary, $this->script], timeout: self::RENDER_TIMEOUT);
            $process->setInput($payload);
            $process->run();
        } catch (ProcessException $e) {
            $this->logger->error('Share image could not be drawn.', ['exception' => $e]);

            return null;
        } finally {
            fclose($lock);
        }

        $png = $process->getOutput();
        if (!$process->isSuccessful() || !str_starts_with($png, "\x89PNG")) {
            $this->logger->error('Share image could not be drawn.', [
                'exitCode' => $process->getExitCode(),
                'stderr'   => mb_strcut($process->getErrorOutput(), 0, 1000),
            ]);

            return null;
        }

        return $png;
    }

    /** @param resource $lock */
    private static function acquire($lock): bool
    {
        $deadline = microtime(true) + self::QUEUE_SECONDS;
        while (!flock($lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep(100_000);
        }

        return true;
    }
}
