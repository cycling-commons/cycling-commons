<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Moderation;

use App\Catalog\Entity\Item;
use App\Catalog\Import\OsmCandidates;
use App\Catalog\ItemState;
use App\Catalog\ItemType;
use App\Catalog\Links\LinkSafety;
use App\Catalog\Links\SafeBrowsing;
use App\Catalog\RegionStory;
use App\Catalog\SubmissionType;
use App\Catalog\SurfaceVocabulary;
use App\Contribution\ChangeValue;
use App\Contribution\PlaceText;
use App\Contribution\SubmissionChangeSummary;
use App\Media\Entity\MediaUpload;
use App\Media\MediaStorage;
use App\Media\PhotoPlace;
use App\Media\PhotoValidator;
use App\Messaging\UserMessageKind;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;

/**
 * Moderation queue: pending + needs-info, shared row shape for desk and map.
 *
 * @see docs/specs/moderation-and-contribution.md §5.2
 *
 * @api
 */
final class SubmissionQueue
{
    /** Rows per page on both desks. */
    public const int PER_PAGE = 25;

    /** Change keys drawn on the map, never in the textual diff. */
    private const array SHAPE_FIELDS = ['route', 'grad', 'lineGrad', 'steep', 'steepPoint', 'segment', 'location'];

    private ?\Collator $collator = null;

    public function __construct(
        private readonly Connection $db,
        private readonly ClockInterface $clock,
        private readonly MediaStorage $mediaStorage,
        private readonly LinkSafety $linkSafety,
        private readonly OsmCandidates $osmCandidates,
        private readonly ReplacedPlaces $replacedPlaces,
        private readonly SubmissionChangeSummary $changeSummary,
        private readonly SameStretchRoad $stretches,
    ) {
    }

    /** @return list<array{id:int,itemId:?int,type:string,letter:string,country:string,region:string,title:string,lat:float,lng:float,who:?string,whoUuid:string,when:string,body:string,rows:list<array{label: string, was: ?string, now: string, diff?: list<array{type: 'eq'|'del'|'ins', text: string}>}>,status:string,asked:?string,riderReply:?string,priorRejection:?array{when:string,note:?string},photos:list<array{id:string,sm:string,lg:string,takenAt:?string,distanceM:?int}>,thread:list<array{who:string,body:string,when:string}>,shape:?array{before: ?array{route: list<array{0:float,1:float}>, grad: list<int|float>, steep: ?array{at:array{0:float,1:float}, pct:string}, point?: array{0:float,1:float}, nothing?: true, cls?: ?string, sm?: ?string}, after: ?array{route: list<array{0:float,1:float}>, grad: list<int|float>, steep: ?array{at:array{0:float,1:float}, pct:string}, point?: array{0:float,1:float}, nothing?: true, cls?: ?string, sm?: ?string}},changes:list<array{key:string,was:?string,now:string}>,linkFlag:?string,bikeway:?array{nearestM:?int,withinM:int},photosHiddenByMove:int,osm:?array{state:string,ref:?string,candidates:list<array{ref:string,name:?string,distanceM:float}>},replaces:list<array{id:int,name:string,from:string,provider:?string,metres:int}>,replacesOsm:?string,addsTo:?array{id:int,name:string},corrected:bool,textTarget:?string,revoked:?array{when:string,reason:string},lang:string,basedOn:?string,code:?string}> */
    public function filtered(ModerationScope $scope, ?string $country, ?string $region, ?string $type, ?string $q = null, int $page = 1, int $perPage = self::PER_PAGE, ?int $byUser = null, ?string $letter = null): array
    {
        [$where, $params] = $this->openFilters($country, $region, $type, $q, $byUser, $letter);

        return $this->rows($scope, implode(' AND ', $where), $params, $perPage, self::offset($page, $perPage));
    }

