<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Scout\Link;

/**
 * The tokens one sign-in or refresh hands the app, in the clear, once.
 *
 * @see docs/specs/scout-app-link.md §3.3
 */
final readonly class TokenPair
{
    /** @param list<string> $scopes */
    public function __construct(
        public string $accessToken,
        public string $refreshToken,
        public int $expiresIn,
        public array $scopes,
    ) {
    }

    /**
     * RFC 6749 §5.1 token response.
     *
     * @return array<string, string|int>
     */
    public function toResponse(): array
    {
        return [
            'access_token' => $this->accessToken,
            'token_type' => 'Bearer',
            'expires_in' => $this->expiresIn,
            'refresh_token' => $this->refreshToken,
            'scope' => implode(' ', $this->scopes),
        ];
    }
}
