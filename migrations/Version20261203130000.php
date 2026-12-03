<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Feature tips (Courtney 2026-12-03): admin-written PA lines that point players at features
 * (Personal Assistant, Tournaments, ...), served in GET /api/game-config `featureTips`.
 * Additive only. Seeds two inactive starter tips for an admin to review and switch on.
 */
final class Version20261203130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create feature_tip (PA feature tips) with two inactive starter tips';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE feature_tip (
                id UUID NOT NULL,
                slug VARCHAR(60) NOT NULL,
                message TEXT NOT NULL,
                target VARCHAR(40) NOT NULL,
                trigger_rule VARCHAR(40) NOT NULL,
                priority INT NOT NULL,
                min_week INT DEFAULT NULL,
                countries JSON DEFAULT NULL,
                min_tier INT DEFAULT NULL,
                max_tier INT DEFAULT NULL,
                only_if_unused BOOLEAN DEFAULT true NOT NULL,
                show_link BOOLEAN DEFAULT false NOT NULL,
                is_active BOOLEAN DEFAULT true NOT NULL,
                starts_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                ends_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY(id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_feature_tip_slug ON feature_tip (slug)');

        // Starter copy from Courtney's brief. Inactive: an admin reads them and switches them on.
        $this->addSql(<<<'SQL'
            INSERT INTO feature_tip (id, slug, message, target, trigger_rule, priority, min_week, only_if_unused, show_link, is_active, created_at, updated_at) VALUES
            (gen_random_uuid(), 'try-tournaments',
             'Boss, have you tried the tournaments yet? A good cup run is a great way to bring extra money into {club}.',
             'tournaments', 'balance_falling', 60, 3, true, false, false, NOW(), NOW()),
            (gen_random_uuid(), 'try-pa-advice',
             'Tough result. If you want a second opinion on how to run {club}, ask me for advice any time. I''m in the Office.',
             'personal_assistant', 'bad_result', 50, 2, true, false, false, NOW(), NOW())
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE feature_tip');
    }
}
