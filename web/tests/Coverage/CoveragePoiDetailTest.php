<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Tests\Coverage;

use App\Catalog\ConfirmationStance;
use App\Catalog\Entity\Item;
use App\Catalog\Entity\ItemConfirmation;
use App\Catalog\ItemSource;
use App\Catalog\ItemState;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /map/coverage/poi/{osmType}/{osmId}
 * (coverage-provider.md §5): drawer detail for a tile POI —
 * display-whitelisted cached OSM tags, curated overlay joined on source_ref
 * (osm-data-architecture.md §8), ODbL attribution, public HTTP caching.
 */
final class CoveragePoiDetailTest extends WebTestCase
{
    use CoverageSchema;

    private function db(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    /** A canonical item sharing a coverage ref (the overlay source). */
    private function item(string $sourceRef, ItemState $state = ItemState::Verified): Item
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $item = (new Item())->setLetter('B')->setName('Fontaine curated')
            ->setGeom('{"type":"Point","coordinates":[5.8,50.4]}')->setCountryCode('BE')
            ->setState($state)->setSource(ItemSource::Osm)->setSourceRef($sourceRef)
            ->setAttributes(['potable' => 'yes']);
        $em->persist($item);
        $em->flush();

        return $item;
    }

    /** @return array<string, mixed> */
    private function getJson(KernelBrowser $client, string $url): array
    {
        $client->request('GET', $url);

        return json_decode((string) $client->getResponse()->getContent(), true);
    }

    public function testUnknownRefIs404(): void
    {
        $client = static::createClient();
        self::ensureCoverageSchema($this->db());

        $client->request('GET', '/map/coverage/poi/node/999999999');
        self::assertResponseStatusCodeSame(404);
    }

    public function testRelationTypeIsNotRouted(): void
    {
        $client = static::createClient();
        self::ensureCoverageSchema($this->db());

        // v1 extracts nodes + ways only (coverage-provider.md §3); the router
        // requirement enforces it — relations 404 (coverage-provider.md §5: osmType ∈ {node, way}).
        $client->request('GET', '/map/coverage/poi/relation/1');
        self::assertResponseStatusCodeSame(404);
    }

    public function testDetailServesWhitelistedTagsOnly(): void
    {
        $client = static::createClient();
        $db = $this->db();
        self::ensureCoverageSchema($db);
        self::insertCoveragePoi($db, [
            'ref' => 'node/61146471', 'letter' => 'B', 'name' => 'Fontaine Sainte-Anne',
            'lat' => 50.4005, 'lng' => 5.8102,
            'tags' => [
                'amenity' => 'drinking_water', 'drinking_water' => 'yes',
                'opening_hours' => '24/7', 'operator' => 'Ville de Test',
                'wikidata' => 'Q1234567', 'source' => 'survey 2024',
            ],
        ]);

        $data = $this->getJson($client, '/map/coverage/poi/node/61146471');
        self::assertResponseIsSuccessful();
        self::assertSame('node/61146471', $data['ref']);
        self::assertSame('B', $data['letter']);
        self::assertSame('Fontaine Sainte-Anne', $data['name']);
        self::assertNull($data['kind']);
        self::assertSame([50.4005, 5.8102], $data['ll']);
        // Store rich, serve trimmed (coverage-provider.md §5): only TAG_WHITELIST keys leave
        // the server. assertEquals — jsonb does not preserve key order.
        // `wikidata` joined the whitelist with the Commons photo cache
        // (coverage-provider.md §7): it is the citation for a picture a rider
        // may be looking at. `amenity` joined it on 2026-09-04: the water pin
        // is drawn blue for `drinking_water=yes` OR for an
        // `amenity=drinking_water` node with nothing said against it, and
        // without the tag the drawer could not tell the second case from
        // "nobody said anything", so the panel read "unknown" beside a blue
        // pin. `source` is still trimmed, which is the assertion that matters
        // here.
        self::assertEquals(
            ['amenity' => 'drinking_water', 'drinking_water' => 'yes', 'opening_hours' => '24/7',
                'operator' => 'Ville de Test', 'wikidata' => 'Q1234567'],
            $data['tags'],
        );
        self::assertArrayNotHasKey('source', (array) $data['tags'], 'the whitelist still trims');
        self::assertNull($data['curated']);
        self::assertSame('© OpenStreetMap contributors (ODbL)', $data['attribution']);
    }

