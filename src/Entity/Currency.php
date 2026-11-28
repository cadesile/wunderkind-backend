<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\CurrencyRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A currency the app can DISPLAY money in (Courtney, 2026-11-28).
 *
 * DISPLAY ONLY. Every financial value in both repositories stays in GBP pence. A row here
 * only tells the app how to show a GBP figure in another currency: multiply by `perGbp`, then
 * format with this row's symbol, separators and decimals. Nothing converted is ever stored,
 * compared or used in an affordability check, on the server or on the device.
 *
 * FIXED GAME RATES, NOT A LIVE FEED. An admin edits `perGbp` by hand. The rows ship to the
 * device on GET /api/game-config (`currencies`) and in the app's bundled offline defaults, so
 * the app converts with no network.
 *
 * GBP IS THE BASE and is pinned: its rate is always 1 and it cannot be disabled or deleted
 * (enforced in CurrencyCrudController), because it is the fallback the app renders whenever a
 * save's currency is unknown.
 *
 * Each CountryProfile picks its currency by `currencyCode`, a soft reference to `code` here.
 */
#[ORM\Entity(repositoryClass: CurrencyRepository::class)]
#[ORM\Table(name: 'currency')]
#[ORM\HasLifecycleCallbacks]
class Currency
{
    public const BASE_CODE = 'GBP';

    public const POSITION_PREFIX = 'prefix';
    public const POSITION_SUFFIX = 'suffix';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** ISO 4217, e.g. 'EUR'. Immutable once shipped: saves and countries reference it. */
    #[ORM\Column(length: 3, unique: true)]
    private string $code;

    #[ORM\Column(length: 60)]
    private string $name;

    /** Shown beside the amount, e.g. '€', 'US$', 'kr'. */
    #[ORM\Column(length: 8)]
    private string $symbol;

    /** 'prefix' (€1,200) or 'suffix' (1,200 kr). */
    #[ORM\Column(length: 6)]
    private string $symbolPosition = self::POSITION_PREFIX;

    /** Units of this currency per £1. GBP = 1. Stored as DECIMAL, returned by Doctrine as a string. */
    #[ORM\Column(type: 'decimal', precision: 18, scale: 6)]
    private string $perGbp = '1.000000';

    #[ORM\Column(length: 1)]
    private string $decimalSeparator = '.';

    /** May be empty (no grouping) or a space. */
    #[ORM\Column(length: 2)]
    private string $groupSeparator = ',';

    /** Decimal places for the 'decimal' style; 0 for JPY, KRW and the like. */
    #[ORM\Column(type: 'smallint')]
    private int $decimals = 2;

    /** Compact suffixes the app appends ('k', 'm'). Per currency so a locale can differ. */
    #[ORM\Column(length: 8)]
    private string $thousandSuffix = 'k';

    #[ORM\Column(length: 8)]
    private string $millionSuffix = 'm';

    /** Disabled currencies are not published and cannot be picked for a country. */
    #[ORM\Column]
    private bool $isEnabled = true;

    #[ORM\Column]
    private int $sortOrder = 0;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $code = '', string $name = '', string $symbol = '')
    {
        $this->code      = strtoupper($code);
        $this->name      = $name;
        $this->symbol    = $symbol;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    public function getCode(): string { return $this->code; }
    public function setCode(string $code): void { $this->code = strtoupper(trim($code)); }

    public function isBase(): bool { return $this->code === self::BASE_CODE; }

    public function getName(): string { return $this->name; }
    public function setName(string $name): void { $this->name = $name; }

    public function getSymbol(): string { return $this->symbol; }
    public function setSymbol(string $symbol): void { $this->symbol = $symbol; }

    public function getSymbolPosition(): string { return $this->symbolPosition; }
    public function setSymbolPosition(string $position): void
    {
        $this->symbolPosition = $position === self::POSITION_SUFFIX ? self::POSITION_SUFFIX : self::POSITION_PREFIX;
    }

    public function getPerGbp(): string { return $this->perGbp; }
    public function setPerGbp(string|float|int $perGbp): void { $this->perGbp = (string) $perGbp; }

    public function getDecimalSeparator(): string { return $this->decimalSeparator; }
    public function setDecimalSeparator(?string $sep): void { $this->decimalSeparator = ($sep ?? '') === '' ? '.' : $sep; }

    public function getGroupSeparator(): string { return $this->groupSeparator; }
    /** EasyAdmin submits an empty text input as null; null and '' both mean "no grouping". */
    public function setGroupSeparator(?string $sep): void { $this->groupSeparator = $sep ?? ''; }

    public function getDecimals(): int { return $this->decimals; }
    public function setDecimals(int $decimals): void { $this->decimals = max(0, min(3, $decimals)); }

    public function getThousandSuffix(): string { return $this->thousandSuffix; }
    public function setThousandSuffix(?string $s): void { $this->thousandSuffix = $s ?? ''; }

    public function getMillionSuffix(): string { return $this->millionSuffix; }
    public function setMillionSuffix(?string $s): void { $this->millionSuffix = $s ?? ''; }

    public function isEnabled(): bool { return $this->isEnabled; }
    public function setIsEnabled(bool $isEnabled): void { $this->isEnabled = $isEnabled; }

    public function getSortOrder(): int { return $this->sortOrder; }
    public function setSortOrder(int $sortOrder): void { $this->sortOrder = $sortOrder; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    #[ORM\PreUpdate]
    public function touch(): void { $this->updatedAt = new \DateTimeImmutable(); }

    /**
     * The shape published on GET /api/game-config `currencies[]`. The app types this as
     * `CurrencyConfig` in src/types/gameConfig.ts; add fields there when adding them here.
     *
     * @return array{code: string, name: string, symbol: string, symbolPosition: string, perGbp: float, decimalSeparator: string, groupSeparator: string, decimals: int, thousandSuffix: string, millionSuffix: string}
     */
    public function toConfigArray(): array
    {
        return [
            'code'             => $this->code,
            'name'             => $this->name,
            'symbol'           => $this->symbol,
            'symbolPosition'   => $this->symbolPosition,
            'perGbp'           => $this->isBase() ? 1.0 : (float) $this->perGbp,
            'decimalSeparator' => $this->decimalSeparator,
            'groupSeparator'   => $this->groupSeparator,
            'decimals'         => $this->decimals,
            'thousandSuffix'   => $this->thousandSuffix,
            'millionSuffix'    => $this->millionSuffix,
        ];
    }

    public function __toString(): string { return "{$this->name} ({$this->code})"; }
}
