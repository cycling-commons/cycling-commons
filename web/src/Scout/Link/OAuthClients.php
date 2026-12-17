<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Scout\Link;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The Scout apps that may sign a rider in: pre-issued public clients, each
 * with its exact redirect URIs. Which of them this instance accepts is
 * deployment config (`CC_SCOUT_CLIENTS`), so a staging build cannot sign in
 * on production and the other way round.
 *
 * @see docs/specs/scout-app-link.md §3.2
 *
 * @api
 */
final readonly class OAuthClients
{
    public const string SCOPE_TAGS = 'tags:create';
    public const string SCOPE_PHOTOS = 'photos:create';
    /** @see docs/specs/traffic-measurements.md §12.1 */
    public const string SCOPE_TRAFFIC = 'traffic:create';

    /** Every scope a Scout app may hold. */
    public const array SCOPES = [self::SCOPE_TAGS, self::SCOPE_PHOTOS, self::SCOPE_TRAFFIC];

    /** @var array<string, array{name: string, redirect_uris: list<string>}> */
    private const array KNOWN = [
        'scout-android' => [
            'name' => 'Scout for Android',
            'redirect_uris' => ['org.cyclingcommons.scout://oauth/callback'],
        ],
        'scout-android-staging' => [
            'name' => 'Scout for Android (staging)',
            'redirect_uris' => ['org.cyclingcommons.scout.staging://oauth/callback'],
        ],
        'scout-ios' => [
            'name' => 'Scout for iPhone',
            'redirect_uris' => ['org.cyclingcommons.scout://oauth/callback'],
        ],
        'scout-ios-staging' => [
            'name' => 'Scout for iPhone (staging)',
            'redirect_uris' => ['org.cyclingcommons.scout.staging://oauth/callback'],
        ],
    ];

    /** @var list<string> */
    private array $enabled;

    /**
     * @param list<string> $enabled
     */
    public function __construct(#[Autowire('%env(csv:CC_SCOUT_CLIENTS)%')] array $enabled)
    {
        $this->enabled = array_values(array_filter(array_map('trim', $enabled), static fn (string $id): bool => isset(self::KNOWN[$id])));
    }

    public function exists(string $clientId): bool
    {
        return \in_array($clientId, $this->enabled, true);
    }

    /** The name the consent page and Settings show; the id for an unknown client. */
    public function name(string $clientId): string
    {
        return self::KNOWN[$clientId]['name'] ?? $clientId;
    }

    /** Exact match only: no prefix, no wildcard, no added path. */
    public function allowsRedirect(string $clientId, string $redirectUri): bool
    {
        return $this->exists($clientId) && \in_array($redirectUri, self::KNOWN[$clientId]['redirect_uris'], true);
    }

    /**
     * The requested scopes, or null when one is not a Scout scope. An empty
     * request means every scope.
     *
     * @return list<string>|null
     */
    public static function parseScopes(string $scope): ?array
    {
        $asked = array_values(array_unique(array_filter(preg_split('/\s+/', trim($scope)) ?: [], static fn (string $s): bool => '' !== $s)));
        if ([] === $asked) {
            return self::SCOPES;
        }
        foreach ($asked as $one) {
            if (!\in_array($one, self::SCOPES, true)) {
                return null;
            }
        }
        sort($asked);

        return $asked;
    }
}
