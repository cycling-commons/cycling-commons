<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Scout\Inbox\ScoutInbox;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The rider removes a draft from the Scout inbox: it and its unsent photos
 * are deleted at once.
 *
 * @see docs/specs/scout-app-link.md §6
 *
 * @api
 */
final class ScoutInboxController extends AbstractController
{
    #[Route('/scout/inbox/{id}', name: 'scout_inbox_remove', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['DELETE'])]
    #[IsGranted('ROLE_USER')]
    public function remove(string $id, Request $request, ScoutInbox $inbox): JsonResponse
    {
        // docs/specs/security-architecture.md §5.1: stateless X-CC-Token, as /scout/tags.
        if (!$this->isCsrfTokenValid('scout-tags', (string) $request->headers->get('X-CC-Token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        $user = $this->getUser();
        \assert($user instanceof User);

        return $inbox->remove((int) $user->getId(), $id)
            ? new JsonResponse(['ok' => true])
            : new JsonResponse(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
    }
}
