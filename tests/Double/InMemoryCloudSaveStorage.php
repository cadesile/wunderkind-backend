<?php

declare(strict_types=1);

namespace App\Tests\Double;

use App\Service\CloudSave\CloudSaveStorage;

/** Object storage held in memory. Static, because each test request gets a new container. */
final class InMemoryCloudSaveStorage implements CloudSaveStorage
{
    public static bool $configured = true;
    /** @var array<string, array{body: string, at: \DateTimeImmutable}> */
    public static array $files = [];

    public static function reset(): void
    {
        self::$configured = true;
        self::$files      = [];
    }

    /** What the phone does with an upload link. */
    public static function put(string $url, string $body, string $at = 'now'): void
    {
        self::$files[substr($url, \strlen('put:'))] = ['body' => $body, 'at' => new \DateTimeImmutable($at)];
    }

    public function isConfigured(): bool { return self::$configured; }

    public function uploadUrl(string $key, \DateTimeImmutable $expires): string { return 'put:' . $key; }

    public function downloadUrl(string $key, \DateTimeImmutable $expires): string { return 'get:' . $key; }

    public function stat(string $key): ?array
    {
        $file = self::$files[$key] ?? null;

        return $file === null ? null : ['size' => \strlen($file['body']), 'md5' => md5($file['body'])];
    }

    public function delete(string $key): void { unset(self::$files[$key]); }

    public function all(): iterable
    {
        foreach (self::$files as $key => $file) {
            yield $key => $file['at'];
        }
    }
}
