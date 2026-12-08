<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds a one-week wage fine to the "Issue club fines" choice of the existing
 * 'dressing-room-unsanctioned-night-out' template (Courtney, 2026-12-08).
 *
 * app:seed-game-events skips slugs that already exist, so the seed change alone never
 * reaches a database that has the template. Only touches a choice whose label mentions a
 * fine and that has no `fine` key yet, so an admin edit is never overwritten.
 */
final class Version20261208210000 extends AbstractMigration
{
    private const SLUG = 'dressing-room-unsanctioned-night-out';

    public function getDescription(): string
    {
        return "Unsanctioned Night Out: 'Issue club fines' fines each player a week's wage";
    }

    public function up(Schema $schema): void
    {
        $this->rewrite(static function (array $choice): ?array {
            if (array_key_exists('fine', $choice) || stripos((string) ($choice['label'] ?? ''), 'fine') === false) {
                return null;
            }
            $choice['fine'] = ['weeks' => 1];

            return $choice;
        });
    }

    public function down(Schema $schema): void
    {
        $this->rewrite(static function (array $choice): ?array {
            if (($choice['fine'] ?? null) !== ['weeks' => 1]) {
                return null;
            }
            unset($choice['fine']);

            return $choice;
        });
    }

    /** @param callable(array): ?array $change returns the new choice, or null to leave it */
    private function rewrite(callable $change): void
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, impacts FROM game_event_template WHERE slug = :slug',
            ['slug' => self::SLUG],
        );
        if ($row === false) {
            return;
        }
        $impacts = json_decode((string) $row['impacts'], true);
        if (!is_array($impacts) || !is_array($impacts['choices'] ?? null)) {
            return;
        }
        $changed = false;
        foreach ($impacts['choices'] as $i => $choice) {
            if (!is_array($choice)) {
                continue;
            }
            $next = $change($choice);
            if ($next !== null) {
                $impacts['choices'][$i] = $next;
                $changed = true;
            }
        }
        if ($changed) {
            $this->addSql(
                'UPDATE game_event_template SET impacts = :impacts WHERE id = :id',
                ['impacts' => json_encode($impacts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'id' => $row['id']],
            );
        }
    }
}
