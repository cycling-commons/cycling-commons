<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Media;

/**
 * A photo the intake refused, with the error code the caller answers.
 *
 * @see docs/specs/photo-uploads.md §3
 */
final class PhotoRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
