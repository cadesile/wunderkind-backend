<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Youth and staff packs (Courtney, 2026-12-04): country_people_pack, pre-built per country and
 * claimed whole by one club, plus their sizes and stock target on starter_config. Additive only.
 */
final class Version20261204160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'country_people_pack (youth + staff packs) and starter_config pack settings';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE country_people_pack (
                id UUID NOT NULL,
                country CHAR(2) NOT NULL,
                kind VARCHAR(10) NOT NULL,
                payload_version SMALLINT NOT NULL,
                status VARCHAR(10) NOT NULL,
                payload JSON DEFAULT NULL,
                person_count INT NOT NULL,
                generated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                claimed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                claimed_by_club_id UUID DEFAULT NULL,
                claim_key VARCHAR(64) DEFAULT NULL,
                PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE INDEX idx_people_pack_stock ON country_people_pack (country, kind, status)');
        $this->addSql('CREATE UNIQUE INDEX uniq_people_pack_claim ON country_people_pack (claimed_by_club_id, kind, claim_key)');
        $this->addSql('ALTER TABLE country_people_pack ADD CONSTRAINT fk_people_pack_club FOREIGN KEY (claimed_by_club_id) REFERENCES club (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');

        $this->addSql('ALTER TABLE starter_config ADD youth_pack_size INT DEFAULT 500 NOT NULL');
        $this->addSql('ALTER TABLE starter_config ADD staff_pack_coach_count INT DEFAULT 400 NOT NULL');
        $this->addSql('ALTER TABLE starter_config ADD staff_pack_scout_count INT DEFAULT 100 NOT NULL');
        $this->addSql('ALTER TABLE starter_config ADD people_pack_target INT DEFAULT 5 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE country_people_pack');
        $this->addSql('ALTER TABLE starter_config DROP youth_pack_size');
        $this->addSql('ALTER TABLE starter_config DROP staff_pack_coach_count');
        $this->addSql('ALTER TABLE starter_config DROP staff_pack_scout_count');
        $this->addSql('ALTER TABLE starter_config DROP people_pack_target');
    }
}
