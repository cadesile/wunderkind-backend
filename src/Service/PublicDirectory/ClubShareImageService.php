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
 * The link-preview picture for a club page (Courtney, 2026-12-28, thread "Create club share
 * images"): a 1200x630 PNG that looks like the top of the page.
 *
 * Drawn by resources/share-image/render-club.mjs under Node, because the badge, kit and stadium
 * sprites only exist as JavaScript; running the page's own compositors keeps the picture and the
 * page the same. A drawing takes about a second, so each club keeps its last picture until
 * something shown on it changes.
 *
 * Only what the public page already shows goes in: never a balance or wages.
 */
class ClubShareImageService
{
    /** Bump after changing the picture's layout, so saved pictures are drawn again. */
    public const DESIGN_VERSION = 1;

    private const KEEP_SECONDS   = 604800;
    private const RENDER_TIMEOUT = 10;

    /** How long a request waits for another drawing to finish before giving up. */
    private const QUEUE_SECONDS = 5;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
        #[Autowire('%kernel.project_dir%/resources/share-image/render-club.mjs')]
        private readonly string $script,
        private readonly string $nodeBinary = 'node',
    ) {}

    /**
     * Changes whenever anything on the picture does.
     *
     * @param array<string, mixed> $club PublicDirectoryService::getClub()
     */
    public function version(array $club): string
    {
        return substr(hash('sha256', self::DESIGN_VERSION . self::payload($club)), 0, 12);
    }

    /**
     * The PNG, or null when it could not be drawn (the caller falls back to the game's crest).
     *
     * @param array<string, mixed> $club PublicDirectoryService::getClub()
     */
    public function png(array $club): ?string
    {
        $version = $this->version($club);
        $draw    = function (ItemInterface $item, bool &$save) use ($club, $version): ?array {
            $item->expiresAfter(self::KEEP_SECONDS);
            $png  = $this->render(self::payload($club));
            $save = $png !== null;

            return $png !== null ? ['version' => $version, 'png' => $png] : null;
        };

        // One entry per club, replaced when out of date, so the cache can't grow with every sync.
        $key   = 'club_share_image_' . $club['id'];
        $saved = $this->cache->get($key, $draw);
        if ($saved !== null && $saved['version'] !== $version) {
            // If the new one can't be drawn, last week's picture still beats the crest.
            $saved = $this->cache->get($key, $draw, INF) ?? $saved;
        }

        return $saved['png'] ?? null;
    }

    /** @param array<string, mixed> $club */
    private static function payload(array $club): string
    {
        return json_encode([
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
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function render(string $payload): ?string
    {
        // One drawing at a time across all requests: this is a public address that starts a
        // process, and a crawler walking every club must not start a dozen at once.
        $lock = @fopen(sys_get_temp_dir() . '/bmc-club-share-image.lock', 'c');
        if ($lock === false || !self::acquire($lock)) {
            $this->logger->info('Club share image skipped: the renderer is busy.');

            return null;
        }

        try {
            $process = new Process([$this->nodeBinary, $this->script], timeout: self::RENDER_TIMEOUT);
            $process->setInput($payload);
            $process->run();
        } catch (ProcessException $e) {
            $this->logger->error('Club share image could not be drawn.', ['exception' => $e]);

            return null;
        } finally {
            fclose($lock);
        }

        $png = $process->getOutput();
        if (!$process->isSuccessful() || !str_starts_with($png, "\x89PNG")) {
            $this->logger->error('Club share image could not be drawn.', [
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
