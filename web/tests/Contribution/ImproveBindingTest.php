<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Tests\Contribution;

use App\Catalog\Entity\ChangeHistory;
use App\Catalog\Entity\Item;
use App\Catalog\Entity\Submission;
use App\Catalog\ItemSource;
use App\Catalog\ItemState;
use App\Catalog\SubmissionStatus;
use App\Catalog\SubmissionType;
use App\Entity\User;
use App\Moderation\ModerationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The edit flow: `/improve?item=<dbId>` binds a real Item, prefills the
 * registry-driven form with its current name + attributes, and on submit
 * persists an Edit submission whose `changes` holds only genuinely-changed
 * fields (was/now). No item id -> an "unbound" explainer, never a fake
 * default editor (moderation-and-contribution.md §1.4).
 *
 * Field-name note: letter D is BikeServices ({@see \App\Catalog\ItemType}).
 * Its real registry fields ({@see \App\Catalog\CatalogFormRegistry::for()})
 * are: name, pumpValve, openingHours, tools, correction (fix) and workStand,
 * chainTool, ebikeCharging (add-missing) — not the `t`/`hours` names an
 * earlier draft of this test assumed. `tools` (free text) stands in for the
 * "prefilled with a plain value" assertion; `openingHours` (a 24/7 / See
 * website / Unknown select) stands in for the was/now snapshot assertion.
 */
