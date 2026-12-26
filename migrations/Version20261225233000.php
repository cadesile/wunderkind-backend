<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stadium expansion (Courtney, 2026-12-25): a media centre, executive boxes for each stand, and stands to level 20.
 *
 * Apps below client API version 3 are sent neither the new rows nor a stand maximum above 10
 * (ClientFacilityCatalogue), so this is safe to run before the app release.
 *
 * Costs, income and upkeep are starting figures, all editable in admin under Facility templates.
 */
final class Version20261225233000 extends AbstractMigration
{
    private const STANDS = ['north_stand', 'east_stand', 'south_stand', 'west_stand'];

    public function getDescription(): string
    {
        return 'Stadium expansion: media centre, executive boxes, stands to level 20, facility requirements, fan event flag';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE facility_template ADD required_facility_slug VARCHAR(60) DEFAULT NULL');
        $this->addSql('ALTER TABLE facility_template ADD required_facility_level SMALLINT DEFAULT NULL');
        $this->addSql('ALTER TABLE facility_template ADD min_client_api_version SMALLINT DEFAULT NULL');
        $this->addSql('ALTER TABLE club ADD fan_event_booked BOOLEAN DEFAULT false NOT NULL');

        // slug, label, description, cost, upkeep, matchday income, multiplier, reputation, max level, weeks, decay, sort, needs
        $rows = [
            ['media_centre', 'Media Centre', "The club's own TV channel, website and online store. Earns more as the audience grows.", 9000000, 60000, 450000, 0.6, 0.05, 10, 6, 2, 3, null],
        ];
        foreach (['north' => 1, 'south' => 1, 'east' => 0, 'west' => 0] as $side => $long) {
            $name   = ucfirst($side);
            $rows[] = [
                $side . '_boxes', $name . ' Executive Boxes',
                sprintf('A row of private boxes between the tiers of the %s Stand, sold to businesses for the season.', $name),
                $long ? 300000000 : 230000000, $long ? 600000 : 460000, $long ? 6000000 : 4600000,
                1, 0.05, 1, 8, 2, 4, $side . '_stand',
            ];
        }

        foreach ($rows as [$slug, $label, $description, $cost, $upkeep, $income, $multiplier, $reputation, $max, $weeks, $decay, $sort, $needs]) {
            $this->addSql(
                "INSERT INTO facility_template (id, slug, label, description, category, base_cost, weekly_upkeep_base, matchday_income,
                    matchday_income_multiplier, reputation_bonus, max_level, base_construction_weeks, decay_base, gameplay_effects,
                    sort_order, is_active, updated_at, required_facility_slug, required_facility_level, min_client_api_version)
                 SELECT gen_random_uuid(), ?, ?, ?, 'STADIUM', CAST(? AS INTEGER), CAST(? AS INTEGER), CAST(? AS BIGINT),
                    CAST(? AS DOUBLE PRECISION), CAST(? AS DOUBLE PRECISION), CAST(? AS SMALLINT), CAST(? AS INTEGER), CAST(? AS DOUBLE PRECISION), '{}',
                    CAST(? AS SMALLINT), true, NOW(), CAST(? AS VARCHAR), CAST(? AS SMALLINT), 3
                 WHERE NOT EXISTS (SELECT 1 FROM facility_template WHERE slug = ?)",
                [$slug, $label, $description, $cost, $upkeep, $income, $multiplier, $reputation, $max, $weeks, $decay, $sort, $needs, $needs !== null ? 11 : null, $slug],
            );
        }

        // Only a stand still on the old ceiling: one set by hand in admin is left alone.
        $this->addSql("UPDATE facility_template SET max_level = 20, updated_at = NOW() WHERE max_level = 10 AND slug IN ('" . implode("', '", self::STANDS) . "')");
        $this->addSql("UPDATE facility_template SET description = REPLACE(description, 'unlocks premium \"Executive Box\" logic at Level 5+.', 'above level 10 it can be fitted with executive boxes.') WHERE slug IN ('" . implode("', '", self::STANDS) . "')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM facility_template WHERE slug IN ('media_centre', 'north_boxes', 'east_boxes', 'south_boxes', 'west_boxes')");
        $this->addSql("UPDATE facility_template SET max_level = 10, updated_at = NOW() WHERE max_level = 20 AND slug IN ('" . implode("', '", self::STANDS) . "')");
        $this->addSql("UPDATE facility_template SET description = REPLACE(description, 'above level 10 it can be fitted with executive boxes.', 'unlocks premium \"Executive Box\" logic at Level 5+.') WHERE slug IN ('" . implode("', '", self::STANDS) . "')");
        $this->addSql('ALTER TABLE facility_template DROP required_facility_slug');
        $this->addSql('ALTER TABLE facility_template DROP required_facility_level');
        $this->addSql('ALTER TABLE facility_template DROP min_client_api_version');
        $this->addSql('ALTER TABLE club DROP fan_event_booked');
    }
}
