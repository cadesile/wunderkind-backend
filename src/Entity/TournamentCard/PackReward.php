<?php

declare(strict_types=1);

namespace App\Entity\TournamentCard;

use App\Enum\TournamentCard\CardBand;
use App\Enum\TournamentCard\PackRewardTrigger;
use App\Repository\TournamentCard\PackRewardRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/** Which pack (band, how many) an in-game trigger grants. One row per trigger. */
#[ORM\Entity(repositoryClass: PackRewardRepository::class)]
#[ORM\Table(name: 'pack_reward')]
#[ORM\UniqueConstraint(name: 'uq_pack_reward_trigger', columns: ['trigger_type'])]
class PackReward
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    // Uuid, not UuidV7: the migration seeds rows with gen_random_uuid() (v4).
    private Uuid $id;

    #[ORM\Column(name: 'trigger_type', length: 30, enumType: PackRewardTrigger::class)]
    private PackRewardTrigger $trigger;

    #[ORM\Column(length: 10, enumType: CardBand::class)]
    private CardBand $band;

    #[ORM\Column(type: 'smallint', options: ['default' => 1])]
    private int $packCount = 1;

    #[ORM\Column(options: ['default' => true])]
    private bool $active = true;

    public function __construct(PackRewardTrigger $trigger = PackRewardTrigger::SEASON_FINISHED, CardBand $band = CardBand::LOW)
    {
        $this->id      = new UuidV7();
        $this->trigger = $trigger;
        $this->band    = $band;
    }

    public function getId(): Uuid { return $this->id; }
    public function getTrigger(): PackRewardTrigger { return $this->trigger; }
    public function setTrigger(PackRewardTrigger $trigger): static { $this->trigger = $trigger; return $this; }
    public function getBand(): CardBand { return $this->band; }
    public function setBand(CardBand $band): static { $this->band = $band; return $this; }
    public function getPackCount(): int { return $this->packCount; }
    public function setPackCount(int $n): static { $this->packCount = max(0, min(5, $n)); return $this; }
    public function isActive(): bool { return $this->active; }
    public function setActive(bool $active): static { $this->active = $active; return $this; }

    public function __toString(): string
    {
        return $this->trigger->label();
    }
}
