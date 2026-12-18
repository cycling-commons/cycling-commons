<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Tests\Vote;

use App\Entity\User;
use App\Vote\VoteReminder;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;

/**
 * A rider who voted gets one email per round, three days before voting
 * closes, with a link that stops them (route-domain.md §8d).
 */
final class VoteReminderTest extends WebTestCase
{
    /** Spring 2027 (north) closes on 1 March 2027 at midnight UTC. */
    private const string IN_TIME = '2027-02-26T06:00:00+00:00';

    private Connection $db;
    private EntityManagerInterface $em;

    private function boot(): void
    {
        $this->db = static::getContainer()->get(Connection::class);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    private function region(string $slug): int
    {
        $this->db->executeStatement(
            "INSERT INTO region (slug, name, geom, area_km2, country_code, iso_code, admin_level, source, created_at, updated_at)
             VALUES (?, ?, ST_GeomFromText('POLYGON((5 50,5 51,6 51,6 50,5 50))', 4326), 1000, 'XA', ?, 4, 'test', NOW(), NOW())",
            [$slug, 'Reminder Hills', strtoupper(substr($slug, 0, 8))],
        );

        return (int) $this->db->fetchOne('SELECT id FROM region WHERE slug = ?', [$slug]);
    }

    private function voter(string $email, ?string $locale = null, bool $reminders = true): User
    {
        $u = (new User())->setEmail($email)->setPassword('x')->setDisplayName('Rider')->setEmailVerified(true)->setLocale($locale)->setVoteReminders($reminders);
        $this->em->persist($u);
        $this->em->flush();

        return $u;
    }

    private function vote(User $u, int $regionId, string $category, int $subject, int $slot, string $start = '2027-03-01', string $season = 'spring'): void
    {
        $this->db->insert('season_vote', [
            'user_id' => $u->getId(), 'region_id' => $regionId, 'category' => $category, 'subject_id' => $subject,
            'season' => $season, 'round_start' => $start, 'slot' => $slot, 'created_at' => '2027-01-10 10:00:00',
        ]);
    }

    /** @return list<Email> */
    private function mailsTo(string $address): array
    {
        return array_values(array_filter(
            self::getMailerMessages(),
            static fn ($m): bool => $m instanceof Email && str_contains((string) $m->getHeaders()->get('To')?->getBodyAsString(), $address),
        ));
    }

    public function testTheRoundsThatCloseWithinThreeDays(): void
    {
        self::assertSame([], VoteReminder::closingSoon(new \DateTimeImmutable('2027-02-25T23:59:00+00:00')), 'more than three days before');
        self::assertSame(['2027-03-01'], array_map(static fn ($r): string => $r->startDate(), VoteReminder::closingSoon(new \DateTimeImmutable(self::IN_TIME))));
        self::assertSame([], VoteReminder::closingSoon(new \DateTimeImmutable('2027-03-01T00:00:00+00:00')), 'closed is too late');
    }

    public function testEveryVoterIsRemindedOnceInTheirLanguage(): void
    {
        self::bootKernel();
        $this->boot();
        $rid = $this->region('xa-reminder');
        $nl = $this->voter('reminder-nl@example.test', 'nl');
        $this->vote($nl, $rid, 'climbs', 1, 1);
        $this->vote($nl, $rid, 'climbs', 2, 2);
        $this->vote($nl, $rid, 'where-to-sleep', 3, 1);
        $off = $this->voter('reminder-off@example.test', null, false);
        $this->vote($off, $rid, 'climbs', 1, 1);
        $other = $this->voter('reminder-other-round@example.test');
        $this->vote($other, $rid, 'climbs', 1, 1, '2027-06-01', 'summer');
        $reminder = static::getContainer()->get(VoteReminder::class);

        $result = $reminder->remind(new \DateTimeImmutable(self::IN_TIME));

        self::assertSame(0, $result['failed']);
        $mails = $this->mailsTo('reminder-nl@');
        self::assertCount(1, $mails);
        self::assertStringContainsString('Laatste dag om te stemmen: 28 februari 2027', (string) $mails[0]->getSubject());
        $html = (string) $mails[0]->getHtmlBody();
        self::assertStringContainsString('Beklimmingen in Reminder Hills: 2 stemmen', $html);
        self::assertStringContainsString('Waar te slapen in Reminder Hills: 1 stem', $html);
        self::assertStringContainsString('/vote-reminders/stop?u=', $html);
        self::assertCount(0, $this->mailsTo('reminder-off@'), 'a rider who stopped them gets none');
        self::assertCount(0, $this->mailsTo('reminder-other-round@'), 'a vote for a round still far from closing gets none');

        self::assertSame(['sent' => 0, 'failed' => 0], $reminder->remind(new \DateTimeImmutable(self::IN_TIME)), 'a second run mails nobody twice');
    }

    public function testTheStopLinkTurnsThemOff(): void
    {
        $client = static::createClient();
        $this->boot();
        $u = $this->voter('reminder-stop@example.test');
        $link = static::getContainer()->get(VoteReminder::class)->stopLink($u);

        $client->request('GET', '/vote-reminders/stop?u='.$u->getUuid().'&t=wrong');
        self::assertResponseIsSuccessful();
        $this->em->clear();
        self::assertTrue($this->em->find(User::class, $u->getId())?->isVoteReminders(), 'a bad signature changes nothing');

        $client->request('GET', parse_url($link, \PHP_URL_PATH).'?'.parse_url($link, \PHP_URL_QUERY));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'No more vote reminders.');
        $this->em->clear();
        self::assertFalse($this->em->find(User::class, $u->getId())?->isVoteReminders());
    }
}
