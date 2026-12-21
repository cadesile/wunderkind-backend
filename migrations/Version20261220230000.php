<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Key staff requests (Courtney, 2026-12-20): seed the PA tutorial for the key staff TALK tab, three
 * screen tips (screen `staff_talk`) that queue by priority, so they read as steps. ACTIVE. Data
 * only; edit or switch them off in admin Comms › Feature tips.
 */
final class Version20261220230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Seed the key staff requests PA tutorial (3 screen tips on staff_talk)';
    }

    public function up(Schema $schema): void
    {
        $tips = [
            ['staff-requests-1-ask', 60, 'This is where you make demands of your key staff, boss. Under REQUESTS you can ask your manager to change how he plays, or your Facility Manager to upgrade a facility. More requests are coming for the DoF and the Chairman.'],
            ['staff-requests-2-sheet', 55, 'Set the terms on the sheet and send it. They will sign, refuse and tell you why, or come back with their own terms, like asking for more budget. Once they sign, it is a promise they owe you.'],
            ['staff-requests-3-word', 50, 'I will keep an eye on every request they sign. If they keep their word their morale and your bond go up. If someone breaks two requests in one season, you can sack them without paying them off.'],
        ];
        foreach ($tips as [$slug, $priority, $message]) {
            $this->addSql(
                "INSERT INTO feature_tip (id, slug, message, target, trigger_rule, screen, priority, only_if_unused, show_link, is_active, created_at, updated_at)
                 SELECT gen_random_uuid(), ?, ?, 'general', 'screen_open', 'staff_talk', CAST(? AS INTEGER), false, false, true, NOW(), NOW()
                 WHERE NOT EXISTS (SELECT 1 FROM feature_tip WHERE slug = ?)",
                [$slug, $message, $priority, $slug],
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM feature_tip WHERE slug IN ('staff-requests-1-ask', 'staff-requests-2-sheet', 'staff-requests-3-word')");
    }
}