    /** How many open submissions match, for the pager. */
    public function countFiltered(ModerationScope $scope, ?string $country, ?string $region, ?string $type, ?string $q = null, ?int $byUser = null, ?string $letter = null): int
    {
        [$where, $params] = $this->openFilters($country, $region, $type, $q, $byUser, $letter);
        $frag = $scope->sqlFragment('s');
        if ('' !== $frag['sql']) {
            $where[] = $frag['sql'];
            $params += $frag['params'];
        }

        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM submission s LEFT JOIN region r ON r.id = s.region_id WHERE '.implode(' AND ', $where),
            $params,
            $frag['types'],
        );
    }

    /**
     * Open-queue WHERE, shared by the page and its count.
     *
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    private function openFilters(?string $country, ?string $region, ?string $type, ?string $q, ?int $byUser = null, ?string $letter = null): array
    {
        // Legal hold leaves the desk (docs/specs/photo-uploads.md §6d).
        $where = ["s.status IN ('pending', 'needs_info')", 's.escalated_at IS NULL'];
        $params = [];
        if (null !== $country && '' !== $country) {
            $where[] = 's.country_code = :country';
            $params['country'] = $country;
        }
        if (null !== $region && '' !== $region) {
            $where[] = 'r.name = :region';
            $params['region'] = $region;
        }
        if (null !== $type && '' !== $type) {
            $where[] = 's.type = :type';
            $params['type'] = $type;
        }
        self::letterFilter($letter, $where, $params);
        if (null !== $q && '' !== trim($q)) {
            self::searchFilter($q, false, $where, $params);
        }
        /* One person's open work, by user id never display name. */
        if (null !== $byUser) {
            $where[] = 's.user_id = :byUser';
            $params['byUser'] = $byUser;
        }

        return [$where, $params];
    }

    /**
     * Which desk holds the submission an exact reference names (`#k7m2x9qa`,
     * `SUB-12`), for a search that found nothing on the desk it was typed on:
     * the open queue while it waits, History once decided. Null for a search
     * that is no reference, and for a submission outside the reader's scope,
     * held, withdrawn or in Trash, which is on no desk.
     *
     * @return array{ref: string, desk: 'queue'|'history'}|null
     */
    public function locate(ModerationScope $scope, string $q): ?array
    {
        if (!self::isReference($q)) {
            return null;
        }
        $where = ['s.escalated_at IS NULL'];
        $params = [];
        self::searchFilter($q, false, $where, $params);
        $frag = $scope->sqlFragment('s');
        if ('' !== $frag['sql']) {
            $where[] = $frag['sql'];
            $params += $frag['params'];
        }
        $row = $this->db->fetchAssociative(
            'SELECT s.code, s.status FROM submission s WHERE '.implode(' AND ', $where).' LIMIT 1',
            $params,
            $frag['types'],
        );
        if (false === $row) {
            return null;
        }
        $desk = match ((string) $row['status']) {
            'pending', 'needs_info' => 'queue',
            'approved', 'rejected' => 'history',
            default => null,
        };

        return null === $desk ? null : ['ref' => SubmissionRef::label((string) $row['code']), 'desk' => $desk];
    }

    /** A search that names one submission: its code, or `SUB-12` / `#12`. */
    private static function isReference(string $q): bool
    {
        return null !== SubmissionRef::codeIn($q) || 1 === preg_match('/^(?:SUB-?|#)\s*\d{1,18}$/i', trim($q));
    }

    /**
     * The search box (docs/specs/moderation-and-contribution.md §5.2).
     *
     * `#k7m2x9qa` or `k7m2x9qa` is the submission with that code
     * (SubmissionRef), and an all-digit code also that running id.
     * `SUB-12`, `sub12` or `#12` is submission 12 and nothing else; the
     * caller's scope and status filters still apply, so a number outside
     * them finds nothing. Anything else matches the title, or the submitter
     * by what the card shows for them (DeskRider::of()): the display name
     * only when their profile is public, the `rider#` pseudonym always. On
     * History (`$settled`) it also matches the deciding curator by display
     * name, as the card names them (DeskRider::colleague()).
     *
     * @param list<string>         $where
     * @param array<string, mixed> $params
     */
    private static function searchFilter(string $q, bool $settled, array &$where, array &$params): void
    {
        $q = trim($q);
        // `#k7m2x9qa` is a submission's code (SubmissionRef); eight digits may also be a running id.
        $code = SubmissionRef::codeIn($q);
        if (null !== $code) {
            $where[] = ctype_digit($code) ? '(s.code = :qcode OR s.id = :qid)' : 's.code = :qcode';
            $params['qcode'] = $code;
            if (ctype_digit($code)) {
                $params['qid'] = (int) $code;
            }

            return;
        }
        if (1 === preg_match('/^(?:SUB-?|#)\s*(\d+)$/i', $q, $m)) {
            // Longer than any bigint id: no submission has the number.
            if (\strlen(ltrim($m[1], '0')) > 18) {
                $where[] = 'FALSE';

                return;
            }
            $where[] = 's.id = :qid';
            $params['qid'] = (int) $m[1];

            return;
        }

        // ILIKE wildcards escaped in the bound value, never concatenated into SQL.
        $submitter = "EXISTS (SELECT 1 FROM users qu WHERE qu.id = s.user_id
                        AND ((qu.public_profile AND qu.display_name ILIKE :q) OR ('rider#' || qu.pseudonym) ILIKE :q))";
        $decider = $settled ? ' OR EXISTS (SELECT 1 FROM users qd WHERE qd.id = s.decided_by AND qd.display_name ILIKE :q)' : '';
        $where[] = '(s.title ILIKE :q OR '.$submitter.$decider.')';
        $params['q'] = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
    }

    /**
     * The kind of place (catalog letter). Only a place kind filters; routes,
     * unknown letters and an empty value leave the list unfiltered.
     *
     * @param list<string>         $where
     * @param array<string, mixed> $params
     */
    private static function letterFilter(?string $letter, array &$where, array &$params): void
    {
        $kind = ItemType::placeKindFromLetter($letter);
        if (null !== $kind) {
            $where[] = 's.letter = :letter';
            $params['letter'] = $kind->letter();
        }
    }

    private static function offset(int $page, int $perPage): int
    {
        return max(0, (max(1, $page) - 1) * $perPage);
    }

    /**
     * Map pending layer: pending only, plus optional `$focusId` for a needs-info pin.
     *
     * @return list<array{id:int,itemId:?int,type:string,letter:string,country:string,region:string,title:string,lat:float,lng:float,who:?string,whoUuid:string,when:string,body:string,rows:list<array{label: string, was: ?string, now: string, diff?: list<array{type: 'eq'|'del'|'ins', text: string}>}>,status:string,asked:?string,riderReply:?string,priorRejection:?array{when:string,note:?string},photos:list<array{id:string,sm:string,lg:string,takenAt:?string,distanceM:?int}>,thread:list<array{who:string,body:string,when:string}>,shape:?array{before: ?array{route: list<array{0:float,1:float}>, grad: list<int|float>, steep: ?array{at:array{0:float,1:float}, pct:string}, point?: array{0:float,1:float}, nothing?: true, cls?: ?string, sm?: ?string}, after: ?array{route: list<array{0:float,1:float}>, grad: list<int|float>, steep: ?array{at:array{0:float,1:float}, pct:string}, point?: array{0:float,1:float}, nothing?: true, cls?: ?string, sm?: ?string}},changes:list<array{key:string,was:?string,now:string}>,linkFlag:?string,bikeway:?array{nearestM:?int,withinM:int},photosHiddenByMove:int,osm:?array{state:string,ref:?string,candidates:list<array{ref:string,name:?string,distanceM:float}>},replaces:list<array{id:int,name:string,from:string,provider:?string,metres:int}>,replacesOsm:?string,addsTo:?array{id:int,name:string},corrected:bool,textTarget:?string,revoked:?array{when:string,reason:string},lang:string,basedOn:?string,code:?string}>
     */
    public function pendingForMap(ModerationScope $scope, ?int $focusId = null): array
    {
        if (null === $focusId) {
            return $this->rows($scope, "s.status = 'pending' AND s.escalated_at IS NULL", []);
        }

        return $this->rows(
            $scope,
            "(s.status = 'pending' OR (s.id = :focus AND s.status = 'needs_info')) AND s.escalated_at IS NULL",
            ['focus' => $focusId],
        );
    }

    /**
     * Rider's own undecided submissions for their map.
     *
     * @return list<array<string, mixed>>
     */
    public function ownPendingForMap(int $userId): array
    {
        $rows = $this->rows(
            ModerationScope::global(),
            "s.user_id = :own AND s.status IN ('pending', 'needs_info') AND s.escalated_at IS NULL",
            ['own' => $userId],
        );
        // The OSM question is a curator's, and so is its candidate list
        // (ContributeController::osmNearby()): a rider's own pin carries none.
        foreach ($rows as &$row) {
            $row['osm'] = null;
        }

        return $rows;
    }

    /**
     * A submission's `changes` blob as the rider reads it on their own list:
     * one row per field, under the form's label (SubmissionChangeSummary).
     *
     * @return list<array{label: string, was: ?string, now: string, diff?: list<array{type: 'eq'|'del'|'ins', text: string}>}>
     */
    private function labelledChanges(string $changesJson, string $letter, ?string $textTarget): array
    {
        /** @var array<string, mixed> $changes */
        $changes = json_decode($changesJson, true) ?: [];
        /* Geometry is reviewed on the map, never as text, exactly as
           changeRows() below does: a shape-only edit leaves no rows, the
           drawer renders no "Proposed change" block at all, and the map's
           Before/After switch is the whole review. */
        foreach (self::SHAPE_FIELDS as $field) {
            unset($changes[$field]);
        }

        return $this->changeSummary->rowsFor($letter, $changes, $textTarget);
    }

    /**
     * Settled history: approved and rejected only (docs/specs/moderation-and-contribution.md §6).
     *
     * @param ?int    $decidedBy scope to one moderator's own decisions
     * @param ?string $status    'approved' | 'rejected'; null = both
     *
     * @return list<array{id:int,itemId:?int,title:string,type:string,rows:list<array{label: string, was: ?string, now: string, diff?: list<array{type: 'eq'|'del'|'ins', text: string}>}>,who:?string,whoUuid:string,when:string,status:string,decidedBy:?string,decidedByUuid:?string,note:?string,riderReply:?string,photos:list<array{id:string,sm:string,lg:string,takenAt:?string,distanceM:?int}>,thread:list<array{who:string,body:string,when:string}>,sortAt:int,textTarget:?string,lang:string,basedOn:?string,code:?string}>
     */
    public function history(ModerationScope $scope, ?int $decidedBy = null, ?string $status = null, ?string $q = null, int $page = 1, int $perPage = self::PER_PAGE, ?string $country = null, ?string $region = null, ?string $type = null, ?int $byUser = null, ?string $letter = null): array
    {
        [$where, $params, $types] = $this->settledFilters($scope, $decidedBy, $status, $q, $country, $region, $type, $byUser, $letter);
        $params['lim'] = $perPage;
        $params['off'] = self::offset($page, $perPage);

        $rows = $this->db->fetchAllAssociative(
            'SELECT s.id, s.code, s.item_id, s.title, s.type, s.letter, s.status, s.user_id, s.decided_at, s.decision_note, s.lang, s.payload->\'_basedOn\'->>\'lang\' AS based_on,
                    CASE WHEN s.type = \'text\' THEN s.payload->>\'target\' END AS text_target,
                    s.changes, u.display_name AS decided_by_name, u.public_profile AS decided_by_public, u.uuid AS decided_by_uuid,
                    su.public_profile, su.display_name, su.uuid AS user_uuid, su.pseudonym,
                    ap.name AS app_name, s.external_author_ref, s.external_author_name,
                    rr.body_text AS rider_reply
             FROM submission s LEFT JOIN users u ON u.id = s.decided_by
                  LEFT JOIN users su ON su.id = s.user_id
                  LEFT JOIN api_app ap ON ap.id = s.api_app_id
                  LEFT JOIN LATERAL (
                      SELECT um.body_text
                      FROM user_message um
                      WHERE um.channel = \'submission\' AND um.ref_id = s.id AND um.sender = \'rider\'
                      ORDER BY um.id DESC
                      LIMIT 1
                  ) rr ON TRUE
             WHERE '.implode(' AND ', $where).'
             ORDER BY s.decided_at DESC NULLS LAST, s.id DESC
             LIMIT :lim OFFSET :off',
            $params,
            $types,
        );
        $now = $this->clock->now();
        /* Settled photos: approved objects only; disposal may leave an empty list. */
        $photosBySubmission = $this->pendingPhotos(array_map(
            static fn (array $r): int => (int) $r['id'],
            $rows,
        ), settled: true);

        $out = array_map(function (array $r) use ($now, $photosBySubmission): array {
            return [
                'id' => (int) $r['id'],
                /* What the card names it by (SubmissionRef). */
                'code' => (string) $r['code'],
                'itemId' => null !== $r['item_id'] ? (int) $r['item_id'] : null,
                'title' => (string) $r['title'],
                'type' => (string) $r['type'],
                'letter' => (string) $r['letter'],
                'textTarget' => self::textTarget($r['text_target'] ?? null),
                /* The language it is written in (moderation-and-contribution.md §3.1d). */
                'lang' => (string) ($r['lang'] ?? 'en'),
                /* The language a translation was made from (§3.1e), else null. */
                'basedOn' => \is_string($r['based_on'] ?? null) ? $r['based_on'] : null,
                /* Type label from letter; template omits null. */
                'typeLabel' => ItemType::fromLetter((string) $r['letter'])?->labelKey(),
                // Same labelled rows the queue card renders.
                'rows' => $this->labelledChanges((string) $r['changes'], (string) $r['letter'], self::textTarget($r['text_target'] ?? null)),
                'photos' => $photosBySubmission[(int) $r['id']] ?? [],
                'who' => self::submitterLabel($r),
                'whoUuid' => self::submitterUuid($r),
                'when' => null !== $r['decided_at']
                    ? RelativeTime::ago(new \DateTimeImmutable((string) $r['decided_at']), $now)
                    : '',
                'status' => (string) $r['status'],
                // A fellow curator: display name, linked when their profile is public (DeskRider::colleague).
                'decidedBy' => DeskRider::colleague($r['decided_by_name'], $r['decided_by_public'], $r['decided_by_uuid'])['name'] ?? null,
                'decidedByUuid' => DeskRider::colleague($r['decided_by_name'], $r['decided_by_public'], $r['decided_by_uuid'])['uuid'] ?? null,
                'note' => null !== $r['decision_note'] && '' !== $r['decision_note'] ? (string) $r['decision_note'] : null,
                'riderReply' => null !== $r['rider_reply'] && '' !== $r['rider_reply'] ? (string) $r['rider_reply'] : null,
                'sortAt' => null !== $r['decided_at'] ? (new \DateTimeImmutable((string) $r['decided_at']))->getTimestamp() : 0,
            ];
        }, $rows);

        // Trash audit is content-free and unscoped (docs/specs/moderation-and-contribution.md §6).
        $threads = $this->threadsFor(array_map(static fn (array $r): int => $r['id'], $out));
        foreach ($out as $i => $row) {
            $out[$i]['thread'] = $threads[$row['id']] ?? [];
        }

        // Trash rows only on page 1 of an unfiltered history: no shared cursor, no title, no submitter.
        if (null === $status && (null === $q || '' === trim($q)) && null === $byUser && 1 === max(1, $page)) {
            $out = array_merge($out, $this->trashed($decidedBy, $perPage, $now));
            usort($out, static fn (array $a, array $b): int => $b['sortAt'] <=> $a['sortAt']);
            $out = \array_slice($out, 0, $perPage);
        }

        return $out;
    }

    /** How many settled submissions match, for the pager. */
    public function countHistory(ModerationScope $scope, ?int $decidedBy = null, ?string $status = null, ?string $q = null, ?string $country = null, ?string $region = null, ?string $type = null, ?int $byUser = null, ?string $letter = null): int
    {
        [$where, $params, $types] = $this->settledFilters($scope, $decidedBy, $status, $q, $country, $region, $type, $byUser, $letter);

        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM submission s LEFT JOIN region r ON r.id = s.region_id WHERE '.implode(' AND ', $where),
            $params,
            $types,
        );
    }

    /**
     * The settled-history WHERE, shared by the page and its count.
     *
     * @return array{0: list<string>, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function settledFilters(ModerationScope $scope, ?int $decidedBy, ?string $status, ?string $q, ?string $country = null, ?string $region = null, ?string $type = null, ?int $byUser = null, ?string $letter = null): array
    {
        $where = ["s.status IN ('approved', 'rejected')", 's.escalated_at IS NULL'];
        $params = [];
        $types = [];
        // Same country/region/type/category filters as the open queue.
        if (null !== $country && '' !== $country) {
            $where[] = 's.country_code = :country';
            $params['country'] = $country;
        }
        if (null !== $region && '' !== $region) {
            $where[] = 'r.name = :region';
            $params['region'] = $region;
        }
        if (null !== $type && '' !== $type) {
            $where[] = 's.type = :type';
            $params['type'] = $type;
        }
        self::letterFilter($letter, $where, $params);
        if (null !== $decidedBy) {
            $where[] = 's.decided_by = :me';
            $params['me'] = $decidedBy;
        }
        /* Filter by who sent, not who decided; by id never display name. */
        if (null !== $byUser) {
            $where[] = 's.user_id = :byUser';
            $params['byUser'] = $byUser;
        }
        // Ignore unknown status values from the query string.
        if (\in_array($status, ['approved', 'rejected'], true)) {
            $where[] = 's.status = :st';
            $params['st'] = $status;
        }
        if (null !== $q && '' !== trim($q)) {
            self::searchFilter($q, true, $where, $params);
        }
        $frag = $scope->sqlFragment('s');
        if ('' !== $frag['sql']) {
            $where[] = $frag['sql'];
            $params += $frag['params'];
            $types += $frag['types'];
        }

        return [$where, $params, $types];
    }

    /**
     * The conversation per submission (questions, curator messages, rider answers), oldest first. One query for the page.
     *
     * @param list<int> $submissionIds
     *
     * @return array<int, list<array{who:string,body:string,when:string}>>
     */
    private function threadsFor(array $submissionIds): array
    {
        if ([] === $submissionIds) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative(
            "SELECT ref_id, kind, body_text, created_at
             FROM user_message
             WHERE channel = 'submission' AND ref_id IN (:ids) AND kind IN (:kinds)
             ORDER BY created_at, id",
            ['ids' => $submissionIds, 'kinds' => [
                UserMessageKind::SubmissionNeedsInfo->value,
                UserMessageKind::CuratorMessage->value,
                UserMessageKind::RiderReply->value,
            ]],
            ['ids' => ArrayParameterType::INTEGER, 'kinds' => ArrayParameterType::STRING],
        );
        $now = $this->clock->now();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['ref_id']][] = [
                'who' => UserMessageKind::RiderReply->value === $r['kind'] ? 'rider' : 'curator',
                'body' => (string) $r['body_text'],
                'when' => RelativeTime::ago(new \DateTimeImmutable((string) $r['created_at']), $now),
            ];
        }

        return $out;
    }

    /**
     * Trash entries, rebuilt from the content-free audit log.
     *
     * @return list<array{id:int,code:null,itemId:?int,title:string,type:string,rows:list<array{label: string, was: ?string, now: string, diff?: list<array{type: 'eq'|'del'|'ins', text: string}>}>,who:?string,whoUuid:string,when:string,status:string,decidedBy:?string,decidedByUuid:?string,note:?string,riderReply:?string,photos:list<array{id:string,sm:string,lg:string,takenAt:?string,distanceM:?int}>,thread:list<array{who:string,body:string,when:string}>,sortAt:int}>
     */
    private function trashed(?int $decidedBy, int $limit, \DateTimeImmutable $now): array
    {
        $where = ['l.action = :act'];
        $params = ['act' => TrashActions::TrashSubmission, 'lim' => max(1, min(500, $limit))];
        if (null !== $decidedBy) {
            $where[] = 'l.actor_id = :me';
            $params['me'] = $decidedBy;
        }
        $rows = $this->db->fetchAllAssociative(
            'SELECT l.note, l.created_at, u.display_name AS actor_name, u.public_profile AS actor_public, u.uuid AS actor_uuid
             FROM admin_action_log l LEFT JOIN users u ON u.id = l.actor_id
             WHERE '.implode(' AND ', $where).'
             ORDER BY l.created_at DESC, l.id DESC
             LIMIT :lim',
            $params,
        );

        return array_map(function (array $r) use ($now): array {
            // Note is `SUB-12 · type=edit`; unexpected degrades to the raw note.
            $note = (string) $r['note'];
            preg_match('/^SUB-(\d+)(?:.*type=(\w+))?/', $note, $m);
            $at = new \DateTimeImmutable((string) $r['created_at']);

            return [
                'id' => isset($m[1]) ? (int) $m[1] : 0,
                // Purged with its row: no code left to show.
                'code' => null,
                'itemId' => null,
                'title' => isset($m[1]) ? 'SUB-'.$m[1] : $note,
                'type' => $m[2] ?? '',
                // Content-free: empty photos keep the shared row shape.
                'photos' => [],
                'who' => '',
                'whoUuid' => '',
                'when' => RelativeTime::ago($at, $now),
                'status' => 'trashed',
                'decidedBy' => DeskRider::colleague($r['actor_name'], $r['actor_public'], $r['actor_uuid'])['name'] ?? null,
                'decidedByUuid' => DeskRider::colleague($r['actor_name'], $r['actor_public'], $r['actor_uuid'])['uuid'] ?? null,
                'note' => null,
                'riderReply' => null,
                'rows' => [],
                'thread' => [],
                'sortAt' => $at->getTimestamp(),
            ];
        }, $rows);
    }

    public function total(ModerationScope $scope): int
    {
        $frag = $scope->sqlFragment('s');
        $sql = "SELECT COUNT(*) FROM submission s WHERE s.status IN ('pending', 'needs_info') AND s.escalated_at IS NULL"
            .('' !== $frag['sql'] ? ' AND '.$frag['sql'] : '');

        return (int) $this->db->fetchOne($sql, $frag['params'], $frag['types']);
    }

    /** Status tuple for option lists; a literal per branch, never interpolated. */
    private static function statusTuple(bool $settled): string
    {
        return $settled ? "('approved', 'rejected')" : "('pending', 'needs_info')";
    }

    /** @return list<string> */
    public function countries(ModerationScope $scope, bool $settled = false): array
    {
        $frag = $scope->sqlFragment('s');
        $sql = 'SELECT DISTINCT s.country_code FROM submission s WHERE s.status IN '.self::statusTuple($settled)." AND s.escalated_at IS NULL AND s.country_code <> ''"
            .('' !== $frag['sql'] ? ' AND '.$frag['sql'] : '');

        return $this->sortLocalized($this->db->fetchFirstColumn($sql, $frag['params'], $frag['types']));
    }

    /** @return list<string> */
    public function regions(ModerationScope $scope, bool $settled = false): array
    {
        $frag = $scope->sqlFragment('s');
        $sql = 'SELECT DISTINCT r.name FROM submission s JOIN region r ON r.id = s.region_id '
            .'WHERE s.status IN '.self::statusTuple($settled).' AND s.escalated_at IS NULL'
            .('' !== $frag['sql'] ? ' AND '.$frag['sql'] : '');

        return $this->sortLocalized($this->db->fetchFirstColumn($sql, $frag['params'], $frag['types']));
    }

    /**
     * @param string               $where  a WHERE body assembled ONLY from
     *                                     class-internal constant fragments
     *                                     (see filtered()/pendingForMap());
     *                                     every user-supplied value is bound
     *                                     via $params, never interpolated
     * @param array<string, mixed> $params bound query parameters
     *
     * @return list<array{id:int,itemId:?int,type:string,letter:string,country:string,region:string,title:string,lat:float,lng:float,who:?string,whoUuid:string,when:string,body:string,rows:list<array{label: string, was: ?string, now: string, diff?: list<array{type: 'eq'|'del'|'ins', text: string}>}>,status:string,asked:?string,riderReply:?string,priorRejection:?array{when:string,note:?string},photos:list<array{id:string,sm:string,lg:string,takenAt:?string,distanceM:?int}>,thread:list<array{who:string,body:string,when:string}>,shape:?array{before: ?array{route: list<array{0:float,1:float}>, grad: list<int|float>, steep: ?array{at:array{0:float,1:float}, pct:string}, point?: array{0:float,1:float}, nothing?: true, cls?: ?string, sm?: ?string}, after: ?array{route: list<array{0:float,1:float}>, grad: list<int|float>, steep: ?array{at:array{0:float,1:float}, pct:string}, point?: array{0:float,1:float}, nothing?: true, cls?: ?string, sm?: ?string}},changes:list<array{key:string,was:?string,now:string}>,linkFlag:?string,bikeway:?array{nearestM:?int,withinM:int},photosHiddenByMove:int,osm:?array{state:string,ref:?string,candidates:list<array{ref:string,name:?string,distanceM:float}>},replaces:list<array{id:int,name:string,from:string,provider:?string,metres:int}>,replacesOsm:?string,addsTo:?array{id:int,name:string},corrected:bool,textTarget:?string,revoked:?array{when:string,reason:string},lang:string,basedOn:?string,code:?string}>
     */
    private function rows(ModerationScope $scope, string $where, array $params, ?int $limit = null, int $offset = 0): array
    {
        $frag = $scope->sqlFragment('s');
        if ('' !== $frag['sql']) {
            $where .= ' AND '.$frag['sql'];
            $params += $frag['params'];
        }
        $rows = $this->db->fetchAllAssociative(
            'SELECT s.id, s.code, s.item_id, s.type, s.letter, s.country_code, COALESCE(r.name, \'\') AS region, s.title, s.status, s.decision_note, s.lang, s.payload->\'_basedOn\'->>\'lang\' AS based_on,
                    ST_Y(s.geom) AS lat, ST_X(s.geom) AS lng, s.user_id, s.created_at, s.changes,
                    COALESCE(s.payload->\'details\'->>\'note\', \'\') AS body,
                    s.payload->\'_bikeway\' AS bikeway,
                    s.payload->\'_replaces\' AS replaces,
                    CASE WHEN s.payload->\'_corrected\' IS NULL THEN 0 ELSE 1 END AS corrected,
                    s.payload->\'_revoked\'->-1 AS revoked,
                    CASE WHEN s.type = \'text\' THEN s.payload->>\'target\' END AS text_target,
                    it.attributes AS item_attributes, it.letter AS item_letter, it.osm_ref, it.osm_checked_at, it.name AS item_name, it.state AS item_state,
                    ST_Y(ST_PointOnSurface(it.geom)) AS item_lat, ST_X(ST_PointOnSurface(it.geom)) AS item_lng,
                    rr.body_text AS rider_reply,
                    u.public_profile, u.display_name, u.uuid AS user_uuid, u.pseudonym,
                    ap.name AS app_name, s.external_author_ref, s.external_author_name
             FROM submission s LEFT JOIN region r ON r.id = s.region_id
                  LEFT JOIN users u ON u.id = s.user_id
                  LEFT JOIN api_app ap ON ap.id = s.api_app_id
                  LEFT JOIN item it ON it.id = s.item_id
                  LEFT JOIN LATERAL (
                      SELECT um.body_text
                      FROM user_message um
                      WHERE um.channel = \'submission\' AND um.ref_id = s.id AND um.sender = \'rider\'
                      ORDER BY um.id DESC
                      LIMIT 1
                  ) rr ON TRUE
             WHERE '.$where.'
             ORDER BY s.created_at DESC, s.id DESC'
             .(null !== $limit ? ' LIMIT :lim OFFSET :off' : ''),
            $params + (null !== $limit ? ['lim' => $limit, 'off' => $offset] : []),
            $frag['types'],
        );
        $now = $this->clock->now();
        $photosBySubmission = $this->pendingPhotos(array_map(
            static fn (array $r): int => (int) $r['id'],
            $rows,
        ));
        $rejectedByItem = $this->priorRejections(array_values(array_unique(array_filter(array_map(
            static fn (array $r): ?int => null !== $r['item_id'] ? (int) $r['item_id'] : null,
            $rows,
        )))));

        $linkFlags = $this->linkFlags($rows);
        $osmBySubmission = $this->osmQuestion($rows);
        $roadsUnder = $this->roadsUnder($rows);

        $threads = $this->threadsFor(array_map(static fn (array $r): int => (int) $r['id'], $rows));

        return array_map(function (array $r) use ($now, $photosBySubmission, $rejectedByItem, $linkFlags, $osmBySubmission, $roadsUnder, $threads): array {
            /* A new road on a stretch we hold adds to that road: the card is that road's change (SameStretchRoad). */
            $road = $roadsUnder[(int) $r['id']] ?? null;
            $newAttributes = null === $road ? null : json_decode((string) $r['item_attributes'], true);
            $added = null === $road ? [] : SameStretchRoad::additions($road['name'], $road['attributes'], (string) $r['item_name'], \is_array($newAttributes) ? $newAttributes : []);

            return [
                'id' => (int) $r['id'],
                /* What the card names it by (SubmissionRef). */
                'code' => (string) $r['code'],
                'itemId' => null !== $r['item_id'] ? (int) $r['item_id'] : null,
                'type' => (string) $r['type'],
                'letter' => (string) $r['letter'],
                'country' => (string) $r['country_code'],
                'region' => (string) $r['region'],
                'title' => (string) $r['title'],
                'lat' => (float) $r['lat'],
                'lng' => (float) $r['lng'],
                'who' => self::submitterLabel($r),
                'whoUuid' => self::submitterUuid($r),
                'when' => RelativeTime::ago(new \DateTimeImmutable((string) $r['created_at']), $now),
                'body' => (string) $r['body'],
                /* What changed, one labelled row per field, as the rider's own list shows it. */
                'rows' => null !== $road
                    ? $this->changeSummary->rowsFor((string) $r['letter'], $added, null)
                    : $this->labelledChanges((string) $r['changes'], (string) $r['letter'], self::textTarget($r['text_target'] ?? null)),
                // needs_info reaches the map only via ?pending=<id>.
                'status' => (string) $r['status'],
                'asked' => null !== $r['decision_note'] && '' !== $r['decision_note'] ? (string) $r['decision_note'] : null,
                'riderReply' => null !== $r['rider_reply'] ? (string) $r['rider_reply'] : null,
                /* Prior rejection on a revived item, if any. */
                'priorRejection' => null !== $r['item_id'] ? ($rejectedByItem[(int) $r['item_id']] ?? null) : null,
                'photos' => $photosBySubmission[(int) $r['id']] ?? [],
                'thread' => $threads[(int) $r['id']] ?? [],
                /* Proposed shape for the drawer before/after switch (docs/specs/moderation-and-contribution.md §5.2b). */
                'shape' => null !== $road
                    ? self::roadSides($road, $added)
                    : self::shapeSides((string) $r['changes'], \is_string($r['item_attributes'] ?? null) ? $r['item_attributes'] : null),
                /* Per-field changes for the drawer; labels stay client-side. */
                'changes' => null !== $road
                    ? self::changeRows(json_encode($added, \JSON_THROW_ON_ERROR))
                    : self::changeRows(
                        (string) $r['changes'],
                        SubmissionType::NewItem->value === (string) $r['type'],
                        null !== $r['item_attributes'] ? (string) $r['item_attributes'] : null,
                    ),
                /* Safe Browsing flag on proposed links; never silently reject. */
                'linkFlag' => $linkFlags[(int) $r['id']] ?? null,
                /* A scenic view far from a bike way that the rider overruled (scenic-views.md). */
                'bikeway' => self::overruledBikeWay($r['bikeway'] ?? null),
                /* Rider photos the proposed pin would hide until a curator confirms them (scenic-views.md §8). */
                'photosHiddenByMove' => self::photosHiddenByMove($r),
                /* The OSM identity of a new place, open or answered (catalog-data-model.md §5b). */
                'osm' => null !== $road ? null : ($osmBySubmission[(int) $r['id']] ?? null),
                /* What approving retires: same OSM point, or ticked by the rider (catalog-data-model.md §5a). */
                'replaces' => null !== $road ? [] : $this->replaces($r),
                /* The OSM point it holds once approved: the free pin that goes (§5a). */
                'replacesOsm' => null !== $road ? null : $this->replacesOsm($r),
                /* The road on the map a new road adds to; its line and OSM answer stay. */
                'addsTo' => null !== $road ? ['id' => $road['id'], 'name' => $road['name']] : null,
                /* A Text proposal a curator corrected before deciding (moderation-and-contribution.md §3.1b). */
                'corrected' => 1 === (int) $r['corrected'],
                /* The language it is written in (moderation-and-contribution.md §3.1d). */
                'lang' => (string) ($r['lang'] ?? 'en'),
                /* The language a translation was made from (§3.1e), else null. */
                'basedOn' => \is_string($r['based_on'] ?? null) ? $r['based_on'] : null,
                /* An approval a curator took back: when and why (moderation-and-contribution.md §5.6). */
                'revoked' => self::revoked($r['revoked'] ?? null, $now),
                /* A Text proposal's town or region, for the row's icon. */
                'textTarget' => self::textTarget($r['text_target'] ?? null),
            ];
        }, $rows);
    }

    /**
     * The served road each waiting new road surface lies on, by submission id (SameStretchRoad).
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, array{id: int, name: string, attributes: array<string, mixed>, route: list<array{0: float, 1: float}>}>
     */
    private function roadsUnder(array $rows): array
    {
        $items = [];
        foreach ($rows as $r) {
            if (SubmissionType::NewItem->value === (string) $r['type'] && null !== $r['item_id']
                && ItemType::RoadSurface->letter() === (string) $r['letter'] && ItemState::Submitted->value === ($r['item_state'] ?? null)
                && \in_array((string) $r['status'], ['pending', 'needs_info'], true)) {
                $items[(int) $r['id']] = (int) $r['item_id'];
            }
        }
        $roads = $this->stretches->servedFor(array_values(array_unique($items)));
        $out = [];
        foreach ($items as $sid => $itemId) {
            if (isset($roads[$itemId])) {
                $out[$sid] = $roads[$itemId];
            }
        }

        return $out;
    }

    /**
     * The places approving this new place would retire, as ReplacedPlaces
     * will retire them: the curator sees the list before deciding.
     *
     * @param array<string, mixed> $r
     *
     * @return list<array{id: int, name: string, from: string, provider: ?string, metres: int}>
     */
    private function replaces(array $r): array
    {
        if (SubmissionType::NewItem->value !== (string) $r['type'] || null === $r['item_id']) {
            return [];
        }
        $ticks = ReplacedPlaces::ticks(null !== ($r['replaces'] ?? null) ? json_decode((string) $r['replaces'], true) : null);

        return $this->replacedPlaces->preview(
            (int) $r['item_id'],
            null !== ($r['osm_ref'] ?? null) ? (string) $r['osm_ref'] : null,
            $ticks,
        );
    }

    /**
     * The OpenStreetMap point this new place takes over once approved, as
     * ReplacedPlaces will hand it over. Null for the place's own answered
     * `osm_ref`: the card's OSM chip names that one already.
     *
     * @param array<string, mixed> $r
     */
    private function replacesOsm(array $r): ?string
    {
        if (SubmissionType::NewItem->value !== (string) $r['type'] || null === $r['item_id']) {
            return null;
        }
        $own = null !== ($r['osm_ref'] ?? null) ? (string) $r['osm_ref'] : null;
        if (null !== $own && null !== ($r['osm_checked_at'] ?? null)) {
            return null;
        }

        return $this->replacedPlaces->takesOsm(
            (int) $r['item_id'],
            $own,
            ReplacedPlaces::ticks(null !== ($r['replaces'] ?? null) ? json_decode((string) $r['replaces'], true) : null),
        );
    }

    /**
     * The OSM identity of every open new place, keyed by submission id
     * (catalog-data-model.md §5b): `open` carries the stored candidate list
     * and waits for an answer, `linked` names the object, `none` records that
     * there is none. Pending and needs-info new places only: a settled row is
     * never asked, so nothing is computed or stored for it, and an edit of
     * the same item carries no question. The drawer, where the decision is
     * made, and the queue card both read this one shape.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, array{state: string, ref: ?string, candidates: list<array{ref: string, name: ?string, distanceM: float}>}>
     */
    private function osmQuestion(array $rows): array
    {
        $openItems = [];
        $out = [];
        foreach ($rows as $r) {
            if (SubmissionType::NewItem->value !== (string) $r['type']
                || null === $r['item_id']
                || !\in_array((string) $r['status'], ['pending', 'needs_info'], true)) {
                continue;
            }
            $sid = (int) $r['id'];
            if (null === $r['osm_checked_at']) {
                $openItems[$sid] = (int) $r['item_id'];
                $out[$sid] = ['state' => 'open', 'ref' => null, 'candidates' => []];
            } elseif (\is_string($r['osm_ref']) && '' !== $r['osm_ref']) {
                $out[$sid] = ['state' => 'linked', 'ref' => $r['osm_ref'], 'candidates' => []];
            } else {
                $out[$sid] = ['state' => 'none', 'ref' => null, 'candidates' => []];
            }
        }
        // Stored once per row, never asked of the coverage table per view.
        $lists = $this->osmCandidates->forItems(array_values(array_unique($openItems)));
        foreach ($openItems as $sid => $itemId) {
            $out[$sid]['candidates'] = $lists[$itemId] ?? [];
        }

        return $out;
    }

    /**
     * How many rider photos the item shows now and would no longer show at the
     * pin this submission proposes: 0 without a `location` change or a target
     * item. PhotoValidator::hiddenByMove() decides, so only a scenic view hides
     * any.
     *
     * @param array<string, mixed> $r one row of rows()
     */
    private static function photosHiddenByMove(array $r): int
    {
        if (!\is_string($r['item_attributes'] ?? null) || !is_numeric($r['item_lat'] ?? null) || !is_numeric($r['item_lng'] ?? null)) {
            return 0;
        }
        $changes = json_decode((string) $r['changes'], true);
        $now = \is_array($changes) && \is_array($changes[Item::LOCATION_FIELD] ?? null) ? ($changes[Item::LOCATION_FIELD]['now'] ?? null) : null;
        $parts = \is_string($now) ? array_map('trim', explode(',', $now)) : [];
        if (2 !== \count($parts) || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
            return 0;
        }
        $attributes = json_decode($r['item_attributes'], true);
        if (!\is_array($attributes)) {
            return 0;
        }

        $letter = (string) $r['item_letter'];

        /* @var array<string, mixed> $attributes */
        return PhotoValidator::hiddenByMove(
            $attributes,
            new PhotoPlace($letter, (float) $r['item_lat'], (float) $r['item_lng']),
            new PhotoPlace($letter, (float) $parts[0], (float) $parts[1]),
        );
    }

    /**
     * The bike-way reading a rider overruled, or null when there is nothing to say.
     *
     * @return array{nearestM: ?int, withinM: int}|null
     */
    private static function overruledBikeWay(mixed $raw): ?array
    {
        $reading = \is_string($raw) ? json_decode($raw, true) : null;
        if (!\is_array($reading) || true !== ($reading['far'] ?? null) || true !== ($reading['overruled'] ?? null)) {
            return null;
        }

        return [
            'nearestM' => is_numeric($reading['nearestM'] ?? null) ? (int) $reading['nearestM'] : null,
            'withinM' => is_numeric($reading['withinM'] ?? null) ? (int) $reading['withinM'] : 250,
        ];
    }

    /**
     * Worst link verdict per submission, one query for the page.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, string>
     */
    private function linkFlags(array $rows): array
    {
        $bySubmission = [];
        foreach ($rows as $r) {
            /** @var array<string, mixed> $changes */
            $changes = json_decode((string) $r['changes'], true) ?: [];
            $links = \is_array($changes['links'] ?? null) ? ($changes['links']['now'] ?? null) : null;
            $urls = SafeBrowsing::urlsIn($links);
            // A region's history text cites in place: its links are in the words (§3.1c).
            foreach ($changes as $key => $pair) {
                if (null !== PlaceText::storyLangOfKey((string) $key) && \is_array($pair) && \is_string($pair['now'] ?? null)) {
                    $urls = array_values(array_unique([...$urls, ...array_column(RegionStory::links($pair['now']), 'href')]));
                }
            }
            if ([] !== $urls) {
                $bySubmission[(int) $r['id']] = $urls;
            }
        }
        if ([] === $bySubmission) {
            return [];
        }

        // A verdict older than it may be used is asked again: the terms allow
        // no "unsafe" on information older than 30 minutes (LinkSafety).
        $verdicts = $this->linkSafety->verdicts(array_values(array_unique(array_merge(...array_values($bySubmission)))));

        $flags = [];
        foreach ($bySubmission as $id => $urls) {
            $flags[$id] = SafeBrowsing::worst(array_intersect_key($verdicts, array_flip($urls)));
        }

        return $flags;
    }

    /**
     * The submitter's desk name (DeskRider: display name when public, else
     * pseudonym); null when the account no longer exists, for the view to
     * write the removed label. A partner app's contribution names its author
     * and the app (DeskRider::ofApp()).
     *
     * @param array<string, mixed> $row
     */
    private static function submitterLabel(array $row): ?string
    {
        if (\is_string($row['app_name'] ?? null)) {
            return DeskRider::ofApp($row['external_author_name'] ?? null, $row['external_author_ref'] ?? null, $row['app_name'])['name'];
        }

        return DeskRider::of($row['pseudonym'] ?? null, $row['display_name'] ?? null, $row['public_profile'] ?? null, $row['user_uuid'] ?? null)['name'];
    }

    /**
     * The latest revoke of a submission's approval, for its card: how long
     * ago and the reason; null when its approval was never taken back.
     *
     * @return array{when: string, reason: string}|null
     */
    private static function revoked(mixed $raw, \DateTimeImmutable $now): ?array
    {
        $last = \is_string($raw) ? json_decode($raw, true) : null;
        if (!\is_array($last) || !\is_string($last['at'] ?? null)) {
            return null;
        }
        try {
            $at = new \DateTimeImmutable($last['at']);
        } catch (\Exception) {
            return null;
        }

        return ['when' => RelativeTime::ago($at, $now), 'reason' => \is_string($last['reason'] ?? null) ? $last['reason'] : ''];
    }

    /** A Text proposal's target when it is one the row can draw, else null. */
    private static function textTarget(mixed $raw): ?string
    {
        return \is_string($raw) && isset(PlaceText::ICONS[$raw]) ? $raw : null;
    }

    /**
     * The submitter's profile uuid when the desk may link their name (DeskRider), else ''.
     *
     * @param array<string, mixed> $row
     */
    private static function submitterUuid(array $row): string
    {
        return DeskRider::of($row['pseudonym'] ?? null, $row['display_name'] ?? null, $row['public_profile'] ?? null, $row['user_uuid'] ?? null)['uuid'] ?? '';
    }

    /**
     * Photos per submission: `sm` thumbnail + `lg` lightbox; never `orig`
     * (docs/specs/photo-uploads.md §5).
     *
     * @param list<int> $submissionIds
     *
     * @return array<int, list<array{id:string,sm:string,lg:string,takenAt:?string,distanceM:?int}>>
     */
    private function pendingPhotos(array $submissionIds, bool $settled = false): array
    {
        if ([] === $submissionIds) {
            return [];
        }

        /* Open queue: pending; history: approved. pending_scan has no objects. */
        $statuses = $settled ? ['approved'] : ['pending'];
        $rows = $this->db->fetchAllAssociative(
            'SELECT id, submission_id, storage_bucket, revision, taken_at, gps_distance_m
             FROM media_upload
             WHERE status IN (:statuses) AND revision IS NOT NULL AND submission_id IN (:ids)
             ORDER BY created_at ASC, id ASC',
            ['ids' => $submissionIds, 'statuses' => $statuses],
            ['ids' => ArrayParameterType::INTEGER, 'statuses' => ArrayParameterType::STRING],
        );

        $bySubmission = [];
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            $takenAt = null !== $row['taken_at']
                ? (new \DateTimeImmutable((string) $row['taken_at']))->format('Y-m')
                : null;
            $prefix = MediaUpload::prefixFor($id, (string) $row['revision']);
            $bySubmission[(int) $row['submission_id']][] = [
                'id' => $id,
                'sm' => $this->mediaStorage->url((string) $row['storage_bucket'], $prefix, 'sm'),
                'lg' => $this->mediaStorage->url((string) $row['storage_bucket'], $prefix, 'lg'),
                'takenAt' => $takenAt,
                'distanceM' => null !== $row['gps_distance_m'] ? (int) $row['gps_distance_m'] : null,
            ];
        }

        return $bySubmission;
    }

    /**
     * Most recent rejection per item, for revived materializations.
     *
     * @param list<int> $itemIds
     *
     * @return array<int, array{when:string, note:?string}>
     */
    private function priorRejections(array $itemIds): array
    {
        if ([] === $itemIds) {
            return [];
        }

        $rows = $this->db->fetchAllAssociative(
            'SELECT DISTINCT ON (s.item_id) s.item_id, s.decided_at, s.decision_note
             FROM submission s
             WHERE s.item_id IN (:ids) AND s.status = \'rejected\'
             ORDER BY s.item_id, s.decided_at DESC NULLS LAST, s.id DESC',
            ['ids' => $itemIds],
            ['ids' => ArrayParameterType::INTEGER],
        );

        $byItem = [];
        foreach ($rows as $row) {
            $note = trim((string) ($row['decision_note'] ?? ''));
            $byItem[(int) $row['item_id']] = [
                // ISO; formatted at render time, never here.
                'when' => null !== $row['decided_at']
                    ? (new \DateTimeImmutable((string) $row['decided_at']))->format(\DateTimeInterface::ATOM)
                    : '',
                'note' => '' !== $note ? $note : null,
            ];
        }

        return $byItem;
    }

    /**
     * @param list<mixed> $values
     *
     * @return list<string>
     */
    private function sortLocalized(array $values): array
    {
        $strings = array_map(strval(...), $values);
        $this->collator ??= new \Collator('en');
        $this->collator->sort($strings);

        return array_values($strings);
    }

    /** A smoothness label as the surface layer keys its dots: `Very bad` -> `very_bad`. */
    private static function smoothnessKey(?string $smoothness): ?string
    {
        return null === $smoothness ? null : str_replace(' ', '_', strtolower(trim($smoothness)));
    }

    /**
     * Before/after geometry a submission proposes, or null.
     *
     * @return array{before: ?array{route: list<array{0:float,1:float}>, grad: list<int|float>, steep: ?array{at:array{0:float,1:float}, pct:string}, point?: array{0:float,1:float}, nothing?: true, cls?: ?string, sm?: ?string}, after: ?array{route: list<array{0:float,1:float}>, grad: list<int|float>, steep: ?array{at:array{0:float,1:float}, pct:string}, point?: array{0:float,1:float}, nothing?: true, cls?: ?string, sm?: ?string}}|null
     */
    private static function shapeSides(string $changesJson, ?string $itemAttributesJson = null): ?array
    {
        /** @var array<string, array{was: mixed, now: mixed}> $changes */
        $changes = json_decode($changesJson, true) ?: [];

        /* A moved pin is a shape too. */
        if (isset($changes['location'])) {
            $point = static function (string $key) use ($changes): ?array {
                $raw = $changes['location'][$key] ?? null;
                if (!\is_string($raw)) {
                    return null;
                }
                $parts = array_map('trim', explode(',', $raw));
                if (2 !== \count($parts) || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
                    return null;
                }

                // `point`, not `route`: one position, not a line.
                return ['point' => [(float) $parts[0], (float) $parts[1]], 'route' => [], 'grad' => [], 'steep' => null];
            };
            $before = $point('was');
            $after = $point('now');

            return (null === $before && null === $after) ? null : ['before' => $before, 'after' => $after];
        }

        /* A road-surface stretch is a shape too. */
        if (isset($changes['segment'])) {
            /** @var array<string, mixed> $attrs */
            $attrs = \is_string($itemAttributesJson) ? (json_decode($itemAttributesJson, true) ?: []) : [];
            // A side's value: the change's own, else the place's (a new place holds what it proposes).
            $look = static function (string $field, string $key) use ($changes, $attrs): ?string {
                $v = \array_key_exists($field, $changes) ? ($changes[$field][$key] ?? null) : ($attrs[$field] ?? null);

                return \is_string($v) && '' !== $v ? $v : null;
            };
            $seg = static function (string $key) use ($changes, $look): ?array {
                $side = $changes['segment'][$key] ?? null;
                if (!\is_array($side)) {
                    return null;
                }
                // Routed path when present, else the two taps.
                $line = \is_array($side['line'] ?? null) ? $side['line'] : null;
                if (null === $line) {
                    $a = $side['a'] ?? null;
                    $b = $side['b'] ?? null;
                    if (!\is_array($a) || !\is_array($b)) {
                        return null;
                    }
                    $line = [$a, $b];
                }
                // Stored [lng,lat]; renderer expects [lat,lng].
                $route = [];
                foreach ($line as $point) {
                    if (\is_array($point) && 2 === \count($point) && is_numeric($point[0]) && is_numeric($point[1])) {
                        $route[] = [(float) $point[1], (float) $point[0]];
                    }
                }

                // Drawn as the surface layer draws it: the class colour and the smoothness dots.
                return \count($route) >= 2
                    ? ['route' => $route, 'grad' => [], 'steep' => null, 'cls' => SurfaceVocabulary::tileClassFor($look('surface', $key)), 'sm' => self::smoothnessKey($look('smoothness', $key))]
                    : null;
            };
            $before = $seg('was');
            $after = $seg('now');
            /* A new stretch has nothing of ours before it: the Before side draws nothing, and the map's own surface
               layer shows the road as OpenStreetMap has it (red dots where it records no surface). The route stays,
               so the map can frame the side. */
            if (null === $before && null !== $after) {
                $before = ['route' => $after['route'], 'grad' => [], 'steep' => null, 'nothing' => true];
            }
            if (null === $after && null === $before) {
                return null;
            }

            return ['before' => $before, 'after' => $after];
        }

        if (!isset($changes['route']) && !isset($changes['steep'])) {
            return null;
        }

        $side = static function (string $key) use ($changes): ?array {
            $route = $changes['route'][$key] ?? null;
            if (!\is_array($route) || [] === $route) {
                return null;
            }
            $grad = $changes['grad'][$key] ?? null;
            $steep = $changes['steep'][$key] ?? null;

            return [
                'route' => array_values(array_filter($route, static fn (mixed $p): bool => \is_array($p) && 2 === \count($p))),
                'grad' => \is_array($grad) ? array_values(array_filter($grad, is_numeric(...))) : [],
                'steep' => \is_array($steep) && isset($steep['at']) ? $steep : null,
            ];
        };

        $before = $side('was');
        $after = $side('now');

        return (null === $before && null === $after) ? null : ['before' => $before, 'after' => $after];
    }

    /**
     * Before/after of a new road added to the road it lies on: the road's own line both sides, as the map draws it
     * now and with the values the new road brings.
     *
     * @param array{id: int, name: string, attributes: array<string, mixed>, route: list<array{0: float, 1: float}>} $road
     * @param array<string, array{was: mixed, now: mixed}>                                                           $added
     *
     * @return array{before: array{route: list<array{0:float,1:float}>, grad: list<int|float>, steep: null, cls: ?string, sm: ?string}, after: array{route: list<array{0:float,1:float}>, grad: list<int|float>, steep: null, cls: ?string, sm: ?string}}|null
     */
    private static function roadSides(array $road, array $added): ?array
    {
        if (\count($road['route']) < 2) {
            return null;
        }
        $side = static function (array $attrs) use ($road): array {
            $surface = $attrs['surface'] ?? null;
            $smoothness = $attrs['smoothness'] ?? null;

            return [
                'route' => $road['route'], 'grad' => [], 'steep' => null,
                'cls' => SurfaceVocabulary::tileClassFor(\is_string($surface) ? $surface : null),
                'sm' => self::smoothnessKey(\is_string($smoothness) ? $smoothness : null),
            ];
        };
        $after = $road['attributes'];
        foreach ($added as $field => $pair) {
            $after[$field] = $pair['now'];
        }

        return ['before' => $side($road['attributes']), 'after' => $side($after)];
    }

    /**
     * Per-field changes. `was` is null when the field had no previous value.
     *
     * @return list<array{key: string, was: ?string, now: string}>
     */
    private static function changeRows(string $changesJson, bool $isNew = false, ?string $itemAttrsJson = null): array
    {
        /** @var array<string, mixed> $changes */
        $changes = json_decode($changesJson, true) ?: [];

        /* A NEW submission proposes the whole item, so the item IS the
           proposal: while it waits it sits in state `submitted` holding exactly
           what the rider asked for, and there is nothing to diff it against.
           Reading it directly also survives a revision, which re-diffs against
           the item and therefore records nothing for the fields it already
           carries. A rider who filed a road and then only lengthened it left
           the curator a shape and no values at all (owner-reported
           2026-08-31); mergeChanges() stops that happening again, and this is
           what shows the submissions it already happened to. */
        if ($isNew && null !== $itemAttrsJson) {
            /** @var array<string, mixed> $attrs */
            $attrs = json_decode($itemAttrsJson, true) ?: [];
            $changes = array_map(static fn (mixed $v): array => ['was' => null, 'now' => $v], $attrs);
        }

        $out = [];
        foreach ($changes as $field => $pair) {
            // Geometry is reviewed on the map, never as text.
            if (\in_array($field, self::SHAPE_FIELDS, true)) {
                continue;
            }
            // A field nobody gave is no row (a road's OSM ways: the OSM chip names them).
            if (\in_array($field, ChangeValue::NOT_A_ROW, true)) {
                continue;
            }
            // Skip a payload that is not {was, now}.
            if (!\is_array($pair)) {
                continue;
            }
            $was = $pair['was'] ?? null;
            $out[] = [
                'key' => (string) $field,
                'was' => null === $was || '' === $was ? null : ChangeValue::format((string) $field, $was),
                'now' => ChangeValue::format((string) $field, $pair['now'] ?? null),
            ];
        }

        return $out;
    }
}
