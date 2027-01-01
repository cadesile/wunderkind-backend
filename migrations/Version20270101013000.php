<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Scout ratings tutorial (Courtney, 2027-01-01): the PA explains, on a player's SCOUT tab, whose
 * opinion each star rating is. One ACTIVE screen tip (screen `player_scout`). Data only; edit or
 * switch it off in admin Comms › Feature tips.
 */
final class Version20270101013000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Seed the scout ratings PA tutorial (screen tip on player_scout)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            "INSERT INTO feature_tip (id, slug, message, target, trigger_rule, screen, priority, only_if_unused, show_link, is_active, created_at, updated_at)
             SELECT gen_random_uuid(), ?, ?, 'general', 'screen_open', 'player_scout', 50, false, false, true, NOW(), NOW()
             WHERE NOT EXISTS (SELECT 1 FROM feature_tip WHERE slug = ?)",
            [
                'player-scout-ratings',
                'You will find two opinions here, boss. The star rating you see on players all through the game is your manager\'s opinion. How accurate it is depends on your manager\'s ability and your scouting facilities. The rating in the Scout\'s Report is your scouting team\'s opinion, and you will only see it on this page. Do not be surprised if the two disagree. Once a player signs for you, that rating is spot on.',
                'player-scout-ratings',
            ],
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM feature_tip WHERE slug = 'player-scout-ratings'");
    }
}