    public function testStationServesItsParkingAndItsRailCompanysBikeRule(): void
    {
        $client = static::createClient();
        $db = $this->db();
        self::ensureCoverageSchema($db);
        self::insertCoveragePoi($db, [
            'ref' => 'node/47077880', 'letter' => 'F', 'name' => 'Hoorn', 'lat' => 52.6451, 'lng' => 5.0546, 'country_code' => 'NL',
            'tags' => ['railway' => 'station', 'train' => 'yes', 'cc:bike_parking' => '7',
                'cc:bike_parking_capacity' => '2816', 'cc:bike_parking_covered' => '3'],
        ]);
        self::insertCoveragePoi($db, [
            'ref' => 'node/47077881', 'letter' => 'F', 'name' => 'Metro', 'lat' => 52.37, 'lng' => 4.9, 'country_code' => 'NL',
            'tags' => ['railway' => 'station', 'station' => 'subway'],
        ]);

        $data = $this->getJson($client, '/map/coverage/poi/node/47077880');
        self::assertResponseIsSuccessful();
        self::assertEquals(['cc:bike_parking' => '7', 'cc:bike_parking_capacity' => '2816', 'cc:bike_parking_covered' => '3'], $data['tags']);
        self::assertSame(['id' => 'nl_ns', 'by' => 'NS', 'url' => 'https://www.ns.nl/en/travel-information/bikes-on-the-train.html'], $data['trainRule']);

        self::assertNull($this->getJson($client, '/map/coverage/poi/node/47077881')['trainRule']);
    }

    public function testFerryServesItsBikeTags(): void
    {
        $client = static::createClient();
        $db = $this->db();
        self::ensureCoverageSchema($db);
        // The drawer's Bikes on board row for letter F reads `bicycle` and
        // `bicycle:fee` (coverage-provider.md §5). `usage` is stored for the
        // harvest's heritage-railway rule only and stays on the server.
        self::insertCoveragePoi($db, [
            'ref' => 'way/1078891286', 'letter' => 'F', 'name' => 'Enkhuizen - Medemblik',
            'tags' => ['route' => 'ferry', 'bicycle' => 'yes', 'bicycle:fee' => 'yes', 'usage' => 'tourism'],
        ]);

        $data = $this->getJson($client, '/map/coverage/poi/way/1078891286');
        self::assertResponseIsSuccessful();
        self::assertEquals(['route' => 'ferry', 'bicycle' => 'yes', 'bicycle:fee' => 'yes'], $data['tags']);
        self::assertNull($data['ferryRoute'], 'a route is not a dock');
    }

    public function testFerryRouteServesItsCrossingFacts(): void
    {
        $client = static::createClient();
        $db = $this->db();
        self::ensureCoverageSchema($db);
        // way/146810803 Enkhuizen - Stavoren (OSM, 2026-09-15). The drawer
        // words `duration`, `seasonal` and `toll` (coverage-provider.md §5).
        self::insertCoveragePoi($db, [
            'ref' => 'way/146810803', 'letter' => 'F', 'name' => 'Enkhuizen - Stavoren',
            'tags' => self::stavorenTags(),
        ]);

        $data = $this->getJson($client, '/map/coverage/poi/way/146810803');
        self::assertResponseIsSuccessful();
        self::assertEquals(self::stavorenTags(), $data['tags']);
    }

    public function testDockServesTheFerryRouteItInheritedFrom(): void
    {
        $client = static::createClient();
        $db = $this->db();
        self::ensureCoverageSchema($db);
        // node/4986359087 has no `bicycle` tag; the harvest gave it the answer
        // of the one ferry route that ends at it (coverage-provider.md §3).
        // The drawer names that route and shows its facts as the route's.
        self::insertCoveragePoi($db, [
            'ref' => 'way/146810803', 'letter' => 'F', 'name' => 'Enkhuizen - Stavoren',
            'tags' => self::stavorenTags(),
        ]);
        self::insertCoveragePoi($db, [
            'ref' => 'node/4986359087', 'letter' => 'F', 'name' => 'Enkhuizen (-Stavoren)',
            'tags' => ['amenity' => 'ferry_terminal', 'wheelchair' => 'limited',
                'cc:bicycle_from_route' => 'yes', 'cc:ferry_route' => 'way/146810803'],
        ]);

        $data = $this->getJson($client, '/map/coverage/poi/node/4986359087');
        self::assertResponseIsSuccessful();
        self::assertEquals(['amenity' => 'ferry_terminal', 'wheelchair' => 'limited',
            'cc:bicycle_from_route' => 'yes', 'cc:ferry_route' => 'way/146810803'], $data['tags']);
        self::assertSame('way/146810803', $data['ferryRoute']['ref']);
        self::assertSame('Enkhuizen - Stavoren', $data['ferryRoute']['name']);
        self::assertEquals(self::stavorenTags(), $data['ferryRoute']['tags']);
    }

