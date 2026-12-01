<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Personal Assistant advice: a daily allowance held against the account (Courtney, 2026-12-01).
 *
 * pa_advice_usage: one row per account per UTC day, counting advice requests. It replaces the
 * per-owner counters that lived in the app cache on a rolling 24 hours. A new day has no row,
 * which is the daily reset.
 *
 * game_config.pa_advice_daily_request_limit: default 15 -> 6. A row still on the old default
 * moves to 6; a value an admin chose is left alone.
 */
final class Version20261201150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'PA advice: per-account daily usage table, and a default allowance of 6 requests a day';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE pa_advice_usage (id UUID NOT NULL, usage_date DATE NOT NULL, requests INT DEFAULT 0 NOT NULL, user_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_DA3185F8A76ED395 ON pa_advice_usage (user_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_pa_advice_usage_user_day ON pa_advice_usage (user_id, usage_date)');
        $this->addSql('ALTER TABLE pa_advice_usage ADD CONSTRAINT FK_DA3185F8A76ED395 FOREIGN KEY (user_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE game_config ALTER pa_advice_daily_request_limit SET DEFAULT 6');
        $this->addSql('UPDATE game_config SET pa_advice_daily_request_limit = 6 WHERE pa_advice_daily_request_limit = 15');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('UPDATE game_config SET pa_advice_daily_request_limit = 15 WHERE pa_advice_daily_request_limit = 6');
        $this->addSql('ALTER TABLE game_config ALTER pa_advice_daily_request_limit SET DEFAULT 15');
        $this->addSql('DROP TABLE pa_advice_usage');
    }
}
