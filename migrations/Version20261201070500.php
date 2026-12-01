<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Personal assistant avatars configurable in admin (Courtney, 2026-12-01).
 * personal_assistant.appearance: the full look from the admin avatar editor, served in
 * game-config. Null keeps every existing PA on its seeded look, so nothing changes until an admin
 * saves a new one.
 */
final class Version20261201070500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Personal assistant: admin-configured avatar (appearance json)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personal_assistant ADD appearance JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personal_assistant DROP appearance');
    }
}
