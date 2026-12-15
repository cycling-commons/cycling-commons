<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Tests\Contribution;

use App\Catalog\Entity\Item;
use App\Catalog\Entity\Submission;
use App\Catalog\ItemSource;
use App\Catalog\ItemState;
use App\Catalog\SubmissionType;
use App\Entity\User;
use App\Tests\Coverage\CoverageSchema;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Materialize-on-edit (osm-data-architecture.md §6, owner decision
 * 2026-07-30): a coverage POI is improved like any other place — the same
 * wizard, location already given — except submit CREATES the item, carrying
 * the OSM ref so provenance is honest and the map dedupes the pair. An
 * already-served materialization binds the existing item instead (plain
 * edit, never a duplicate).
 */
final class MaterializeFlowTest extends WebTestCase
{
    use CoverageSchema;

    private const REF = 'node/424242';

    private function loginFreshUser(KernelBrowser $client, string $tag): void
    {
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $user = new User();
        $user->setEmail("mat-{$tag}@example.com");
        $user->setDisplayName('Materializer');
        $user->setEmailVerified(true);
        $user->setEmailVerifiedAt(new \DateTimeImmutable());
        $user->setRoles([]);
        $user->setPassword($container->get(UserPasswordHasherInterface::class)->hashPassword($user, 'securepass12345!'));
        $em->persist($user);
        $em->flush();

        $crawler = $client->request('GET', '/login');
        $client->submit($crawler->selectButton('Sign in')->form(['_username' => "mat-{$tag}@example.com", '_password' => 'securepass12345!']));
        $client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    private function seedWaterPoi(): void
    {
        $db = static::getContainer()->get(Connection::class);
        self::ensureCoverageSchema($db);
        self::insertCoveragePoi($db, [
            'ref' => self::REF,
            'letter' => 'B',
            'name' => 'Waterpunt Geestmerambacht',
            'lat' => 52.66,
            'lng' => 4.77,
            'country_code' => 'NL',
        ]);
    }

    public function testRefOpensThePrefilledAddWizard(): void
    {
        $client = static::createClient();
        $this->loginFreshUser($client, 'render');
        $this->seedWaterPoi();

        $client->request('GET', '/improve?ref='.self::REF.'&type=water-food&lat=52.66&lng=4.77');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-improve-unbound]');
        self::assertSelectorExists('form[name="improve"]');
        self::assertSame(
            'Waterpunt Geestmerambacht',
            $client->getCrawler()->filter('input[name="improve[details][name]"]')->attr('value'),
            'the OSM name prefills the required name field',
        );
    }

    public function testAnOsmWaterfallOpensTheWizardWithItsKindChosen(): void
    {
        // A waterfall in OSM stays a waterfall here (osm-data-architecture.md §5a).
        $client = static::createClient();
        $this->loginFreshUser($client, 'kind');
        $db = static::getContainer()->get(Connection::class);
        self::ensureCoverageSchema($db);
        self::insertCoveragePoi($db, [
            'ref' => 'node/737373', 'letter' => 'P', 'kind' => 'waterfall', 'name' => 'Cascade de Coo',
            'tags' => ['waterway' => 'waterfall'], 'lat' => 50.39, 'lng' => 5.88,
        ]);

        $client->request('GET', '/improve?ref=node/737373&type=scenic-views&lat=50.39&lng=5.88');

        self::assertResponseIsSuccessful();
        self::assertSame(
            'waterfall',
            $client->getCrawler()->filter('select[name="improve[details][type]"] option[selected]')->attr('value'),
        );
    }

    public function testAnOsmHotelOpensTheWizardWithHotelChosen(): void
    {
        // The owner's Hotel Beemster: an OSM hotel converts to our hotel type.
        $client = static::createClient();
        $this->loginFreshUser($client, 'stay');
        $db = static::getContainer()->get(Connection::class);
        self::ensureCoverageSchema($db);
        self::insertCoveragePoi($db, [
            'ref' => 'way/281301259', 'letter' => 'O', 'name' => 'Hotel Beemster',
            'tags' => ['tourism' => 'hotel'], 'lat' => 52.527, 'lng' => 4.922,
        ]);

        $client->request('GET', '/improve?ref=way/281301259&type=O&lat=52.527&lng=4.922');

        self::assertResponseIsSuccessful();
        self::assertSame(
            'hotel',
            $client->getCrawler()->filter('select[name="improve[details][type]"] option[selected]')->attr('value'),
        );
        // In alphabetical order of the rider's language (owner 2026-10-08), after the empty option.
        $values = $client->getCrawler()->filter('select[name="improve[details][type]"] option')->each(static fn ($o) => (string) $o->attr('value'));
        self::assertSame(['', 'camp', 'chalet', 'guest_house', 'apartment', 'hostel', 'hotel'], \array_slice($values, 0, 7));
    }

