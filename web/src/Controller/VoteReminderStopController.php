<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Controller;

use App\Vote\VoteReminder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The stop link in every vote reminder. GET and unprefixed, and the same
 * answer whether or not it worked, for the reasons UnsubscribeController
 * gives.
 *
 * @see docs/specs/route-domain.md §8d
 *
 * @api
 */
final class VoteReminderStopController extends AbstractController
{
    #[Route('/vote-reminders/stop', name: 'vote_reminders_stop', methods: ['GET'])]
    public function stop(Request $request, VoteReminder $reminder): Response
    {
        $reminder->stop((string) $request->query->get('u', ''), (string) $request->query->get('t', ''));

        return $this->render('pages/vote_reminders_stopped.html.twig', [
            'page_title' => 'meta.vote_reminders_stopped_title',
            'page_description' => 'meta.vote_reminders_stopped_description',
            'nav_active' => '',
        ]);
    }
}
