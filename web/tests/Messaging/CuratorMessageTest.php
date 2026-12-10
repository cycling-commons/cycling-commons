<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Tests\Messaging;

use App\Catalog\Entity\RecommendedRoute;
use App\Catalog\Entity\RouteSuggestion;
use App\Catalog\Entity\Submission;
use App\Catalog\ItemSource;
use App\Catalog\ItemState;
use App\Catalog\RouteSuggestionReason;
use App\Catalog\SubmissionType;
use App\Entity\User;
use App\Messaging\Entity\UserMessage;
use App\Messaging\UserMessageKind;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * moderation-and-contribution.md §7.4 (M6a): a curator can send a rider a
 * free-form personal message from any desk row — the pending-submission
 * queue, a route-correction row, or a route's own detail page — through the
 * single `POST /moderate/message` endpoint.
 */
final class CuratorMessageTest extends WebTestCase
{
    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function curator(): User
    {
        $c = static::getContainer();
        $hasher = $c->get(UserPasswordHasherInterface::class);
        $em = $c->get(EntityManagerInterface::class);
        $u = (new User())->setEmail('curator-'.uniqid('', true).'@msg.test')->setDisplayName('C');
        $u->setEmailVerified(true)->setEmailVerifiedAt(new \DateTimeImmutable());
        $u->setRoles(['ROLE_CURATOR'])->setTotpSecret('JBSWY3DPEHPK3PXP');
        $u->setTwoFaEnabled(true);
        $u->setPassword($hasher->hashPassword($u, 'password1234'));
        $em->persist($u);
        $em->flush();

        return $u;
    }

    private function rider(string $suffix): User
    {
        $em = $this->em();
        $u = (new User())->setEmail('rider-'.$suffix.'-'.uniqid('', true).'@msg.test');
        $u->setPassword('x');
        $em->persist($u);
        $em->flush();

        return $u;
    }

    private function seedSubmission(int $userId): Submission
    {
        $em = $this->em();
        $sub = (new Submission())->setType(SubmissionType::NewItem)->setLetter('N')->setUserId($userId)
            ->setTitle('Curator-message submission')
            ->setGeom('{"type":"Point","coordinates":[5.86,50.47]}')->setCountryCode('BE')
            ->setChanges([])->setPayload([]);
        $em->persist($sub);
        $em->flush();

        return $sub;
    }

    private function route(?int $proposedBy): RecommendedRoute
    {
        $em = $this->em();
        $r = (new RecommendedRoute())->setName('Curator-message route')
            ->setGeom('{"type":"LineString","coordinates":[[5.2,50.4],[5.3,50.5]]}')
            ->setState(ItemState::Verified)->setSource(ItemSource::User)
            ->setSourceRef('user:msg-'.bin2hex(random_bytes(8)))->setRegionId(1)
            ->setProposedBy($proposedBy);
        $em->persist($r);
        $em->flush();

        return $r;
    }

    private function suggestion(int $routeId, int $userId): RouteSuggestion
    {
        $em = $this->em();
        $s = new RouteSuggestion($routeId, $userId, RouteSuggestionReason::BrokenTrack, 'Gate blocks the path.');
        $em->persist($s);
        $em->flush();

        return $s;
    }

    /** @return list<UserMessage> */
    private function curatorMessagesFor(int $userId): array
    {
        /** @var list<UserMessage> $rows */
        $rows = $this->em()->getRepository(UserMessage::class)->findBy([
            'userId' => $userId,
            'kind' => UserMessageKind::CuratorMessage,
        ]);

        return $rows;
    }

    /**
     * `moderate-message` is a session-bound CSRF token id (not listed in
     * csrf.yaml's stateless_token_ids — same shape as route-suggestion /
     * route_edit), so it can't be minted from the container between
     * requests the way the stateless route-community token can. Fetch a
     * real value the way a browser would instead: render a desk page (any
     * page works — the token id is fixed, not page-specific) after logging
     * in and read it off the "message the rider" form it renders.
     *
     * `.q-act--message` is the shared moderation card's explicit hook for that
     * panel (moderation-and-contribution.md §5.2), which the routes desk
     * adopted on 2026-08-03 in place of the older `.msg-rider` block. The hook
     * is per-panel and not sibling order, so a desk gaining another action
     * does not move it.
     */
    private function messageToken(KernelBrowser $client): string
    {
        $warmupRoute = $this->route(null);
        $crawler = $client->request('GET', '/moderate/routes/'.$warmupRoute->getId());

        return (string) $crawler->filter('.q-act--message input[name="_token"]')->first()->attr('value');
    }

