<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Player club sales (Courtney, 2026-12-01). A club a player sells is written into the NPC club
 * list in place of an existing NPC club in the same division:
 *   - npc_club.created_by_player marks it;
 *   - npc_club.player_origin holds who built it, when it was founded, the real-world date it was
 *     sold, the price and its breakdown, the NPC club it replaced, and its squad.
 */
final class Version20261201203000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'NPC club: created_by_player flag + player_origin json (player club sales)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE npc_club ADD created_by_player BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE npc_club ADD player_origin JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE npc_club DROP created_by_player');
        $this->addSql('ALTER TABLE npc_club DROP player_origin');
    }
}
