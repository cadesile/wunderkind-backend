<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Match report v2 (Courtney, 2026-12-18, tournament results overhaul): the public report
 * (structured events, team stats, shoot-out kicks, star player) on cup results and friendlies,
 * and the moment each played tournament card shows in the match UI. All nullable: results
 * generated before v2 keep null and the app hides what they lack. No backfill.
 */
final class Version20261218200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'competition_result.report, friendly_challenge.report, competition_result_card.moment';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE competition_result ADD COLUMN IF NOT EXISTS report JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE friendly_challenge ADD COLUMN IF NOT EXISTS report JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE competition_result_card ADD COLUMN IF NOT EXISTS moment JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE competition_result DROP COLUMN IF EXISTS report');
        $this->addSql('ALTER TABLE friendly_challenge DROP COLUMN IF EXISTS report');
        $this->addSql('ALTER TABLE competition_result_card DROP COLUMN IF EXISTS moment');
    }
}
