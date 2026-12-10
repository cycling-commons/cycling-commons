<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Scout\Link;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * The OAuth 2.0 state of the Scout app sign-in: one-time codes, sign-ins
 * (grants) and their tokens. A code or token is shown once and stored only as
 * its SHA-256, like a partner key, so a database read hands nobody a working
 * credential.
 *
 * A refresh token works once. Using it returns a new pair; using it a second
 * time means somebody kept a copy, so the whole sign-in is revoked.
 *
 * @see docs/specs/scout-app-link.md §3
 *
 * @api
 */
final readonly class OAuthServer
{
    public const int CODE_TTL = 300;
    public const int ACCESS_TTL = 3600;
    public const int REFRESH_TTL = 2592000;

    private const string ACCESS_PREFIX = 'cca_';
    private const string REFRESH_PREFIX = 'ccr_';

    public function __construct(
        private Connection $db,
        private ClockInterface $clock,
    ) {
    }

    /** @param list<string> $scopes */
    public function consentCovers(int $userId, string $clientId, array $scopes): bool
    {
        $stored = $this->db->fetchOne('SELECT scopes::text FROM oauth_consent WHERE user_id = :u AND client_id = :c', ['u' => $userId, 'c' => $clientId]);
        if (false === $stored) {
            return false;
        }
        $have = json_decode((string) $stored, true);

        return \is_array($have) && [] === array_diff($scopes, $have);
    }

    /** @param list<string> $scopes */
    public function recordConsent(int $userId, string $clientId, array $scopes): void
    {
        $this->db->executeStatement(
            'INSERT INTO oauth_consent (user_id, client_id, scopes, granted_at) VALUES (:u, :c, CAST(:s AS jsonb), :at)
             ON CONFLICT (user_id, client_id) DO UPDATE SET scopes = EXCLUDED.scopes, granted_at = EXCLUDED.granted_at',
            ['u' => $userId, 'c' => $clientId, 's' => self::scopesJson($scopes), 'at' => $this->now()],
        );
    }

    /** @param list<string> $scopes */
    public function issueCode(int $userId, string $clientId, array $scopes, string $redirectUri, string $challenge): string
    {
        $code = self::random('');
        $this->db->executeStatement(
            'INSERT INTO oauth_code (code_hash, user_id, client_id, scopes, redirect_uri, code_challenge, expires_at)
             VALUES (:h, :u, :c, CAST(:s AS jsonb), :r, :ch, :exp)',
            [
                'h' => hash('sha256', $code), 'u' => $userId, 'c' => $clientId, 's' => self::scopesJson($scopes),
                'r' => $redirectUri, 'ch' => $challenge, 'exp' => $this->at(self::CODE_TTL),
            ],
        );

        return $code;
    }

    /**
     * Trade a code for a first token pair. The code is deleted whatever the
     * outcome: it works once, and a failed try does not leave it for another.
     */
    public function exchangeCode(string $code, string $clientId, string $redirectUri, string $verifier): ?TokenPair
    {
        if (1 !== preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) || \strlen($code) > 200) {
            return null;
        }

        /** @var array{user_id: int|string, client_id: string, scopes: string, redirect_uri: string, code_challenge: string, expires_at: string}|false $row */
        $row = $this->db->fetchAssociative(
            'DELETE FROM oauth_code WHERE code_hash = :h RETURNING user_id, client_id, scopes::text AS scopes, redirect_uri, code_challenge, expires_at',
            ['h' => hash('sha256', $code)],
        );
        if (false === $row
            || new \DateTimeImmutable($row['expires_at']) <= $this->clock->now()
            || !hash_equals($row['client_id'], $clientId)
            || !hash_equals($row['redirect_uri'], $redirectUri)
            || !hash_equals($row['code_challenge'], self::challengeOf($verifier))) {
            return null;
        }
        $scopes = self::decodeScopes($row['scopes']);
        $grantId = (int) $this->db->fetchOne(
            'INSERT INTO oauth_grant (user_id, client_id, scopes, created_at, last_used_at) VALUES (:u, :c, CAST(:s AS jsonb), :at, :at) RETURNING id',
            ['u' => (int) $row['user_id'], 'c' => $clientId, 's' => self::scopesJson($scopes), 'at' => $this->now()],
        );

        return $this->issuePair($grantId, $scopes);
    }

    /**
     * A new pair for a refresh token; null for an unknown, expired, revoked
     * or foreign one. A refresh token seen a second time revokes its sign-in.
     */
    public function refresh(string $refreshToken, string $clientId): ?TokenPair
    {
        if (!str_starts_with($refreshToken, self::REFRESH_PREFIX) || \strlen($refreshToken) > 200) {
            return null;
        }

        return $this->db->transactional(function () use ($refreshToken, $clientId): ?TokenPair {
            /** @var array{grant_id: int|string, expires_at: string, used_at: string|null, client_id: string, scopes: string, revoked_at: string|null}|false $row */
            $row = $this->db->fetchAssociative(
                "SELECT t.grant_id, t.expires_at, t.used_at, g.client_id, g.scopes::text AS scopes, g.revoked_at
                 FROM oauth_token t JOIN oauth_grant g ON g.id = t.grant_id
                 WHERE t.token_hash = :h AND t.kind = 'refresh' FOR UPDATE OF t, g",
                ['h' => hash('sha256', $refreshToken)],
            );
            if (false === $row || null !== $row['revoked_at'] || !hash_equals($row['client_id'], $clientId)) {
                return null;
            }
            $grantId = (int) $row['grant_id'];
            if (null !== $row['used_at']) {
                $this->revokeGrantId($grantId);

                return null;
            }
            if (new \DateTimeImmutable($row['expires_at']) <= $this->clock->now()) {
                return null;
            }
            $this->db->executeStatement('UPDATE oauth_token SET used_at = :at WHERE token_hash = :h', ['at' => $this->now(), 'h' => hash('sha256', $refreshToken)]);
            $this->db->executeStatement('UPDATE oauth_grant SET last_used_at = :at WHERE id = :id', ['at' => $this->now(), 'id' => $grantId]);

            return $this->issuePair($grantId, self::decodeScopes($row['scopes']));
        });
    }

    /**
     * RFC 7009: signing out with either token ends the whole sign-in. A token
     * that is unknown or belongs to another app changes nothing.
     */
    public function revokeToken(string $token, string $clientId): void
    {
        if (\strlen($token) > 200) {
            return;
        }
        $grant = $this->db->fetchAssociative(
            'SELECT g.id, g.client_id FROM oauth_token t JOIN oauth_grant g ON g.id = t.grant_id WHERE t.token_hash = :h',
            ['h' => hash('sha256', $token)],
        );
        if (false !== $grant && hash_equals((string) $grant['client_id'], $clientId)) {
            $this->revokeGrantId((int) $grant['id']);
        }
    }

    /** Who a live access token signs in, and with what; null otherwise. */
    public function authenticate(string $accessToken): ?AccessContext
    {
        if (!str_starts_with($accessToken, self::ACCESS_PREFIX) || \strlen($accessToken) > 200) {
            return null;
        }
        /** @var array{grant_id: int|string, user_id: int|string, client_id: string, scopes: string, last_used_at: string|null}|false $row */
        $row = $this->db->fetchAssociative(
            "SELECT g.id AS grant_id, g.user_id, g.client_id, g.scopes::text AS scopes, g.last_used_at
             FROM oauth_token t JOIN oauth_grant g ON g.id = t.grant_id
             WHERE t.token_hash = :h AND t.kind = 'access' AND t.expires_at > :now AND g.revoked_at IS NULL",
            ['h' => hash('sha256', $accessToken), 'now' => $this->now()],
        );
        if (false === $row) {
            return null;
        }
        // At most one write a minute per sign-in: enough for Settings to say when it was last used.
        $this->db->executeStatement(
            "UPDATE oauth_grant SET last_used_at = :at WHERE id = :id AND (last_used_at IS NULL OR last_used_at < CAST(:at AS timestamptz) - interval '1 minute')",
            ['at' => $this->now(), 'id' => (int) $row['grant_id']],
        );

        return new AccessContext((int) $row['user_id'], self::decodeScopes($row['scopes']));
    }

    /**
     * The rider's live sign-ins, newest first, for Settings.
     *
     * @return list<array{id: int, client_id: string, created_at: string, last_used_at: string|null}>
     */
    public function grantsFor(int $userId): array
    {
        /** @var list<array{id: int|string, client_id: string, created_at: string, last_used_at: string|null}> $rows */
        $rows = $this->db->fetchAllAssociative(
            "SELECT g.id, g.client_id, g.created_at, g.last_used_at FROM oauth_grant g
             WHERE g.user_id = :u AND g.revoked_at IS NULL
               AND EXISTS (SELECT 1 FROM oauth_token t WHERE t.grant_id = g.id AND t.expires_at > :now AND (t.kind = 'access' OR t.used_at IS NULL))
             ORDER BY g.created_at DESC, g.id DESC",
            ['u' => $userId, 'now' => $this->now()],
        );

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'client_id' => $r['client_id'], 'created_at' => $r['created_at'], 'last_used_at' => $r['last_used_at']], $rows);
    }

    /**
     * The rider removes one app in Settings: its sign-in ends and the next
     * sign-in asks Allow again.
     *
     * @return bool whether the rider had that live sign-in
     */
    public function revokeGrant(int $userId, int $grantId): bool
    {
        return $this->db->transactional(function () use ($userId, $grantId): bool {
            $clientId = $this->db->fetchOne(
                'UPDATE oauth_grant SET revoked_at = :at WHERE id = :id AND user_id = :u AND revoked_at IS NULL RETURNING client_id',
                ['at' => $this->now(), 'id' => $grantId, 'u' => $userId],
            );
            if (false === $clientId) {
                return false;
            }
            $this->db->executeStatement('DELETE FROM oauth_consent WHERE user_id = :u AND client_id = :c', ['u' => $userId, 'c' => $clientId]);
            $this->db->executeStatement('DELETE FROM oauth_code WHERE user_id = :u AND client_id = :c', ['u' => $userId, 'c' => $clientId]);

            return true;
        });
    }

    /** Every sign-in of the rider ends and every app asks Allow again: a password change, a reset, a removal. */
    public function revokeAllFor(int $userId): int
    {
        $this->db->executeStatement('DELETE FROM oauth_code WHERE user_id = :u', ['u' => $userId]);
        $this->db->executeStatement('DELETE FROM oauth_consent WHERE user_id = :u', ['u' => $userId]);

        return (int) $this->db->executeStatement(
            'UPDATE oauth_grant SET revoked_at = :at WHERE user_id = :u AND revoked_at IS NULL',
            ['at' => $this->now(), 'u' => $userId],
        );
    }

    /** Nothing of the rider's app sign-ins stays: account removal. */
    public function forget(int $userId): void
    {
        $this->db->executeStatement('DELETE FROM oauth_code WHERE user_id = :u', ['u' => $userId]);
        $this->db->executeStatement('DELETE FROM oauth_grant WHERE user_id = :u', ['u' => $userId]);
        $this->db->executeStatement('DELETE FROM oauth_consent WHERE user_id = :u', ['u' => $userId]);
    }

    /**
     * Drop what can no longer sign anybody in: expired codes and tokens, and
     * sign-ins that are revoked or have no live token left.
     *
     * @return int sign-ins removed
     */
    public function sweep(): int
    {
        $now = $this->now();
        $this->db->executeStatement('DELETE FROM oauth_code WHERE expires_at <= :now', ['now' => $now]);
        $this->db->executeStatement("DELETE FROM oauth_token WHERE expires_at <= :now OR (kind = 'refresh' AND used_at IS NOT NULL AND used_at < CAST(:now AS timestamptz) - interval '30 days')", ['now' => $now]);

        return (int) $this->db->executeStatement(
            "DELETE FROM oauth_grant g WHERE g.revoked_at IS NOT NULL
                OR (g.created_at < CAST(:now AS timestamptz) - interval '1 day'
                    AND NOT EXISTS (SELECT 1 FROM oauth_token t WHERE t.grant_id = g.id AND t.expires_at > :now AND (t.kind = 'access' OR t.used_at IS NULL)))",
            ['now' => $now],
        );
    }

    /**
     * The rider's sign-ins and consents, for the data export. Never a token.
     *
     * @return array{sign_ins: list<array<string, mixed>>, consents: list<array<string, mixed>>}
     */
    public function exportFor(int $userId): array
    {
        return [
            'sign_ins' => $this->db->fetchAllAssociative('SELECT client_id, scopes::text AS scopes, created_at, last_used_at, revoked_at FROM oauth_grant WHERE user_id = :u ORDER BY created_at', ['u' => $userId]),
            'consents' => $this->db->fetchAllAssociative('SELECT client_id, scopes::text AS scopes, granted_at FROM oauth_consent WHERE user_id = :u ORDER BY granted_at', ['u' => $userId]),
        ];
    }

    /** RFC 7636 S256: BASE64URL(SHA256(verifier)), no padding. */
    public static function challengeOf(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /** @param list<string> $scopes */
    private function issuePair(int $grantId, array $scopes): TokenPair
    {
        $access = self::random(self::ACCESS_PREFIX);
        $refresh = self::random(self::REFRESH_PREFIX);
        $this->db->executeStatement(
            "INSERT INTO oauth_token (token_hash, grant_id, kind, expires_at) VALUES (:a, :g, 'access', :ae), (:r, :g, 'refresh', :re)",
            ['a' => hash('sha256', $access), 'r' => hash('sha256', $refresh), 'g' => $grantId, 'ae' => $this->at(self::ACCESS_TTL), 're' => $this->at(self::REFRESH_TTL)],
        );

        return new TokenPair($access, $refresh, self::ACCESS_TTL, $scopes);
    }

    private function revokeGrantId(int $grantId): void
    {
        $this->db->executeStatement('UPDATE oauth_grant SET revoked_at = :at WHERE id = :id AND revoked_at IS NULL', ['at' => $this->now(), 'id' => $grantId]);
    }

    private static function random(string $prefix): string
    {
        return $prefix.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** @param list<string> $scopes */
    private static function scopesJson(array $scopes): string
    {
        return json_encode($scopes, \JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private static function decodeScopes(string $json): array
    {
        $scopes = json_decode($json, true);

        return \is_array($scopes) ? array_values(array_filter($scopes, is_string(...))) : [];
    }

    private function now(): string
    {
        return $this->clock->now()->format(\DATE_ATOM);
    }

    private function at(int $seconds): string
    {
        return $this->clock->now()->modify('+'.$seconds.' seconds')->format(\DATE_ATOM);
    }
}
