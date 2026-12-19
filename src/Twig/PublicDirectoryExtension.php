<?php

declare(strict_types=1);

namespace App\Twig;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Uid\Uuid;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Links into the public owners directory: owner_url(userId, name) and club_url(clubId, name).
 *
 * URLs carry the id in base58 (22 characters) plus a readable slug of the name:
 * /owners/{id}/{slug}, /clubs/{id}/{slug}. The id is what the page is looked up by, so a
 * renamed club keeps every old link working: the controller redirects a stale slug to the
 * current one. No slug column, no migration.
 */
final class PublicDirectoryExtension extends AbstractExtension
{
    public function __construct(private readonly UrlGeneratorInterface $urlGenerator) {}

    public function getFunctions(): array
    {
        return [
            new TwigFunction('owner_url', $this->ownerUrl(...)),
            new TwigFunction('club_url', $this->clubUrl(...)),
        ];
    }

    public function ownerUrl(string $userId, ?string $name, bool $absolute = false): string
    {
        return $this->urlGenerator->generate(
            'public_owner',
            ['id' => self::shortId($userId), 'slug' => self::slug($name)],
            $absolute ? UrlGeneratorInterface::ABSOLUTE_URL : UrlGeneratorInterface::ABSOLUTE_PATH,
        );
    }

    public function clubUrl(string $clubId, ?string $name, bool $absolute = false): string
    {
        return $this->urlGenerator->generate(
            'public_club',
            ['id' => self::shortId($clubId), 'slug' => self::slug($name)],
            $absolute ? UrlGeneratorInterface::ABSOLUTE_URL : UrlGeneratorInterface::ABSOLUTE_PATH,
        );
    }

    public static function shortId(string $uuid): string
    {
        return Uuid::fromString($uuid)->toBase58();
    }

    /** The RFC 4122 id for a base58 id from a URL, or null when it is not one. */
    public static function longId(string $shortId): ?string
    {
        try {
            return Uuid::fromBase58($shortId)->toRfc4122();
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    public static function slug(?string $name): string
    {
        $slug = (new AsciiSlugger())->slug((string) $name)->lower()->toString();

        return $slug !== '' ? $slug : 'club';
    }
}
