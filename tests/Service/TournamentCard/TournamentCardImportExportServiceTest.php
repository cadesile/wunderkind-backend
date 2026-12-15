<?php

declare(strict_types=1);

namespace App\Tests\Service\TournamentCard;

use App\Entity\TournamentCard\TournamentCardDefinition;
use App\Enum\TournamentCard\CardBand;
use App\Enum\TournamentCard\CardEffectType;
use App\Repository\TournamentCard\CardPackBandRepository;
use App\Repository\TournamentCard\PackRewardRepository;
use App\Repository\TournamentCard\TournamentCardDefinitionRepository;
use App\Service\TournamentCard\TournamentCardImportExportService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class TournamentCardImportExportServiceTest extends TestCase
{
    private function service(?TournamentCardDefinition $existing, EntityManagerInterface $em): TournamentCardImportExportService
    {
        $defs = $this->createMock(TournamentCardDefinitionRepository::class);
        $defs->method('findOneBy')->willReturn($existing);
        $defs->method('findBy')->willReturn($existing ? [$existing] : []);

        return new TournamentCardImportExportService(
            $em, $defs, $this->createMock(CardPackBandRepository::class), $this->createMock(PackRewardRepository::class),
        );
    }

    public function testRefusesAnotherKindOfFile(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $r = $this->service(null, $em)->import(['kind' => 'setup_quiz'], false);
        self::assertSame(0, $r['created']);
        self::assertCount(1, $r['errors']);
    }

    public function testCreatesANewCardAndSkipsABadRow(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist');
        $em->expects(self::once())->method('flush');
        $r = $this->service(null, $em)->import(['version' => 1, 'cards' => [
            ['slug' => 'fresh-legs-low', 'effectType' => 'fresh_legs', 'band' => 'low', 'duration' => 'match'],
            ['slug' => 'nope', 'effectType' => 'not_a_card', 'band' => 'low'],
        ]], false);
        self::assertSame(1, $r['created']);
        self::assertSame(1, $r['skipped']);
    }

    public function testUnchangedRowIsCountedAndDryRunWritesNothing(): void
    {
        $existing = (new TournamentCardDefinition('fresh-legs-low', CardEffectType::FRESH_LEGS, CardBand::LOW))->setWeight(10)->setActive(true);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');
        $em->expects(self::once())->method('clear');
        $r = $this->service($existing, $em)->import(['cards' => [
            ['slug' => 'fresh-legs-low', 'effectType' => 'fresh_legs', 'band' => 'low', 'duration' => 'match', 'weight' => 10, 'active' => true],
        ]], true);
        self::assertSame(1, $r['unchanged']);
    }
}
