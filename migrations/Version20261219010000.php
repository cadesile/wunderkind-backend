<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Share rewards (Courtney, 2026-12-18, owner profiles and club sharing, phase 2): share_link
 * (one per share from the app) and share_visit (one per unique visitor of a link), plus the
 * five admin values on game_config. Additive only; nothing existing changes.
 */
final class Version20261219010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'share_link, share_visit, game_config share reward settings';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE share_link (
            id UUID NOT NULL,
            code VARCHAR(16) NOT NULL,
            user_id UUID NOT NULL,
            club_id UUID DEFAULT NULL,
            kind VARCHAR(8) NOT NULL,
            moment VARCHAR(24) NOT NULL,
            reward_pence BIGINT DEFAULT 0 NOT NULL,
            visit_count INT DEFAULT 0 NOT NULL,
            paid_visit_count INT DEFAULT 0 NOT NULL,
            visit_reward_pence BIGINT DEFAULT 0 NOT NULL,
            created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            PRIMARY KEY(id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_share_link_code ON share_link (code)');
        $this->addSql('CREATE INDEX idx_share_link_user_created ON share_link (user_id, created_at)');
        $this->addSql('CREATE INDEX IDX_8B6B946861190A32 ON share_link (club_id)');
        $this->addSql('ALTER TABLE share_link ADD CONSTRAINT FK_SHARE_LINK_USER FOREIGN KEY (user_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE share_link ADD CONSTRAINT FK_SHARE_LINK_CLUB FOREIGN KEY (club_id) REFERENCES club (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');

        $this->addSql('CREATE TABLE share_visit (
            id UUID NOT NULL,
            share_link_id UUID NOT NULL,
            owner_id UUID NOT NULL,
            visitor_hash VARCHAR(64) NOT NULL,
            reward_pence BIGINT DEFAULT 0 NOT NULL,
            created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            PRIMARY KEY(id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_share_visit_link_visitor ON share_visit (share_link_id, visitor_hash)');
        $this->addSql('CREATE INDEX idx_share_visit_owner_created ON share_visit (owner_id, created_at)');
        $this->addSql('CREATE INDEX IDX_CA1005D4EFC8A8ED ON share_visit (share_link_id)');
        $this->addSql('ALTER TABLE share_visit ADD CONSTRAINT FK_SHARE_VISIT_LINK FOREIGN KEY (share_link_id) REFERENCES share_link (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');

        $this->addSql('ALTER TABLE game_config ADD COLUMN IF NOT EXISTS share_reward_pounds INT DEFAULT 10000 NOT NULL');
        $this->addSql('ALTER TABLE game_config ADD COLUMN IF NOT EXISTS share_reward_cooldown_hours INT DEFAULT 24 NOT NULL');
        $this->addSql('ALTER TABLE game_config ADD COLUMN IF NOT EXISTS share_visit_reward_pounds INT DEFAULT 1000 NOT NULL');
        $this->addSql('ALTER TABLE game_config ADD COLUMN IF NOT EXISTS share_visit_rewards_per_link INT DEFAULT 25 NOT NULL');
        $this->addSql('ALTER TABLE game_config ADD COLUMN IF NOT EXISTS share_visit_rewards_per_day INT DEFAULT 50 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS share_visit');
        $this->addSql('DROP TABLE IF EXISTS share_link');
        foreach (['share_reward_pounds', 'share_reward_cooldown_hours', 'share_visit_reward_pounds', 'share_visit_rewards_per_link', 'share_visit_rewards_per_day'] as $col) {
            $this->addSql('ALTER TABLE game_config DROP COLUMN IF EXISTS ' . $col);
        }
    }
}
