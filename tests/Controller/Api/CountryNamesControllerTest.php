<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class CountryNamesControllerTest extends WebTestCase
{
    public function testReturnsThePoolForACountryWithoutAJwt(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/countries/EN/names');

        $this->assertResponseStatusCodeSame(200);
        $payload = json_decode($client->getResponse()->getContent(), true);

        $this->assertSame(['code', 'nationality', 'pooled', 'firstNames', 'lastNames'], array_keys($payload));
        $this->assertSame('EN', $payload['code']);
        $this->assertSame('English', $payload['nationality']);
        $this->assertTrue($payload['pooled']);
        $this->assertNotEmpty($payload['firstNames']);
        $this->assertNotEmpty($payload['lastNames']);
    }

    public function testCodeIsCaseInsensitive(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/countries/es/names');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('ES', json_decode($client->getResponse()->getContent(), true)['code']);
    }

    public function testUnknownCodeIs404(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/countries/ZZZ/names');

        $this->assertResponseStatusCodeSame(404);
    }
}
