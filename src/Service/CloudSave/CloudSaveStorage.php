<?php

declare(strict_types=1);

namespace App\Service\CloudSave;

/**
 * Where cloud save files live. Phones upload and download straight to and from it with
 * short-lived links; the files never pass through this server.
 *
 * Keys are relative: each environment keeps its files under its own prefix, so dev, running on a
 * copy of production's database, can neither read nor delete production's files.
 */
interface CloudSaveStorage
{
    /** False until the bucket and keys are set. Nothing else may be called then. */
    public function isConfigured(): bool;

    public function uploadUrl(string $key, \DateTimeImmutable $expires): string;

    public function downloadUrl(string $key, \DateTimeImmutable $expires): string;

    /** @return array{size: int, md5: string}|null null when there is no such file */
    public function stat(string $key): ?array;

    public function delete(string $key): void;

    /** @return iterable<string, \DateTimeImmutable> key => when it was written */
    public function all(): iterable;
}