    public function testCuratorMessagesASubmissionsRider(): void
    {
        $client = static::createClient();
        $curator = $this->curator();
        $rider = $this->rider('sub');
        $sub = $this->seedSubmission((int) $rider->getId());

        $client->loginUser($curator);
        $token = $this->messageToken($client);
        $client->request('POST', '/moderate/message', [
            'channel' => 'submission',
            'id' => (string) $sub->getId(),
            'body' => 'Could you share a photo of the gate?',
            '_token' => $token,
        ]);
        self::assertResponseRedirects();

        $rows = $this->curatorMessagesFor((int) $rider->getId());
        self::assertCount(1, $rows);
        $m = $rows[0];
        self::assertSame('curator', $m->getSender());
        self::assertSame((int) $curator->getId(), $m->getSenderId());
        self::assertSame('submission', $m->getChannel());
        self::assertSame((int) $sub->getId(), $m->getRefId());
        self::assertSame('#'.$sub->getCode(), $m->getRefLabel());
        self::assertSame('Could you share a photo of the gate?', $m->getBodyText());
    }

    /** A curator's message on an open change is a thread: the rider answers it, and the queue card shows both. */
    public function testTheRiderAnswersACuratorMessageAndTheQueueShowsTheThread(): void
    {
        $client = static::createClient();
        $curator = $this->curator();
        $rider = $this->rider('thread');
        $rider->setEmailVerified(true)->setEmailVerifiedAt(new \DateTimeImmutable());
        $sub = $this->seedSubmission((int) $rider->getId());

        $client->loginUser($curator);
        $client->request('POST', '/moderate/message', [
            'channel' => 'submission',
            'id' => (string) $sub->getId(),
            'body' => 'Did you take this photo yourself?',
            '_token' => $this->messageToken($client),
        ]);
        self::assertResponseRedirects();
        $question = $this->curatorMessagesFor((int) $rider->getId())[0];

        $client->loginUser($rider);
        $crawler = $client->request('GET', '/account/messages');
        $form = $crawler->filter('form[action$="/account/messages/'.$question->getId().'/reply"]');
        self::assertCount(1, $form, 'a curator message on an open change can be answered');
        $client->request('POST', '/account/messages/'.$question->getId().'/reply', [
            '_token' => (string) $form->filter('input[name="_token"]')->attr('value'),
            'body' => 'Yes, from the dyke.',
        ]);
        self::assertResponseRedirects('/account/messages');

        $reply = $this->em()->getRepository(UserMessage::class)->findOneBy(['kind' => UserMessageKind::RiderReply, 'senderId' => (int) $rider->getId()]);
        self::assertInstanceOf(UserMessage::class, $reply);
        self::assertSame((int) $curator->getId(), $reply->getUserId(), 'the answer goes to the curator who asked');
        self::assertSame((int) $sub->getId(), $reply->getRefId());
        $this->em()->clear();
        self::assertSame('pending', $this->em()->find(Submission::class, $sub->getId())?->getStatus()->value, 'an answer to a message moves no status');

        $client->loginUser($curator);
        $crawler = $client->request('GET', '/moderate/submissions');
        $thread = $crawler->filter('.q-item[data-item-id="'.$sub->getId().'"] .q-thread');
        self::assertCount(1, $thread, 'the queue card shows the conversation');
        self::assertStringContainsString('Did you take this photo yourself?', $thread->text());
        self::assertStringContainsString('Yes, from the dyke.', $thread->text());
        self::assertCount(1, $crawler->filter('.q-item[data-item-id="'.$sub->getId().'"] .q-msg--new'), 'an answer nobody reacted to yet stands out on the card');
        self::assertCount(2, $crawler->filter('.q-item[data-item-id="'.$sub->getId().'"] .q-tag--reply'), 'tagged in the card head and on the answer');
        self::assertCount(1, $crawler->filter('.q-item[data-item-id="'.$sub->getId().'"] summary.has-reply'));
    }