    public function testDockWithItsOwnBicycleTagStillServesItsFerryRoute(): void
    {
        $client = static::createClient();
        $db = $this->db();
        self::ensureCoverageSchema($db);
        // A dock tagged `bicycle` keeps its own answer, and the harvest still
        // links the one route that ends at it, so the drawer shows that route's
        // crossing facts (coverage-provider.md §3, §5).
        self::insertCoveragePoi($db, [
            'ref' => 'way/146810803', 'letter' => 'F', 'name' => 'Enkhuizen - Stavoren',
            'tags' => self::stavorenTags(),
        ]);
        self::insertCoveragePoi($db, [
            'ref' => 'node/505', 'letter' => 'F', 'name' => 'Stavoren',
            'tags' => ['amenity' => 'ferry_terminal', 'bicycle' => 'yes', 'cc:ferry_route' => 'way/146810803'],
        ]);

        $data = $this->getJson($client, '/map/coverage/poi/node/505');
        self::assertResponseIsSuccessful();
        self::assertEquals(['amenity' => 'ferry_terminal', 'bicycle' => 'yes', 'cc:ferry_route' => 'way/146810803'], $data['tags']);
        self::assertSame('way/146810803', $data['ferryRoute']['ref']);
        self::assertEquals(self::stavorenTags(), $data['ferryRoute']['tags']);
    }

    public function testDockWithSeveralRoutesOrAMissingRouteServesNoRoute(): void
    {
        $client = static::createClient();
        $db = $this->db();
        self::ensureCoverageSchema($db);
        self::insertCoveragePoi($db, ['ref' => 'way/501', 'letter' => 'F', 'name' => 'A', 'tags' => ['route' => 'ferry', 'bicycle' => 'yes']]);
        self::insertCoveragePoi($db, ['ref' => 'way/502', 'letter' => 'F', 'name' => 'B', 'tags' => ['route' => 'ferry', 'bicycle' => 'yes']]);
        self::insertCoveragePoi($db, ['ref' => 'node/503', 'letter' => 'F', 'tags' => [
            'amenity' => 'ferry_terminal', 'cc:bicycle_from_route' => 'yes', 'cc:ferry_route' => 'way/501;way/502']]);
        self::insertCoveragePoi($db, ['ref' => 'node/504', 'letter' => 'F', 'tags' => [
            'amenity' => 'ferry_terminal', 'cc:bicycle_from_route' => 'yes', 'cc:ferry_route' => 'way/999']]);

        self::assertNull($this->getJson($client, '/map/coverage/poi/node/503')['ferryRoute'], 'two routes: no one route speaks for the dock');
        self::assertNull($this->getJson($client, '/map/coverage/poi/node/504')['ferryRoute'], 'a route not in the cache');
    }

    /** @return array<string, string> */
    private static function stavorenTags(): array
    {
        return ['route' => 'ferry', 'bicycle' => 'yes', 'duration' => 'PT85M', 'seasonal' => 'April-October',
            'opening_hours' => 'Apr 13,14,20-22,Apr 27-May 05,May-Sep 08:45-17:25; Oct Sa,Su 08:45-17:25',
            'toll' => 'yes', 'operator' => 'Rederij V&O b.v.', 'website' => 'https://www.veerboot.info'];
    }

    public function testWayRefResolves(): void
    {
        $client = static::createClient();
        $db = $this->db();
        self::ensureCoverageSchema($db);
        self::insertCoveragePoi($db, [
            'ref' => 'way/123456', 'letter' => 'G', 'name' => 'Abri du bois',
            'tags' => ['amenity' => 'shelter'],
        ]);

        $data = $this->getJson($client, '/map/coverage/poi/way/123456');
        self::assertResponseIsSuccessful();
        self::assertSame('way/123456', $data['ref']);
        self::assertSame('G', $data['letter']);
    }