    public function testAnOsmStationOpensTheWizardOnWhatItsDrawerShows(): void
    {
        // The parking kinds round the station tick their boxes; NS's rule answers Bikes on board and Bike ticket needed?.
        $client = static::createClient();
        $this->loginFreshUser($client, 'station');
        $db = static::getContainer()->get(Connection::class);
        self::ensureCoverageSchema($db);
        self::insertCoveragePoi($db, [
            'ref' => 'node/47077880', 'letter' => 'F', 'name' => 'Hoorn', 'country_code' => 'NL',
            'tags' => ['railway' => 'station', 'train' => 'yes', 'cc:bike_parking' => '7', 'cc:bike_parking_kinds' => 'open;covered;indoor'],
            'lat' => 52.645, 'lng' => 5.055,
        ]);

        $crawler = $client->request('GET', '/improve?ref=node/47077880&type=F&lat=52.645&lng=5.055');

        self::assertResponseIsSuccessful();
        $ticked = $crawler->filter('input[type="checkbox"][name$="[bikeParking][]"]')->each(static fn ($i) => null !== $i->attr('checked') ? (string) $i->attr('value') : null);
        self::assertSame(['Open racks', 'Covered racks', 'Indoor storage'], array_values(array_filter($ticked)));
        self::assertSame('Restricted at peak', $crawler->filter('select[name$="[bikesOnBoard]"] option[selected]')->attr('value'));
        self::assertSame('Yes', $crawler->filter('select[name$="[bikeTicket]"] option[selected]')->attr('value'));
    }

    public function testUnknownAndMalformedRefsFallBackToTheExplainer(): void
    {
        $client = static::createClient();
        $this->loginFreshUser($client, 'unknown');
        $this->seedWaterPoi();

        $client->request('GET', '/improve?ref=node/999999999&type=water-food');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-improve-unbound]', 'a ref the coverage cache does not hold');

