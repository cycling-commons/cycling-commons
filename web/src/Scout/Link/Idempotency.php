<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Scout\Link;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * One answer per Idempotency-Key and rider, for 14 days: a retry of the same
 * upload gets the first answer back instead of a second draft or photo.
 *
 * The key row is claimed before the work starts, so two copies of one request
 * arriving together cannot both do it.
 *
 * @see docs/specs/scout-app-link.md §4.3
 *
 * @api
 */
final readonly class Idempotency
{
    public const int KEEP_DAYS = 14;

    public function __construct(
        private Connection $db,
        private ClockInterface $clock,
    ) {
    }

    /** A usable key: 64 lowercase hex characters, as the app sends a SHA-256. */
    public static function valid(string $key): bool
    {
        return 1 === preg_match('/^[0-9a-f]{64}$/', $key);
    }

    /**
     * Claim the key. Null: it is ours, do the work. Otherwise the stored
     * answer, or `['pending' => true]` while the first copy is still working.
     *
     * @return array<string, mixed>|null
     */
    public function claim(int $userId, string $scope, string $key): ?array
    {
        $hash = hash('sha256', $key);
        $claimed = $this->db->executeStatement(
            'INSERT INTO api_idempotency (user_id, scope, key_hash, created_at) VALUES (:u, :s, :h, :at) ON CONFLICT DO NOTHING',
            ['u' => $userId, 's' => $scope, 'h' => $hash, 'at' => $this->clock->now()->format(\DATE_ATOM)],
        );
        if ($claimed > 0) {
            return null;
        }
        // A first copy that died mid-work never answers; after five minutes a retry takes the key over.
        $takenOver = $this->db->executeStatement(
            'UPDATE api_idempotency SET created_at = :at WHERE user_id = :u AND scope = :s AND key_hash = :h AND response IS NULL AND created_at < :stale',
            ['at' => $this->clock->now()->format(\DATE_ATOM), 'u' => $userId, 's' => $scope, 'h' => $hash, 'stale' => $this->clock->now()->modify('-5 minutes')->format(\DATE_ATOM)],
        );
        if ($takenOver > 0) {
            return null;
        }
        $stored = $this->db->fetchOne('SELECT response::text FROM api_idempotency WHERE user_id = :u AND scope = :s AND key_hash = :h', ['u' => $userId, 's' => $scope, 'h' => $hash]);
        $answer = \is_string($stored) ? json_decode($stored, true) : null;

        return \is_array($answer) ? $answer : ['pending' => true];
    }

    /** @param array<string, mixed> $response */
    public function store(int $userId, string $scope, string $key, int $status, array $response): void
    {
        $this->db->executeStatement(
            'UPDATE api_idempotency SET status = :st, response = CAST(:r AS jsonb) WHERE user_id = :u AND scope = :s AND key_hash = :h',
            ['st' => $status, 'r' => json_encode($response, \JSON_THROW_ON_ERROR), 'u' => $userId, 's' => $scope, 'h' => hash('sha256', $key)],
        );
    }

    /** The work failed: free the key so a corrected retry is not answered with nothing. */
    public function release(int $userId, string $scope, string $key): void
    {
        $this->db->executeStatement(
            'DELETE FROM api_idempotency WHERE user_id = :u AND scope = :s AND key_hash = :h AND response IS NULL',
            ['u' => $userId, 's' => $scope, 'h' => hash('sha256', $key)],
        );
    }

    /** @return int keys dropped */
    public function sweep(): int
    {
        return (int) $this->db->executeStatement(
            'DELETE FROM api_idempotency WHERE created_at < :cutoff',
            ['cutoff' => $this->clock->now()->modify('-'.self::KEEP_DAYS.' days')->format(\DATE_ATOM)],
        );
    }
}
