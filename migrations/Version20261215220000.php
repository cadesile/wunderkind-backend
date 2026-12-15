<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tournament cards, first version (Courtney, 2026-12-15): the card catalogue, the Low/Mid/High
 * pack bands (price range, colour, art, odds), owner packs and cards, in-game pack rewards,
 * per-result card records, and the cup template's card limit (default 5, 0 allowed).
 *
 * Seeds every effect at every band, the three pack bands and the three reward triggers, so a
 * fresh database has a working shop. Admin edits are never overwritten: seeds insert only
 * where the slug / band / trigger is missing.
 */
final class Version20261215220000 extends AbstractMigration
{
    /** effect => duration */
    private const EFFECTS = [
        'fresh_legs'       => 'match',
        'team_talk'        => 'match',
        'togetherness'     => 'cup',
        'tactical_edge'    => 'match',
        'giant_killer'     => 'cup',
        'clean_hands'      => 'cup',
        'spot_kick_ace'    => 'cup',
        'star_turn'        => 'match',
        'prize_boost'      => 'match',
        'fee_back'         => 'cup',
        'scout_report'     => 'match',
        'calm_heads'       => 'match',
        'tactical_reset'   => 'match',
        'clean_sheet_pact' => 'cup',
    ];

    /** band => [min, max, odds low, mid, high] (pence) */
    private const PACKS = [
        'low'  => [5_000_000, 10_000_000, 80, 18, 2],
        'mid'  => [25_000_000, 50_000_000, 30, 60, 10],
        'high' => [100_000_000, 200_000_000, 10, 40, 50],
    ];

    private const REWARDS = [
        'season_finished' => 'low',
        'mandate_hit'     => 'mid',
        'mandate_beaten'  => 'high',
    ];

