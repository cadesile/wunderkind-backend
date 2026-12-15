<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tournament branding (2026-12-15): primary/secondary colour + pixel logo on competition_template.
 * All nullable: a template with no logo draws the one generated from its id, and no colour means no strip.
 */
final class Version20261215233000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'competition_template: primary_colour, secondary_colour, logo (tournament branding)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE competition_template ADD primary_colour VARCHAR(7) DEFAULT NULL');
        $this->addSql('ALTER TABLE competition_template ADD secondary_colour VARCHAR(7) DEFAULT NULL');
        $this->addSql('ALTER TABLE competition_template ADD logo JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE competition_template DROP primary_colour');
        $this->addSql('ALTER TABLE competition_template DROP secondary_colour');
        $this->addSql('ALTER TABLE competition_template DROP logo');
    }
}
