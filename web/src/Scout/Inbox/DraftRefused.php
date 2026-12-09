<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Scout\Inbox;

/**
 * A draft the inbox refused: the error code and the field it is about.
 *
 * @see docs/specs/scout-app-link.md §4.3
 */
final class DraftRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly string $field)
    {
        parent::__construct($reason.': '.$field);
    }
}