    public function getDescription(): string
    {
        return 'Tournament cards: catalogue, pack bands, owner packs/cards, pack rewards, result cards, template card limit';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE tournament_card_definition (
                id UUID NOT NULL,
                slug VARCHAR(60) NOT NULL,
                effect_type VARCHAR(30) NOT NULL,
                band VARCHAR(10) NOT NULL,
                duration VARCHAR(10) NOT NULL,
                name VARCHAR(60) DEFAULT NULL,
                description VARCHAR(200) DEFAULT NULL,
                art JSON DEFAULT NULL,
                weight INT DEFAULT 10 NOT NULL,
                active BOOLEAN DEFAULT true NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uq_tournament_card_definition_slug ON tournament_card_definition (slug)');

        $this->addSql(<<<'SQL'
            CREATE TABLE card_pack_band (
                id UUID NOT NULL,
                band VARCHAR(10) NOT NULL,
                name VARCHAR(60) DEFAULT NULL,
                price_min_pence BIGINT NOT NULL,
                price_max_pence BIGINT NOT NULL,
                colour VARCHAR(7) DEFAULT NULL,
                art JSON DEFAULT NULL,
                cards_per_pack SMALLINT DEFAULT 5 NOT NULL,
                odds_low SMALLINT NOT NULL,
                odds_mid SMALLINT NOT NULL,
                odds_high SMALLINT NOT NULL,
                on_sale BOOLEAN DEFAULT true NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uq_card_pack_band_band ON card_pack_band (band)');

        $this->addSql(<<<'SQL'
            CREATE TABLE card_pack (
                id UUID NOT NULL,
                owner_id UUID NOT NULL,
                band VARCHAR(10) NOT NULL,
                status VARCHAR(10) NOT NULL,
                source_kind VARCHAR(20) NOT NULL,
                source_ref VARCHAR(120) NOT NULL,
                price_pence BIGINT DEFAULT 0 NOT NULL,
                label VARCHAR(120) DEFAULT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                sealed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                opened_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uq_card_pack_source ON card_pack (source_kind, source_ref)');
        $this->addSql('CREATE INDEX idx_card_pack_owner_status ON card_pack (owner_id, status)');
        $this->addSql('ALTER TABLE card_pack ADD CONSTRAINT fk_card_pack_owner FOREIGN KEY (owner_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE');

        $this->addSql(<<<'SQL'
            CREATE TABLE owner_tournament_card (
                id UUID NOT NULL,
                owner_id UUID NOT NULL,
                definition_id UUID NOT NULL,
                pack_id UUID DEFAULT NULL,
                status VARCHAR(10) NOT NULL,
                entrant_id UUID DEFAULT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                entered_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                spent_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_owner_tournament_card_owner_status ON owner_tournament_card (owner_id, status)');
        $this->addSql('CREATE INDEX idx_owner_tournament_card_entrant ON owner_tournament_card (entrant_id)');
        $this->addSql('CREATE INDEX idx_owner_tournament_card_definition ON owner_tournament_card (definition_id)');
        $this->addSql('CREATE INDEX idx_owner_tournament_card_pack ON owner_tournament_card (pack_id)');
        $this->addSql('ALTER TABLE owner_tournament_card ADD CONSTRAINT fk_otc_owner FOREIGN KEY (owner_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE owner_tournament_card ADD CONSTRAINT fk_otc_definition FOREIGN KEY (definition_id) REFERENCES tournament_card_definition (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('ALTER TABLE owner_tournament_card ADD CONSTRAINT fk_otc_pack FOREIGN KEY (pack_id) REFERENCES card_pack (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE owner_tournament_card ADD CONSTRAINT fk_otc_entrant FOREIGN KEY (entrant_id) REFERENCES competition_entrant (id) ON DELETE SET NULL NOT DEFERRABLE');

        $this->addSql(<<<'SQL'
            CREATE TABLE pack_reward (
                id UUID NOT NULL,
                trigger_type VARCHAR(30) NOT NULL,
                band VARCHAR(10) NOT NULL,
                pack_count SMALLINT DEFAULT 1 NOT NULL,
                active BOOLEAN DEFAULT true NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uq_pack_reward_trigger ON pack_reward (trigger_type)');

        $this->addSql(<<<'SQL'
            CREATE TABLE competition_result_card (
                id UUID NOT NULL,
                result_id UUID NOT NULL,
                entrant_id UUID NOT NULL,
                side VARCHAR(4) NOT NULL,
                owner_card_id UUID DEFAULT NULL,
                card_snapshot JSON NOT NULL,
                verdict VARCHAR(20) NOT NULL,
                cancelled_by VARCHAR(36) DEFAULT NULL,
                effect_key VARCHAR(80) NOT NULL,
                audit JSON NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_competition_result_card_result ON competition_result_card (result_id)');
        $this->addSql('CREATE INDEX idx_competition_result_card_entrant ON competition_result_card (entrant_id)');
        $this->addSql('CREATE INDEX idx_competition_result_card_owner_card ON competition_result_card (owner_card_id)');
        $this->addSql('ALTER TABLE competition_result_card ADD CONSTRAINT fk_crc_result FOREIGN KEY (result_id) REFERENCES competition_result (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_result_card ADD CONSTRAINT fk_crc_entrant FOREIGN KEY (entrant_id) REFERENCES competition_entrant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_result_card ADD CONSTRAINT fk_crc_owner_card FOREIGN KEY (owner_card_id) REFERENCES owner_tournament_card (id) ON DELETE SET NULL NOT DEFERRABLE');

        $this->addSql('ALTER TABLE competition_template ADD card_limit SMALLINT DEFAULT 5 NOT NULL');

        // ── Seeds ─────────────────────────────────────────────────────────────────────────
        foreach (self::EFFECTS as $effect => $duration) {
            foreach (['low', 'mid', 'high'] as $band) {
                $this->addSql(
                    'INSERT INTO tournament_card_definition (id, slug, effect_type, band, duration, weight, active, created_at)
                     VALUES (gen_random_uuid(), :slug, :effect, :band, :duration, 10, true, NOW())
                     ON CONFLICT (slug) DO NOTHING',
                    ['slug' => $effect . '-' . $band, 'effect' => $effect, 'band' => $band, 'duration' => $duration],
                );
            }
        }
        foreach (self::PACKS as $band => [$min, $max, $low, $mid, $high]) {
            $this->addSql(
                'INSERT INTO card_pack_band (id, band, price_min_pence, price_max_pence, cards_per_pack, odds_low, odds_mid, odds_high, on_sale)
                 VALUES (gen_random_uuid(), :band, :min, :max, 5, :low, :mid, :high, true)
                 ON CONFLICT (band) DO NOTHING',
                ['band' => $band, 'min' => $min, 'max' => $max, 'low' => $low, 'mid' => $mid, 'high' => $high],
            );
        }
        foreach (self::REWARDS as $trigger => $band) {
            $this->addSql(
                'INSERT INTO pack_reward (id, trigger_type, band, pack_count, active)
                 VALUES (gen_random_uuid(), :trigger, :band, 1, true)
                 ON CONFLICT (trigger_type) DO NOTHING',
                ['trigger' => $trigger, 'band' => $band],
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE competition_template DROP card_limit');
        $this->addSql('DROP TABLE competition_result_card');
        $this->addSql('DROP TABLE pack_reward');
        $this->addSql('DROP TABLE owner_tournament_card');
        $this->addSql('DROP TABLE card_pack');
        $this->addSql('DROP TABLE card_pack_band');
        $this->addSql('DROP TABLE tournament_card_definition');
    }
}
