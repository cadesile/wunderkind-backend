<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Cloud saves (2026-12-30): the per-account switch, each club's save, and its uploaded copies. */
final class Version20261230233000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cloud saves: account switch, cloud_save and cloud_save_revision';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD cloud_saves_enabled BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE "user" ADD cloud_saves_until TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql(<<<'SQL'
            CREATE TABLE cloud_save (
                id UUID NOT NULL,
                club_id UUID NOT NULL,
                current_revision INT DEFAULT 0 NOT NULL,
                holder_device_id VARCHAR(64) DEFAULT NULL,
                holder_device_name VARCHAR(80) DEFAULT NULL,
                held_since TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX UNIQ_899218BA61190A32 ON cloud_save (club_id)');
        $this->addSql('ALTER TABLE cloud_save ADD CONSTRAINT FK_CLOUD_SAVE_CLUB FOREIGN KEY (club_id) REFERENCES club (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql(<<<'SQL'
            CREATE TABLE cloud_save_revision (
                id UUID NOT NULL,
                cloud_save_id UUID NOT NULL,
                revision INT DEFAULT NULL,
                object_key VARCHAR(200) NOT NULL,
                base_revision INT NOT NULL,
                take_over BOOLEAN DEFAULT false NOT NULL,
                size_bytes INT NOT NULL,
                md5 VARCHAR(32) NOT NULL,
                db_version INT NOT NULL,
                app_version VARCHAR(32) NOT NULL,
                meta JSON NOT NULL,
                device_id VARCHAR(64) NOT NULL,
                device_name VARCHAR(80) NOT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                completed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX IDX_705F12343292D44E ON cloud_save_revision (cloud_save_id)');
        $this->addSql('CREATE UNIQUE INDEX uq_cloud_save_revision ON cloud_save_revision (cloud_save_id, revision)');
        $this->addSql('ALTER TABLE cloud_save_revision ADD CONSTRAINT FK_CLOUD_SAVE_REVISION_SAVE FOREIGN KEY (cloud_save_id) REFERENCES cloud_save (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE cloud_save_revision');
        $this->addSql('DROP TABLE cloud_save');
        $this->addSql('ALTER TABLE "user" DROP cloud_saves_enabled');
        $this->addSql('ALTER TABLE "user" DROP cloud_saves_until');
    }
}