        $client->request('GET', '/improve?ref=relation/12&type=water-food');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-improve-unbound]', 'only node|way refs are valid');
    }

    public function testServedMaterializationBindsTheExistingItem(): void
    {
        $client = static::createClient();
        $this->loginFreshUser($client, 'bound');
        $this->seedWaterPoi();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $item = (new Item())->setLetter('B')->setName('Bestaand waterpunt')
            ->setGeom('{"type":"Point","coordinates":[4.77,52.66]}')->setCountryCode('NL')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Osm)
            ->setSourceRef(self::REF)->setAttributes([]);
        $em->persist($item);
        $em->flush();

        $client->request('GET', '/improve?ref='.self::REF.'&type=water-food');
        self::assertResponseRedirects();
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1.disp', 'Bestaand waterpunt', 'plain edit of the existing item, never a duplicate');
    }

    public function testPostMaterializesTheItemCarryingTheOsmRef(): void
    {
        $client = static::createClient();
        $this->loginFreshUser($client, 'post');
        $this->seedWaterPoi();

        $crawler = $client->request('GET', '/improve?ref='.self::REF.'&type=water-food&lat=52.66&lng=4.77');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Next →')->form([
            'improve[details][potable]' => 'Yes (public supply)',
            'improve[lat]' => '52.66',
            'improve[lng]' => '4.77',
            'improve[place]' => 'Geestmerambacht',
        ]);
        $client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression('/#[0-9a-hjkmnp-tv-z]{8}/', $client->getCrawler()->filter('.receipt .ref')->text(), 'the receipt names the submission by its code');

        $em = static::getContainer()->get(EntityManagerInterface::class);
        /** @var Item $item */
        $item = $em->getRepository(Item::class)->findOneBy(['sourceRef' => self::REF]);
        self::assertNotNull($item, 'the item now exists, keyed by the OSM ref (map dedup)');
        // catalog-data-model.md §5b: born linked, and answered by construction.
        // This row exists BECAUSE a rider edited a known OSM object, so there
        // is nothing left to ask a curator about its identity.
        self::assertSame(self::REF, $item->getOsmRef(), 'the identity, not just the upsert key');
        self::assertTrue($item->osmAnswered());
        self::assertSame(ItemSource::Osm, $item->getSource());
        self::assertSame(ItemState::Submitted, $item->getState());
        self::assertSame('Waterpunt Geestmerambacht', $item->getName());
        /** @var Submission $submission */
        $submission = $em->getRepository(Submission::class)->findOneBy(['itemId' => $item->getId()]);
        self::assertSame(SubmissionType::NewItem, $submission->getType());
    }

    public function testDuplicateMaterializationIsRejected(): void
    {
        $client = static::createClient();
        $this->loginFreshUser($client, 'dupe');
        $this->seedWaterPoi();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        // A Submitted (not yet served) twin: the GET can't bind it, so the
        // wizard renders — the SUBMIT is where the duplicate must be stopped.
        $twin = (new Item())->setLetter('B')->setName('Race twin')
            ->setGeom('{"type":"Point","coordinates":[4.77,52.66]}')->setCountryCode('NL')
            ->setState(ItemState::Submitted)->setSource(ItemSource::Osm)
            ->setSourceRef(self::REF)->setAttributes([]);
        $em->persist($twin);
        $em->flush();

        $crawler = $client->request('GET', '/improve?ref='.self::REF.'&type=water-food&lat=52.66&lng=4.77');
        $form = $crawler->selectButton('Next →')->form([
            'improve[lat]' => '52.66',
            'improve[lng]' => '4.77',
        ]);
        $client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $em->getRepository(Item::class)->count(['sourceRef' => self::REF]), 'no second item minted');
    }

    public function testASurfaceLineOpensTheWizardWithBothEndsAndTheClassChosen(): void
    {
        // A clicked surface line: no coverage_poi row exists for it and never
        // will (lines are tile-only), the ends come from the clicked geometry,
        // and "This surface is correct" pre-picks the class it confirms.
        $client = static::createClient();
        $this->loginFreshUser($client, 'surface');

        $crawler = $client->request('GET', '/improve?ref=way/778899&type=road-surface&lat=50.49&lng=6.04&sa=6.04,50.49&sb=6.06,50.51&surface=gravel');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-improve-unbound]', 'a surface line must not fall through to "pick a place"');
        self::assertSelectorExists('input[name="improve[segment]"]');
        self::assertSame('Gravel', $crawler->filter('select[name="improve[details][surface]"] option[selected]')->attr('value'));
    }

    public function testASurfaceLineOpensTheWizardOnTheRoadTypeOsmGivesIt(): void
    {
        $client = static::createClient();
        $this->loginFreshUser($client, 'roadtype');

        $crawler = $client->request('GET', '/improve?ref=way/778899&type=road-surface&lat=50.49&lng=6.04&osm_highway=unclassified');
        self::assertResponseIsSuccessful();
        self::assertSame('Local road', $crawler->filter('select[name="improve[details][roadType]"] option[selected]')->attr('value'));

        // A highway value we have no road type for leaves the choice to the rider.
        $crawler = $client->request('GET', '/improve?ref=way/778899&type=road-surface&lat=50.49&lng=6.04&osm_highway=motorway');
        self::assertCount(0, $crawler->filter('select[name="improve[details][roadType]"] option[selected]'));
    }

    public function testAClassThatConfirmsNothingLeavesTheSurfaceUnchosen(): void
    {
        $client = static::createClient();
        $this->loginFreshUser($client, 'unverified');

        // `unverified` is the absence of a claim, and `moon_dust` is not ours
        // at all. Neither may arrive in the form as a chosen answer.
        foreach (['unverified', 'moon_dust', 'Gravel'] as $cls) {
            $crawler = $client->request('GET', '/improve?ref=way/778899&type=road-surface&lat=50.49&lng=6.04&surface='.$cls);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('select[name="improve[details][surface]"] option[selected]'), $cls);
        }
    }
}
