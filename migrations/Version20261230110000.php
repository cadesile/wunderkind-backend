<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Guests registering and email changes (2026-12-30): the login asked for, held until the emailed code confirms it. */
final class Version20261230110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Pending email and password on email_verification, for guests registering and email changes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE email_verification ADD pending_email VARCHAR(180) DEFAULT NULL');
        $this->addSql('ALTER TABLE email_verification ADD pending_password_hash VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE email_verification DROP pending_email');
        $this->addSql('ALTER TABLE email_verification DROP pending_password_hash');
    }
}
