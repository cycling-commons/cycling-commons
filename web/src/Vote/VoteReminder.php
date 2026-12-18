<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Vote;

use App\Catalog\ItemType;
use App\Catalog\RegionLabels;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One email per round to every rider who voted in it, three days before
 * voting closes: which lists they voted in, and that the order can still
 * change. A rider who stopped them (`users.vote_reminders`) gets none; one row
 * per account and round (`season_vote_reminder`) makes the daily run mail
 * nobody twice.
 *
 * The stop link is signed rather than stored, like the release list's
 * unsubscribe link: an HMAC over the account uuid.
 *
 * @see docs/specs/route-domain.md §8d
 *
 * @api
 */
final readonly class VoteReminder
{
    public const int DAYS_BEFORE = 3;

    private const array LOCALES = ['en', 'fr', 'nl', 'de', 'es'];

    public function __construct(
        private Connection $db,
        private EntityManagerInterface $em,
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
        private RegionLabels $regionLabels,
        private LoggerInterface $logger,
        #[Autowire('%kernel.secret%')]
        private string $secret,
    ) {
    }

    /**
     * The rounds whose voting closes within {@see self::DAYS_BEFORE} days of `$now`, one per start date.
     *
     * @return list<Round>
     */
    public static function closingSoon(\DateTimeImmutable $now): array
    {
        $rounds = [];
        foreach (Hemisphere::cases() as $hemisphere) {
            $round = Round::votingAt($now, $hemisphere);
            $closes = $round->votingClosesAt();
            if ($now < $closes && $now >= $closes->modify('-'.self::DAYS_BEFORE.' days')) {
                $rounds[$round->startDate()] ??= $round;
            }
        }

        return array_values($rounds);
    }

    /** @return array{sent: int, failed: int} accounts mailed in this run, and accounts the mail server refused */
    public function remind(\DateTimeImmutable $now): array
    {
        $sent = 0;
        $failed = 0;
        foreach (self::closingSoon($now) as $round) {
            /** @var list<array{id: int|string, uuid: string, email: string, display_name: string, locale: ?string, category: string, slug: ?string, name: ?string, votes: int|string}> $rows */
            $rows = $this->db->fetchAllAssociative(
                'SELECT u.id, u.uuid, u.email, u.display_name, u.locale, sv.category, r.slug, r.name, COUNT(*) AS votes
                   FROM season_vote sv
                   JOIN users u ON u.id = sv.user_id
                   LEFT JOIN region r ON r.id = sv.region_id
                  WHERE sv.round_start = :start
                    AND u.vote_reminders = true AND u.email_verified = true
                    AND (u.suspended_at IS NULL OR u.suspended_until <= :now)
                    AND NOT EXISTS (SELECT 1 FROM season_vote_reminder s WHERE s.user_id = u.id AND s.round_start = :start)
                  GROUP BY u.id, u.uuid, u.email, u.display_name, u.locale, sv.category, r.slug, r.name
                  ORDER BY u.id, r.name, sv.category',
                ['start' => $round->startDate(), 'now' => $now->format('Y-m-d H:i:s')],
            );
            $byUser = [];
            foreach ($rows as $row) {
                $byUser[(int) $row['id']][] = $row;
            }
            foreach ($byUser as $userId => $lists) {
                try {
                    $this->mailer->send($this->email($round, $lists));
                } catch (TransportExceptionInterface $e) {
                    // By id: the message of a refusal can repeat the address.
                    $this->logger->warning('Vote reminder refused by the mail server; the next run tries again.', [
                        'user_id' => $userId,
                        'round_start' => $round->startDate(),
                        'exception_class' => $e::class,
                    ]);
                    ++$failed;
                    continue;
                }
                $this->db->executeStatement(
                    'INSERT INTO season_vote_reminder (user_id, round_start, sent_at) VALUES (:u, :start, :at) ON CONFLICT DO NOTHING',
                    ['u' => $userId, 'start' => $round->startDate(), 'at' => $now->format('Y-m-d H:i:s')],
                );
                ++$sent;
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /** The one-click link that stops these emails for this account. */
    public function stopLink(User $user): string
    {
        $uuid = (string) $user->getUuid();

        return $this->urls->generate('vote_reminders_stop', ['u' => $uuid, 't' => $this->token($uuid)], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * Turns the reminders off for whoever this link belongs to. False for a
     * bad signature, an unknown account or one already off, so the caller
     * answers the same way in every case.
     */
    public function stop(string $uuid, string $token): bool
    {
        if (!hash_equals($this->token($uuid), $token)) {
            return false;
        }
        $user = $this->em->getRepository(User::class)->findOneBy(['uuid' => $uuid]);
        if (!$user instanceof User || !$user->isVoteReminders()) {
            return false;
        }
        $user->setVoteReminders(false);
        $this->em->flush();

        return true;
    }

    /** @param non-empty-list<array{id: int|string, uuid: string, email: string, display_name: string, locale: ?string, category: string, slug: ?string, name: ?string, votes: int|string}> $lists */
    private function email(Round $round, array $lists): TemplatedEmail
    {
        $first = $lists[0];
        $locale = \in_array($first['locale'], self::LOCALES, true) ? (string) $first['locale'] : 'en';
        $date = (new \IntlDateFormatter($locale, \IntlDateFormatter::LONG, \IntlDateFormatter::NONE, 'UTC'))->format($round->lastVotingDay());
        $lines = array_map(function (array $l) use ($locale): string {
            $category = $this->translator->trans(ItemType::from($l['category'])->labelKey(), [], 'messages', $locale);
            $region = null !== $l['slug'] ? $this->regionLabels->label($l['slug'], $l['name'], $locale) : '';
            $votes = (int) $l['votes'];

            return $this->translator->trans(1 === $votes ? 'vote_mail.list_one' : 'vote_mail.list_many', ['%category%' => $category, '%region%' => $region, '%count%' => $votes], 'messages', $locale);
        }, $lists);
        $uuid = $first['uuid'];

        return (new TemplatedEmail())
            ->from(new Address('noreply@cyclingcommons.org', 'Cycling Commons'))
            ->to(new Address($first['email'], $first['display_name']))
            ->subject($this->translator->trans('vote_mail.subject', ['%date%' => $date], 'messages', $locale))
            ->htmlTemplate('emails/vote_reminder.html.twig')
            ->context([
                'locale' => $locale,
                'name' => $first['display_name'],
                'date' => $date,
                'lists' => $lines,
                'ballot_url' => $this->urls->generate('vote', ['_locale' => $locale], UrlGeneratorInterface::ABSOLUTE_URL),
                'stop_url' => $this->urls->generate('vote_reminders_stop', ['u' => $uuid, 't' => $this->token($uuid)], UrlGeneratorInterface::ABSOLUTE_URL),
            ]);
    }

    private function token(string $uuid): string
    {
        return substr(hash_hmac('sha256', 'vote-reminders-stop|'.$uuid, $this->secret), 0, 32);
    }
}
