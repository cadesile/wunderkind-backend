<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Sponsor logos (Courtney, 2026-12-02): a nullable json column holding the sponsor16 sprite's
 * {mark, fill, accent, colour, initials}. Additive only. Existing rows stay null until
 * `app:sponsors:backfill-logos` runs; until then the API sends the logo generated from the id,
 * which is the same one the backfill stores.
 */
final class Version20261202100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add sponsor.logo (sponsor16 pixel logo config)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sponsor ADD logo JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sponsor DROP logo');
    }
}
