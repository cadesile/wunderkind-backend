<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Owner default currency (Courtney, 2026-12-01): the ISO code the app's hub draws owner-level
 * money in, set at sign-up and on the hub via POST /api/owner-avatar. Null = GBP.
 */
final class Version20261201233000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'User: default_currency (owner hub display currency)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD default_currency VARCHAR(3) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" DROP default_currency');
    }
}