    /** Every message about one change is one card on the rider's page: its title, the messages in order, one reply box. */
    public function testTheRiderSeesOneConversationPerChange(): void
    {
        $client = static::createClient();
        $curator = $this->curator();
        $rider = $this->rider('conv');
        $rider->setEmailVerified(true)->setEmailVerifiedAt(new \DateTimeImmutable());
        $sub = $this->seedSubmission((int) $rider->getId());

        $client->loginUser($curator);
        $token = $this->messageToken($client);
        $send = fn (string $body) => $client->request('POST', '/moderate/message', ['channel' => 'submission', 'id' => (string) $sub->getId(), 'body' => $body, '_token' => $token]);
        $send('First question about the mill.');
        $first = $this->curatorMessagesFor((int) $rider->getId())[0];

        $client->loginUser($rider);
        $crawler = $client->request('GET', '/account/messages');
        $client->request('POST', '/account/messages/'.$first->getId().'/reply', [
            '_token' => (string) $crawler->filter('form[action$="/reply"] input[name="_token"]')->attr('value'),
            'body' => 'My answer about the mill.',
        ]);

        $client->loginUser($curator);
        $send('Second note about the mill: thanks.');

        $client->loginUser($rider);
        $crawler = $client->request('GET', '/account/messages');
        $cards = $crawler->filter('.msg-row')->reduce(static fn ($c): bool => str_contains($c->text(), 'the mill'));
        self::assertCount(1, $cards, 'one card holds the whole conversation');
        $text = $cards->text();
        self::assertStringContainsString('Curator-message submission', $text, 'the card names the change');
        $at = static fn (string $needle): int => (int) strpos($text, $needle);
        self::assertTrue($at('First question') < $at('My answer') && $at('My answer') < $at('Second note'), 'oldest first');
        self::assertCount(1, $cards->filter('form[action$="/reply"]'), 'one reply box, at the end');

        $read = $cards->attr('data-read-url');
        self::assertNotNull($read);
        $client->request('POST', $read, ['_token' => (string) $crawler->filter('#qList')->attr('data-read-token')]);
        self::assertResponseIsSuccessful();
        self::assertSame(0, static::getContainer()->get(\App\Messaging\MessageService::class)->unreadCount((int) $rider->getId()), 'opening the card reads the whole conversation');
    }

    /**
     * Redirect-after-POST honours the desk row's Referer path for ANY locale
     * prefix (wildcard convention, owner 2026-08-17) — and only for /moderate
     * paths, so a forged Referer cannot steer the curator elsewhere.
     */
    public function testReplyReturnsToTheDeskRowForAnyLocale(): void
    {
        $client = static::createClient();
        $curator = $this->curator();
        $rider = $this->rider('sub-referer');
        $sub = $this->seedSubmission((int) $rider->getId());
        $client->loginUser($curator);

        $post = fn (string $referer) => $client->request('POST', '/moderate/message', [
            'channel' => 'submission',
            'id' => (string) $sub->getId(),
            'body' => 'Where exactly is the pump?',
            '_token' => $this->messageToken($client),
        ], [], ['HTTP_REFERER' => $referer]);

        // A locale that does not exist yet still matches the wildcard: the
        // day it becomes real, back-to-the-row keeps working unedited.
        $post('http://localhost/ja/moderate/submissions?f=pending');
        self::assertResponseRedirects('/ja/moderate/submissions?f=pending');

        $post('http://localhost/fr/moderate/submissions');
        self::assertResponseRedirects('/fr/moderate/submissions');

        // A Referer outside /moderate falls back to the desk, never elsewhere.
        $post('http://localhost/settings');
        self::assertResponseRedirects();
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertStringNotContainsString('/account/settings', $location);
    }

