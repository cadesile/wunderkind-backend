<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use App\Twig\PublicDirectoryExtension;
use PHPUnit\Framework\TestCase;

/**
 * Public owner and club URLs: /owners/{base58 id}/{slug}. The id round-trips to the
 * database uuid; the slug is cosmetic and falls back when a name has no ASCII left.
 */
class PublicDirectoryExtensionTest extends TestCase
{
    public function testShortIdRoundTrips(): void
    {
        $uuid = '01930001-0000-7000-8000-000000000001';
        $short = PublicDirectoryExtension::shortId($uuid);

        self::assertMatchesRegularExpression('/^[1-9A-HJ-NP-Za-km-z]{20,24}$/', $short);
        self::assertSame($uuid, PublicDirectoryExtension::longId($short));
    }

    public function testInvalidShortIdIsNull(): void
    {
        self::assertNull(PublicDirectoryExtension::longId('not-a-real-id'));
        self::assertNull(PublicDirectoryExtension::longId(''));
    }

    public function testSlug(): void
    {
        self::assertSame('lucia-ferrer', PublicDirectoryExtension::slug('Lucía Ferrer'));
        self::assertSame('cf-girona-nord', PublicDirectoryExtension::slug('  CF Girona Nord '));
        self::assertSame('club', PublicDirectoryExtension::slug(null));
        self::assertSame('club', PublicDirectoryExtension::slug('★★★'));
    }
}
