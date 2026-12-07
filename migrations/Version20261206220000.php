<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * PA first-season guide (Courtney, 2026-12-06): guide_step (steps + key moments, served in
 * GET /api/game-config `guideSteps`) and the game_config.guide_enabled switch (default off).
 * Additive only. Seeds the nine steps and six key moments from the approved plan.
 */
final class Version20261206220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create guide_step (PA first-season guide) with seeded lines; game_config.guide_enabled';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE game_config ADD guide_enabled BOOLEAN DEFAULT false NOT NULL');

        $this->addSql(<<<'SQL'
            CREATE TABLE guide_step (
                id UUID NOT NULL,
                slug VARCHAR(60) NOT NULL,
                kind VARCHAR(10) NOT NULL,
                position INT NOT NULL,
                title VARCHAR(60) NOT NULL,
                message TEXT NOT NULL,
                button_label VARCHAR(40) DEFAULT NULL,
                target VARCHAR(40) NOT NULL,
                screen_note TEXT DEFAULT NULL,
                completion_signal VARCHAR(40) DEFAULT NULL,
                unlock_week INT DEFAULT NULL,
                moment VARCHAR(40) DEFAULT NULL,
                is_active BOOLEAN DEFAULT true NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY(id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_guide_step_slug ON guide_step (slug)');

        $this->addSql(<<<'SQL'
            INSERT INTO guide_step (id, slug, kind, position, title, message, button_label, target, screen_note, completion_signal, unlock_week, moment, is_active, created_at, updated_at) VALUES
            (gen_random_uuid(), 'meet-squad', 'step', 10, 'Meet your squad',
             'These are the players you''ve inherited at {club}. Your Manager picks the team, but who stays and who goes is on you.',
             'Meet your squad', 'squad', 'Your players. Stars and potential matter more than one week''s form.', 'screen_opened', 1, NULL, true, NOW(), NOW()),
            (gen_random_uuid(), 'set-spending', 'step', 20, 'Set your spending',
             'Wages and upkeep come off the top. The % you set on the budget is what your staff can spend; the rest stays in reserve.',
             'Set your spending', 'budget', 'Your development % is the lever. Wages are safe either way.', 'screen_opened', 1, NULL, true, NOW(), NOW()),
            (gen_random_uuid(), 'first-week', 'step', 30, 'Play your first week',
             'When you''re ready, tap ADVANCE. Results, news and decisions land in your inbox.',
             'Got it', 'dashboard', NULL, 'week_advanced', 1, NULL, true, NOW(), NOW()),
            (gen_random_uuid(), 'answer-inbox', 'step', 40, 'Answer your inbox',
             'People want answers from you, {owner}. Decisions you ignore get made for you, and not always well.',
             'Open the inbox', 'inbox', 'Anything with buttons is waiting on you.', 'screen_opened', 2, NULL, true, NOW(), NOW()),
            (gen_random_uuid(), 'ask-pa', 'step', 50, 'Ask me anything',
             'Stuck? Ask me about money, the squad or transfers and I''ll tell you straight.',
             'Ask {pa}', 'pa_advice', 'Pick a topic and I''ll look at the numbers for you.', 'advice_asked', 2, NULL, true, NOW(), NOW()),
            (gen_random_uuid(), 'find-players', 'step', 60, 'Find new players',
             'Your Director of Football is already scouting. Check the shortlist before a rival does.',
             'See transfers', 'transfers', 'Your DoF works from this shortlist. You approve the money.', 'screen_opened', 3, NULL, true, NOW(), NOW()),
            (gen_random_uuid(), 'improve-ground', 'step', 70, 'Improve your ground',
             'Better facilities mean better players, faster. Your Facility Manager has ideas, if the budget allows.',
             'See facilities', 'facilities', 'Upgrades come out of the Facility Manager''s pot.', 'screen_opened', 4, NULL, true, NOW(), NOW()),
            (gen_random_uuid(), 'board-target', 'step', 80, 'Know what the board expects',
             'The board has set {club} a target for this season. Miss it and they''ll want words.',
             'See the target', 'mandate', 'This is what the board will judge the season on.', 'screen_opened', 5, NULL, true, NOW(), NOW()),
            (gen_random_uuid(), 'try-tournament', 'step', 90, 'Try a tournament',
             'Tournaments pay prize money every round and pit {club} against other owners'' clubs.',
             'See tournaments', 'tournaments', 'Each round won pays out. Entry fees come from the club balance.', 'screen_opened', 6, NULL, true, NOW(), NOW()),
            (gen_random_uuid(), 'moment-first-defeat', 'moment', 110, 'First defeat',
             'A defeat, {owner}. One result doesn''t make a season. Morale and the Manager''s choices matter more; it''s worth seeing how they''re feeling.',
             'See the Manager', 'manager', NULL, NULL, NULL, 'first_defeat', true, NOW(), NOW()),
            (gen_random_uuid(), 'moment-money-down', 'moment', 120, 'Money going down',
             'More money has gone out than come in over the last few weeks. Wages and upkeep come first; the development % decides how much more your staff can spend.',
             'See the balance', 'balance', NULL, NULL, NULL, 'balance_falling', true, NOW(), NOW()),
            (gen_random_uuid(), 'moment-first-promise', 'moment', 130, 'First promise',
             'You''ve made your first promise. I keep track of every one; break it and morale pays for it.',
             'See promises', 'promises', NULL, NULL, NULL, 'first_promise', true, NOW(), NOW()),
            (gen_random_uuid(), 'moment-transfer-window', 'moment', 140, 'Transfer window open',
             'The transfer window is open. Your Director of Football will bring you proposals; you decide whether the money is right.',
             'See transfers', 'transfers', NULL, NULL, NULL, 'transfer_window', true, NOW(), NOW()),
            (gen_random_uuid(), 'moment-halfway', 'moment', 150, 'Halfway',
             'We''re halfway through the league season. Worth checking where {club} stands against the board''s target.',
             'See the target', 'mandate', NULL, NULL, NULL, 'halfway', true, NOW(), NOW()),
            (gen_random_uuid(), 'moment-season-end', 'moment', 160, 'Season end near',
             'A few weeks left. Contracts ending this summer need a decision, and prize money is paid on final positions.',
             'See the squad', 'squad', NULL, NULL, NULL, 'season_end_near', true, NOW(), NOW())
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE guide_step');
        $this->addSql('ALTER TABLE game_config DROP guide_enabled');
    }
}