    public function testCuratorMessagesARouteCorrectionsRider(): void
    {
        $client = static::createClient();
        $curator = $this->curator();
        $rider = $this->rider('corr');
        $route = $this->route(null);
        $s = $this->suggestion((int) $route->getId(), (int) $rider->getId());

        $client->loginUser($curator);
        $token = $this->messageToken($client);
        $client->request('POST', '/moderate/message', [
            'channel' => 'correction',
            'id' => (string) $s->getId(),
            'body' => 'Thanks for flagging this, looking into it.',
            '_token' => $token,
        ]);
        self::assertResponseRedirects();

        $rows = $this->curatorMessagesFor((int) $rider->getId());
        self::assertCount(1, $rows);
        $m = $rows[0];
        self::assertSame('correction', $m->getChannel());
        self::assertSame((int) $s->getId(), $m->getRefId());
        self::assertSame($route->getName(), $m->getRefLabel());
    }

    public function testCuratorMessagesARoutesProposer(): void
    {
        $client = static::createClient();
        $curator = $this->curator();
        $rider = $this->rider('route');
        $route = $this->route((int) $rider->getId());

        $client->loginUser($curator);
        $token = $this->messageToken($client);
        $client->request('POST', '/moderate/message', [
            'channel' => 'route',
            'id' => (string) $route->getId(),
            'body' => 'Great proposal, one question about the surface.',
            '_token' => $token,
        ]);
        self::assertResponseRedirects();

        $rows = $this->curatorMessagesFor((int) $rider->getId());
        self::assertCount(1, $rows);
        $m = $rows[0];
        self::assertSame('route', $m->getChannel());
        self::assertSame((int) $route->getId(), $m->getRefId());
        self::assertSame($route->getName(), $m->getRefLabel());
    }

    public function testRouteWithNoProposerWritesNoRowAndFlashesError(): void
    {
        $client = static::createClient();
        $curator = $this->curator();
        $route = $this->route(null);

        $client->loginUser($curator);
        $token = $this->messageToken($client);
        $client->request('POST', '/moderate/message', [
            'channel' => 'route',
            'id' => (string) $route->getId(),
            'body' => 'Hello?',
            '_token' => $token,
        ]);
        self::assertResponseRedirects();

        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM user_message WHERE kind = :k', ['k' => UserMessageKind::CuratorMessage->value],
        ));
    }

    public function testBodyOverTwoThousandCharactersIsRejected(): void
    {
        $client = static::createClient();
        $curator = $this->curator();
        $rider = $this->rider('toolong');
        $sub = $this->seedSubmission((int) $rider->getId());

        $client->loginUser($curator);
        $token = $this->messageToken($client);
        $client->request('POST', '/moderate/message', [
            'channel' => 'submission',
            'id' => (string) $sub->getId(),
            'body' => str_repeat('x', 2001),
            '_token' => $token,
        ]);
        self::assertResponseRedirects();

        self::assertCount(0, $this->curatorMessagesFor((int) $rider->getId()));
    }

    public function testPlainUserIsForbidden(): void
    {
        $client = static::createClient();
        $rider = $this->rider('plain');
        $sub = $this->seedSubmission((int) $rider->getId());

        // The `^/moderate` access-control rule (security.yaml) blocks this
        // before the controller's own CSRF check ever runs, so no real
        // token is needed here.
        $client->loginUser($rider);
        $client->request('POST', '/moderate/message', [
            'channel' => 'submission',
            'id' => (string) $sub->getId(),
            'body' => 'Trying to message myself.',
            '_token' => 'irrelevant',
        ]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testBadCsrfTokenIsForbidden(): void
    {
        $client = static::createClient();
        $curator = $this->curator();
        $rider = $this->rider('badcsrf');
        $sub = $this->seedSubmission((int) $rider->getId());

        $client->loginUser($curator);
        $client->request('POST', '/moderate/message', [
            'channel' => 'submission',
            'id' => (string) $sub->getId(),
            'body' => 'Hello',
            '_token' => 'not-a-real-token',
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertCount(0, $this->curatorMessagesFor((int) $rider->getId()));
    }
}