final class ImproveBindingTest extends WebTestCase
{
    public function testImproveFormIsPrefilledFromTheRealItem(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $item = (new Item())->setLetter('D')->setName('Repair station · Malmedy')
            ->setGeom('{"type":"Point","coordinates":[6.027,50.426]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Osm)->setSourceRef('node/999001')
            ->setAttributes(['tools' => 'Repair station']);
        $em->persist($item);

        $user = (new User())->setEmail('improver@test.test');
        $user->setPassword('x');
        $em->persist($user);
        $em->flush();

        $client->loginUser($user);
        $crawler = $client->request('GET', '/improve?item='.$item->getId());

        self::assertResponseIsSuccessful();
        // Edit-bridge acceptance (moderation-and-contribution.md §1.4): current name visible, and the
        // registry field holding 'tools' is prefilled with the item's value.
        self::assertStringContainsString('Repair station · Malmedy', (string) $client->getResponse()->getContent());
        self::assertGreaterThan(0, $crawler->filter('input[value="Repair station"], option[selected][value="Repair station"]')->count());
    }

    /**
     * The climb drawer shows effort/famousFor/approach plus road quality (sq)
     * and traffic (tr), all registry-declared selects
     * (CatalogFormRegistry::for(Climbs)), so
     * /improve?item=<id> must prefill all five for a bound climb.
     */
    public function testImproveFormForClimbExposesEffortRoadQualityTrafficFamousForAndApproach(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $item = (new Item())->setLetter('N')->setName('Côte de Test Reconciliation')
            ->setGeom('{"type":"Point","coordinates":[5.699,50.492]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Osm)->setSourceRef('node/999003')
            ->setAttributes([
                'effort' => 'Tough',
                'famousFor' => 'La Flèche Wallonne summit finish',
                'approach' => 'From Sougné-Remouchamps (Aywaille)',
                'sq' => 'Good',
                'tr' => 'Quiet',
            ]);
        $em->persist($item);

        $user = (new User())->setEmail('improver-climb@test.test');
        $user->setPassword('x');
        $em->persist($user);
        $em->flush();

        $client->loginUser($user);
        $crawler = $client->request('GET', '/improve?item='.$item->getId());

        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('option[selected][value="Tough"]')->count(), 'effort prefilled');
        self::assertGreaterThan(0, $crawler->filter('option[selected][value="Good"]')->count(), 'sq (road quality) prefilled');
        self::assertGreaterThan(0, $crawler->filter('option[selected][value="Quiet"]')->count(), 'tr (traffic) prefilled');
        self::assertGreaterThan(0, $crawler->filter('input[value="La Flèche Wallonne summit finish"]')->count(), 'famousFor prefilled');
        self::assertGreaterThan(0, $crawler->filter('input[value="From Sougné-Remouchamps (Aywaille)"]')->count(), 'approach prefilled');
    }

    /**
     * The reported bug: an imported climb (Wallonia harvest, source=wikidata)
     * bakes its displayed Average/Max gradient, Surface and Famous-for values
     * as pre-formatted strings inside a `record` array — the drawer renders
     * `record` directly so it shows them fine, but before
     * {@see \App\Catalog\Command\BackfillAttributesCommand} ran, the improve
     * FORM (which prefills from discrete `attributes.<key>`) rendered those
     * four fields blank. This is the exact baked shape confirmed on the real
     * dev-DB item ("Côte de Bohissau", id 3132): no discrete avgGradient/
     * maxGradient/surface/famousFor keys, only `record`. Running the backfill
     * command (as `make`/ops would against a real DB) must make
     * `/improve?item=<id>` prefill all four — the real acceptance criterion,
     * not just "the command wrote some attributes".
     */
    public function testImproveFormPrefillsGradientSurfaceAndFamousForBackfilledFromABakedRecord(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $item = (new Item())->setLetter('N')->setName('Côte de Bohissau')
            ->setGeom('{"type":"Point","coordinates":[5.11182,50.49479]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Wikidata)->setSourceRef('wikidata:Q3430429-test')
            ->setAttributes([
                'sq' => 'Good', 'tr' => 'Quiet', 'cur' => true,
                'record' => [
                    ['label' => 'Length', 'value' => '1.1 km'],
                    ['label' => 'Average gradient', 'value' => '5.7%'],
                    ['label' => 'Max gradient', 'value' => '~13% (steepest ramp)'],
                    ['label' => 'Famous for', 'value' => 'La Flèche Wallonne'],
                    ['label' => 'Surface', 'value' => 'Asphalt', 'method' => 'OSM'],
                ],
            ]);
        $em->persist($item);

        $user = (new User())->setEmail('improver-backfill@test.test');
        $user->setPassword('x');
        $em->persist($user);
        $em->flush();

        // Run the backfill against the TEST DB, exactly as ops would run it
        // against the real one — the acceptance criterion is the form after
        // the backfill, not a hand-seeded discrete attribute.
        $tester = new CommandTester((new Application(self::$kernel))->find('app:catalog:backfill-attributes'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        $em->clear();

        $client->loginUser($em->find(User::class, $user->getId()));
        $crawler = $client->request('GET', '/improve?item='.$item->getId());

        self::assertResponseIsSuccessful();
        /* BOTH gradients are DERIVED now (CatalogField::$derived): the backfill
           still writes them and the drawer still shows them, but the edit form
           offers no box for either — computed values nobody types. The average
           joined the maximum on 2026-08-04, once it was measured ascent-only
           from the drawn line rather than typed (climb-elevation.md §4).

           So the assertion moves from "the form prefills it" to "the backfill
           produced it", which is what this test was really about: the discrete
           attribute has to exist for the drawer to render it, whether or not
           anything offers to edit it. */
        self::assertSame(0, $crawler->filter('input[name="improve[details][avgGradient]"]')->count(), 'no input for a derived field');
        self::assertSame(0, $crawler->filter('input[name="improve[details][maxGradient]"]')->count(), 'no input for a derived field');
        $baked = $em->find(Item::class, $item->getId())->getAttributes();
        self::assertSame('5.7', $baked['avgGradient'] ?? null, 'avgGradient backfilled from the baked record');
        self::assertGreaterThan(0, $crawler->filter('option[selected][value="Asphalt"]')->count(), 'surface prefilled from the baked record');
        self::assertGreaterThan(0, $crawler->filter('input[value="La Flèche Wallonne"]')->count(), 'famousFor prefilled from the baked record');
    }

    /**
     * D · Bike services drawer reconciliation, pumpValve
     * now renders as a real drawer row (map.js's POI_ATTR_FIELDS.services),
     * so an approved edit must actually update the item and leave a
     * change_history row, not just prefill the form.
     */
    public function testEditRoundTripUpdatesBikeServicesPumpValveWithHistory(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $service = static::getContainer()->get(\App\Service\ContributionStubInterface::class);
        $moderation = static::getContainer()->get(ModerationService::class);

        $item = (new Item())->setLetter('D')->setName('Repair station · Reconciliation')
            ->setGeom('{"type":"Point","coordinates":[6.027,50.426]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Osm)->setSourceRef('node/999004')
            ->setAttributes(['pumpValve' => 'Presta only']);
        $user = (new User())->setEmail('improver-d@test.test');
        $user->setPassword('x');
        $em->persist($item);
        $em->persist($user);
        $em->flush();

        $receipt = $service->submit('improve', [
            '_item_id' => $item->getId(), 'type' => 'bike-services',
            'details' => ['pumpValve' => 'Presta + Schrader'],
            'extras' => [], 'lat' => '50.426', 'lng' => '6.027',
        ], $user);

        $curator = (new User())->setEmail('curator-d@test.test');
        $curator->setPassword('x');
        $em->persist($curator);
        $em->flush();

        $moderation->decide((int) $receipt->submissionId, 'approve', $curator, null);

        $em->refresh($item);
        self::assertSame('Presta + Schrader', $item->getAttributes()['pumpValve']);
        $history = $em->getRepository(ChangeHistory::class)->findOneBy(['itemId' => $item->getId(), 'field' => 'pumpValve']);
        self::assertNotNull($history);
        self::assertSame('Presta only', $history->getOldValue());
        self::assertSame('Presta + Schrader', $history->getNewValue());
    }

    /**
     * An approved SEGMENT edit rebuilds the item's LineString: the map draws
     * the line from geom, not from the attribute, so applying only
     * attributes.segment would keep showing the old road (2026-08-14, part of
     * "editing a surface item does not show its track").
     */
    public function testApprovedSegmentEditRebuildsTheItemGeometry(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $service = static::getContainer()->get(\App\Service\ContributionStubInterface::class);
        $moderation = static::getContainer()->get(ModerationService::class);

        $item = (new Item())->setLetter('A')->setName('Testdijk')
            ->setGeom('{"type":"LineString","coordinates":[[5.86,50.47],[5.87,50.48]]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::User)->setSourceRef('test-seg')
            ->setAttributes(['surface' => 'Asphalt', 'segment' => ['a' => [5.86, 50.47], 'b' => [5.87, 50.48]]]);
        $user = (new User())->setEmail('improver-a@test.test');
        $user->setPassword('x');
        $em->persist($item);
        $em->persist($user);
        $em->flush();

        $receipt = $service->submit('improve', [
            '_item_id' => $item->getId(), 'type' => 'road-surface',
            'segment' => '{"a":[5.86,50.47],"b":[5.90,50.50],"line":[[5.86,50.47],[5.88,50.485],[5.90,50.50]]}',
            'details' => ['surface' => 'Asphalt'],
        ], $user);

        $curator = (new User())->setEmail('curator-a@test.test');
        $curator->setPassword('x');
        $em->persist($curator);
        $em->flush();

        $moderation->decide((int) $receipt->submissionId, 'approve', $curator, null);

        $em->refresh($item);
        $geom = json_decode((string) $item->getGeom(), true);
        self::assertSame('LineString', $geom['type']);
        self::assertCount(3, $geom['coordinates'], 'geom rebuilt from the redrawn line, not left at the old shape');
        self::assertEqualsWithDelta(5.90, $geom['coordinates'][2][0], 1e-9);
        self::assertSame([5.90, 50.50], $item->getAttributes()['segment']['b']);
    }

    /**
     * Changing what OSM already said shows up as a change, not as a blank
     * filled in.
     *
     * `was` is normally what our catalogue held, which for a new item is
     * nothing. But "our catalogue held nothing" is not "nothing was known". A
     * rider turning an asphalt road into a gravel one produced exactly the same
     * submission as one describing a road nobody had touched, and the curator
     * could not tell them apart. The first is the one worth a second look:
     * usually the rider is right, and when they are not, this is the only place
     * anybody would notice (owner-reported 2026-08-31).
     */
    public function testChangingWhatOsmSaidReadsAsAChange(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $service = static::getContainer()->get(\App\Service\ContributionStubInterface::class);

        $rider = (new User())->setEmail('contradictor@test.test');
        $rider->setPassword('x');
        $em->persist($rider);
        $em->flush();

        $receipt = $service->submit('add', [
            'type' => 'road-surface',
            '_osm_ref' => 'way/999123',
            '_ways_spanned' => '',
            // What the map handed the wizard: OSM calls this paved asphalt.
            '_osm_was' => ['surface' => 'Asphalt', 'roadType' => 'Local road'],
            'details' => ['name' => 'Contradiction Road', 'surface' => 'Gravel', 'roadType' => 'Local road'],
            'extras' => [],
            'segment' => json_encode(['a' => [5.1, 52.6], 'b' => [5.2, 52.7],
                'line' => [[5.1, 52.6], [5.2, 52.7]]], \JSON_THROW_ON_ERROR),
            'lat' => '52.6', 'lng' => '5.1',
        ], $rider);

        $sub = $em->getRepository(Submission::class)->find((int) $receipt->submissionId);
        self::assertNotNull($sub);
        $changes = $sub->getChanges();

        // The contradiction the curator has to see.
        self::assertSame('Asphalt', $changes['surface']['was'] ?? null,
            'the side the rider changed FROM must be what OSM said');
        self::assertSame('Gravel', $changes['surface']['now'] ?? null);

        // Agreeing with OSM still records the baseline: the desk decides what
        // to show, this only has to stop throwing the fact away.
        self::assertSame('Local road', $changes['roadType']['was'] ?? null);

        // A field OSM said nothing about stays honestly blank on the was side.
        // array_key_exists, not ??: the point is that the key is there AND null.
        self::assertArrayHasKey('segment', $changes);
        self::assertTrue(array_key_exists('was', $changes['segment']));
        self::assertNull($changes['segment']['was'], 'nobody had said anything about the shape');
    }

    public function testAStationsTickedParkingIsItsBaseline(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $service = static::getContainer()->get(\App\Service\ContributionStubInterface::class);

        $rider = (new User())->setEmail('station-baseline@test.test');
        $rider->setPassword('x');
        $em->persist($rider);
        $em->flush();

        $receipt = $service->submit('add', [
            'type' => 'getting-there',
            '_osm_ref' => 'node/999124',
            '_osm_was' => ['bikeParking' => ['Open racks', 'Covered racks'], 'bikesOnBoard' => 'Restricted at peak'],
            'details' => ['name' => 'Baseline Station', 'bikeParking' => ['Open racks', 'Indoor storage'], 'bikesOnBoard' => 'Restricted at peak'],
            'extras' => [],
            'lat' => '52.6', 'lng' => '5.1',
        ], $rider);

        $sub = $em->getRepository(Submission::class)->find((int) $receipt->submissionId);
        self::assertNotNull($sub);
        $changes = $sub->getChanges();
        self::assertSame(['Open racks', 'Covered racks'], $changes['bikeParking']['was'] ?? null);
        self::assertSame(['Open racks', 'Indoor storage'], $changes['bikeParking']['now'] ?? null);
        self::assertSame('Restricted at peak', $changes['bikesOnBoard']['was'] ?? null);
    }

    /**
     * A revision of a pending NEW item reaches the ITEM, and survives approval.
     *
     * For a new item the item IS the proposal: it waits in state `submitted`
     * holding what the rider asked for, and `ModerationService::approveNew()`
     * only flips its state, because by design there is nothing to apply. So a
     * revision recorded only in `changes` was read by nobody and dropped the
     * moment a curator approved: a rider filed a road, went back and lengthened
     * it, and the approved item kept the first, shorter line
     * (owner-reported 2026-08-31). Not a display fault. The longer road was
     * gone.
     *
     * The assertion is deliberately on the ITEM, because that is what the map
     * draws and what approval keeps.
     */
    public function testARevisionOfAPendingNewItemReachesTheItemItself(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $service = static::getContainer()->get(\App\Service\ContributionStubInterface::class);

        $rider = (new User())->setEmail('lengthener@test.test');
        $rider->setPassword('x');
        $em->persist($rider);

        // A stretch as the first round leaves it: two points, filed and pending.
        $short = ['a' => [5.1076, 52.6543], 'b' => [5.1201, 52.6503],
            'line' => [[5.1076, 52.6543], [5.1201, 52.6503]]];
        $item = (new Item())->setLetter('A')->setName('Zuiderdracht · revise')
            ->setGeom('{"type":"LineString","coordinates":[[5.1076,52.6543],[5.1201,52.6503]]}')
            ->setCountryCode('NL')
            ->setState(ItemState::Submitted)->setSource(ItemSource::Osm)->setSourceRef('way/999077')
            ->setAttributes(['surface' => 'Asphalt', 'segment' => $short]);
        $em->persist($item);
        $em->flush();

        $open = (new Submission())
            ->setType(SubmissionType::NewItem)->setLetter('A')->setUserId((int) $rider->getId())
            ->setItemId((int) $item->getId())
            ->setTitle('Zuiderdracht · revise')
            ->setGeom('{"type":"Point","coordinates":[5.1076,52.6543]}')
            ->setCountryCode('NL')
            ->setChanges(['surface' => ['was' => null, 'now' => 'Asphalt']])
            ->setPayload([]);
        $em->persist($open);
        $em->flush();

        // Round two: the rider only lengthens the stretch, northward.
        $longer = json_encode(['a' => [5.1076, 52.6637], 'b' => [5.1201, 52.6503],
            'line' => [[5.1076, 52.6637], [5.1100, 52.6580], [5.1201, 52.6503]]], \JSON_THROW_ON_ERROR);
        $service->submit('improve', [
            '_item_id' => $item->getId(), 'type' => 'road-surface',
            'details' => ['surface' => 'Asphalt'], 'extras' => [],
            'segment' => $longer,
            'lat' => '52.6637', 'lng' => '5.1076',
        ], $rider);

        $em->refresh($item);
        $attrs = $item->getAttributes();
        self::assertIsArray($attrs['segment'] ?? null, 'the item must carry the revised stretch');
        self::assertCount(3, $attrs['segment']['line'], 'the item kept the shorter line: the revision was lost');
        self::assertStringContainsString('52.6637', (string) $item->getGeom(),
            'the drawn geometry must follow the revised stretch, since that is what the map shows');
    }

    /**
     * A revision ADDS to the proposal. It must never erase the earlier round.
     *
     * The second round is diffed against the ITEM, and the item already holds
     * round one's values while the submission is still pending. So round two
     * finds them unchanged and records nothing for them. Replacing the map
     * with that result left the curator reviewing whatever the rider touched
     * last and nothing else: a road filed with a surface, a road type and a
     * smoothness, then lengthened, showed a shape and no values at all
     * (owner-reported 2026-08-31). They were still being proposed, and the
     * curator would have approved values never shown to them.
     */
    public function testARevisionKeepsWhatTheEarlierRoundProposed(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $service = static::getContainer()->get(\App\Service\ContributionStubInterface::class);

        $item = (new Item())->setLetter('D')->setName('Repair station · Revision')
            ->setGeom('{"type":"Point","coordinates":[6.028,50.427]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Osm)->setSourceRef('node/999011')
            ->setAttributes([]);
        $rider = (new User())->setEmail('reviser@test.test');
        $rider->setPassword('x');
        $em->persist($item);
        $em->persist($rider);
        $em->flush();

        $payload = [
            '_item_id' => $item->getId(), 'type' => 'bike-services',
            'extras' => [], 'lat' => '50.427', 'lng' => '6.028',
        ];
        $service->submit('improve', ['details' => ['pumpValve' => 'Presta + Schrader']] + $payload, $rider);

        // The rider files the first round, so the item now carries it. Round
        // two touches a different field only, exactly as lengthening a stretch
        // leaves every form field alone.
        $open = $service->openSubmissionFor((int) $item->getId(), $rider);
        self::assertNotNull($open);
        $item->setAttributes($item->getAttributes() + ['pumpValve' => 'Presta + Schrader']);
        $em->flush();

        $second = $service->submit('improve', ['details' => ['pumpKind' => 'Floor pump']] + $payload, $rider);
        $open = $em->getRepository(Submission::class)->find((int) $second->submissionId);
        self::assertNotNull($open);

        $changes = $open->getChanges();
        self::assertArrayHasKey('pumpKind', $changes, 'the new round has to be recorded');
        self::assertArrayHasKey(
            'pumpValve',
            $changes,
            'the first round is still being proposed and must stay in the review',
        );
        self::assertSame('Presta + Schrader', $changes['pumpValve']['now'] ?? null);
    }

    /**
     * A rider revising an undecided submission AMENDS it (owner decision,
     * 2026-08-04) — "he needs to update his update".
     *
     * Filing a second submission instead would leave the desk holding two
     * competing proposals for one item with nothing to say which supersedes
     * which, and would strand the curator's question on the abandoned one.
     */
    public function testASecondEditAmendsTheOpenSubmissionInsteadOfForkingIt(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $service = static::getContainer()->get(\App\Service\ContributionStubInterface::class);

        $item = (new Item())->setLetter('D')->setName('Repair station · Amend')
            ->setGeom('{"type":"Point","coordinates":[6.028,50.427]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Osm)->setSourceRef('node/999005')
            ->setAttributes(['pumpValve' => 'Presta only']);
        $rider = (new User())->setEmail('amender@test.test');
        $rider->setPassword('x');
        $em->persist($item);
        $em->persist($rider);
        $em->flush();

        $payload = [
            '_item_id' => $item->getId(), 'type' => 'bike-services',
            'extras' => [], 'lat' => '50.427', 'lng' => '6.028',
        ];
        $first = $service->submit('improve', ['details' => ['pumpValve' => 'Presta + Schrader']] + $payload, $rider);

        // The curator asks a question: the submission is undecided, not closed.
        $open = $em->getRepository(Submission::class)->find((int) $first->submissionId);
        self::assertNotNull($open);
        $open->setStatus(SubmissionStatus::NeedsInfo)->setDecisionNote('Which valve exactly?');
        $em->flush();

        $second = $service->submit('improve', ['details' => ['pumpValve' => 'Schrader only']] + $payload, $rider);

        self::assertSame($first->submissionId, $second->submissionId, 'the revision amends, it does not fork');
        self::assertSame(
            1,
            $em->getRepository(Submission::class)->count(['itemId' => $item->getId(), 'userId' => (int) $rider->getId()]),
            'one submission, not two',
        );

        $em->refresh($open);
        self::assertSame('Schrader only', $open->getChanges()['pumpValve']['now'], 'the revision replaced the proposal');
        self::assertSame('Presta only', $open->getChanges()['pumpValve']['was'], 'still diffed against the ITEM, not the old proposal');
        self::assertSame(SubmissionStatus::Pending, $open->getStatus(), 'the ball is back with the curator');
        self::assertNull($open->getDecisionNote(), 'last round\'s question does not haunt the revision');
    }

    /**
     * The climb editor round-trips its steepest marker as `{at, pct, manual}`
     * while the catalog stores `{at, pct}` — the same marker, in the same
     * place, at the same percentage, with one extra default. Compared
     * strictly that counted as a change, so every climb edit recorded a
     * phantom `steep: ~20% at 50.4908, 5.7058 → ~20% at 50.4908, 5.7058` and a
     * curator was asked to approve a difference that did not exist.
     */
    public function testAnUnchangedSteepestMarkerIsNotRecordedAsAChange(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $service = static::getContainer()->get(\App\Service\ContributionStubInterface::class);

        $stored = ['at' => [50.49077, 5.70583], 'pct' => '~20%'];
        $item = (new Item())->setLetter('N')->setName('Côte de Phantom')
            ->setGeom('{"type":"Point","coordinates":[5.70391,50.48321]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::User)->setSourceRef('node/999007')
            ->setAttributes(['steep' => $stored, 'hairpins' => '3']);
        $rider = (new User())->setEmail('phantom@test.test');
        $rider->setPassword('x');
        $em->persist($item);
        $em->persist($rider);
        $em->flush();

        // The editor re-sends the marker verbatim, plus its `manual` default,
        // while the rider actually changes something else entirely.
        $receipt = $service->submit('improve', [
            '_item_id' => $item->getId(), 'type' => 'climbs',
            'details' => [], 'extras' => ['hairpins' => '4'],
            'steep' => json_encode(['at' => [50.49077, 5.70583], 'pct' => '~20%', 'manual' => false]),
            'lat' => '50.48321', 'lng' => '5.70391',
        ], $rider);

        $submission = $em->getRepository(Submission::class)->find((int) $receipt->submissionId);
        self::assertNotNull($submission);
        self::assertArrayNotHasKey('steep', $submission->getChanges(), 'an unmoved marker is not a change');
        self::assertArrayHasKey('hairpins', $submission->getChanges(), 'the real change is still recorded');
    }

    /** A marker that genuinely moved is still a change. */
    public function testAMovedSteepestMarkerIsRecorded(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $service = static::getContainer()->get(\App\Service\ContributionStubInterface::class);

        $item = (new Item())->setLetter('N')->setName('Côte de Moved')
            ->setGeom('{"type":"Point","coordinates":[5.70391,50.48321]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::User)->setSourceRef('node/999008')
            ->setAttributes(['steep' => ['at' => [50.49077, 5.70583], 'pct' => '~20%']]);
        $rider = (new User())->setEmail('moved@test.test');
        $rider->setPassword('x');
        $em->persist($item);
        $em->persist($rider);
        $em->flush();

        $receipt = $service->submit('improve', [
            '_item_id' => $item->getId(), 'type' => 'climbs',
            'details' => [], 'extras' => [],
            'steep' => json_encode(['at' => [50.49500, 5.70900], 'pct' => '18%', 'manual' => true]),
            'lat' => '50.48321', 'lng' => '5.70391',
        ], $rider);

        $submission = $em->getRepository(Submission::class)->find((int) $receipt->submissionId);
        self::assertNotNull($submission);
        self::assertArrayHasKey('steep', $submission->getChanges());
    }

    /** An approved submission is history: editing again is a NEW contribution. */
    public function testADecidedSubmissionIsNeverAmended(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $service = static::getContainer()->get(\App\Service\ContributionStubInterface::class);

        $item = (new Item())->setLetter('D')->setName('Repair station · Decided')
            ->setGeom('{"type":"Point","coordinates":[6.029,50.428]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Osm)->setSourceRef('node/999006')
            ->setAttributes(['pumpValve' => 'Presta only']);
        $rider = (new User())->setEmail('decided@test.test');
        $rider->setPassword('x');
        $em->persist($item);
        $em->persist($rider);
        $em->flush();

        $payload = [
            '_item_id' => $item->getId(), 'type' => 'bike-services',
            'extras' => [], 'lat' => '50.428', 'lng' => '6.029',
        ];
        $first = $service->submit('improve', ['details' => ['pumpValve' => 'Presta + Schrader']] + $payload, $rider);

        $decided = $em->getRepository(Submission::class)->find((int) $first->submissionId);
        self::assertNotNull($decided);
        $decided->setStatus(SubmissionStatus::Approved);
        $em->flush();

        $second = $service->submit('improve', ['details' => ['pumpValve' => 'Schrader only']] + $payload, $rider);

        self::assertNotSame($first->submissionId, $second->submissionId, 'a decided submission is history');
    }

    /**
     * O · Where to sleep, the registry's Website field is
     * now keyed 'web' (not 'website'), matching the key osmDrawer already
     * reads/renders and every OSM-harvested stay already carries. Confirms
     * both the prefill (regression for the rename) and the round-trip for
     * 'web' + the newly-drawer-visible 'bikeStorage'.
     */
    public function testEditRoundTripUpdatesStaysWebAndBikeStorageWithHistory(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $service = static::getContainer()->get(\App\Service\ContributionStubInterface::class);
        $moderation = static::getContainer()->get(ModerationService::class);

        $item = (new Item())->setLetter('O')->setName('Cyclist-friendly gîte · Test')
            ->setGeom('{"type":"Point","coordinates":[5.62,50.45]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Osm)->setSourceRef('node/999005')
            ->setAttributes(['web' => 'https://old.example.test', 'bikeStorage' => 'On request']);
        $user = (new User())->setEmail('improver-e@test.test');
        $user->setPassword('x');
        $em->persist($item);
        $em->persist($user);
        $em->flush();

        $client->loginUser($user);
        $crawler = $client->request('GET', '/improve?item='.$item->getId());
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('input[value="https://old.example.test"]')->count(), 'web prefilled under the renamed key');
        self::assertGreaterThan(0, $crawler->filter('option[selected][value="On request"]')->count(), 'bikeStorage prefilled');

        $receipt = $service->submit('improve', [
            '_item_id' => $item->getId(), 'type' => 'where-to-sleep',
            'details' => ['web' => 'https://new.example.test', 'bikeStorage' => 'Yes — locked room'],
            'extras' => [], 'lat' => '50.45', 'lng' => '5.62',
        ], $user);

        $curator = (new User())->setEmail('curator-e@test.test');
        $curator->setPassword('x');
        $em->persist($curator);
        $em->flush();

        $moderation->decide((int) $receipt->submissionId, 'approve', $curator, null);

        $em->refresh($item);
        self::assertSame('https://new.example.test', $item->getAttributes()['web']);
        self::assertSame('Yes — locked room', $item->getAttributes()['bikeStorage']);
        $history = $em->getRepository(ChangeHistory::class)->findBy(['itemId' => $item->getId()], ['field' => 'ASC']);
        self::assertCount(2, $history);
        self::assertSame(['bikeStorage', 'web'], [$history[0]->getField(), $history[1]->getField()]);
    }

    /**
     * The edit flow wires the shared three-point climb editor
     * (window.Cc.mountClimbEditor) into `/improve?item=<id>` for a climb
     * (letter N). ImproveType adds hidden `route`/`grad`/`steep` fields
     * top-level (not nested under details/extras) so the form renders them
     * and the template emits `window.CC_ITEM` (letter + the item's current
     * shape) for improve.js to hydrate the editor from.
     */
    public function testImproveFormForClimbRendersThreePointEditorFieldsAndCcItem(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $item = (new Item())->setLetter('N')->setName('Mur de Test Editor')
            ->setGeom('{"type":"Point","coordinates":[5.24874,50.51426]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Manual)->setSourceRef('manual:mur-de-test-editor')
            ->setAttributes([
                'route' => [[50.51426, 5.24874], [50.516, 5.250]],
                'grad' => [4, 8, 12],
                'steep' => ['at' => [50.516, 5.250], 'pct' => '12%', 'manual' => false],
            ]);
        $em->persist($item);

        $user = (new User())->setEmail('improver-climb-editor@test.test');
        $user->setPassword('x');
        $em->persist($user);
        $em->flush();

        $client->loginUser($user);
        $crawler = $client->request('GET', '/improve?item='.$item->getId());
        $html = (string) $client->getResponse()->getContent();

        self::assertResponseIsSuccessful();
        self::assertSame(1, $crawler->filter('input[name="improve[route]"]')->count(), 'hidden route field renders');
        self::assertSame(1, $crawler->filter('input[name="improve[grad]"]')->count(), 'hidden grad field renders');
        self::assertSame(1, $crawler->filter('input[name="improve[steep]"]')->count(), 'hidden steep field renders');
        self::assertStringContainsString('window.CC_ITEM', $html);
        self::assertStringContainsString('"letter":"N"', $html);
        self::assertStringContainsString('50.51426', $html, 'the climb\'s current route is emitted for the editor to hydrate from');
    }

    /**
     * Non-climb items must keep the current single-pin Locate untouched —
     * ImproveType only adds route/grad/steep for letter N, so no hidden
     * shape fields should render for them.
     */
    public function testImproveFormForNonClimbHasNoClimbEditorFields(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $item = (new Item())->setLetter('D')->setName('Repair station · No Editor')
            ->setGeom('{"type":"Point","coordinates":[6.027,50.426]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Osm)->setSourceRef('node/999009')
            ->setAttributes(['tools' => 'Repair station']);
        $em->persist($item);

        $user = (new User())->setEmail('improver-no-editor@test.test');
        $user->setPassword('x');
        $em->persist($user);
        $em->flush();

        $client->loginUser($user);
        $crawler = $client->request('GET', '/improve?item='.$item->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(0, $crawler->filter('input[name="improve[route]"]')->count());
        self::assertSame(0, $crawler->filter('input[name="improve[grad]"]')->count());
        self::assertSame(0, $crawler->filter('input[name="improve[steep]"]')->count());
    }

    /**
     * submitImprove decodes route/grad/steep from the top-level
     * payload (App\Contribution\ClimbGeometry, same shape the shared editor
     * writes) and merges them into $proposed, so a route edit is both
     * recorded in the submission's was/now `changes` and applied to
     * `attributes` on approve — exactly like every other edited field.
     */
    public function testImproveRouteChangeIsRecordedInSubmissionChanges(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $service = static::getContainer()->get(\App\Service\ContributionStubInterface::class);

        $oldRoute = [[50.51426, 5.24874], [50.516, 5.250]];
        $newRoute = [[50.51426, 5.24874], [50.52, 5.26]];

        $item = (new Item())->setLetter('N')->setName('Mur de Test Route Change')
            ->setGeom('{"type":"Point","coordinates":[5.24874,50.51426]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Manual)->setSourceRef('manual:mur-de-test-route-change')
            ->setAttributes(['route' => $oldRoute, 'grad' => [4, 8]]);
        $user = (new User())->setEmail('improver-route-change@test.test');
        $user->setPassword('x');
        $em->persist($item);
        $em->persist($user);
        $em->flush();

        $receipt = $service->submit('improve', [
            '_item_id' => $item->getId(), 'type' => 'climbs',
            'details' => [], 'extras' => [], 'lat' => '50.51426', 'lng' => '5.24874',
            // Top-level, mirroring what ImproveType's hidden route/grad/steep
            // fields land as in $data — NOT nested under details/extras.
            'route' => json_encode($newRoute, \JSON_THROW_ON_ERROR),
            'grad' => json_encode([4, 8], \JSON_THROW_ON_ERROR),
        ], $user);

        $sub = $em->find(Submission::class, $receipt->submissionId);
        self::assertSame(SubmissionType::Edit, $sub->getType());
        self::assertArrayHasKey('route', $sub->getChanges(), 'the route change is recorded');
        self::assertSame($oldRoute, $sub->getChanges()['route']['was']);
        self::assertSame($newRoute, $sub->getChanges()['route']['now']);
        self::assertArrayNotHasKey('grad', $sub->getChanges(), 'unchanged grad is not snapshotted');
    }

    public function testUnboundImproveShowsExplainerNotForm(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())->setEmail('improver2@test.test');
        $user->setPassword('x');
        $em->persist($user);
        $em->flush();

        $client->loginUser($user);
        $crawler = $client->request('GET', '/improve');

        self::assertResponseIsSuccessful();
        self::assertSame(0, $crawler->filter('form[name="improve"]')->count());
        self::assertGreaterThan(0, $crawler->filter('[data-improve-unbound]')->count());
    }

    /**
     * The R (Recommended routes) layer
     * lives in `recommended_route` — a separate table and id sequence from
     * `item`. The map edit-bridge renders its "Edit this ride" link as
     * `/improve?item=<recommended_route.id>&type=R` (map.js), so resolving that
     * id against the item table binds the edit to an UNRELATED item that merely
     * shares the numeric id (cross-sequence collision). A K request must never
     * bind an Item — it falls through to the unbound explainer (route editing
     * has no item binding yet).
     */
    public function testImproveRefusesToBindAKRouteIdToACollidingItem(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        // A real item whose id collides with a recommended_route id of the same
        // number — exactly what the "Edit this ride" link sends as ?item=.
        $item = (new Item())->setLetter('D')->setName('Repair station · Collision')
            ->setGeom('{"type":"Point","coordinates":[6.027,50.426]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Osm)->setSourceRef('node/999010')
            ->setAttributes(['tools' => 'Repair station']);
        $em->persist($item);

        $user = (new User())->setEmail('improver-k-collision@test.test');
        $user->setPassword('x');
        $em->persist($user);
        $em->flush();

        $client->loginUser($user);
        $crawler = $client->request('GET', '/improve?item='.$item->getId().'&type=R&name=Some+Ride');

        self::assertResponseIsSuccessful();
        self::assertSame(0, $crawler->filter('form[name="improve"]')->count(), 'an R route id must not bind the colliding item to an edit form');
        self::assertGreaterThan(0, $crawler->filter('[data-improve-unbound]')->count(), 'an R route id renders the unbound explainer');
        self::assertStringNotContainsString('Repair station · Collision', (string) $client->getResponse()->getContent(), 'the colliding item is not leaked into the page');
    }

    /**
     * Same defense generalised: the client tells the controller which type it
     * opened via `type`. If the resolved item's real letter disagrees, the id
     * collided across sequences (or the link was hand-crafted) — refuse to bind
     * rather than edit the wrong item.
     */
    public function testImproveRefusesToBindWhenDeclaredTypeMismatchesItemLetter(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $item = (new Item())->setLetter('D')->setName('Repair station · Mismatch')
            ->setGeom('{"type":"Point","coordinates":[6.027,50.426]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Osm)->setSourceRef('node/999011')
            ->setAttributes(['tools' => 'Repair station']);
        $em->persist($item);

        $user = (new User())->setEmail('improver-mismatch@test.test');
        $user->setPassword('x');
        $em->persist($user);
        $em->flush();

        $client->loginUser($user);
        // Claims to be a climb (N) but the id resolves to a bike-service (D).
        $crawler = $client->request('GET', '/improve?item='.$item->getId().'&type=N');

        self::assertResponseIsSuccessful();
        self::assertSame(0, $crawler->filter('form[name="improve"]')->count(), 'a type/letter mismatch must not bind the edit form');
        self::assertGreaterThan(0, $crawler->filter('[data-improve-unbound]')->count(), 'a type/letter mismatch renders the unbound explainer');
    }

    /**
     * The guard must not over-reach: when the declared `type` agrees with the
     * resolved item's real letter (the normal edit-bridge case for every item-table letter), the
     * item still binds and prefills as before.
     */
    public function testImproveStillBindsWhenDeclaredTypeMatchesItemLetter(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $item = (new Item())->setLetter('D')->setName('Repair station · Matched')
            ->setGeom('{"type":"Point","coordinates":[6.027,50.426]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Osm)->setSourceRef('node/999012')
            ->setAttributes(['tools' => 'Repair station']);
        $em->persist($item);

        $user = (new User())->setEmail('improver-matched@test.test');
        $user->setPassword('x');
        $em->persist($user);
        $em->flush();

        $client->loginUser($user);
        $crawler = $client->request('GET', '/improve?item='.$item->getId().'&type=D');

        self::assertResponseIsSuccessful();
        self::assertSame(1, $crawler->filter('form[name="improve"]')->count(), 'a matching type still binds the edit form');
        self::assertStringContainsString('Repair station · Matched', (string) $client->getResponse()->getContent());
    }

    public function testEditSubmissionSnapshotsOnlyChangedFields(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $service = static::getContainer()->get(\App\Service\ContributionStubInterface::class);

        $item = (new Item())->setLetter('D')->setName('Repair station · Malmedy')
            ->setGeom('{"type":"Point","coordinates":[6.027,50.426]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Osm)->setSourceRef('node/999002')
            ->setAttributes(['tools' => 'Repair station', 'openingHours' => '24/7']);
        $user = (new User())->setEmail('improver3@test.test');
        $user->setPassword('x');
        $em->persist($item);
        $em->persist($user);
        $em->flush();

        $receipt = $service->submit('improve', [
            '_item_id' => $item->getId(), 'type' => 'bike-services',
            'details' => ['tools' => 'Repair station', 'openingHours' => 'See website'],
            'extras' => [], 'lat' => '50.426', 'lng' => '6.027',
        ], $user);

        $sub = $em->find(Submission::class, $receipt->submissionId);
        self::assertSame(SubmissionType::Edit, $sub->getType());
        self::assertSame($item->getId(), $sub->getItemId());
        self::assertArrayNotHasKey('tools', $sub->getChanges(), 'unchanged fields are not snapshotted');
        self::assertSame(['was' => '24/7', 'now' => 'See website'], $sub->getChanges()['openingHours']);
    }

    /**
     * 'name' is a pseudo-field (lives on Item::name, never in attributes —
     * see ModerationService::applyEdit). Before this fix, submitImprove
     * compared the proposed name against $item->getAttributes()['name']
     * (always null), so an unchanged name was wrongly snapshotted as
     * {was: null, now: <name>}. It must be compared against
     * $item->getName() instead, and a genuinely changed field must still
     * record the correct `was`.
     */
    public function testEditSubmissionSnapshotsNameOnlyWhenActuallyChanged(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $service = static::getContainer()->get(\App\Service\ContributionStubInterface::class);

        $item = (new Item())->setLetter('D')->setName('Repair station · Malmedy')
            ->setGeom('{"type":"Point","coordinates":[6.027,50.426]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Osm)->setSourceRef('node/999006')
            ->setAttributes(['tools' => 'Repair station']);
        $user = (new User())->setEmail('improver4@test.test');
        $user->setPassword('x');
        $em->persist($item);
        $em->persist($user);
        $em->flush();

        // Name resubmitted unchanged alongside a genuinely changed field.
        $receipt = $service->submit('improve', [
            '_item_id' => $item->getId(), 'type' => 'bike-services',
            'details' => ['name' => 'Repair station · Malmedy', 'tools' => 'Repair station + Allen keys'],
            'extras' => [], 'lat' => '50.426', 'lng' => '6.027',
        ], $user);

        $sub = $em->find(Submission::class, $receipt->submissionId);
        self::assertArrayNotHasKey('name', $sub->getChanges(), 'unchanged name is not snapshotted');
        self::assertSame(['was' => 'Repair station', 'now' => 'Repair station + Allen keys'], $sub->getChanges()['tools']);

        // A second submission with a genuinely changed name records the
        // correct `was` (the item's actual name, not null).
        $receipt2 = $service->submit('improve', [
            '_item_id' => $item->getId(), 'type' => 'bike-services',
            'details' => ['name' => 'Repair station · Malmedy (renamed)'],
            'extras' => [], 'lat' => '50.426', 'lng' => '6.027',
        ], $user);

        $sub2 = $em->find(Submission::class, $receipt2->submissionId);
        self::assertSame(
            ['was' => 'Repair station · Malmedy', 'now' => 'Repair station · Malmedy (renamed)'],
            $sub2->getChanges()['name'],
        );
    }

    /**
     * C5 data-loss follow-up: the improve wizard's "Photos & video" step used
     * to only offer to ADD media — it never showed what the item already
     * had. `/improve?item=<id>` must now render the item's EXISTING photo(s)
     * (from its `photo`/`photos` attribute) in a read-only strip, so a rider
     * editing an item sees what's already there. Plural `photos` wins over
     * singular `photo` (mirrors map.js's photoList()).
     */
    public function testImproveFormShowsExistingPluralPhotosGallery(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $item = (new Item())->setLetter('N')->setName('Mur de Test')
            ->setGeom('{"type":"Point","coordinates":[5.24874,50.51426]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Manual)->setSourceRef('manual:mur-de-test')
            ->setAttributes([
                'photos' => [
                    ['sm' => 'https://example.test/a-sm.jpg', 'lg' => 'https://example.test/a.jpg', 'credit' => 'Alice', 'license' => 'CC BY-SA 4.0'],
                    ['sm' => 'https://example.test/b-sm.jpg', 'lg' => 'https://example.test/b.jpg', 'credit' => 'Bob', 'license' => 'CC0'],
                ],
            ]);
        $user = (new User())->setEmail('improver-photos@test.test');
        $user->setPassword('x');
        $em->persist($item);
        $em->persist($user);
        $em->flush();

        $client->loginUser($user);
        $crawler = $client->request('GET', '/improve?item='.$item->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(2, $crawler->filter('#cur-photos .cur-photo')->count(), 'both existing photos are shown');
        self::assertGreaterThan(0, $crawler->filter('#cur-photos img[src="https://example.test/a-sm.jpg"]')->count());
        self::assertGreaterThan(0, $crawler->filter('#cur-photos img[src="https://example.test/b-sm.jpg"]')->count());
        self::assertStringContainsString('Alice', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('Bob', (string) $client->getResponse()->getContent());
    }

    /** Singular `photo` (still the common case for most items) also renders. */
    public function testImproveFormShowsExistingSinglePhoto(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $item = (new Item())->setLetter('D')->setName('Repair station · Photo Test')
            ->setGeom('{"type":"Point","coordinates":[6.027,50.426]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Osm)->setSourceRef('node/999007')
            ->setAttributes(['photo' => ['sm' => 'https://example.test/solo-sm.jpg', 'lg' => 'https://example.test/solo.jpg', 'credit' => 'Solo Photographer']]);
        $user = (new User())->setEmail('improver-photo@test.test');
        $user->setPassword('x');
        $em->persist($item);
        $em->persist($user);
        $em->flush();

        $client->loginUser($user);
        $crawler = $client->request('GET', '/improve?item='.$item->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(1, $crawler->filter('#cur-photos .cur-photo')->count());
        self::assertGreaterThan(0, $crawler->filter('#cur-photos img[src="https://example.test/solo-sm.jpg"]')->count());
    }

    /** An item with no photo attribute at all: no current-photos block rendered. */
    public function testImproveFormHidesCurrentPhotosBlockWhenNoneExist(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $item = (new Item())->setLetter('D')->setName('Repair station · No Photo')
            ->setGeom('{"type":"Point","coordinates":[6.027,50.426]}')->setCountryCode('BE')
            ->setState(ItemState::Unverified)->setSource(ItemSource::Osm)->setSourceRef('node/999008')
            ->setAttributes(['tools' => 'Repair station']);
        $user = (new User())->setEmail('improver-nophoto@test.test');
        $user->setPassword('x');
        $em->persist($item);
        $em->persist($user);
        $em->flush();

        $client->loginUser($user);
        $crawler = $client->request('GET', '/improve?item='.$item->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(0, $crawler->filter('#cur-photos')->count());
    }
}
