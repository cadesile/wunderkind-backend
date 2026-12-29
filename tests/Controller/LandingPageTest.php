<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\GameConfig;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Android is on Google Play: no page state may say otherwise, whatever the admin has saved. */
class LandingPageTest extends WebTestCase
{
    public function testEveryAndroidButtonIsVisibleAndLinksToTheStore(): void
    {
        $crawler = static::createClient()->request('GET', '/');

        self::assertResponseIsSuccessful();
        $buttons = $crawler->filter('[data-store-link="android"]');
        self::assertCount(2, $buttons);
        foreach ($buttons as $button) {
            self::assertSame(GameConfig::ANDROID_STORE_URL, $button->getAttribute('href'));
            self::assertSame('', $button->getAttribute('style'));
        }
        self::assertStringNotContainsStringIgnoringCase('not yet available', $crawler->html());
        self::assertStringNotContainsStringIgnoringCase('not yet available', (string) file_get_contents(__DIR__ . '/../../public/landing.js'));
    }

    public function testAppLinksAlwaysCarriesAnAndroidLink(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/app-links');

        self::assertResponseIsSuccessful();
        self::assertNotEmpty(json_decode((string) $client->getResponse()->getContent(), true)['android']);
    }
}
