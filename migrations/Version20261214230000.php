<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Dressing Room Leak: "Back the manager — fine and drop the player" fines only the leaker
 * (player_1) a week's wage (Courtney, 2026-12-14). Without the key the app would read the
 * label and fine both named players, including the sympathetic ear.
 *
 * app:seed-game-events skips existing slugs, so the seed change alone never reaches a
 * database that has the template. Only touches a choice whose label mentions a fine and
 * that has no `fine` key yet, so an admin edit is never overwritten.
 */
final class Version20261214230000 extends AbstractMigration
{
    private const SLUG = 'dressing-room-rogue-press-leak';

    public function getDescription(): string
    {
        return "Dressing Room Leak: the fine choice fines only player_1 a week's wage";
    }

    public function up(Schema $schema): void
    {
        $this->rewrite(static function (array $choice): ?array {
            if (array_key_exists('fine', $choice) || stripos((string) ($choice['label'] ?? ''), 'fine') === false) {
                return null;
            }
            $choice['fine'] = ['weeks' => 1, 'targets' => ['player_1']];

            return $choice;
        });
    }

    public function down(Schema $schema): void
    {
        $this->rewrite(static function (array $choice): ?array {
            if (($choice['fine'] ?? null) !== ['weeks' => 1, 'targets' => ['player_1']]) {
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
