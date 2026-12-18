<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * App release tracking (Courtney, 2026-12-18): each account's latest app version + platform,
 * for admin notices targeted by release, and game_config.min_app_version, a release-based
 * access gate next to min_client_api_version. All nullable: nothing changes until the app
 * sends X-App-Version (1.3.2) and an admin sets a minimum.
 */
final class Version20261218090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Users: last app version/platform/seen-at; game_config.min_app_version';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD COLUMN IF NOT EXISTS last_app_version VARCHAR(32) DEFAULT NULL');
        $this->addSql('ALTER TABLE "user" ADD COLUMN IF NOT EXISTS last_app_platform VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE "user" ADD COLUMN IF NOT EXISTS last_app_version_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_user_last_app_version ON "user" (last_app_version)');
        $this->addSql('ALTER TABLE game_config ADD COLUMN IF NOT EXISTS min_app_version VARCHAR(32) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS idx_user_last_app_version');
        $this->addSql('ALTER TABLE "user" DROP COLUMN IF EXISTS last_app_version');
        $this->addSql('ALTER TABLE "user" DROP COLUMN IF EXISTS last_app_platform');
        $this->addSql('ALTER TABLE "user" DROP COLUMN IF EXISTS last_app_version_at');
        $this->addSql('ALTER TABLE game_config DROP COLUMN IF EXISTS min_app_version');
    }
}
