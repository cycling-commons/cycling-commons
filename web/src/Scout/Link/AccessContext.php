<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Scout\Link;

/**
 * Who a live access token signs in, through which sign-in, with which scopes.
 *
 * @see docs/specs/scout-app-link.md §3.3
 */
final readonly class AccessContext
{
    /** Request attribute the bearer authenticator sets for the app controllers. */
    public const string ATTRIBUTE = '_scout_access';

    /** @param list<string> $scopes */
    public function __construct(
        public int $userId,
        public int $grantId,
        public string $clientId,
        public array $scopes,
    ) {
    }

    public function allows(string $scope): bool
    {
        return \in_array($scope, $this->scopes, true);
    }
}
