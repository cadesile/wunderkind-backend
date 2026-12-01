<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Per-country skin-tone mix for generated people (Courtney, 2026-12-01). NULL keeps today's
 * built-in WorldRegion weights, so the migration changes nothing on its own.
 */
final class Version20261201010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'country_profile.skin_weights (per-country skin-tone mix, null = built-in region table)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE country_profile ADD skin_weights JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE country_profile DROP skin_weights');
    }
}
