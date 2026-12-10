<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Tests\Media;

use App\Catalog\Entity\Item;
use App\Catalog\Entity\Submission;
use App\Catalog\ItemSource;
use App\Catalog\ItemState;
use App\Catalog\SubmissionStatus;
use App\Catalog\SubmissionType;
use App\Entity\User;
use App\Media\Entity\ConsentRecord;
use App\Media\Entity\MediaUpload;
use App\Media\MediaConsent;
use App\Media\MediaDecisionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The way a rider photo's camera faced, set from the edit form: written on the
 * upload row and on the place's gallery entry, by the uploader or a curator in
 * their areas only. The edit form shows the photos waiting with the rider's
 * own change.
 *
 * @see docs/specs/photo-uploads.md §5e
 */
final class PhotoBearingTest extends WebTestCase
{
    private function tokenFor(KernelBrowser $client): string
    {
        $client->request('GET', '/media/token');
        self::assertResponseIsSuccessful();
        /** @var array{token?: string} $data */
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return (string) ($data['token'] ?? '');
    }

    private function user(EntityManagerInterface $em, string $email): User
    {
        $user = (new User())->setEmail($email);
        $user->setPassword('x');
        $user->setDisplayName($email);
        $em->persist($user);

        return $user;
    }

    private function photo(EntityManagerInterface $em, User $owner): MediaUpload
    {
        $consent = new ConsentRecord(Uuid::v4(), (int) $owner->getId(), MediaConsent::KIND, MediaConsent::VERSION, MediaConsent::hash('x'));
        $em->persist($consent);
        $upload = new MediaUpload(Uuid::v4(), (int) $owner->getId(), $consent->getId(), 'EU', 1200, 900, 4242, bucket: 'test-bucket-eu-01');
        $em->persist($upload);
        $upload->release(MediaUpload::mintRevision(), 1200, 900, 4242, null);

        return $upload;
    }

    public function testTheUploaderSetsAndClearsTheDirectionOnRowAndGallery(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $owner = $this->user($em, 'bearing-owner@example.test');
        $item = (new Item())->setLetter('P')->setName('Dyke view')
            ->setGeom('{"type":"Point","coordinates":[5.02,52.84]}')->setCountryCode('NL')
            ->setSourceRef('bearing-test')->setSource(ItemSource::User)->setState(ItemState::Verified);
        $em->persist($item);
        $em->flush();
        $upload = $this->photo($em, $owner);
        $upload->approve($item->getId());
        $em->flush();
        $item->setAttributes(['photos' => [static::getContainer()->get(MediaDecisionService::class)->describe($upload)]]);
        $em->flush();

        $client->loginUser($owner);
        $token = $this->tokenFor($client);
        $url = '/media/photos/'.$upload->getId()->toRfc4122().'/bearing';

        $client->request('POST', $url, ['_token' => $token, 'bearing' => '270']);
        self::assertResponseIsSuccessful();
        $em->clear();
        $fresh = $em->find(MediaUpload::class, $upload->getId());
        $freshItem = $em->find(Item::class, $item->getId());
        self::assertSame(270, $fresh?->getBearingDeg());
        self::assertSame(270, $freshItem?->getAttributes()['photos'][0]['bearing'] ?? null, 'the map reads the gallery entry');

        $client->request('POST', $url, ['_token' => $token, 'bearing' => '400']);
        self::assertResponseStatusCodeSame(422);

        $client->request('POST', $url, ['_token' => $token, 'bearing' => '']);
        self::assertResponseIsSuccessful();
        $em->clear();
        self::assertNull($em->find(MediaUpload::class, $upload->getId())?->getBearingDeg());
        self::assertArrayNotHasKey('bearing', $em->find(Item::class, $item->getId())?->getAttributes()['photos'][0] ?? []);
    }

    public function testAnotherRiderGetsNotFound(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $owner = $this->user($em, 'bearing-owner-2@example.test');
        $rider = $this->user($em, 'bearing-rider@example.test');
        $em->flush();
        $upload = $this->photo($em, $owner);
        $em->flush();

        $client->loginUser($rider);
        $client->request('POST', '/media/photos/'.$upload->getId()->toRfc4122().'/bearing', ['_token' => $this->tokenFor($client), 'bearing' => '90']);
        self::assertResponseStatusCodeSame(404);
        $em->clear();
        self::assertNull($em->find(MediaUpload::class, $upload->getId())?->getBearingDeg());
    }

