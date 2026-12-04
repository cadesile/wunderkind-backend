<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\PeoplePackKind;
use App\Repository\CountryPeoplePackRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7;

/**
 * One pre-built batch of people for one country, claimed whole by exactly one club
 * (Courtney, 2026-12-04). Works like a world pack set: the backend keeps a few READY packs per
 * live country, a device claims one, and the hourly maintain sweep builds a replacement.
 *
 *  - YOUTH: 12-14 year olds for the season's youth intake (user and NPC academies), every one
 *    the country's nationality. Replaces the shared-pool draw of GET /api/players/youth.
 *  - STAFF: coaches for every staff role, scouts and agents for the hire market. Replaces the
 *    coaches/scouts/agents of GET /api/market/data.
 *
 * People are generated in memory and only ever exist as this payload, never as player, staff
 * or scout rows, so packs cannot drain or pollute the shared pool. No money is in a payload:
 * the device prices everyone, as it does for world pack people.
 *
 * A claim is idempotent per (club, kind, claimKey): a retried claim replays the same payload.
 * Once served, the payload is kept for a short grace and then cleared, so a claimed pack lives
 * on the device only (the world pack rule, 2026-11-22).
 */
#[ORM\Entity(repositoryClass: CountryPeoplePackRepository::class)]
#[ORM\Table(name: 'country_people_pack')]
#[ORM\Index(name: 'idx_people_pack_stock', columns: ['country', 'kind', 'status'])]
#[ORM\UniqueConstraint(name: 'uniq_people_pack_claim', columns: ['claimed_by_club_id', 'kind', 'claim_key'])]
class CountryPeoplePack
{
    public const STATUS_READY   = 'ready';
    public const STATUS_CLAIMED = 'claimed';

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private UuidV7 $id;

    #[ORM\Column(length: 2, options: ['fixed' => true])]
    private string $country;

    #[ORM\Column(length: 10, enumType: PeoplePackKind::class)]
    private PeoplePackKind $kind;

    /** PeoplePackService::PAYLOAD_VERSION at generation; an older pack is never handed out. */
    #[ORM\Column(type: 'smallint')]
    private int $payloadVersion;

    #[ORM\Column(length: 10)]
    private string $status = self::STATUS_READY;

    /** Null once the served payload has been cleared. */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $payload;

    #[ORM\Column(type: 'integer')]
    private int $personCount;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $generatedAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $claimedAt = null;

    #[ORM\ManyToOne(targetEntity: Club::class)]
    #[ORM\JoinColumn(name: 'claimed_by_club_id', nullable: true, onDelete: 'SET NULL')]
    private ?Club $claimedByClub = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $claimKey = null;

    public function __construct(string $country, PeoplePackKind $kind, int $payloadVersion, array $payload, int $personCount)
    {
        $this->id             = new UuidV7();
        $this->country        = $country;
        $this->kind           = $kind;
        $this->payloadVersion = $payloadVersion;
        $this->payload        = $payload;
        $this->personCount    = $personCount;
        $this->generatedAt    = new \DateTimeImmutable();
    }

    public function getId(): UuidV7 { return $this->id; }
    public function getCountry(): string { return $this->country; }
    public function getKind(): PeoplePackKind { return $this->kind; }
    public function getPayloadVersion(): int { return $this->payloadVersion; }
    public function getStatus(): string { return $this->status; }
    public function getPayload(): ?array { return $this->payload; }
    public function getPersonCount(): int { return $this->personCount; }
    public function getGeneratedAt(): \DateTimeImmutable { return $this->generatedAt; }
    public function getClaimedAt(): ?\DateTimeImmutable { return $this->claimedAt; }
    public function getClaimedByClub(): ?Club { return $this->claimedByClub; }
    public function getClaimKey(): ?string { return $this->claimKey; }

    public function markClaimed(Club $club, ?string $claimKey): void
    {
        $this->status        = self::STATUS_CLAIMED;
        $this->claimedByClub = $club;
        $this->claimKey      = $claimKey;
        $this->claimedAt     = new \DateTimeImmutable();
    }

    public function clearPayload(): void
    {
        $this->payload = null;
    }
}
