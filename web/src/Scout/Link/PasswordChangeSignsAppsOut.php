<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Scout\Link;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;

/**
 * A new password ends every Scout app sign-in, whichever way it was set:
 * Settings, a reset link, or an administrator. Somebody who changes a
 * password because it leaked must not stay signed in on a phone they lost.
 *
 * @see docs/specs/scout-app-link.md §3.3
 *
 * @api
 */
#[AsDoctrineListener(event: Events::preUpdate)]
final readonly class PasswordChangeSignsAppsOut
{
    public function __construct(private OAuthServer $oauth)
    {
    }

    public function preUpdate(PreUpdateEventArgs $args): void
    {
        $user = $args->getObject();
        if ($user instanceof User && null !== $user->getId() && $args->hasChangedField('password')) {
            $this->oauth->revokeAllFor($user->getId());
        }
    }
}
