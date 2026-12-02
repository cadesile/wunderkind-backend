<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * World pack companies (Courtney 2026-12-02): world_pack_set.companies_json holds the
 * set's own sponsors and investors, served once by GET /api/initialize/companies and then kept on
 * the device. Additive only; older sets stay null and are served a list generated on demand.
 */
final class Version20261202120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add world_pack_set.companies_json (pack sponsors + investors)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE world_pack_set ADD companies_json JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE world_pack_set DROP companies_json');
    }
}
