<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Admin messages (Courtney, 2026-12-18): optional push title + push text, so the OS
 * notification can say something shorter than the inbox title/body. Nullable: blank falls
 * back to the old behaviour.
 */
final class Version20261218180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'admin_message: push_title, push_text';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE admin_message ADD COLUMN IF NOT EXISTS push_title VARCHAR(100) DEFAULT NULL');
        $this->addSql('ALTER TABLE admin_message ADD COLUMN IF NOT EXISTS push_text VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE admin_message DROP COLUMN IF EXISTS push_title');
        $this->addSql('ALTER TABLE admin_message DROP COLUMN IF EXISTS push_text');
    }
}
