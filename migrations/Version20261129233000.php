<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * FUND ceiling (Courtney, 2026-11-29): a new club may be funded with at most N x the app's
 * minimum. Hundredths; 200 = 2x, 0 = no ceiling.
 */
final class Version20261129233000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'starter_config.club_funding_max_multiple_bp (default 200 = 2x minimum)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE starter_config ADD club_funding_max_multiple_bp INT DEFAULT 200 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE starter_config DROP club_funding_max_multiple_bp');
    }
}
