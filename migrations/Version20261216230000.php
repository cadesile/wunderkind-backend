<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * PA screen tips (Courtney, 2026-12-16): feature_tip gains a `screen` for the new trigger
 * screen_open, the owner account remembers DON'T SHOW AGAIN in user.dismissed_tips, and the
 * first screen tip (tournament cards, hub CARDS tab) is seeded ACTIVE. Additive only.
 */
final class Version20261216230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'feature_tip.screen + user.dismissed_tips; seed the tournament cards PA screen tip';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE feature_tip ADD screen VARCHAR(40) DEFAULT NULL');
        $this->addSql('ALTER TABLE "user" ADD dismissed_tips JSON DEFAULT NULL');
        $this->addSql(<<<'SQL'
            INSERT INTO feature_tip (id, slug, message, target, trigger_rule, screen, priority, only_if_unused, show_link, is_active, created_at, updated_at)
            SELECT gen_random_uuid(), 'tournament-cards-intro',
             'These are your tournament cards, boss. Play them when you enter a cup and they can swing a tie your way. They only work in tournaments, never in your league games, so save them for the cups. Cards belong to you, not a club, so any of your saves can use them. Open packs here, or buy more in the SHOP.',
             'tournaments', 'screen_open', 'tournament_cards', 50, false, false, true, NOW(), NOW()
            WHERE NOT EXISTS (SELECT 1 FROM feature_tip WHERE slug = 'tournament-cards-intro')
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM feature_tip WHERE slug = 'tournament-cards-intro'");
        $this->addSql('ALTER TABLE feature_tip DROP screen');
        $this->addSql('ALTER TABLE "user" DROP dismissed_tips');
    }
}
