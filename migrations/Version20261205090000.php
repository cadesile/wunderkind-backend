<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Pence columns that can pass £21.47m (2,147,483,647 pence, the integer limit) move to BIGINT.
 * Sentry WUNDERKIND-BACKEND-H (2026-12-04): a £103.7m transfer made every sync for that club fail
 * at flush. Investor and sponsor amounts are priced from club value, so they get the same room.
 * Widening is lossless; down() narrows back and fails if a stored value no longer fits.
 */
final class Version20261205090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'transfer fee/agent_commission/net_proceeds, investor.investment_amount, sponsor.monthly_payment/early_termination_fee to BIGINT';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE transfer ALTER fee TYPE BIGINT');
        $this->addSql('ALTER TABLE transfer ALTER agent_commission TYPE BIGINT');
        $this->addSql('ALTER TABLE transfer ALTER net_proceeds TYPE BIGINT');
        $this->addSql('ALTER TABLE investor ALTER investment_amount TYPE BIGINT');
        $this->addSql('ALTER TABLE sponsor ALTER monthly_payment TYPE BIGINT');
        $this->addSql('ALTER TABLE sponsor ALTER early_termination_fee TYPE BIGINT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE transfer ALTER fee TYPE INT');
        $this->addSql('ALTER TABLE transfer ALTER agent_commission TYPE INT');
        $this->addSql('ALTER TABLE transfer ALTER net_proceeds TYPE INT');
        $this->addSql('ALTER TABLE investor ALTER investment_amount TYPE INT');
        $this->addSql('ALTER TABLE sponsor ALTER monthly_payment TYPE INT');
        $this->addSql('ALTER TABLE sponsor ALTER early_termination_fee TYPE INT');
    }
}
