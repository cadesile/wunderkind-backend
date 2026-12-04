<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Per-country Appearance profile (Courtney, 2026-12-04): hair colour, hair texture, facial hair,
 * beard share and tattoo likelihood. NULL (or a missing field) follows the country's WorldRegion
 * preset, so the migration stores nothing on its own.
 */
final class Version20261204090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'country_profile.appearance_profile (hair, facial hair, tattoos; null = region preset)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE country_profile ADD appearance_profile JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE country_profile DROP appearance_profile');
    }
}
