<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Christmas theme switch + month-day window on game_config (Courtney, 2026-12-05).
 * Defaults: on, 12-25 to 12-25, so the app shows it on Christmas Day only.
 */
final class Version20261206010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'game_config christmas_theme_enabled/from/to';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE game_config ADD christmas_theme_enabled BOOLEAN DEFAULT true NOT NULL");
        $this->addSql("ALTER TABLE game_config ADD christmas_theme_from VARCHAR(5) DEFAULT '12-25' NOT NULL");
        $this->addSql("ALTER TABLE game_config ADD christmas_theme_to VARCHAR(5) DEFAULT '12-25' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE game_config DROP christmas_theme_enabled');
        $this->addSql('ALTER TABLE game_config DROP christmas_theme_from');
        $this->addSql('ALTER TABLE game_config DROP christmas_theme_to');
    }
}
