<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** "Last places" push (2026-12-31): when a cup's one nudge went out, so it is never sent twice. */
final class Version20261231150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'When the last-places push for a cup was sent (active_competition.last_places_push_at)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE active_competition ADD last_places_push_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE active_competition DROP last_places_push_at');
    }
}
