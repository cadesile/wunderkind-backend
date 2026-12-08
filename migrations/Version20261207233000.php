<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * PA nav tour + tournaments tutorial (Courtney, 2026-12-07): guide_step.anchor, the ten tour
 * stops, the four tutorial parts and two cup moments. "Try a tournament" now unlocks at week 2.
 * Additive; older apps drop tour/tutorial lines and unknown moments.
 */
final class Version20261207233000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'guide_step.anchor + seeded nav tour, tournaments tutorial and cup moments';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE guide_step ADD anchor VARCHAR(30) DEFAULT NULL');
        $this->addSql("UPDATE guide_step SET unlock_week = 2 WHERE slug = 'try-tournament' AND unlock_week = 6");

        $this->addSql(<<<'SQL'
            INSERT INTO guide_step (id, slug, kind, position, title, message, button_label, target, screen_note, completion_signal, unlock_week, moment, anchor, is_active, created_at, updated_at) VALUES
            (gen_random_uuid(), 'tour-inbox', 'tour', 10, 'Inbox',
             'Everything lands in your Inbox. Anything that needs your answer pops up after you advance a week, so nothing gets missed.',
             NULL, 'inbox', NULL, NULL, NULL, NULL, 'inbox', true, NOW(), NOW()),
            (gen_random_uuid(), 'tour-office', 'tour', 20, 'Office',
             'The Office is your front room: me, your fans, the promises you''ve made and {club}''s history.',
             NULL, 'dashboard', NULL, NULL, NULL, NULL, 'office', true, NOW(), NOW()),
            (gen_random_uuid(), 'tour-staff', 'tour', 30, 'Staff',
             'Staff runs the club for you. Open each key person to set their responsibilities: the Director of Football buys and sells, the Chairman guards the money, the Manager picks the team and the Facility Manager looks after the ground.',
             NULL, 'manager', NULL, NULL, NULL, NULL, 'staff', true, NOW(), NOW()),
            (gen_random_uuid(), 'tour-squad', 'tour', 40, 'Squad',
             'Squad is your players: first team, youth, tactics and the dressing room mood.',
             NULL, 'squad', NULL, NULL, NULL, NULL, 'squad', true, NOW(), NOW()),
            (gen_random_uuid(), 'tour-transfers', 'tour', 50, 'Transfers',
             'Transfers is where you search, shortlist and scout. Your Director of Football does the buying within the budget you give them.',
             NULL, 'transfers', NULL, NULL, NULL, NULL, 'transfers', true, NOW(), NOW()),
            (gen_random_uuid(), 'tour-finances', 'tour', 60, 'Finances',
             'Finances shows the money: your budget split, balance, sponsors, investors and loans.',
             NULL, 'budget', NULL, NULL, NULL, NULL, 'finances', true, NOW(), NOW()),
            (gen_random_uuid(), 'tour-facilities', 'tour', 70, 'Facilities',
             'Facilities are your ground: training, medical, scouting and the stadium. Better buildings help your players develop and bring in more money.',
             NULL, 'facilities', NULL, NULL, NULL, NULL, 'facilities', true, NOW(), NOW()),
            (gen_random_uuid(), 'tour-pyramid', 'tour', 80, 'Pyramid and Rankings',
             'The Pyramid is your league ladder: the table, fixtures and every other club. Rankings, just below, show how you compare with other owners.',
             NULL, 'dashboard', NULL, NULL, NULL, NULL, 'pyramid', true, NOW(), NOW()),
            (gen_random_uuid(), 'tour-tournaments', 'tour', 90, 'Tournaments',
             'Tournaments is where the money is. Cups run alongside the league, and every round you win pays prize money, doubling each round to the final.',
             NULL, 'tournaments', NULL, NULL, NULL, NULL, 'tournaments', true, NOW(), NOW()),
            (gen_random_uuid(), 'tour-advance', 'tour', 100, 'Advance',
             'That''s the lot. When you''re ready, ADVANCE plays the week. I''ll check in after each one with what to look at next.',
             NULL, 'dashboard', NULL, NULL, NULL, NULL, 'advance', true, NOW(), NOW()),
            (gen_random_uuid(), 'cup-dashboard', 'tutorial', 10, 'Cups pay every round',
             'Cups run alongside the league. Pick one you qualify for, and every round you win pays prize money straight to {club}.',
             NULL, 'tournaments', NULL, NULL, NULL, NULL, 'cup_dashboard', true, NOW(), NOW()),
            (gen_random_uuid(), 'cup-ladder', 'tutorial', 20, 'The prize ladder',
             'Here''s the ladder for {cup}: win your first tie and {firstPrize} lands in the bank. Go all the way and that''s {championPrize}.',
             NULL, 'tournaments', NULL, NULL, NULL, NULL, 'cup_ladder', true, NOW(), NOW()),
            (gen_random_uuid(), 'cup-snapshot', 'tutorial', 30, 'Entries are a snapshot',
             'When you enter, the cup takes a snapshot of your squad exactly as it is at that moment. Cup ties don''t touch your league form or your players'' fitness, so there''s nothing to lose in the league.',
             NULL, 'tournaments', NULL, NULL, NULL, NULL, 'cup_snapshot', true, NOW(), NOW()),
            (gen_random_uuid(), 'cup-entry', 'tutorial', 40, 'Entering',
             'You qualify for {cup}. The entry fee is {fee}, paid once when you register, against {firstPrize} for winning your first tie. Tap REGISTER when you''re ready.',
             NULL, 'tournaments', NULL, NULL, NULL, NULL, 'cup_entry', true, NOW(), NOW()),
            (gen_random_uuid(), 'moment-first-round-won', 'moment', 170, 'First cup round won',
             'That''s {amount} in the bank from the cup, {owner}. Win the next round and it''s {next}.',
             'See tournaments', 'tournaments', NULL, NULL, NULL, 'first_round_won', NULL, true, NOW(), NOW()),
            (gen_random_uuid(), 'moment-no-cup-yet', 'moment', 180, 'No cup entered yet',
             'We still haven''t entered a cup. {cup} is open now, and its first round alone pays {firstPrize}.',
             'See tournaments', 'tournaments', NULL, NULL, NULL, 'no_cup_yet', NULL, true, NOW(), NOW())
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM guide_step WHERE kind IN ('tour', 'tutorial') OR slug IN ('moment-first-round-won', 'moment-no-cup-yet')");
        $this->addSql("UPDATE guide_step SET unlock_week = 6 WHERE slug = 'try-tournament' AND unlock_week = 2");
        $this->addSql('ALTER TABLE guide_step DROP anchor');
    }
}
