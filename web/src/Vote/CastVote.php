<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Vote;

/**
 * A vote just cast: its place on the rider's list (1 is their first choice)
 * and the region of that list.
 *
 * @see docs/specs/route-domain.md §8d
 */
final readonly class CastVote
{
    public function __construct(
        public int $slot,
        public int $regionId,
    ) {
    }
}
