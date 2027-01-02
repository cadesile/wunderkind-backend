<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ticket prices up by half in economy rows 3 to 8 (Courtney, 2027-01-02). Rows 1 and 2 keep their
 * price. Data only: the same field as World > Economy, TICKET RATIO, so it can be retuned there.
 *
 * Applies only where the ladder still holds the figures tuned on 2026-12-20; a ladder retuned since
 * is left alone. The app's shirt price is a fixed share of the ticket, so shirts rise with it.
 */
final class Version20270102194000 extends AbstractMigration
{
    private const BEFORE = '[10000,7500,4688,3500,2567,1833,1333,1167]';
    private const AFTER  = '[10000,7500,7032,5250,3850,2750,2000,1750]';

    public function getDescription(): string
    {
        return 'Raise ticket prices by 50% in economy rows 3 to 8';
    }

    public function up(Schema $schema): void
    {
        $this->move(self::BEFORE, self::AFTER);
    }

    public function down(Schema $schema): void
    {
        $this->move(self::AFTER, self::BEFORE);
    }

    private function move(string $from, string $to): void
    {
        $this->addSql(
            'UPDATE game_config SET economy_ticket_price_tier_ratio_bp = CAST(? AS JSON)
             WHERE CAST(economy_ticket_price_tier_ratio_bp AS JSONB) = CAST(? AS JSONB)',
            [$to, $from],
        );
    }
}
