<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Controller;

use App\Catalog\Entity\Submission;
use App\Catalog\SubmissionStatus;
use App\Contribution\SubmissionChangeSummary;
use App\Entity\User;
use App\Media\Entity\MediaUpload;
use App\Media\MediaStorage;
use App\Messaging\ApprovedSubmissionLinks;
use App\Messaging\Entity\UserMessage;
use App\Messaging\MessageCategory;
use App\Messaging\MessageService;
use App\Messaging\UserMessageKind;
use App\Moderation\SubmissionRef;
use App\Pagination\Pager;
use App\Pagination\PageSize;
use App\Routing\LocalePrefix;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Rider messages dashboard and the needs-info reply loop.
 *
 * @see docs/specs/moderation-and-contribution.md §7.3
 *
 * @api
 */
#[Route(LocalePrefix::PATHS)]
#[IsGranted('ROLE_USER')]
final class MessagesController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MediaStorage $mediaStorage,
        private readonly PageSize $pageSize,
    ) {
    }

    #[Route('/account/messages', name: 'messages')]
    public function index(Request $request, MessageService $messages, Connection $db, SubmissionChangeSummary $changes, ApprovedSubmissionLinks $approvedLinks): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $userId = (int) $user->getId();

        // docs/specs/moderation-and-contribution.md §7.9 — unknown ?cat= shows all.
        $category = MessageCategory::tryFrom($request->query->getString('cat'));
        $unreadOnly = $request->query->getBoolean('unread');

        $pager = Pager::of(
            $request->query->getInt('page', 1),
            $messages->countFor($userId, $category, $unreadOnly),
            $this->pageSize->resolve(MessageService::PER_PAGE),
        );

        // Loading the page marks nothing read: a message is read once it is
        // opened (docs/specs/moderation-and-contribution.md §7.5a).
        $heads = $messages->listFor($userId, $pager['offset'], $pager['perPage'], $category, $unreadOnly);

        // Heads only so a question and its answer never split across a page.
        $list = [...$heads, ...$messages->repliesBySender(
            $userId,
            array_values(array_unique(array_map(
                static fn (UserMessage $m): int => $m->getRefId(),
                array_filter($heads, static fn (UserMessage $m): bool => \in_array($m->getChannel(), ['submission', 'correction'], true)),
            ))),
        )];

        // Reply form only while the submission is still needs_info.
        $needsInfoRefIds = array_values(array_unique(array_map(
            static fn (UserMessage $m): int => $m->getRefId(),
            array_filter($list, static fn (UserMessage $m): bool => UserMessageKind::SubmissionNeedsInfo === $m->getKind()),
        )));
        $replyableSubmissionIds = [] !== $needsInfoRefIds
            ? array_map(intval(...), $db->fetchFirstColumn(
                "SELECT id FROM submission WHERE id IN (:ids) AND status = 'needs_info'",
                ['ids' => $needsInfoRefIds],
                ['ids' => ArrayParameterType::INTEGER],
            ))
            : [];

        // One card per change's conversation: every message on it, oldest first, and the change's title.
        $talkRefIds = array_values(array_unique(array_map(
            static fn (UserMessage $m): int => $m->getRefId(),
            array_filter($list, static fn (UserMessage $m): bool => 'submission' === $m->getChannel()
                && \in_array($m->getKind(), MessageService::TALK, true)),
        )));
        $conversations = $messages->conversationsFor($userId, $talkRefIds);
        $submissionTitles = [] !== $talkRefIds
            ? array_map(strval(...), $db->fetchAllKeyValue(
                'SELECT id, title FROM submission WHERE id IN (:ids) AND user_id = :u',
                ['ids' => $talkRefIds, 'u' => $userId],
                ['ids' => ArrayParameterType::INTEGER],
            ))
            : [];

        // A curator's own message on a change runs both ways too, while the change is open.
        $curatorNoteRefIds = array_values(array_unique(array_map(
            static fn (UserMessage $m): int => $m->getRefId(),
            array_filter($list, static fn (UserMessage $m): bool => 'submission' === $m->getChannel()
                && UserMessageKind::CuratorMessage === $m->getKind()),
        )));
        $replyableNoteIds = [] !== $curatorNoteRefIds
            ? array_map(intval(...), $db->fetchFirstColumn(
                "SELECT id FROM submission WHERE id IN (:ids) AND status IN ('pending', 'needs_info')",
                ['ids' => $curatorNoteRefIds],
                ['ids' => ArrayParameterType::INTEGER],
            ))
            : [];

        // docs/specs/route-domain.md §7.1: a correction's thread runs both ways,
        // the rider answers the curator who wrote to them, while it is pending.
        $correctionRefIds = array_values(array_unique(array_map(
            static fn (UserMessage $m): int => $m->getRefId(),
            array_filter($list, static fn (UserMessage $m): bool => 'correction' === $m->getChannel()
                && UserMessageKind::CuratorMessage === $m->getKind()),
        )));
        $replyableCorrectionIds = [] !== $correctionRefIds
            ? array_map(intval(...), $db->fetchFirstColumn(
                "SELECT id FROM route_suggestion WHERE id IN (:ids) AND status = 'pending'",
                ['ids' => $correctionRefIds],
                ['ids' => ArrayParameterType::INTEGER],
            ))
            : [];

        $answers = self::answersToQuestions($list, $userId);

        // Where an approval sends its reader: the item, the town card, or the
        // region page (docs/specs/moderation-and-contribution.md §7.7).
        $approvedRefIds = array_values(array_unique(array_map(
            static fn (UserMessage $m): int => $m->getRefId(),
            array_filter($list, static fn (UserMessage $m): bool => 'submission' === $m->getChannel()
                && UserMessageKind::SubmissionApproved === $m->getKind()),
        )));

        return $this->render('messages/index.html.twig', [
            'page_title' => 'meta.messages_title',
            'page_description' => 'meta.messages_description',
            'nav_active' => '',
            'cc_user' => $user,
            'messages' => array_values(array_filter(
                $list,
                // A reply inside a change's conversation shows in that conversation's card, not as a card of its own.
                static fn (UserMessage $m): bool => !isset($answers['attached'][(int) $m->getId()])
                    && !(UserMessageKind::RiderReply === $m->getKind() && 'submission' === $m->getChannel() && isset($conversations[$m->getRefId()])),
            )),
            'answers' => $answers['byQuestion'],
            'replyable_submission_ids' => $replyableSubmissionIds,
            'replyable_note_ids' => $replyableNoteIds,
            'conversations' => $conversations,
            'submission_titles' => $submissionTitles,
            'edit_targets' => $this->editTargets($db, $needsInfoRefIds, $userId),
            'approved_targets' => $approvedLinks->for($approvedRefIds, $userId),
            'replyable_correction_ids' => $replyableCorrectionIds,
            'message_photos' => $this->messagePhotos(array_merge($list, ...array_values($conversations))),
            'submission_changes' => $this->submissionChanges($list, $userId, $changes),
            'pager' => $pager,
            'pager_params' => array_filter([
                'cat' => $category?->value,
                'unread' => $unreadOnly ? '1' : null,
            ], static fn (?string $v): bool => null !== $v),
            'filter_category' => $category?->value,
            'filter_unread' => $unreadOnly,
            'counts' => $messages->countsFor($userId),
            'categories' => MessageCategory::cases(),
        ]);
    }

    /**
     * Where a needs-info question opens: the edit form of the place it asks
     * about, keyed by submission id. Only the reader's own submissions with a
     * catalog item behind them; a route (R) has no item form.
     *
     * @param list<int> $submissionIds
     *
     * @return array<int, array{item: int, type: string}>
     */
    private function editTargets(Connection $db, array $submissionIds, int $userId): array
    {
        if ([] === $submissionIds) {
            return [];
        }
        $rows = $db->fetchAllAssociative(
            "SELECT id, item_id, letter FROM submission
              WHERE id IN (:ids) AND user_id = :uid AND item_id IS NOT NULL AND letter <> 'R'",
            ['ids' => $submissionIds, 'uid' => $userId],
            ['ids' => ArrayParameterType::INTEGER],
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['id']] = ['item' => (int) $r['item_id'], 'type' => (string) $r['letter']];
        }

        return $out;
    }

    /**
     * The reader opened one message on the messages page. JSON `{read,
     * unread}`: whether this took it off the count, and the count now. 404
     * for a message not addressed to the reader.
     *
     * @see docs/specs/moderation-and-contribution.md §7.5a
     */
    #[Route('/account/messages/{id}/read', name: 'messages_read', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function read(int $id, Request $request, MessageService $messages): JsonResponse
    {
        if (!$this->isCsrfTokenValid('message-read', $request->request->getString('_token'))) {
            return new JsonResponse(['error' => 'csrf'], Response::HTTP_FORBIDDEN);
        }
        /** @var User $user */
        $user = $this->getUser();
        $userId = (int) $user->getId();

        $read = $messages->markOpened($userId, $id);
        if (null === $read) {
            throw $this->createNotFoundException();
        }

        return new JsonResponse(['read' => $read, 'unread' => $messages->unreadCount($userId)]);
    }

    /**
     * The reader marks every message addressed to them read at once ("Mark all as read"), and comes back to the
     * shelf they were on. Their own sent messages are never unread, so nothing of theirs changes.
     *
     * @see docs/specs/moderation-and-contribution.md §7.5a
     */
    #[Route('/account/messages/read-all', name: 'messages_read_all', methods: ['POST'])]
    public function readAll(Request $request, MessageService $messages): Response
    {
        if (!$this->isCsrfTokenValid('message-read-all', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        /** @var User $user */
        $user = $this->getUser();
        $messages->markAllRead((int) $user->getId());
        $this->addFlash('success', 'messages.marked_all_read');

        $category = MessageCategory::tryFrom($request->request->getString('cat'));

        return $this->redirectToRoute('messages', null !== $category ? ['cat' => $category->value] : []);
    }

    /**
     * Change rows keyed by submission id. `userId` is the access rule — refId is not.
     *
     * @param list<UserMessage> $list
     *
     * @return array<int, list<array{label: string, was: ?string, now: string, diff?: list<array{type: 'eq'|'del'|'ins', text: string}>}>>
     */
    private function submissionChanges(array $list, int $userId, SubmissionChangeSummary $changes): array
    {
        $refIds = array_values(array_unique(array_map(
            static fn (UserMessage $m): int => $m->getRefId(),
            array_filter($list, static fn (UserMessage $m): bool => 'submission' === $m->getChannel()),
        )));
        if ([] === $refIds) {
            return [];
        }

        /** @var list<Submission> $subs */
        $subs = $this->em->createQueryBuilder()
            ->select('s')
            ->from(Submission::class, 's')
            ->where('s.id IN (:ids)')
            ->andWhere('s.userId = :uid')
            ->setParameter('ids', $refIds)
            ->setParameter('uid', $userId)
            ->getQuery()
            ->getResult();

        $out = [];
        foreach ($subs as $sub) {
            $rows = $changes->rows($sub);
            if ([] !== $rows) {
                $out[(int) $sub->getId()] = $rows;
            }
        }

        return $out;
    }

    /**
     * Pair the reader's own replies with the question they answer.
     *
     * @param list<UserMessage> $list
     *
     * @return array{byQuestion: array<int, list<UserMessage>>, attached: array<int, true>}
     */
    private static function answersToQuestions(array $list, int $userId): array
    {
        // Oldest-first; `$list` mixes newest-first heads with appended replies.
        $chronological = $list;
        usort(
            $chronological,
            static fn (UserMessage $a, UserMessage $b): int => [$a->getCreatedAt(), (int) $a->getId()]
                <=> [$b->getCreatedAt(), (int) $b->getId()],
        );
        $openQuestion = []; // "<channel>:<ref id>" => the message being answered
        $byQuestion = [];
        $attached = [];

        foreach ($chronological as $m) {
            $channel = $m->getChannel();
            if (!\in_array($channel, ['submission', 'correction'], true)) {
                continue;
            }
            $thread = $channel.':'.$m->getRefId();
            // What the rider answers: a needs-info question or a curator's message
            // on a submission, a curator's message on a correction (docs/specs/route-domain.md §7.1).
            $isQuestion = UserMessageKind::CuratorMessage === $m->getKind()
                || ('submission' === $channel && UserMessageKind::SubmissionNeedsInfo === $m->getKind());
            if ($isQuestion) {
                $openQuestion[$thread] = (int) $m->getId();
                continue;
            }
            // Only the reader's own replies fold in.
            if (UserMessageKind::RiderReply === $m->getKind() && $userId === $m->getSenderId()
                && isset($openQuestion[$thread])) {
                $byQuestion[$openQuestion[$thread]][] = $m;
                $attached[(int) $m->getId()] = true;
            }
        }

        return ['byQuestion' => $byQuestion, 'attached' => $attached];
    }

    /**
     * The rider's side of a moderation thread: answering a needs-info question
     * (the submission returns to `pending`), or answering a curator's message
     * about a route correction while that correction is still open.
     *
     * @see docs/specs/moderation-and-contribution.md §7.3
     * @see docs/specs/route-domain.md §7.1
     */
    #[Route('/account/messages/{id}/reply', name: 'messages_reply', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function reply(int $id, Request $request, EntityManagerInterface $em, MessageService $messages, Connection $db): Response
    {
        if (!$this->isCsrfTokenValid('message-reply', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        /** @var User $user */
        $user = $this->getUser();
        $userId = (int) $user->getId();

        $message = $em->find(UserMessage::class, $id);
        // A thread in Trash is in no inbox, so there is nothing to answer.
        if (null === $message || $userId !== $message->getUserId() || null !== $message->getTrashedAt()) {
            throw $this->createNotFoundException();
        }

        // A correction's thread: the rider answers the curator who wrote to
        // them, on the same channel, while the correction is still open. No
        // status to flip, so nothing but the message moves.
        if ('correction' === $message->getChannel() && UserMessageKind::CuratorMessage === $message->getKind()) {
            $suggestionId = $message->getRefId();
            $curatorId = $message->getSenderId();
            $stillOpen = null !== $curatorId
                && false !== $db->fetchOne('SELECT 1 FROM route_suggestion WHERE id = :id AND status = :s', ['id' => $suggestionId, 's' => 'pending'])
                && false !== $db->fetchOne('SELECT 1 FROM users WHERE id = :id', ['id' => $curatorId]);
            if (!$stillOpen) {
                $this->addFlash('danger', 'messages.reply_too_late');

                return $this->redirectToRoute('messages');
            }
            try {
                $messages->sendRiderReply($curatorId, $userId, 'correction', $suggestionId, $message->getRefLabel(), (string) $request->request->get('body', ''));
            } catch (\InvalidArgumentException $e) {
                $this->addFlash('danger', $e->getMessage());

                return $this->redirectToRoute('messages');
            }
            $this->addFlash('success', 'messages.reply_sent');

            return $this->redirectToRoute('messages');
        }

        // A curator's message on a change: the answer goes to that curator, the change stays where it is.
        if ('submission' === $message->getChannel() && UserMessageKind::CuratorMessage === $message->getKind()) {
            $submission = $em->find(Submission::class, $message->getRefId());
            $curatorId = $message->getSenderId();
            if (null === $submission || null === $curatorId
                || !\in_array($submission->getStatus(), [SubmissionStatus::Pending, SubmissionStatus::NeedsInfo], true)
                || false === $db->fetchOne('SELECT 1 FROM users WHERE id = :id', ['id' => $curatorId])) {
                $this->addFlash('danger', 'messages.reply_too_late');

                return $this->redirectToRoute('messages');
            }
            try {
                $messages->sendRiderReply($curatorId, $userId, 'submission', (int) $submission->getId(), SubmissionRef::of($submission), (string) $request->request->get('body', ''));
            } catch (\InvalidArgumentException $e) {
                $this->addFlash('danger', $e->getMessage());

                return $this->redirectToRoute('messages');
            }
            $this->addFlash('success', 'messages.reply_sent');

            return $this->redirectToRoute('messages');
        }

        if (UserMessageKind::SubmissionNeedsInfo !== $message->getKind()) {
            throw $this->createNotFoundException();
        }

        $submissionId = $message->getRefId();
        $submission = $em->find(Submission::class, $submissionId);
        $decidingCuratorId = $submission?->getDecidedBy();

        // Too late: decided again, already answered, or the decider's account is gone.
        if (null === $submission || SubmissionStatus::NeedsInfo !== $submission->getStatus() || null === $decidingCuratorId
            || false === $db->fetchOne('SELECT 1 FROM users WHERE id = :id', ['id' => $decidingCuratorId])) {
            $this->addFlash('danger', 'messages.reply_too_late');

            return $this->redirectToRoute('messages');
        }

        try {
            $em->wrapInTransaction(function () use ($messages, $decidingCuratorId, $userId, $submissionId, $submission, $request): void {
                $messages->sendRiderReply($decidingCuratorId, $userId, 'submission', $submissionId, SubmissionRef::of($submission), (string) $request->request->get('body', ''));
                $submission->setStatus(SubmissionStatus::Pending);
            });
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('danger', $e->getMessage());

            return $this->redirectToRoute('messages');
        }

        $this->addFlash('success', 'messages.reply_sent');

        return $this->redirectToRoute('messages');
    }

    /**
     * Thumbnail URL per referenced photo.
     *
     * @see docs/specs/photo-uploads.md §5b
     *
     * @param list<UserMessage> $messages
     *
     * @return array<string, string>
     */
    private function messagePhotos(array $messages): array
    {
        $ids = [];
        foreach ($messages as $message) {
            $mediaId = $message->getMediaId();
            if (null !== $mediaId) {
                $ids[] = $mediaId;
            }
        }
        if ([] === $ids) {
            return [];
        }

        $urls = [];
        foreach ($this->em->getRepository(MediaUpload::class)->findBy(['id' => $ids]) as $upload) {
            if (!$upload->hasPublishedObjects()) {
                continue;
            }
            $urls[$upload->getId()->toRfc4122()] = $this->mediaStorage->url(
                $upload->getStorageBucket(),
                $upload->getPathPrefix(),
                'sm',
            );
        }

        return $urls;
    }
}
