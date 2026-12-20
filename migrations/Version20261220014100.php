<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Transfer Exchange (Courtney, 2026-12-20): owner-to-owner player auctions. exchange_player (one
 * row per footballer for life), exchange_listing (one auction, with the player snapshot) and
 * exchange_bid. Additive only. The Game Config keys live in game_config.client_tuning, so no
 * column is added there.
 */
final class Version20261220014100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Transfer Exchange: exchange_player, exchange_listing, exchange_bid';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE exchange_bid (id UUID NOT NULL, bidder_club_id VARCHAR(36) NOT NULL, bidder_club_name VARCHAR(100) NOT NULL, bidder_club_country VARCHAR(8) DEFAULT NULL, bidder_owner_name VARCHAR(120) DEFAULT NULL, amount_pence BIGINT NOT NULL, idempotency_key VARCHAR(64) DEFAULT NULL, placed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, listing_id UUID NOT NULL, bidder_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_exchange_bid_listing_amount ON exchange_bid (listing_id, amount_pence)');
        $this->addSql('CREATE INDEX idx_exchange_bid_bidder_placed ON exchange_bid (bidder_id, placed_at)');
        $this->addSql('CREATE UNIQUE INDEX uq_exchange_bid_listing_key ON exchange_bid (listing_id, idempotency_key)');
        $this->addSql('CREATE INDEX IDX_F798D759D4619D1A ON exchange_bid (listing_id)');
        $this->addSql('CREATE INDEX IDX_F798D759BE40AFAE ON exchange_bid (bidder_id)');
        $this->addSql('CREATE TABLE exchange_listing (id UUID NOT NULL, idempotency_key VARCHAR(64) DEFAULT NULL, seller_club_id VARCHAR(36) NOT NULL, seller_club_name VARCHAR(100) NOT NULL, seller_club_country VARCHAR(8) DEFAULT NULL, seller_owner_name VARCHAR(120) DEFAULT NULL, seller_player_local_id VARCHAR(64) NOT NULL, snapshot JSON NOT NULL, player_name VARCHAR(120) NOT NULL, position VARCHAR(8) NOT NULL, nationality VARCHAR(64) DEFAULT NULL, age_at_listing SMALLINT NOT NULL, contract_weeks_at_listing INT NOT NULL, starting_bid_pence BIGINT NOT NULL, buy_now_pence BIGINT DEFAULT NULL, current_bid_pence BIGINT DEFAULT NULL, bid_count INT DEFAULT 0 NOT NULL, duration_hours SMALLINT NOT NULL, starts_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, ends_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, status VARCHAR(16) NOT NULL, method VARCHAR(16) DEFAULT NULL, ended_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, final_fee_pence BIGINT DEFAULT NULL, winner_club_id VARCHAR(36) DEFAULT NULL, winner_club_name VARCHAR(100) DEFAULT NULL, winner_club_country VARCHAR(8) DEFAULT NULL, winner_owner_name VARCHAR(120) DEFAULT NULL, seller_collected_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, buyer_collected_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, withdraw_reason VARCHAR(32) DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, exchange_player_id UUID NOT NULL, seller_id UUID NOT NULL, winner_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_exchange_listing_status_ends ON exchange_listing (status, ends_at)');
        $this->addSql('CREATE INDEX idx_exchange_listing_seller_club_status ON exchange_listing (seller_club_id, status)');
        $this->addSql('CREATE INDEX idx_exchange_listing_ended ON exchange_listing (ended_at)');
        $this->addSql('CREATE UNIQUE INDEX uq_exchange_listing_seller_key ON exchange_listing (seller_id, idempotency_key)');
        $this->addSql('CREATE INDEX IDX_8CCA9E55D4CE6CFE ON exchange_listing (exchange_player_id)');
        $this->addSql('CREATE INDEX IDX_8CCA9E558DE820D9 ON exchange_listing (seller_id)');
        $this->addSql('CREATE INDEX IDX_8CCA9E555DFCD4B8 ON exchange_listing (winner_id)');
        $this->addSql('CREATE TABLE exchange_player (id UUID NOT NULL, name VARCHAR(120) NOT NULL, position VARCHAR(8) NOT NULL, nationality VARCHAR(64) DEFAULT NULL, times_listed INT DEFAULT 0 NOT NULL, times_sold INT DEFAULT 0 NOT NULL, total_bids INT DEFAULT 0 NOT NULL, total_fees_pence BIGINT DEFAULT 0 NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_exchange_player_times_sold ON exchange_player (times_sold)');
        $this->addSql('ALTER TABLE exchange_bid ADD CONSTRAINT FK_F798D759D4619D1A FOREIGN KEY (listing_id) REFERENCES exchange_listing (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE exchange_bid ADD CONSTRAINT FK_F798D759BE40AFAE FOREIGN KEY (bidder_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE exchange_listing ADD CONSTRAINT FK_8CCA9E55D4CE6CFE FOREIGN KEY (exchange_player_id) REFERENCES exchange_player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE exchange_listing ADD CONSTRAINT FK_8CCA9E558DE820D9 FOREIGN KEY (seller_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE exchange_listing ADD CONSTRAINT FK_8CCA9E555DFCD4B8 FOREIGN KEY (winner_id) REFERENCES "user" (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE exchange_bid DROP CONSTRAINT FK_F798D759D4619D1A');
        $this->addSql('ALTER TABLE exchange_bid DROP CONSTRAINT FK_F798D759BE40AFAE');
        $this->addSql('ALTER TABLE exchange_listing DROP CONSTRAINT FK_8CCA9E55D4CE6CFE');
        $this->addSql('ALTER TABLE exchange_listing DROP CONSTRAINT FK_8CCA9E558DE820D9');
        $this->addSql('ALTER TABLE exchange_listing DROP CONSTRAINT FK_8CCA9E555DFCD4B8');
        $this->addSql('DROP TABLE exchange_bid');
        $this->addSql('DROP TABLE exchange_listing');
        $this->addSql('DROP TABLE exchange_player');
    }
}
