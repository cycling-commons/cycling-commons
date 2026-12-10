<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Tests\Scout;

use App\Catalog\CatalogFormRegistry;
use App\Catalog\ClosureExpiryService;
use App\Catalog\Entity\Item;
use App\Catalog\Entity\Submission;
use App\Catalog\ItemSource;
use App\Catalog\SurfaceVocabulary;
use App\Entity\User;
use App\Scout\ScoutTag;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Scout intake: one approved tag, one ordinary submission — and a track that
 * cannot be sent even by accident.
 *
 * @see docs/specs/moderation-and-contribution.md, "Scout intake"
 */
final class ScoutIntakeTest extends WebTestCase
{
    private function login(KernelBrowser $client, string $tag): void
    {
        $c = static::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $user = new User();
        $user->setEmail("scout-{$tag}@example.com");
        $user->setDisplayName('Scout rider');
        $user->setEmailVerified(true);
        $user->setEmailVerifiedAt(new \DateTimeImmutable());
        $user->setRoles([]);
        $user->setPassword($c->get(UserPasswordHasherInterface::class)->hashPassword($user, 'securepass12345!'));
        $em->persist($user);
        $em->flush();
        $client->loginUser($user);
    }

    /** @param array<string, mixed> $payload */
    private function post(KernelBrowser $client, array $payload): void
    {
        // Token + same-origin signal: the stateless 'scout-tags' CSRF check
        // (security-architecture.md §5.1) refuses the POST without them.
        $token = static::getContainer()->get(\Symfony\Component\Security\Csrf\CsrfTokenManagerInterface::class)->getToken('scout-tags')->getValue();
        $client->request('POST', '/scout/tags', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CC_TOKEN' => $token,
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ], json_encode($payload, \JSON_THROW_ON_ERROR));
    }

    public function testACrossSitePostWithoutTheTokenIs403(): void
    {
        $client = static::createClient();
        $this->login($client, 'csrf');
        $client->request('POST', '/scout/tags', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CC_TOKEN' => 'nope',
            'HTTP_SEC_FETCH_SITE' => 'cross-site',
        ], json_encode(['tag' => 'notice', 'letter' => 'E', 'lat' => 50.5, 'lng' => 6.05, 'details' => ['name' => 'X']], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnApprovedTagBecomesAnOrdinarySubmission(): void
    {
        $client = static::createClient();
        $this->login($client, 'ok');

        $this->post($client, [
            'tag' => 'resupply',
            'letter' => 'B',
            'lat' => 50.49,
            'lng' => 6.04,
            'observedAt' => '2026-08-10T09:15:00Z',
            'details' => ['name' => 'Fontaine de Sinsin'],
        ]);

        self::assertResponseIsSuccessful();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $submission = $em->getRepository(Submission::class)->findOneBy(['title' => 'Fontaine de Sinsin']);
        self::assertNotNull($submission, 'a Scout tag lands in the ordinary queue');
        self::assertSame('B', $submission->getLetter());

        /** @var Item $item */
        $item = $em->getRepository(Item::class)->find($submission->getItemId());
        // Provenance says HOW it arrived. It must not imply verification: the
        // server never saw the ride file.
        self::assertSame(ItemSource::Scout, $item->getSource());
    }

    public function testTheObservationDateSurvivesIntoTheSubmission(): void
    {
        // The half of a Scout tag a form cannot supply: when the rider was
        // actually there. Kept in the raw payload the moderator reads until it
        // becomes a first-class attribute.
        $client = static::createClient();
        $this->login($client, 'date');

        $tapped = new \DateTimeImmutable('-20 days', new \DateTimeZone('UTC'));
        $this->post($client, [
            'tag' => 'scenery', 'letter' => 'P', 'lat' => 50.51, 'lng' => 6.06,
            'observedAt' => $tapped->format('Y-m-d').'T14:03:00Z',
            'details' => ['name' => 'Vue sur la vallée', 'type' => 'viewpoint'],
        ]);

        self::assertResponseIsSuccessful();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $submission = $em->getRepository(Submission::class)->findOneBy(['title' => 'Vue sur la vallée']);
        self::assertNotNull($submission);
        self::assertSame($tapped->format('Y-m-d'), $submission->getPayload()['observedAt'] ?? null);
    }

    public function testAnImplausibleObservationDateIsNotKept(): void
    {
        // A device with no clock fix reports the FIT epoch, 1989-12-31; one
        // set ahead reports a year that has not come. Neither may start, or
        // stop, a closure's clock (ClosureExpiryService): the upload date stands.
        $client = static::createClient();
        $this->login($client, 'baddate');
        $ancient = new \DateTimeImmutable('-'.(ClosureExpiryService::OBSERVED_MAX_AGE_DAYS + 2).' days', new \DateTimeZone('UTC'));
        $dates = [
            'epoch' => '1989-12-31T00:00:00Z',
            'future' => '2099-01-01T08:00:00Z',
            'tomorrow+' => (new \DateTimeImmutable('+3 days'))->format('Y-m-d\\TH:i:s\\Z'),
            'old' => $ancient->format('Y-m-d').'T08:00:00Z',
            'nodate' => '2026-02-30',
            'words' => 'yesterday',
        ];
        foreach ($dates as $name => $observed) {
            $this->post($client, [
                'tag' => 'notice', 'letter' => 'E', 'lat' => 50.52, 'lng' => 6.07,
                'observedAt' => $observed,
                'details' => ['name' => 'Date test '.$name, 'hazardType' => 'Road closed'],
            ]);
            self::assertResponseIsSuccessful();
        }

        $em = static::getContainer()->get(EntityManagerInterface::class);
        foreach (array_keys($dates) as $name) {
            $submission = $em->getRepository(Submission::class)->findOneBy(['title' => 'Date test '.$name]);
            self::assertNotNull($submission, $name);
            self::assertNull($submission->getPayload()['observedAt'] ?? null, $name.' is not a date the rider was there');
        }
    }

    /** @return array{a: array{float, float}, b: array{float, float}, line: list<array{float, float}>} */
    private static function stretchGeometry(): array
    {
        return [
            'a' => [6.040, 50.490],
            'b' => [6.050, 50.492],
            'line' => [[6.040, 50.490], [6.045, 50.491], [6.050, 50.492]],
        ];
    }

    public function testASurfaceStretchBecomesAnASubmission(): void
    {
        // A start/END pair plus the ridden line between them is the one way
        // letter A is reachable from Scout.
        $client = static::createClient();
        $this->login($client, 'stretch');

        $this->post($client, [
            'tag' => 'surface', 'letter' => 'A', 'lat' => 50.490, 'lng' => 6.040,
            'observedAt' => '2026-08-15T10:00:00Z',
            'details' => ['name' => 'Kwelderweg'],
            'osmSurface' => 'gravel',
            'segment' => json_encode(self::stretchGeometry(), \JSON_THROW_ON_ERROR),
        ]);

        self::assertResponseIsSuccessful();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $submission = $em->getRepository(Submission::class)->findOneBy(['title' => 'Kwelderweg']);
        self::assertNotNull($submission, 'a stretch lands in the ordinary queue');
        self::assertSame('A', $submission->getLetter());

        /** @var Item $item */
        $item = $em->getRepository(Item::class)->find($submission->getItemId());
        $attrs = $item->getAttributes();
        // The excerpt survived decodeSegment: endpoints and the ridden line.
        self::assertSame([6.040, 50.490], $attrs['segment']['a'] ?? null);
        self::assertSame([6.050, 50.492], $attrs['segment']['b'] ?? null);
        self::assertCount(3, $attrs['segment']['line'] ?? []);
        // The device's OSM value became the declarable label...
        self::assertSame('Gravel', $attrs['surface'] ?? null);
        // ...and the raw OSM-side fact is kept verbatim for the day this data
        // goes back to OSM (owner, 2026-08-18).
        self::assertSame('gravel', $submission->getPayload()['osmSurface'] ?? null);
    }

    public function testAnExplicitSurfaceChoiceOutranksTheDevice(): void
    {
        $client = static::createClient();
        $this->login($client, 'stretch-choice');

        $this->post($client, [
            'tag' => 'surface', 'letter' => 'A', 'lat' => 50.490, 'lng' => 6.040,
            'details' => ['name' => 'Slaperdijk', 'surface' => 'Compacted'],
            'osmSurface' => 'gravel',
            'segment' => json_encode(self::stretchGeometry(), \JSON_THROW_ON_ERROR),
        ]);

        self::assertResponseIsSuccessful();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $submission = $em->getRepository(Submission::class)->findOneBy(['title' => 'Slaperdijk']);
        self::assertNotNull($submission);
        /** @var Item $item */
        $item = $em->getRepository(Item::class)->find($submission->getItemId());
        self::assertSame('Compacted', $item->getAttributes()['surface'] ?? null, 'the rider corrected the device; their word wins');
    }

    public function testASurfaceStretchWithoutTheLineIsRefused(): void
    {
        $client = static::createClient();
        $this->login($client, 'stretch-noline');

        $this->post($client, [
            'tag' => 'surface', 'letter' => 'A', 'lat' => 50.490, 'lng' => 6.040,
            'details' => ['name' => 'Nowhere'],
        ]);

        self::assertResponseStatusCodeSame(422);
        /** @var array{error: string} $body */
        $body = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame('segment_required', $body['error']);
    }

    public function testAnOtherTagAutoFilesAsANotice(): void
    {
        /* 'Other' asks for words, not a category (owner, 2026-08-18): no
           letter arrives, the server files it as an E notice with hazardType
           Other, and the curator's read of the description decides. */
        $client = static::createClient();
        $this->login($client, 'other-note');

        $this->post($client, [
            'tag' => 'other', 'letter' => '', 'lat' => 50.49, 'lng' => 6.04,
            'details' => ['name' => 'Loose planks on the small bridge'],
        ]);

        self::assertResponseIsSuccessful();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $submission = $em->getRepository(Submission::class)->findOneBy(['title' => 'Loose planks on the small bridge']);
        self::assertNotNull($submission);
        self::assertSame('E', $submission->getLetter());
        /** @var Item $item */
        $item = $em->getRepository(Item::class)->find($submission->getItemId());
        self::assertSame('Other', $item->getAttributes()['hazardType'] ?? null);
    }

    public function testAPointTagMayNotCarryASegment(): void
    {
        // The other direction of the same fence: a point letter shipping a
        // line would be an open geometry channel.
        $client = static::createClient();
        $this->login($client, 'point-line');

        $this->post($client, [
            'tag' => 'resupply', 'letter' => 'B', 'lat' => 50.49, 'lng' => 6.04,
            'details' => ['name' => 'Fontaine'],
            'segment' => json_encode(self::stretchGeometry(), \JSON_THROW_ON_ERROR),
        ]);

        self::assertResponseStatusCodeSame(400);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function trackKeys(): iterable
    {
        yield 'a track' => ['track'];
        yield 'a polyline' => ['polyline'];
        yield 'raw records' => ['records'];
        yield 'the file itself' => ['fit'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('trackKeys')]
    public function testAPayloadCarryingATraceIsRefusedRatherThanIgnored(string $key): void
    {
        /* This is the promise, in code. `/scout` and `/privacy` tell riders the
           route is read in their own browser and never uploaded; an endpoint
           that quietly ignored an unexpected field would let a future client
           change start sending traces with nobody noticing for a year. */
        $client = static::createClient();
        $this->login($client, 'guard'.$key);

        $this->post($client, [
            'tag' => 'notice', 'letter' => 'E', 'lat' => 50.5, 'lng' => 6.05,
            'details' => ['name' => 'Bad corner'],
            $key => [[6.0, 50.4], [6.1, 50.5]],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('track_not_accepted', (string) $client->getResponse()->getContent());
        self::assertSame(0, static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Submission::class)->count(['title' => 'Bad corner']));
    }

    public function testAMisTappedTagCanBeReFiledAsAnythingElse(): void
    {
        /* A mis-tap at 30 km/h is the normal case, not the exception — six
           tiles on a bike computer, and the rider is riding. Whatever they meant
           they know at home, so review must let them move a tag ANYWHERE, not
           only within the type they hit by accident (owner 2026-08-12: "I now
           can't change from scenic view to another category").

           The sub-menu still decides what is offered FIRST. It never decides
           what is allowed. */
        $client = static::createClient();
        $this->login($client, 'letter');

        $this->post($client, [
            'tag' => 'scenery', 'letter' => 'B', 'lat' => 50.5, 'lng' => 6.05,
            'details' => ['name' => 'Actually a fountain'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame('B', static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Submission::class)->findOneBy(['title' => 'Actually a fountain'])->getLetter());
    }

    public function testTheOfferLeadsWithWhatTheSubmenuSaidAndStillListsTheRest(): void
    {
        // Best first, everything after: the narrowing is guidance, and the
        // guidance must not become a cage.
        $offer = ScoutTag::offerFor('scenery', 2);
        self::assertSame('Q', $offer[0], 'SCENERY · HISTORY leads with history & culture');
        self::assertContains('B', $offer, 'and a mis-tap can still become water & food');
        self::assertNotContains('A', $offer, 'road surface is not reachable from a single point');
    }

    public function testAnUnnamedTagIsRefused(): void
    {
        $client = static::createClient();
        $this->login($client, 'noname');

        $this->post($client, [
            'tag' => 'notice', 'letter' => 'E', 'lat' => 50.5, 'lng' => 6.05,
            'details' => ['name' => '   '],
        ]);

        self::assertResponseStatusCodeSame(400);
    }

    public function testAnonymousRidersCannotSubmitTags(): void
    {
        $client = static::createClient();
        $this->post($client, [
            'tag' => 'notice', 'letter' => 'E', 'lat' => 50.5, 'lng' => 6.05,
            'details' => ['name' => 'Anonymous'],
        ]);

        self::assertResponseRedirects();
    }

    public function testEveryTagTypeResolvesToLettersThatExist(): void
    {
        foreach (ScoutTag::TYPES as $type) {
            $letters = ScoutTag::lettersFor($type);
            self::assertNotEmpty($letters, "{$type} must resolve somewhere");
            foreach ($letters as $letter) {
                self::assertNotNull(ScoutTag::itemTypeFor($letter), "{$type} → {$letter}");
            }
        }
    }

    public function testAPhotoTravelsWithTheTag(): void
    {
        // A camera without GPS cannot say where a picture was taken; the tag
        // can. An unknown media id must fail the whole submission rather than
        // land a half-attached contribution.
        $client = static::createClient();
        $this->login($client, 'photo');

        $this->post($client, [
            'tag' => 'scenery', 'letter' => 'P', 'lat' => 52.0, 'lng' => 4.0,
            'details' => ['name' => 'Waterkering', 'type' => 'viewpoint'],
            'mediaIds' => '00000000-0000-4000-8000-000000000000',
        ]);

        self::assertResponseStatusCodeSame(422, 'an id that claims nothing is refused');
        self::assertSame(0, static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Submission::class)->count(['title' => 'Waterkering']));
    }

    public function testASurfaceTapAloneIsStillRefusedAsAPoint(): void
    {
        /* A · road surface is SEGMENT-located. A single tapped point minted as
           an A item would get Point geometry — which
           CatalogProvider::surfaceSegments() skips by design: a contribution
           that succeeds, tells the rider so, and then never appears anywhere.
           A is reachable from Scout, but ONLY with
           the segment excerpt — this guard is what keeps the old failure mode
           impossible. */
        $client = static::createClient();
        $this->login($client, 'osmsurface');

        $this->post($client, [
            'tag' => 'surface', 'letter' => 'A', 'lat' => 52.0, 'lng' => 4.0,
            'details' => ['name' => 'Cobbled stretch'],
            'osmSurface' => 'cobblestone',
        ]);

        self::assertResponseStatusCodeSame(422, 'A without the ridden line is refused');
        /** @var array{error: string} $body */
        $body = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame('segment_required', $body['error']);
        self::assertSame(0, static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Submission::class)->count(['title' => 'Cobbled stretch']));
    }

    public function testTheDevicesSurfaceWordStillTranslatesForThePointLetters(): void
    {
        // The vocabulary mapping is not going anywhere — it is what a surface
        // stretch will use the moment segments are wired.
        self::assertSame('Sett — pavé', SurfaceVocabulary::fromOsmValue('cobblestone'));
        self::assertSame('Gravel', SurfaceVocabulary::fromOsmValue('gravel'));
        self::assertNull(SurfaceVocabulary::fromOsmValue('moon_dust'), 'no guess');
    }

    public function testASceneryTagAboutHistoryBecomesHistoryAndCulture(): void
    {
        // The device's submenu says which kind of view it was, and HISTORY is
        // letter Q — not the scenic-views letter the tag type alone implies.
        // Offering only P made the rider re-file their own answer.
        self::assertSame(['Q'], ScoutTag::lettersFor('scenery', 2));
        self::assertSame(['P'], ScoutTag::lettersFor('scenery', 4), 'a VIEW is a scenic view');
        self::assertSame(['D'], ScoutTag::lettersFor('resupply', 3), 'REPAIR is a bike service');
        self::assertSame(['B'], ScoutTag::lettersFor('resupply', 1), 'WATER is water & food');
    }

    public function testAClosureArrivesKnowingItsOwnDuration(): void
    {
        // CLOSED FOR? WEEKS is the whole reason the map can retire a closure by
        // itself; asking the rider to pick it again at home would be asking
        // them to remember what they already answered on the road.
        $client = static::createClient();
        $this->login($client, 'closure');

        $this->post($client, [
            'tag' => 'closure', 'letter' => 'E', 'detail' => 3,
            'lat' => 52.0, 'lng' => 4.0,
            'details' => ['name' => 'Dijk dicht'],
        ]);

        self::assertResponseIsSuccessful();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $submission = $em->getRepository(Submission::class)->findOneBy(['title' => 'Dijk dicht']);
        /** @var Item $item */
        $item = $em->getRepository(Item::class)->find($submission->getItemId());
        self::assertSame('Road closed', $item->getAttributes()['hazardType'] ?? null);
        self::assertSame('Weeks', $item->getAttributes()['closedFor'] ?? null);
    }

    public function testANoticeCarriesTheHazardTheRiderPicked(): void
    {
        $client = static::createClient();
        $this->login($client, 'potholes');

        $this->post($client, [
            'tag' => 'notice', 'letter' => 'E', 'detail' => 1,
            'lat' => 52.0, 'lng' => 4.0,
            'details' => ['name' => 'Gatenweg'],
        ]);

        self::assertResponseIsSuccessful();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $submission = $em->getRepository(Submission::class)->findOneBy(['title' => 'Gatenweg']);
        /** @var Item $item */
        $item = $em->getRepository(Item::class)->find($submission->getItemId());
        self::assertSame('Potholes', $item->getAttributes()['hazardType'] ?? null);
    }

    public function testTheSubmissionKeepsTheRawScoutPick(): void
    {
        // The Type is a lossy reading of the pick: VIEW becomes "Viewpoint /
        // high point", which is two OSM tags. The raw pick is kept so a later
        // mapping can give every sent tag its exact OSM kind.
        $client = static::createClient();
        $this->login($client, 'rawpick');

        $this->post($client, [
            'tag' => 'scenery', 'letter' => 'Q', 'detail' => 5,
            'lat' => 52.0, 'lng' => 4.0,
            'details' => ['name' => 'Raw pick kept', 'type' => 'manor'],
        ]);
        $this->post($client, [
            'tag' => 'other', 'letter' => 'P',
            'lat' => 52.001, 'lng' => 4.001,
            'details' => ['name' => 'No pick at all', 'type' => 'viewpoint'],
        ]);

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $kept = $em->getRepository(Submission::class)->findOneBy(['title' => 'Raw pick kept']);
        self::assertSame(['tag' => 'scenery', 'detail' => 5], $kept->getPayload()['scoutPick'] ?? null);
        $bare = $em->getRepository(Submission::class)->findOneBy(['title' => 'No pick at all']);
        self::assertSame(['tag' => 'other', 'detail' => null], $bare->getPayload()['scoutPick'] ?? null);
    }

    public function testASubmenuAnswerNeverFollowsATagToAnotherLetter(): void
    {
        // Re-filing is allowed; carrying the old answer along is not.
        // `hazardType` does not exist on P, and the submission would be refused
        // for something the rider never said.
        $client = static::createClient();
        $this->login($client, 'refiled');

        $this->post($client, [
            'tag' => 'notice', 'letter' => 'P', 'detail' => 1,
            'lat' => 52.0, 'lng' => 4.0,
            'details' => ['name' => 'Refiled as a view', 'type' => 'viewpoint'],
        ]);

        self::assertResponseIsSuccessful();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $submission = $em->getRepository(Submission::class)->findOneBy(['title' => 'Refiled as a view']);
        self::assertSame('P', $submission->getLetter());
        /** @var Item $item */
        $item = $em->getRepository(Item::class)->find($submission->getItemId());
        self::assertArrayNotHasKey('hazardType', $item->getAttributes());
    }

    public function testABroadSceneryPickNeedsTheKindTheRiderSaw(): void
    {
        // ARCHITECT is no OSM tag: a castle and a manor are. The rider was
        // there, so the review asks which one before the tag is sent
        // (docs/specs/osm-data-architecture.md §5a).
        $client = static::createClient();
        $this->login($client, 'arch');

        $this->post($client, [
            'tag' => 'scenery', 'letter' => 'Q', 'detail' => 5,
            'lat' => 50.8949, 'lng' => 4.3415,
            'details' => ['name' => 'Kasteel zonder soort'],
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('kind_required', json_decode((string) $client->getResponse()->getContent(), true)['error'] ?? null);

        $this->post($client, [
            'tag' => 'scenery', 'letter' => 'Q', 'detail' => 5,
            'lat' => 50.8949, 'lng' => 4.3415,
            'details' => ['name' => 'Kasteel met soort', 'type' => 'Architecture'],
        ]);
        self::assertResponseStatusCodeSame(422, 'an old broad label is no kind');

        $this->post($client, [
            'tag' => 'scenery', 'letter' => 'Q', 'detail' => 5,
            'lat' => 50.8949, 'lng' => 4.3415,
            'details' => ['name' => 'Kasteel van Gaasbeek', 'type' => 'castle'],
        ]);
        self::assertResponseIsSuccessful();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $submission = $em->getRepository(Submission::class)->findOneBy(['title' => 'Kasteel van Gaasbeek']);
        self::assertSame('Q', $submission->getLetter());
        /** @var Item $item */
        $item = $em->getRepository(Item::class)->find($submission->getItemId());
        self::assertSame('castle', $item->getAttributes()['type'] ?? null);
    }

    public function testASceneryViewFillsTheTypeOnScenicViews(): void
    {
        $client = static::createClient();
        $this->login($client, 'view');

        $this->post($client, [
            'tag' => 'scenery', 'letter' => 'P', 'detail' => 4,
            'lat' => 50.5, 'lng' => 6.0,
            'details' => ['name' => 'Over the Ardennes'],
        ]);

        self::assertResponseIsSuccessful();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $submission = $em->getRepository(Submission::class)->findOneBy(['title' => 'Over the Ardennes']);
        /** @var Item $item */
        $item = $em->getRepository(Item::class)->find($submission->getItemId());
        self::assertSame('viewpoint', $item->getAttributes()['type'] ?? null);
    }

    public function testAViewRefiledToAnotherLetterCarriesTheRidersKind(): void
    {
        // VIEW fills `viewpoint` on P only: on Q the rider names the kind.
        $client = static::createClient();
        $this->login($client, 'viewrefiled');

        $this->post($client, [
            'tag' => 'scenery', 'letter' => 'Q', 'detail' => 4,
            'lat' => 50.5, 'lng' => 6.0,
            'details' => ['name' => 'Refiled tower', 'type' => 'ruins'],
        ]);

        self::assertResponseIsSuccessful();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $submission = $em->getRepository(Submission::class)->findOneBy(['title' => 'Refiled tower']);
        self::assertSame('Q', $submission->getLetter());
        /** @var Item $item */
        $item = $em->getRepository(Item::class)->find($submission->getItemId());
        self::assertSame('ruins', $item->getAttributes()['type'] ?? null);
    }

    public function testEveryScenerySubmenuPickHasOneHomeAndItsKindsExistThere(): void
    {
        // The two Type lists and the Scout picker must not drift apart.
        $registry = static::getContainer()->get(CatalogFormRegistry::class);
        foreach ([1, 2, 3, 4, 5, 7] as $detail) {
            $home = ScoutTag::lettersFor('scenery', $detail);
            self::assertCount(1, $home, "SCENERY pick $detail has one home");
            $options = [];
            foreach ($registry->for(ScoutTag::itemTypeFor($home[0]))->all() as $field) {
                if ('type' === $field->name) {
                    $options = $field->choices;
                }
            }
            $kinds = ScoutTag::kindsFor('scenery', $detail);
            self::assertNotSame([], $kinds, "SCENERY pick $detail offers kinds");
            foreach ($kinds as $kind) {
                self::assertContains($kind, $options, "$kind is a Type on $home[0]");
            }
        }
        self::assertSame(['type' => 'viewpoint'], ScoutTag::fieldsFor('scenery', 4), 'VIEW is one kind, so it is filled');
        self::assertSame([], ScoutTag::fieldsFor('scenery', 1), 'NATURE is many kinds: the rider picks');
        self::assertSame('nature', ScoutTag::kindsFor('scenery', 1)[0], 'a forest or a valley comes first');
        self::assertSame(['type' => 'road'], ScoutTag::fieldsFor('scenery', 7), 'ROAD is one kind, so it is filled');
        self::assertSame(['P'], ScoutTag::lettersFor('scenery', 7));
        self::assertSame('architecture', ScoutTag::kindsFor('scenery', 5)[0]);
        self::assertSame([], ScoutTag::fieldsFor('scenery', 6), 'UNKNOWN fills nothing');
    }
}
