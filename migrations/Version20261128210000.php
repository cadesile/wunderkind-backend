<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Per-country economy ladder anchoring (Courtney, 2026-11-28). Every country defaults to
 * 'top', which is today's row = tier lookup, so this migration changes no figure.
 */
final class Version20261128210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'country_profile.economy_ladder_anchoring + economy_ladder_rows';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE country_profile ADD economy_ladder_anchoring VARCHAR(16) DEFAULT 'top' NOT NULL");
        $this->addSql('ALTER TABLE country_profile ADD economy_ladder_rows JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE country_profile DROP economy_ladder_anchoring');
        $this->addSql('ALTER TABLE country_profile DROP economy_ladder_rows');
    }
}
