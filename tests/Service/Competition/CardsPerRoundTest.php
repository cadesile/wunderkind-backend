<?php

declare(strict_types=1);

namespace App\Tests\Service\Competition;

use App\Entity\Club;
use App\Entity\Competition\ActiveCompetition;
use App\Entity\Competition\CompetitionEntrant;
use App\Entity\Competition\CompetitionFixture;
use App\Entity\Competition\CompetitionRound;
use App\Entity\Competition\CompetitionTemplate;
use App\Entity\TournamentCard\CompetitionResultCard;
use App\Entity\TournamentCard\OwnerTournamentCard;
use App\Entity\TournamentCard\TournamentCardDefinition;
use App\Entity\User;
use App\Enum\Competition\CompetitionDuration;
use App\Enum\Competition\CompetitionEntrantStatus;
use App\Enum\TournamentCard\CardBand;
use App\Enum\TournamentCard\CardEffectType;
use App\Enum\TournamentCard\OwnerCardStatus;
use App\Repository\Competition\CompetitionRoundRepository;
use App\Service\Competition\CompetitionDrawService;
use App\Service\Competition\CompetitionRegistrationService;
use App\Service\Competition\CompetitionResultsService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Tournament cards are played one round at a time (Courtney, 2026-12-25). */
class CardsPerRoundTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private CompetitionRegistrationService $registration;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em           = self::getContainer()->get(EntityManagerInterface::class);
        $this->registration = self::getContainer()->get(CompetitionRegistrationService::class);
        $this->em->getConnection()->executeStatement(
            'TRUNCATE competition_entrant, competition_fixture, competition_result, competition_round, active_competition,
                      competition_template, owner_tournament_card, tournament_card_definition, inbox_message CASCADE',
        );
    }

    private function cup(?int $perRound = null): ActiveCompetition
    {
        $template = new CompetitionTemplate('Card Cup', 'card-cup-' . uniqid('', true), 4, CompetitionDuration::ONE_DAY);
        $template->setCardsPerRound($perRound);
        $cup = new ActiveCompetition($template);
        $this->em->persist($template);
        $this->em->persist($cup);
        $this->em->flush();

        return $cup;
    }

    private function club(string $name): Club
    {
        $user = new User(uniqid('cards-', true) . '@example.com');
        $user->setPassword('x');
        $user->setRoles([User::ROLE_CLUB]);
        $club = new Club($name, $user);
        $this->em->persist($user);
        $this->em->persist($club);
        $this->em->flush();

        return $club;
    }

    private function card(Club $club, CardEffectType $effect): OwnerTournamentCard
    {
        $def = new TournamentCardDefinition(uniqid($effect->value, true), $effect, CardBand::HIGH);
        $card = new OwnerTournamentCard($club->getUser(), $def);
        $this->em->persist($def);
        $this->em->persist($card);
        $this->em->flush();

        return $card;
    }

    /** @param array<string, int> $rounds */
    private function enter(ActiveCompetition $cup, Club $club, array $cards = [], array $rounds = []): CompetitionEntrant
    {
        $players = [];
        for ($i = 0; $i < 11; $i++) {
            $players[] = ['id' => "p$i", 'position' => $i === 0 ? 'GK' : 'MID', 'currentAbility' => 50, 'name' => "P $i"];
        }

        return $this->registration->register(
            $cup,
            $club,
            ['club' => ['id' => (string) $club->getId(), 'name' => $club->getName()], 'players' => $players, 'staff' => []],
            array_map(static fn (OwnerTournamentCard $c) => (string) $c->getId(), $cards),
            $rounds,
        )['entrant'];
    }

    public function testEachCardPlaysInItsOwnRoundAndUnreachedOnesComeBack(): void
    {
        $cup   = $this->cup();
        $clubs = array_map($this->club(...), ['A', 'B', 'C', 'D']);
        $first = $final = $entrants = [];
        foreach ($clubs as $i => $club) {
            $first[$i]    = $this->card($club, CardEffectType::FRESH_LEGS);
            // Used to last the whole cup: must now sit out the first round.
            $final[$i]    = $this->card($club, CardEffectType::TOGETHERNESS);
            $entrants[$i] = $this->enter($cup, $club, [$first[$i], $final[$i]], [(string) $first[$i]->getId() => 1, (string) $final[$i]->getId() => 2]);
        }
        $this->em->refresh($cup);

        $rounds = self::getContainer()->get(CompetitionRoundRepository::class);
        $draw   = self::getContainer()->get(CompetitionDrawService::class);

        $round1 = $rounds->findByCompetitionOrderedByIndex($cup)[0];
        $draw->forceDrawRound($round1);
        $this->resolve($round1);

        foreach ($clubs as $i => $club) {
            foreach ([$first[$i], $final[$i], $entrants[$i]] as $o) {
                $this->em->refresh($o);
            }
            self::assertSame(OwnerCardStatus::SPENT, $first[$i]->getStatus());
            $out = $entrants[$i]->getStatus() === CompetitionEntrantStatus::ELIMINATED;
            self::assertSame($out ? OwnerCardStatus::READY : OwnerCardStatus::ENTERED, $final[$i]->getStatus());
            self::assertSame($out ? null : 2, $final[$i]->getRoundIndex());
            self::assertSame($out, $final[$i]->getEntrant() === null);
        }
        self::assertCount(4, $this->em->getRepository(CompetitionResultCard::class)->findAll(), 'only the round 1 cards were played');

        $round2 = $rounds->findByCompetitionOrderedByIndex($cup)[1];
        $draw->forceDrawRound($round2);
        $this->resolve($round2);
        self::assertCount(6, $this->em->getRepository(CompetitionResultCard::class)->findAll());
        $spent = 0;
        foreach ($final as $card) {
            $this->em->refresh($card);
            $spent += $card->getStatus() === OwnerCardStatus::SPENT ? 1 : 0;
            if ($card->getStatus() === OwnerCardStatus::SPENT) {
                self::assertNotNull($card->getEntrant());
            }
        }
        self::assertSame(2, $spent, 'both finalists played their final card');
    }

    private function resolve(CompetitionRound $round): void
    {
        $service = self::getContainer()->get(CompetitionResultsService::class);
        foreach ($this->em->getRepository(CompetitionFixture::class)->findBy(['round' => $round]) as $fixture) {
            $service->forceResolveFixture($fixture);
        }
    }

    public function testATwoCardRoundIsRefusedAndNothingIsTaken(): void
    {
        $cup  = $this->cup();
        $club = $this->club('Greedy');
        $a    = $this->card($club, CardEffectType::FRESH_LEGS);
        $b    = $this->card($club, CardEffectType::TEAM_TALK);

        try {
            $this->enter($cup, $club, [$a, $b], [(string) $a->getId() => 1, (string) $b->getId() => 1]);
            self::fail('expected too_many_cards');
        } catch (\DomainException $e) {
            self::assertSame('too_many_cards', $e->getMessage());
        }
        $this->em->refresh($a);
        self::assertSame(OwnerCardStatus::READY, $a->getStatus());
    }

    public function testTheTemplateValueIsFixedWhenTheCupOpens(): void
    {
        $cup = $this->cup(2);
        self::assertSame(2, $cup->getCardsPerRound());
        self::assertSame(4, $cup->getCardSlots());
        $cup->getTemplate()->setCardsPerRound(0);
        self::assertSame(2, $cup->getCardsPerRound());

        $club = $this->club('None');
        $this->expectExceptionMessage('cards_not_allowed');
        $this->enter($this->cup(0), $club, [$this->card($club, CardEffectType::FRESH_LEGS)]);
    }

    public function testWithdrawingReturnsCardsWithNoRound(): void
    {
        $cup  = $this->cup();
        $club = $this->club('Leaver');
        $card = $this->card($club, CardEffectType::FRESH_LEGS);
        $this->enter($cup, $club, [$card]);
        $this->em->refresh($card);
        self::assertSame(1, $card->getRoundIndex());

        $this->registration->withdraw($cup, $club);
        $this->em->refresh($card);
        self::assertSame(OwnerCardStatus::READY, $card->getStatus());
        self::assertNull($card->getRoundIndex());
    }

    public function testACupRunningUnderTheOldRulesKeepsItsWholeCupCards(): void
    {
        $cup     = $this->cup();
        $club    = $this->club('Old');
        $match   = $this->card($club, CardEffectType::FRESH_LEGS);
        $whole   = $this->card($club, CardEffectType::TOGETHERNESS);
        $entrant = $this->enter($cup, $club);
        $sql     = "UPDATE owner_tournament_card SET status = 'entered', entrant_id = :e, round_index = :r WHERE id = :id";
        foreach ([[$match, null], [$whole, OwnerTournamentCard::WHOLE_CUP]] as [$c, $r]) {
            $this->em->getConnection()->executeStatement($sql, ['e' => (string) $entrant->getId(), 'r' => $r, 'id' => (string) $c->getId()]);
            $this->em->refresh($c);
        }
        $service = self::getContainer()->get(\App\Service\TournamentCard\TournamentCardService::class);
        self::assertCount(2, $service->enteredCards($entrant, 1));
        $match->markSpent();
        $this->em->flush();
        self::assertSame([$whole], $service->enteredCards($entrant, 2));

        $service->closeRun($entrant, 3);
        $this->em->refresh($whole);
        self::assertSame(OwnerCardStatus::SPENT, $whole->getStatus());
    }
}
