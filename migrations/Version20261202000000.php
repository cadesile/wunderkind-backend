<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Sold clubs no longer keep their players and staff (Courtney, 2026-12-01: storing them broke
 * world pack generation). Strip any squad already stored in npc_club.player_origin, so those
 * clubs are generated like any other NPC club.
 */
final class Version20261202000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Strip stored squads from npc_club.player_origin';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE npc_club SET player_origin = (player_origin::jsonb - 'squad')::json WHERE player_origin IS NOT NULL AND (player_origin::jsonb -> 'squad') IS NOT NULL");
    }

    public function down(Schema $schema): void
    {
        // The stripped squads are not restored.
    }
}