    public function testServiceKindSurfaces(): void
    {
        $client = static::createClient();
        $db = $this->db();
        self::ensureCoverageSchema($db);
        self::insertCoveragePoi($db, [
            'ref' => 'node/8800', 'letter' => 'D', 'kind' => 'pump', 'name' => 'Pompe publique',
            'tags' => ['amenity' => 'compressed_air'],
        ]);

        $data = $this->getJson($client, '/map/coverage/poi/node/8800');
        self::assertResponseIsSuccessful();
        self::assertSame('pump', $data['kind']);
    }

    public function testAScenicOrHistoryPointNamesItsKindFromItsTags(): void
    {
        // Until the pipeline stamps `kind` on P and Q, the tag says it
        // (osm-data-architecture.md §5a): the drawer reads "Ruins", not the layer name.
        $client = static::createClient();
        $db = $this->db();
        self::ensureCoverageSchema($db);
        self::insertCoveragePoi($db, [
            'ref' => 'node/8801', 'letter' => 'Q', 'name' => 'Ruine test', 'tags' => ['historic' => 'ruins'],
        ]);

        $data = $this->getJson($client, '/map/coverage/poi/node/8801');
        self::assertResponseIsSuccessful();
        self::assertSame('ruins', $data['kind']);
    }

    public function testEveryTypedLetterNamesItsKindFromItsTags(): void
    {
        // osm-data-architecture.md §5a: G and O too (PlaceKind::TYPED_LETTERS); an O point has no glyph, but the wizard starts on its type.
        $client = static::createClient();
        $db = $this->db();
        self::ensureCoverageSchema($db);
        self::insertCoveragePoi($db, [
            'ref' => 'node/8802', 'letter' => 'O', 'name' => 'Hotel test', 'tags' => ['tourism' => 'hotel'],
        ]);
        self::insertCoveragePoi($db, [
            'ref' => 'node/8803', 'letter' => 'G', 'name' => 'Abri test', 'tags' => ['amenity' => 'shelter', 'shelter_type' => 'lean_to'],
        ]);

        self::assertSame('hotel', $this->getJson($client, '/map/coverage/poi/node/8802')['kind']);
        self::assertSame('lean_to', $this->getJson($client, '/map/coverage/poi/node/8803')['kind']);
    }

    public function testCuratedOverlayMergesItemFieldsAndConfirmations(): void
    {
        $client = static::createClient();
        $db = $this->db();
        self::ensureCoverageSchema($db);
        self::insertCoveragePoi($db, ['ref' => 'node/777001', 'letter' => 'B', 'name' => 'Fontaine OSM']);
        $item = $this->item('node/777001');

        // Two riders confirmed potable, one disagreed (plain int user ids —
        // item_confirmation has no FK, matching ItemConfirmationService's raw tallies).
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new ItemConfirmation((int) $item->getId(), 9001, ConfirmationStance::Potable));
        $em->persist(new ItemConfirmation((int) $item->getId(), 9002, ConfirmationStance::Potable));
        $em->persist(new ItemConfirmation((int) $item->getId(), 9003, ConfirmationStance::NotPotable));
        $em->flush();

