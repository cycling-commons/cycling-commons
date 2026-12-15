<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Tests\Moderation;

use App\Catalog\Entity\Region;
use App\Entity\User;
use App\Onboarding\CountryCoverage;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The Countries desk (moderation-and-contribution.md §5.7): one row per
 * country with its base content, its regions and their texts inside.
 */
final class ModerateCountriesTest extends WebTestCase
{
    private function curator(): User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User();
        $user->setEmail('countries-desk@example.com');
        $user->setDisplayName('Desk');
        $user->setEmailVerified(true);
        $user->setEmailVerifiedAt(new \DateTimeImmutable());
        $user->setRoles(['ROLE_CURATOR']);
        $user->setPassword('x');
        $user->setTotpSecret('JBSWY3DPEHPK3PXP');
        $user->setTwoFaEnabled(true);
        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function seedCountry(): void
    {
        $db = static::getContainer()->get(Connection::class);
        $db->executeStatement("INSERT INTO country (code, name, subtype, status, labels) VALUES ('NL', 'Netherlands', 'country', 'live', '{}')
            ON CONFLICT (code) DO UPDATE SET status = 'live', elevation_checked_at = NULL, elevation_has_dem = NULL");
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $region = (new Region())->setSlug('desk-noord-holland')->setName('Desk Noord-Holland')->setCountryCode('NL')
            ->setGeom('{"type":"MultiPolygon","coordinates":[[[[4.5,52.3],[5.2,52.3],[5.2,53.0],[4.5,53.0],[4.5,52.3]]]]}');
        $em->persist($region);
        $em->flush();
        $db->executeStatement(
            "UPDATE region SET context = :about, context_curated = :geo, story = :story WHERE slug = 'desk-noord-holland'",
            [
                'about' => '{"nl":{"extract":"Noord-Holland is een provincie."},"en":{"extract":""}}',
                'geo' => '{"en":{"text":"Low and flat.","userId":7,"derived":true}}',
                'story' => '{"en":{"text":"Almost everything here was once wet.","userId":7},"nl":{"text":"Bijna alles was ooit nat."}}',
            ],
        );
    }

    public function testACuratorSeesEachCountrysBaseContentAndItsRegions(): void
    {
        $client = static::createClient();
        $this->seedCountry();
        $client->loginUser($this->curator());

        $crawler = $client->request('GET', '/moderate/countries');

        self::assertResponseIsSuccessful();
        $row = $crawler->filter('details.cv-row')->reduce(static fn ($d) => str_contains($d->filter('.cv-name')->text(), 'Netherlands'));
        self::assertCount(1, $row);
        self::assertSame('NS', $row->filter('a[href^="https://www.ns.nl"]')->text());
        self::assertStringContainsString('not checked', $row->text(), 'no elevation check recorded yet');
        $region = $row->filter('tr')->reduce(static fn ($tr) => str_contains($tr->text(), 'Desk Noord-Holland'));
        // The first text: Wikipedia in Dutch, and in English the geography a person adapted in its place.
        self::assertSame(
            ['EN adapted from Wikipedia NL Wikipedia', 'EN written NL generated'],
            $region->filter('td')->slice(1)->each(static fn ($td) => trim(preg_replace('/\s+/', ' ', $td->text()) ?? '')),
        );
    }

    public function testTheGapFilterLeavesOutACountryWithNone(): void
    {
        self::assertSame(0, CountryCoverage::gaps(['places' => 10, 'surfaceWays' => 5, 'elevation' => true, 'shown' => 2, 'geography' => 2, 'story' => 2]));
        self::assertSame(3, CountryCoverage::gaps(['places' => 10, 'surfaceWays' => null, 'elevation' => false, 'shown' => 2, 'geography' => 1, 'story' => 2]));
        self::assertSame(1, CountryCoverage::gaps(['places' => 10, 'surfaceWays' => 5, 'elevation' => null, 'shown' => 2, 'geography' => 2, 'story' => 2]), 'never checked is a gap');
        self::assertSame(2, CountryCoverage::gaps(['places' => 10, 'surfaceWays' => 5, 'elevation' => true, 'shown' => 0, 'geography' => 0, 'story' => 0]), 'no regions is a gap in both text columns');
    }

    public function testARegionCountsOnceUnderItsWeightiestOrigin(): void
    {
        self::assertSame(
            ['written' => 1, 'wikipedia' => 1, 'adapted' => 1],
            CountryCoverage::originCounts([['en' => 'written', 'nl' => 'generated'], [], ['nl' => 'wikipedia'], ['de' => 'adapted', 'fr' => 'wikipedia']]),
        );
    }

    public function testOnlySignedInCuratorsOpenTheDesk(): void
    {
        $client = static::createClient();
        $client->request('GET', '/moderate/countries');
        self::assertResponseRedirects();
    }
}
