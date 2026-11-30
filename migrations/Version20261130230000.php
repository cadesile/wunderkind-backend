<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Personal Assistant advice limits, tightened before AI wording goes live on prod (Courtney,
 * 2026-11-30):
 * - game_config.pa_advice_daily_request_limit (default 15): every request per owner per day,
 *   cached replies included.
 * - game_config.pa_advice_global_daily_call_limit (default 500): paid calls across all owners.
 * - pa_advice_daily_call_limit default 20 -> 5. A row still on the old default of 20 moves to 5;
 *   any other admin-set value is left alone.
 */
final class Version20261130230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'PA advice: per-owner request cap, global call cap, paid-call default 20 -> 5';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE game_config ADD pa_advice_daily_request_limit INT DEFAULT 15 NOT NULL');
        $this->addSql('ALTER TABLE game_config ADD pa_advice_global_daily_call_limit INT DEFAULT 500 NOT NULL');
        $this->addSql('ALTER TABLE game_config ALTER pa_advice_daily_call_limit SET DEFAULT 5');
        $this->addSql('UPDATE game_config SET pa_advice_daily_call_limit = 5 WHERE pa_advice_daily_call_limit = 20');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE game_config ALTER pa_advice_daily_call_limit SET DEFAULT 20');
        $this->addSql('ALTER TABLE game_config DROP pa_advice_global_daily_call_limit');
        $this->addSql('ALTER TABLE game_config DROP pa_advice_daily_request_limit');
    }
}
