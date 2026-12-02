<?php

declare(strict_types=1);

namespace App\Service\Location;

use App\Enum\Location\EnrichmentStatus;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Deletes towns that enrichment could not place, from the "Needs a human" review queue.
 *
 * WHY DELETE AT ALL, when LocationStatus says "retired, never deleted". That rule exists for
 * towns that clubs already sit on. A town pulled in by mistake — "Nanjing Placeholder" filed
 * under Canada — has never been played on and never will be: it cannot be enriched, so it has
 * no coordinates and no land value, and it sits on the review queue forever. Retiring it would
 * only hide it from the queue while leaving a row nobody wants. So deletion is allowed, but
 * ONLY where nothing real points at the town, and every case that would orphan or destroy
 * real data is refused instead.
 *
 * WHAT BLOCKS A DELETE (each is real data that must not be lost or orphaned):
 *  - any plot_claim, released or not — claims carry real money and their history is the
 *    ledger's evidence; the FK is ON DELETE RESTRICT for that reason;
 *  - a user club with this as its home town (club.home_location_id would silently go NULL);
 *  - an open plot hold — a player is part-way through buying land here right now.
 *
 * WHAT GOES WITH IT, deliberately: its unclaimed plots, spent/expired holds on them, the NPC
 * clubs placed in it or seated on its plots (Courtney, 2026-12-02: review towns are deleted
 * with their plots and clubs, not left with unseated NPC clubs behind), its enrichment
 * attempts, stadium estimates and rival rows. An NPC club's match results and transfers keep
 * their rows with the club link nulled (FK SET NULL); its world-pack generation rows cascade. Holds go first, explicitly, because
 * plot_hold → stadium_estimate is ON DELETE RESTRICT and would otherwise fight the location's
 * own cascade. Towns that listed the deleted town as a rival are marked stale so the next
 * rivals pass refills their set, and the country is re-banded so the city-size pyramid does
 * not keep a gap where the town was.
 *
 * ONLY review-queue towns (FAILED / NEEDS_REVIEW) can be deleted here. The route takes ids
 * from a POST body, and this is the guard that stops a crafted request deleting a good town.
 */
final class LocationDeletionService
{
    /** The enrichment statuses the review queue lists, and so the only ones deletable here. */
    public const DELETABLE_STATUSES = EnrichmentStatus::REVIEW_QUEUE_VALUES;

    public function __construct(
        private readonly Connection                    $connection,
        private readonly LocationClassificationService $classificationService,
    ) {}

    /**
     * Delete each given town that is safe to delete, and say why the rest were kept.
     *
     * @param list<string> $ids location ids
     *
     * @return array{deleted: list<string>, blocked: array<string, string>, npcClubs: int, plots: int}
     *         deleted town names, town name => reason for each one kept, and how many NPC clubs
     *         and free plots went with the deleted towns
     */
    public function deleteUnenrichable(array $ids): array
    {
        $none = ['deleted' => [], 'blocked' => [], 'npcClubs' => 0, 'plots' => 0];
        $ids  = array_values(array_unique(array_filter($ids, static fn ($id): bool => \is_string($id) && $id !== '')));

        if ($ids === []) {
            return $none;
        }

        // Ids that are not valid uuids would make Postgres throw on the cast; drop them here.
        $ids = array_values(array_filter($ids, static fn (string $id): bool => (bool) preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $id,
        )));

        if ($ids === []) {
            return $none;
        }

