<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Scout\Inbox;

use App\Catalog\ClosureExpiryService;
use App\Controller\MediaController;
use App\Controller\ScoutIntakeController;
use App\Entity\User;
use App\Media\Entity\MediaUpload;
use App\Media\MediaDisposalService;
use App\Media\MediaStatus;
use App\Media\MediaStorage;
use App\Scout\ScoutTag;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The rider's Scout inbox: tags and photos a signed-in Scout app sent, kept
 * until the rider finishes and sends them on the website, removes them, or
 * 14 days pass. A draft holds a place, the Scout pick, a note, the day (never
 * a time) and for a surface stretch its line; never a ride.
 *
 * @see docs/specs/scout-app-link.md §4.2, §6
 *
 * @api
 */
final readonly class ScoutInbox
{
    public const int KEEP_DAYS = MediaDisposalService::SCOUT_DRAFT_DAYS;
    public const int MAX_PHOTOS = 6;
    public const int MAX_SEGMENT_POINTS = 3000;
    public const int NOTE_MAX = 200;
    public const int TITLE_MAX = 120;
    public const int DESCRIPTION_MAX = MediaController::ALT_MAX;

    /** The keys a draft may carry; anything else is refused, so a typo is never silently lost. */
    private const array KEYS = ['tag', 'detail', 'lat', 'lon', 'at', 'note', 'title', 'description', 'segment', 'photo_ids'];

    public function __construct(
        private Connection $db,
        private EntityManagerInterface $em,
        private MediaDisposalService $disposal,
        private MediaStorage $storage,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Check and store one draft from the app.
     *
     * @param array<mixed> $payload
     *
     * @return array{id: string, status: string}
     *
     * @throws DraftRefused
     */
    public function create(User $user, array $payload, ?string $client): array
    {
        foreach (ScoutIntakeController::TRACK_KEYS as $forbidden) {
            if (\array_key_exists($forbidden, $payload)) {
                throw new DraftRefused('track_not_accepted', $forbidden);
            }
        }
        foreach (array_keys($payload) as $key) {
            if (!\in_array($key, self::KEYS, true)) {
                throw new DraftRefused('invalid_field', (string) $key);
            }
        }

        $tag = $payload['tag'] ?? null;
        if (null !== $tag && (!\is_string($tag) || !\in_array($tag, ScoutTag::TYPES, true))) {
            throw new DraftRefused('bad_tag', 'tag');
        }
        $detail = $payload['detail'] ?? null;
        if (null !== $detail && (!\is_int($detail) || null === $tag)) {
            throw new DraftRefused('bad_tag', 'detail');
        }
        if (null !== $tag && null !== $detail && !self::detailFits($tag, $detail)) {
            throw new DraftRefused('bad_tag', 'detail');
        }
        if ('surface' === $tag && null === $detail) {
            throw new DraftRefused('bad_tag', 'detail');
        }

        $lat = $payload['lat'] ?? null;
        $lng = $payload['lon'] ?? null;
        if (!\is_int($lat) && !\is_float($lat) || !\is_int($lng) && !\is_float($lng) || abs((float) $lat) > 90.0 || abs((float) $lng) > 180.0) {
            throw new DraftRefused('missing_location', 'lat');
        }

        $observed = null;
        if (isset($payload['at'])) {
            if (!\is_string($payload['at'])) {
                throw new DraftRefused('invalid_field', 'at');
            }
            $observed = ClosureExpiryService::observedDate($payload['at'], $this->clock->now())?->format('Y-m-d');
        }

        $note = self::text($payload, 'note', self::NOTE_MAX);
        $title = self::text($payload, 'title', self::TITLE_MAX);
        $description = self::text($payload, 'description', self::DESCRIPTION_MAX);
        if (null !== $tag && (null !== $title || null !== $description)) {
            throw new DraftRefused('invalid_field', null !== $title ? 'title' : 'description');
        }

        $segment = null;
        if ('surface' === $tag) {
            $segment = self::segment($payload['segment'] ?? null);
        } elseif (\array_key_exists('segment', $payload)) {
            throw new DraftRefused('invalid_field', 'segment');
        }

        $photos = $this->photos($user, $payload['photo_ids'] ?? []);
        if (null === $tag && [] === $photos) {
            throw new DraftRefused('invalid_field', 'photo_ids');
        }

        $id = Uuid::v4();
        $this->em->wrapInTransaction(function () use ($id, $user, $tag, $detail, $lat, $lng, $observed, $note, $title, $description, $segment, $photos, $client): void {
            $this->db->executeStatement(
                'INSERT INTO scout_draft (id, user_id, tag, detail, lat, lng, observed_on, note, title, description, segment, photo_ids, client, created_at)
                 VALUES (:id, :u, :tag, :detail, :lat, :lng, :obs, :note, :title, :descr, CAST(:seg AS jsonb), CAST(:photos AS jsonb), :client, :at)',
                [
                    'id' => $id->toRfc4122(), 'u' => (int) $user->getId(), 'tag' => $tag, 'detail' => $detail,
                    'lat' => (float) $lat, 'lng' => (float) $lng, 'obs' => $observed, 'note' => $note, 'title' => $title,
                    'descr' => $description, 'seg' => null === $segment ? null : json_encode($segment, \JSON_THROW_ON_ERROR),
                    'photos' => json_encode(array_map(static fn (MediaUpload $m): string => $m->getId()->toRfc4122(), $photos), \JSON_THROW_ON_ERROR),
                    'client' => null === $client ? null : mb_substr($client, 0, 60), 'at' => $this->clock->now()->format(\DATE_ATOM),
                ],
            );
            foreach ($photos as $photo) {
                $photo->holdForScoutDraft($id);
                // A photo-only draft's pin is the photo's own spot: a distance to it says nothing.
                if (null === $tag) {
                    $photo->resolveGps(null, null, null);
                }
                if (null !== $description) {
                    $photo->setAltText($description);
                }
            }
            $this->em->flush();
        });

        return ['id' => $id->toRfc4122(), 'status' => 'draft'];
    }

    /**
     * The rider's drafts, newest ride day first, for the inbox page.
     *
     * @return list<array<string, mixed>>
     */
    public function listFor(int $userId): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT id, tag, detail, lat, lng, observed_on, note, title, description, segment::text AS segment, photo_ids::text AS photo_ids, created_at
             FROM scout_draft WHERE user_id = :u ORDER BY observed_on DESC NULLS LAST, created_at DESC',
            ['u' => $userId],
        );
        $now = $this->clock->now();
        $out = [];
        foreach ($rows as $row) {
            $created = new \DateTimeImmutable((string) $row['created_at']);
            $expires = $created->modify('+'.self::KEEP_DAYS.' days');
            $photoIds = json_decode((string) $row['photo_ids'], true);
            $out[] = [
                'id' => (string) $row['id'],
                'tag' => $row['tag'],
                'detail' => null === $row['detail'] ? null : (int) $row['detail'],
                'lat' => (float) $row['lat'],
                'lng' => (float) $row['lng'],
                'observedOn' => $row['observed_on'],
                'note' => $row['note'],
                'title' => $row['title'],
                'description' => $row['description'],
                'segment' => null === $row['segment'] ? null : json_decode((string) $row['segment'], true),
                'photos' => $this->photoStates($userId, \is_array($photoIds) ? $photoIds : []),
                'daysLeft' => max(0, (int) ceil(($expires->getTimestamp() - $now->getTimestamp()) / 86400)),
            ];
        }

        return $out;
    }

    public function countFor(int $userId): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM scout_draft WHERE user_id = :u', ['u' => $userId]);
    }

    /** The rider removes a draft: it and its unsent photos go at once. */
    public function remove(int $userId, string $id): bool
    {
        return $this->drop($userId, $id);
    }

    /**
     * A draft was sent as a submission: the draft goes, the photos the
     * submission took stay with it, and the ones the rider left out go.
     */
    public function sent(int $userId, string $id): void
    {
        $this->drop($userId, $id);
    }

    /** @return int drafts deleted after their 14 days */
    public function sweep(): int
    {
        $cutoff = $this->clock->now()->modify('-'.self::KEEP_DAYS.' days')->format(\DATE_ATOM);
        $expired = $this->db->fetchAllAssociative('SELECT id, user_id FROM scout_draft WHERE created_at < :cutoff', ['cutoff' => $cutoff]);
        foreach ($expired as $row) {
            $this->drop((int) $row['user_id'], (string) $row['id']);
        }

        return \count($expired);
    }

    /** Account removal: every draft goes. Its photos are the media hook's. */
    public function forget(int $userId): void
    {
        $this->db->executeStatement('DELETE FROM scout_draft WHERE user_id = :u', ['u' => $userId]);
    }

    /**
     * The rider's drafts for the data export.
     *
     * @return list<array<string, mixed>>
     */
    public function exportFor(int $userId): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT id, tag, detail, lat, lng, observed_on, note, title, description, segment::text AS segment, photo_ids::text AS photo_ids, client, created_at
             FROM scout_draft WHERE user_id = :u ORDER BY created_at',
            ['u' => $userId],
        );

        return array_map(static function (array $r): array {
            $r['segment'] = null === $r['segment'] ? null : json_decode((string) $r['segment'], true);
            $r['photo_ids'] = json_decode((string) $r['photo_ids'], true);

            return $r;
        }, $rows);
    }

    private function drop(int $userId, string $id): bool
    {
        if (!Uuid::isValid($id)) {
            return false;
        }
        $draftId = Uuid::fromString($id);

        return $this->em->wrapInTransaction(function () use ($userId, $draftId): bool {
            $gone = $this->db->executeStatement('DELETE FROM scout_draft WHERE id = :id AND user_id = :u', ['id' => $draftId->toRfc4122(), 'u' => $userId]);
            if (0 === $gone) {
                return false;
            }
            $held = $this->em->getRepository(MediaUpload::class)->findBy(['scoutDraftId' => $draftId]);
            foreach ($held as $photo) {
                if ($photo->isClaimed()) {
                    $photo->holdForScoutDraft(null);
                } else {
                    $this->disposal->purge($photo);
                }
            }
            $this->em->flush();

            return true;
        });
    }

    /**
     * The rider's own unclaimed photos the draft names, or a refusal.
     *
     * @return list<MediaUpload>
     */
    private function photos(User $user, mixed $raw): array
    {
        if (!\is_array($raw) || !array_is_list($raw) || \count($raw) > self::MAX_PHOTOS) {
            throw new DraftRefused('invalid_field', 'photo_ids');
        }
        $out = [];
        foreach (array_unique($raw, \SORT_REGULAR) as $id) {
            $photo = \is_string($id) && Uuid::isValid($id) ? $this->em->find(MediaUpload::class, Uuid::fromString($id)) : null;
            if (!$photo instanceof MediaUpload
                || $photo->getUserId() !== (int) $user->getId()
                || $photo->isClaimed()
                || null !== $photo->getScoutDraftId()
                || !\in_array($photo->getStatus(), [MediaStatus::PendingScan, MediaStatus::Pending], true)) {
                throw new DraftRefused('unknown_photo', 'photo_ids');
            }
            $out[] = $photo;
        }

        return $out;
    }

    /**
     * @param list<mixed> $ids
     *
     * @return list<array{id: string, ready: bool, sm: string|null, alt: string|null, bearing: int|null}>
     */
    private function photoStates(int $userId, array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $photo = \is_string($id) && Uuid::isValid($id) ? $this->em->find(MediaUpload::class, Uuid::fromString($id)) : null;
            if (!$photo instanceof MediaUpload || $photo->getUserId() !== $userId || MediaStatus::Rejected === $photo->getStatus()) {
                continue;
            }
            $ready = $photo->hasPublishedObjects();
            $out[] = [
                'id' => $photo->getId()->toRfc4122(),
                'ready' => $ready,
                'sm' => $ready ? $this->storage->url($photo->getStorageBucket(), $photo->getPathPrefix(), 'sm') : null,
                'alt' => $photo->getAltText(),
                'bearing' => $photo->getBearingDeg(),
            ];
        }

        return $out;
    }

    private static function detailFits(string $tag, int $detail): bool
    {
        if ('surface' === $tag) {
            return isset(ScoutTag::SURFACE_OSM[$detail]);
        }

        return isset(ScoutTag::DETAIL_LETTERS[$tag][$detail]);
    }

    /**
     * One line of plain text, control and invisible characters removed; null when absent or empty.
     *
     * @param array<string, mixed> $payload
     */
    private static function text(array $payload, string $key, int $max): ?string
    {
        if (!isset($payload[$key])) {
            return null;
        }
        if (!\is_string($payload[$key])) {
            throw new DraftRefused('invalid_field', $key);
        }
        $clean = trim((string) preg_replace(['/[\p{Cc}\p{Cf}]+/u', '/\s+/u'], [' ', ' '], $payload[$key]));
        if (mb_strlen($clean) > $max) {
            throw new DraftRefused('invalid_field', $key);
        }

        return '' === $clean ? null : $clean;
    }

    /**
     * A stretch's line: `{a, b, line}` in `[lon, lat]` pairs, 2 to 3000
     * points. Length is not limited; the point count is. The send re-checks it
     * with the map wizard's own decoder.
     *
     * @return array{a: array{float, float}, b: array{float, float}, line: list<array{float, float}>}
     */
    private static function segment(mixed $raw): array
    {
        if (!\is_array($raw) || !isset($raw['a'], $raw['b'], $raw['line']) || 3 !== \count($raw)
            || !\is_array($raw['line']) || !array_is_list($raw['line'])
            || \count($raw['line']) < 2 || \count($raw['line']) > self::MAX_SEGMENT_POINTS) {
            throw new DraftRefused('segment_required', 'segment');
        }
        $point = static function (mixed $p): array {
            if (!\is_array($p) || !array_is_list($p) || 2 !== \count($p)
                || !(\is_int($p[0]) || \is_float($p[0])) || !(\is_int($p[1]) || \is_float($p[1]))
                || abs((float) $p[0]) > 180.0 || abs((float) $p[1]) > 90.0) {
                throw new DraftRefused('segment_required', 'segment');
            }

            return [(float) $p[0], (float) $p[1]];
        };

        return ['a' => $point($raw['a']), 'b' => $point($raw['b']), 'line' => array_map($point, $raw['line'])];
    }
}