        $data = $this->getJson($client, '/map/coverage/poi/node/777001');
        self::assertResponseIsSuccessful();
        $curated = $data['curated'];
        self::assertSame($item->getId(), $curated['itemId']);
        self::assertSame('verified', $curated['state']);
        self::assertSame('yes', $curated['fields']['potable']);
        self::assertSame('Fontaine curated', $curated['fields']['name']);   // Item::NAME_FIELD merged in
        self::assertEquals(['potable' => 2, 'not_potable' => 1], $curated['confirmations']);
    }

    /**
     * The curated overlay of a scenic view carries only the photos whose
     * camera stood near the item's pin (PhotoValidator), the same filter the
     * catalog payload applies. A water tap's overlay keeps a far photo.
     */
    public function testScenicOverlayDropsPhotosTakenAwayFromThePin(): void
    {
        $client = static::createClient();
        $db = $this->db();
        self::ensureCoverageSchema($db);
        // The item pin is 50.4, 5.8; 0.0009 degrees north is about 100 m, 0.0036 about 400 m.
        $near = ['sm' => 'https://img.test/near.webp', 'cameraAt' => [50.4009, 5.8], 'credit' => 'Jane Rider', 'license' => 'CC BY-SA 4.0'];
        $far = ['sm' => 'https://img.test/far.webp', 'cameraAt' => [50.4036, 5.8], 'credit' => 'Jane Rider', 'license' => 'CC BY-SA 4.0'];

        self::insertCoveragePoi($db, ['ref' => 'node/777010', 'letter' => 'P', 'name' => 'Belvédère OSM', 'tags' => ['tourism' => 'viewpoint']]);
        $scenic = $this->item('node/777010');
        $scenic->setLetter('P')->setAttributes(['photo' => $far, 'photos' => [$far, $near]]);
        self::insertCoveragePoi($db, ['ref' => 'node/777011', 'letter' => 'B', 'name' => 'Fontaine photo']);
        $tap = $this->item('node/777011');
        $tap->setAttributes(['potable' => 'yes', 'photo' => $far]);
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        $fields = $this->getJson($client, '/map/coverage/poi/node/777010')['curated']['fields'];
        self::assertArrayNotHasKey('photo', $fields, 'a photo from 400 m away is not the view from the pin');
        self::assertSame(['https://img.test/near.webp'], array_column($fields['photos'], 'sm'));

        $fields = $this->getJson($client, '/map/coverage/poi/node/777011')['curated']['fields'];
        self::assertSame('https://img.test/far.webp', $fields['photo']['sm'] ?? null, 'other letters are unaffected');
    }

    public function testUnservedItemDoesNotOverlay(): void
    {
        $client = static::createClient();
        $db = $this->db();
        self::ensureCoverageSchema($db);
        self::insertCoveragePoi($db, ['ref' => 'node/777002', 'letter' => 'B', 'name' => 'Fontaine rejetée']);
        $this->item('node/777002', ItemState::Rejected);

        $data = $this->getJson($client, '/map/coverage/poi/node/777002');
        self::assertResponseIsSuccessful();
        self::assertNull($data['curated']);
    }

    public function testUntouchedLegacyRowDoesNotOverlay(): void
    {
        $client = static::createClient();
        $db = $this->db();
        self::ensureCoverageSchema($db);
        // Coverage-retirement predicate (CoverageRetirement::untouchedOsmSql):
        // imported OSM, unverified, zero human touches — its tile renders as
        // community, so the drawer must not present a curated{...} overlay
        // (the app:coverage:retire-legacy --force run must not change what
        // the drawer shows: coverage-provider.md §9 "zero display change").
        self::insertCoveragePoi($db, ['ref' => 'node/777004', 'letter' => 'B', 'name' => 'Fontaine oubliée']);
        $this->item('node/777004', ItemState::Unverified);

        $data = $this->getJson($client, '/map/coverage/poi/node/777004');
        self::assertResponseIsSuccessful();
        self::assertNull($data['curated']);
    }

    public function testHumanTouchedUnverifiedRowStillOverlays(): void
    {
        $client = static::createClient();
        $db = $this->db();
        self::ensureCoverageSchema($db);
        // Unverified but a rider confirmed it — "anything a human ever
        // touched stays canonical" (coverage-provider.md §9): it stays
        // payload-served, so the overlay must survive, state included.
        self::insertCoveragePoi($db, ['ref' => 'node/777005', 'letter' => 'B', 'name' => 'Fontaine confirmée']);
        $item = $this->item('node/777005', ItemState::Unverified);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new ItemConfirmation((int) $item->getId(), 9201, ConfirmationStance::Potable));
        $em->flush();

        $data = $this->getJson($client, '/map/coverage/poi/node/777005');
        self::assertResponseIsSuccessful();
        self::assertSame($item->getId(), $data['curated']['itemId']);
        self::assertSame('unverified', $data['curated']['state']);
        self::assertEquals(['potable' => 1], $data['curated']['confirmations']);
    }

    public function testEtagRevalidationAnd304(): void
    {
        $client = static::createClient();
        $db = $this->db();
        self::ensureCoverageSchema($db);
        self::insertCoveragePoi($db, ['ref' => 'node/777003']);

        $client->request('GET', '/map/coverage/poi/node/777003');
        self::assertResponseIsSuccessful();
        $response = $client->getResponse();
        self::assertSame('max-age=300, public', $response->headers->get('Cache-Control'));
        $etag = (string) $response->headers->get('ETag');
        self::assertNotSame('', $etag);

        $client->request('GET', '/map/coverage/poi/node/777003', [], [], ['HTTP_IF_NONE_MATCH' => $etag]);
        self::assertResponseStatusCodeSame(304);
    }
}
