<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tournament cards per round (Courtney, 2026-12-25): each card is played in one round.
 *
 * - Cups already drawn finish under the old rules: cards_per_round stays NULL and their entered
 *   cards keep round_index NULL (next tie) or 0 (whole cup).
 * - Cups still open for entry move to the new rule. Cards already in them are spread one per
 *   round, Fee Back first; any that do not fit go back to the owner, ready to play.
 */
final class Version20261225230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tournament cards per round: template override, value fixed per cup, round on each entered card';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE competition_template ADD cards_per_round SMALLINT DEFAULT NULL');
        $this->addSql('ALTER TABLE active_competition ADD cards_per_round SMALLINT DEFAULT NULL');
        $this->addSql('ALTER TABLE owner_tournament_card ADD round_index SMALLINT DEFAULT NULL');

        // A no-cards cup stays one; every other template follows the global value.
        $this->addSql('UPDATE competition_template SET cards_per_round = 0 WHERE card_limit = 0');
        $this->addSql("UPDATE active_competition a SET cards_per_round = COALESCE(t.cards_per_round, 1)
                         FROM competition_template t WHERE t.id = a.template_id AND a.status = 'registering'");

        $this->addSql("UPDATE owner_tournament_card c SET round_index = 0
                         FROM tournament_card_definition d, competition_entrant e, active_competition a
                        WHERE d.id = c.definition_id AND e.id = c.entrant_id AND a.id = e.active_competition_id
                          AND c.status = 'entered' AND d.duration = 'cup' AND a.status <> 'registering'");

        // One card per round from the first; capacity is a power of two, so log2 = rounds.
        $this->addSql("UPDATE owner_tournament_card c SET round_index = r.n
                         FROM (SELECT c2.id, a.entrant_capacity,
                                      ROW_NUMBER() OVER (PARTITION BY c2.entrant_id ORDER BY (d.effect_type = 'fee_back') DESC, c2.id) AS n
                                 FROM owner_tournament_card c2
                                 JOIN tournament_card_definition d ON d.id = c2.definition_id
                                 JOIN competition_entrant e ON e.id = c2.entrant_id
                                 JOIN active_competition a ON a.id = e.active_competition_id
                                WHERE c2.status = 'entered' AND a.status = 'registering') r
                        WHERE r.id = c.id");
        $this->addSql("UPDATE owner_tournament_card c SET status = 'ready', entrant_id = NULL, entered_at = NULL, round_index = NULL
                         FROM competition_entrant e, active_competition a
                        WHERE e.id = c.entrant_id AND a.id = e.active_competition_id
                          AND c.status = 'entered' AND a.status = 'registering'
                          AND c.round_index > ROUND(LOG(2, a.entrant_capacity))");

        $this->addSql("UPDATE tournament_card_definition SET duration = 'match' WHERE duration = 'cup'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE tournament_card_definition SET duration = 'cup'
                        WHERE effect_type IN ('togetherness', 'giant_killer', 'clean_hands', 'spot_kick_ace', 'fee_back', 'clean_sheet_pact')");
        $this->addSql('ALTER TABLE owner_tournament_card DROP round_index');
        $this->addSql('ALTER TABLE active_competition DROP cards_per_round');
        $this->addSql('ALTER TABLE competition_template DROP cards_per_round');
    }
}