    public function testTheEditFormShowsThePhotosWaitingWithTheRidersChange(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $owner = $this->user($em, 'bearing-waiting@example.test');
        $em->flush();
        $item = (new Item())->setLetter('P')->setName('Polder at dusk')
            ->setGeom('{"type":"Point","coordinates":[5.03,52.85]}')->setCountryCode('NL')
            ->setSourceRef('bearing-waiting')->setSource(ItemSource::User)->setState(ItemState::Submitted);
        $em->persist($item);
        $em->flush();
        $sub = (new Submission())->setType(SubmissionType::NewItem)->setLetter('P')
            ->setUserId((int) $owner->getId())->setItemId($item->getId())
            ->setStatus(SubmissionStatus::Pending)->setTitle('Polder at dusk')
            ->setGeom('{"type":"Point","coordinates":[5.03,52.85]}')->setCountryCode('NL')
            ->setChanges([])->setPayload([]);
        $em->persist($sub);
        $em->flush();
        $upload = $this->photo($em, $owner);
        $upload->claim((int) $sub->getId());
        $upload->setBearingDeg(45);
        $em->flush();

        $client->loginUser($owner);
        $crawler = $client->request('GET', '/improve?item='.$item->getId().'&type=P');
        self::assertResponseIsSuccessful();

        $id = $upload->getId()->toRfc4122();
        self::assertCount(1, $crawler->filter('#waiting-photos .cur-alt[data-photo="'.$id.'"]'), 'the waiting photo shows on the photos step');
        self::assertCount(1, $crawler->filter('#wz-bearing'));
        self::assertStringContainsString('"id":"'.$id.'"', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('"bearing":45', (string) $client->getResponse()->getContent());
    }

    public function testTheCuratorReviewingANewPlaceSeesAndSetsItsPhotoDirection(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $owner = $this->user($em, 'bearing-review-rider@example.test');
        $curator = $this->user($em, 'bearing-review-curator@example.test');
        $curator->setRoles(['ROLE_CURATOR'])->setTotpSecret('JBSWY3DPEHPK3PXP')->setTwoFaEnabled(true);
        $em->flush();
        $item = (new Item())->setLetter('P')->setName('Dyke at noon')
            ->setGeom('{"type":"Point","coordinates":[5.13,52.67]}')->setCountryCode('NL')
            ->setSourceRef('bearing-review')->setSource(ItemSource::User)->setState(ItemState::Submitted);
        $em->persist($item);
        $em->flush();
        $sub = (new Submission())->setType(SubmissionType::NewItem)->setLetter('P')
            ->setUserId((int) $owner->getId())->setItemId($item->getId())
            ->setStatus(SubmissionStatus::Pending)->setTitle('Dyke at noon')
            ->setGeom('{"type":"Point","coordinates":[5.13,52.67]}')->setCountryCode('NL')
            ->setChanges([])->setPayload([]);
        $em->persist($sub);
        $em->flush();
        $upload = $this->photo($em, $owner);
        $upload->claim((int) $sub->getId());
        $upload->setBearingDeg(186);
        $loose = $this->photo($em, $owner);
        $em->flush();

        $client->loginUser($curator);
        $client->request('GET', '/improve?item='.$item->getId().'&type=P&sub='.$sub->getId());
        self::assertResponseIsSuccessful();
        $page = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('"id":"'.$upload->getId()->toRfc4122().'"', $page, 'the reviewed photo is in the direction list');
        self::assertStringContainsString('"bearing":186', $page);

        $token = $this->tokenFor($client);
        $client->request('POST', '/media/photos/'.$upload->getId()->toRfc4122().'/bearing', ['_token' => $token, 'bearing' => '190']);
        self::assertResponseIsSuccessful();
        $client->request('POST', '/media/photos/'.$loose->getId()->toRfc4122().'/bearing', ['_token' => $token, 'bearing' => '10']);
        self::assertResponseStatusCodeSame(404, 'a photo sent with no change is its uploader\'s alone');
        $em->clear();
        self::assertSame(190, $em->find(MediaUpload::class, $upload->getId())?->getBearingDeg());
    }

    public function testTheAddPlaceFormOffersTheDirection(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $rider = $this->user($em, 'bearing-adder@example.test');
        $em->flush();

        $client->loginUser($rider);
        $crawler = $client->request('GET', '/improve?type=P&mode=add');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#wz-bearing'), 'a new place can set the direction of the photo it adds');
        self::assertStringContainsString('window.CC_BEARING', (string) $client->getResponse()->getContent());
    }
}
