<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ceiling on the starting fan base (Courtney, 2026-12-01).
 * starter_config.fan_base_ceiling: absolute headcount band per tier; a catchment-share draw above
 * max is anchored to a random value in the band. Seeded with the authored default; same add-default-then-drop shape as
 * Version20261119190000 because starter_config always holds one row.
 */
final class Version20261201200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add starter_config.fan_base_ceiling (per-tier cap band on the starting fan base).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE starter_config ADD fan_base_ceiling JSON NOT NULL DEFAULT '
            . '\'{"1":{"min":20000,"max":30000},"2":{"min":20000,"max":30000},"3":{"min":20000,"max":30000},"4":{"min":20000,"max":30000},"5":{"min":20000,"max":30000},"6":{"min":20000,"max":30000},"7":{"min":20000,"max":30000},"8":{"min":20000,"max":30000}}\''
        );
        $this->addSql('ALTER TABLE starter_config ALTER fan_base_ceiling DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE starter_config DROP fan_base_ceiling');
    }
}
