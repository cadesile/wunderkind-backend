<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Exchange\ExchangePlayer;
use App\Service\Exchange\ExchangeService;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Website helpers for the Transfer Exchange pages (Courtney, 2026-12-20).
 *
 * `exchange_website_open()` drives the header's Transfers link: hidden until the configured
 * number of sales has completed (exchangeWebsiteMinSales, default 50). Asked once per request.
 */
final class ExchangeExtension extends AbstractExtension
{
    private ?bool $open = null;

    public function __construct(
        private readonly ExchangeService $service,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {}

    public function getFunctions(): array
    {
        return [
            new TwigFunction('exchange_website_open', $this->isOpen(...)),
            new TwigFunction('exchange_player_url', $this->playerUrl(...)),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('exchange_money', self::money(...)),
            new TwigFilter('exchange_left', self::timeLeft(...)),
        ];
    }

    public function isOpen(): bool
    {
        if ($this->open === null) {
            try {
                $this->open = $this->service->isWebsiteOpen();
            } catch (\Throwable) {
                $this->open = false;
            }
        }
        return $this->open;
    }

    public function playerUrl(ExchangePlayer $player): string
    {
        return $this->urlGenerator->generate('public_transfers_player', [
            'id'   => $player->getId()->toBase58(),
            'slug' => PublicDirectoryExtension::slug($player->getName()),
        ]);
    }

    /** England pence as a short price: £950, £431k, £1.2m. */
    public static function money(?int $pence): string
    {
        if ($pence === null) {
            return '—';
        }
        $pounds = $pence / 100;
        if ($pounds >= 1_000_000) {
            $m = $pounds / 1_000_000;
            return '£' . rtrim(rtrim(number_format($m, $m >= 100 ? 0 : 1, '.', ''), '0'), '.') . 'm';
        }
        if ($pounds >= 1_000) {
            return '£' . number_format($pounds / 1_000, 0) . 'k';
        }
        return '£' . number_format($pounds, 0);
    }

    /** Time left on a clock: "2d 4h", "3h 12m", "4m", "ended". */
    public static function timeLeft(\DateTimeInterface $endsAt): string
    {
        $s = $endsAt->getTimestamp() - time();
        if ($s <= 0) {
            return 'ended';
        }
        $d = intdiv($s, 86400);
        $h = intdiv($s % 86400, 3600);
        $m = intdiv($s % 3600, 60);
        if ($d > 0) {
            return sprintf('%dd %dh', $d, $h);
        }
        if ($h > 0) {
            return sprintf('%dh %dm', $h, $m);
        }
        return $m > 0 ? sprintf('%dm', $m) : '<1m';
    }
}