        return $this->connection->transactional(function (Connection $c) use ($ids): array {
            // Lock the rows so a claim or hold cannot land between the check and the delete.
            $rows = $c->fetchAllAssociative(
                'SELECT id, town, country_code, enrichment_status FROM location WHERE id IN (:ids) FOR UPDATE',
                ['ids' => $ids],
                ['ids' => ArrayParameterType::STRING],
            );

            $deleted   = [];
            $blocked   = [];
            $deletable = [];
            $countries = [];

            foreach ($rows as $row) {
                $reason = $this->blockReason($c, $row);

                if ($reason !== null) {
                    $blocked[(string) $row['town']] = $reason;

                    continue;
                }

                $deletable[] = (string) $row['id'];
                $deleted[]   = (string) $row['town'];
                $countries[(string) $row['country_code']] = true;
            }

            $npcClubs = 0;
            $plots    = 0;

            if ($deletable !== []) {
                $npcClubs = $this->deleteNpcClubs($c, $deletable);
                $plots    = (int) $c->fetchOne(
                    'SELECT COUNT(*) FROM land_plot WHERE location_id IN (:ids)',
                    ['ids' => $deletable],
                    ['ids' => ArrayParameterType::STRING],
                );
                $this->deleteRows($c, $deletable);
            }

            foreach (array_keys($countries) as $country) {
                $this->classificationService->reclassifyCountry((string) $country);
            }

            return ['deleted' => $deleted, 'blocked' => $blocked, 'npcClubs' => $npcClubs, 'plots' => $plots];
        });
    }

    /**
     * Delete one town from the Locations CRUD, enriched or not, unless a plot there is taken.
     *
     * LOOSER THAN deleteUnenrichable() ON PURPOSE (Courtney, 2026-11-26): a town is freely
     * deletable, whatever its enrichment status, so long as nothing a player owns sits on it.
     * Blocked by a player's claim (active, or released history, which the ledger still points
     * at), a user club homed there, or an open hold. NPC clubs seated there are unseated by
     * the FK's own SET NULL, the same recoverable loss the plot reaper accepts; re-run the
     * seating backfill to give them a new home.
     *
     * @return string|null why it was kept, or null when it was deleted
     */
    public function deleteTown(string $id): ?string
    {
        return $this->connection->transactional(function (Connection $c) use ($id): ?string {
            $row = $c->fetchAssociative(
                'SELECT id, town, country_code FROM location WHERE id = :id FOR UPDATE',
                ['id' => $id],
            );

            if ($row === false) {
                return 'it no longer exists';
            }

            $reason = $this->takenReason($c, (string) $row['id']);

            if ($reason !== null) {
                return $reason;
            }

            $this->deleteRows($c, [(string) $row['id']]);
            $this->classificationService->reclassifyCountry((string) $row['country_code']);

            return null;
        });
    }

    /**
     * Every town in a country, and which of them a player still holds (Courtney, 2026-12-02).
     *
     * The dry run behind the dashboard's DELETE ALL TOWNS confirm step: the same rule as
     * deleteTown(), asked of every town, with nothing deleted.
     *
     * @return array{total: int, deletable: int, blocked: array<string, string>, npcClubs: int}
     *         blocked = town name => reason; npcClubs = NPC clubs placed in deletable towns,
     *         which lose their town (and so their seat) when it goes
     */
    public function previewDeleteAllTowns(string $countryCode): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, town FROM location WHERE country_code = :code ORDER BY town',
            ['code' => $countryCode],
        );

        $blocked   = [];
        $deletable = [];

        foreach ($rows as $row) {
            $reason = $this->takenReason($this->connection, (string) $row['id']);

            if ($reason !== null) {
                $blocked[(string) $row['town']] = $reason;
            } else {
                $deletable[] = (string) $row['id'];
            }
        }

        $npcClubs = $deletable === [] ? 0 : (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM npc_club WHERE location_id IN (:ids)',
            ['ids' => $deletable],
            ['ids' => ArrayParameterType::STRING],
        );

        return [
            'total'     => \count($rows),
            'deletable' => \count($deletable),
            'blocked'   => $blocked,
            'npcClubs'  => $npcClubs,
        ];
    }

    /**
     * Delete every town in a country that no player holds, so the list can be rebuilt
     * (Courtney, 2026-12-02 — e.g. China and Egypt after the Latin-alphabet fix).
     *
     * Same rule as deleteTown(): kept when a player has a claim there (active or released), a
     * player club calls it home, or a plot is on hold. NPC clubs seated in a deleted town lose
     * their town and seat through the FK's SET NULL, as with a single delete.
     *
     * @return array{deleted: int, blocked: array<string, string>} blocked = town name => reason
     */
    public function deleteAllTowns(string $countryCode): array
    {
        return $this->connection->transactional(function (Connection $c) use ($countryCode): array {
            // Locked so a claim or hold cannot land between the check and the delete.
            $rows = $c->fetchAllAssociative(
                'SELECT id, town FROM location WHERE country_code = :code ORDER BY town FOR UPDATE',
                ['code' => $countryCode],
            );

            $blocked   = [];
            $deletable = [];

            foreach ($rows as $row) {
                $reason = $this->takenReason($c, (string) $row['id']);

                if ($reason !== null) {
                    $blocked[(string) $row['town']] = $reason;
                } else {
                    $deletable[] = (string) $row['id'];
                }
            }

            foreach (array_chunk($deletable, 500) as $chunk) {
                $this->deleteRows($c, $chunk);
            }

            if ($deletable !== [] && \count($deletable) < \count($rows)) {
                $this->classificationService->reclassifyCountry($countryCode);
            }

            return ['deleted' => \count($deletable), 'blocked' => $blocked];
        });
    }

    /** Why a player still holds part of this town, or null. */
    private function takenReason(Connection $c, string $locationId): ?string
    {
        $id = ['id' => $locationId];

        $active = (int) $c->fetchOne('SELECT COUNT(*) FROM plot_claim WHERE location_id = :id AND released_at IS NULL', $id);
        if ($active > 0) {
            return \sprintf('%d of its plots are taken by a player — retire it instead', $active);
        }

        $released = (int) $c->fetchOne('SELECT COUNT(*) FROM plot_claim WHERE location_id = :id', $id);
        if ($released > 0) {
            return \sprintf('it has %d released plot claim(s) whose money history the ledger still points at — retire it instead', $released);
        }

        $clubs = (int) $c->fetchOne('SELECT COUNT(*) FROM club WHERE home_location_id = :id', $id);
        if ($clubs > 0) {
            return \sprintf('%d player club(s) call it home — retire it instead', $clubs);
        }

        $openHolds = (int) $c->fetchOne(
            'SELECT COUNT(*) FROM plot_hold h JOIN land_plot p ON p.id = h.plot_id
              WHERE p.location_id = :id
                AND h.released_at IS NULL AND h.consumed_at IS NULL AND h.expires_at > NOW()',
            $id,
        );
        if ($openHolds > 0) {
            return 'a player is holding a plot there right now — try again once the hold expires';
        }

        return null;
    }

    /**
     * Why this town must be kept, or null if nothing real depends on it.
     *
     * @param array<string, mixed> $row
     */
    private function blockReason(Connection $c, array $row): ?string
    {
        if (!\in_array($row['enrichment_status'], self::DELETABLE_STATUSES, true)) {
            return 'it is not on the review queue (only FAILED or NEEDS_REVIEW towns can be deleted here)';
        }

        $id = ['id' => (string) $row['id']];

        $claims = (int) $c->fetchOne('SELECT COUNT(*) FROM plot_claim WHERE location_id = :id', $id);
        if ($claims > 0) {
            return \sprintf('it has %d plot claim(s) carrying real money — retire it instead', $claims);
        }

        $clubs = (int) $c->fetchOne('SELECT COUNT(*) FROM club WHERE home_location_id = :id', $id);
        if ($clubs > 0) {
            return \sprintf('%d club(s) call it home — retire it instead', $clubs);
        }

        $openHolds = (int) $c->fetchOne(
            'SELECT COUNT(*) FROM plot_hold h JOIN land_plot p ON p.id = h.plot_id
              WHERE p.location_id = :id
                AND h.released_at IS NULL AND h.consumed_at IS NULL AND h.expires_at > NOW()',
            $id,
        );
        if ($openHolds > 0) {
            return 'a player is holding a plot there right now — try again once the hold expires';
        }

        return null;
    }

    /**
     * Delete the NPC clubs placed in these towns or seated on their plots, and say how many.
     *
     * Raw delete, the same one CountryDeletionService uses: match_result.opponent_club_id and
     * transfer.npc_club_id are ON DELETE SET NULL (the history rows stay), and
     * world_pack_generation_club_run cascades. NPC squads live inside the club row.
     *
     * @param list<string> $ids location ids
     */
    private function deleteNpcClubs(Connection $c, array $ids): int
    {
        return (int) $c->executeStatement(
            'DELETE FROM npc_club
              WHERE location_id IN (:ids)
                 OR land_plot_id IN (SELECT id FROM land_plot WHERE location_id IN (:ids))',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );
    }

    /**
     * What deleting these review-queue towns would take with it, per town, for the queue's
     * columns: free plots, NPC clubs, and what a player holds there (which keeps the town).
     *
     * @param list<string> $ids location ids
     *
     * @return array<string, array{plots: int, npcClubs: int, playerClaims: int, playerClubs: int}>
     */
    public function reviewQueueImpact(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT l.id,
                    (SELECT COUNT(*) FROM land_plot p WHERE p.location_id = l.id) AS plots,
                    (SELECT COUNT(*) FROM npc_club n
                      WHERE n.location_id = l.id
                         OR n.land_plot_id IN (SELECT p.id FROM land_plot p WHERE p.location_id = l.id)) AS npc_clubs,
                    (SELECT COUNT(*) FROM plot_claim pc WHERE pc.location_id = l.id) AS player_claims,
                    (SELECT COUNT(*) FROM club c WHERE c.home_location_id = l.id) AS player_clubs
               FROM location l
              WHERE l.id IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );

        $out = [];

        foreach ($rows as $row) {
            $out[(string) $row['id']] = [
                'plots'        => (int) $row['plots'],
                'npcClubs'     => (int) $row['npc_clubs'],
                'playerClaims' => (int) $row['player_claims'],
                'playerClubs'  => (int) $row['player_clubs'],
            ];
        }

        return $out;
    }

    /** @param list<string> $ids */
    private function deleteRows(Connection $c, array $ids): void
    {
        $params = ['ids' => $ids];
        $types  = ['ids' => ArrayParameterType::STRING];

        // Neighbours that named a deleted town as a rival need their set recomputed.
        $c->executeStatement(
            'UPDATE location SET rivals_computed_at = NULL
              WHERE id IN (SELECT location_id FROM location_rival WHERE rival_location_id IN (:ids))
                AND id NOT IN (:ids)',
            $params,
            $types,
        );

        $c->executeStatement(
            'DELETE FROM plot_hold WHERE plot_id IN (SELECT id FROM land_plot WHERE location_id IN (:ids))',
            $params,
            $types,
        );
        $c->executeStatement('DELETE FROM land_plot WHERE location_id IN (:ids)', $params, $types);

        // Attempts, rivals (both directions) and stadium estimates cascade from here.
        $c->executeStatement('DELETE FROM location WHERE id IN (:ids)', $params, $types);
    }
}
