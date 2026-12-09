<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Scout\Link;

use App\Entity\User;
use App\Scout\Inbox\ScoutInbox;
use App\Service\UserDeletionHookInterface;

/**
 * Account removal ends every Scout app sign-in and empties the Scout inbox.
 * The drafts' photos are unsent uploads, which the media hook purges.
 *
 * @see docs/specs/scout-app-link.md §3.3, §6.1
 *
 * @api
 */
final readonly class ScoutLinkDeletionHook implements UserDeletionHookInterface
{
    public function __construct(
        private OAuthServer $oauth,
        private ScoutInbox $inbox,
    ) {
    }

    #[\Override]
    public function preDelete(User $user): void
    {
        $id = (int) $user->getId();
        $this->oauth->forget($id);
        $this->inbox->forget($id);
    }
}
