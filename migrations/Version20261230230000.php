<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The week of the newest dividend each club has paid its owner, so a season end replayed from an
 * older save cannot pay twice. Filled from the draws already booked (a draw is booked in the week
 * after the week its sync carried).
 */
final class Version20261230230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'club.last_dividend_week, filled from existing dividend draws';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE club ADD last_dividend_week INT DEFAULT 0 NOT NULL');
        $this->addSql(<<<'SQL'
            UPDATE club c SET last_dividend_week = paid.week
            FROM (
                SELECT ul.club_id, MAX(sr.client_week_number) + 1 AS week
                FROM user_ledger ul
                JOIN sync_record sr ON sr.id = ul.source_sync_record_id
                WHERE ul.type = 'dividend_draw' AND ul.club_id IS NOT NULL
                GROUP BY ul.club_id
            ) paid
            WHERE paid.club_id = c.id
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE club DROP last_dividend_week');
    }
}
