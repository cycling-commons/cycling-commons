<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Moderation;

use App\Catalog\ClimbFoot;
use App\Catalog\ConfirmationStance;
use App\Catalog\Entity\ChangeHistory;
use App\Catalog\Entity\Item;
use App\Catalog\Entity\Submission;
use App\Catalog\Import\OsmCandidates;
use App\Catalog\Import\OsmLinker;
use App\Catalog\ItemState;
use App\Catalog\ItemType;
use App\Catalog\PlaceAuthor;
use App\Catalog\SubmissionStatus;
use App\Catalog\SubmissionType;
use App\Community\ItemConfirmationService;
use App\Contribution\DrawnRoadLinker;
use App\Entity\User;
use App\Media\Entity\MediaUpload;
use App\Media\HeldPhotoNotRestored;
use App\Media\MediaDecisionService;
use App\Media\MediaEscalationService;
use App\Media\PhotoAltSuggestion;
use App\Messaging\MessageService;
use App\Messaging\UserMessageKind;
use App\Service\AdminActionLogger;
use App\Support\ReportedSubjects;
use App\Support\ReportTarget;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Write-path for moderation decisions. History records the item's value at apply time.
 *
 * @see docs/specs/moderation-and-contribution.md §4
 *
 * @api
 */
final class ModerationService
{
    /** Content-free audit actions for the escalation path (docs/specs/photo-uploads.md §6d). */
    public const string ACTION_ESCALATE = 'submission_escalated';
    public const string ACTION_ESCALATE_RELEASE = 'submission_escalation_released';

    /** Rows per page in the admin held-submission list. */
    public const int HELD_PER_PAGE = 25;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MessageService $messages,
        private readonly AdminActionLogger $adminLog,
        private readonly ModerationScopeProvider $scopeProvider,
        private readonly MediaDecisionService $mediaDecisions,
        private readonly ItemConfirmationService $confirmations,
        private readonly EscalationAlert $escalationAlert,
        private readonly OsmCandidates $osmCandidates,
        private readonly OsmLinker $osmLinker,
        private readonly ReplacedPlaces $replacedPlaces,
        private readonly PlaceTextWriter $placeTexts,
        private readonly ClockInterface $clock,
        private readonly MediaEscalationService $mediaEscalations,
        private readonly PlaceAuthor $placeAuthor,
        // Whether a report led here, for the statement's source line (content-reports.md §7).
        private readonly ReportedSubjects $reported,
        // A drawn road surface links itself before its approval asks for an OSM answer (edit-items/A-road-surface.md).
        private readonly ?DrawnRoadLinker $roads = null,
        // A new road on a stretch we already hold adds to that road (edit-items/A-road-surface.md).
        private readonly ?SameStretchRoad $stretches = null,
    ) {
    }

    /**
     * EntityManager::wrapInTransaction(), except on a DecisionRefusal: its
     * checks run before anything changes, so the transaction rolls back and
     * the EntityManager stays open for the rest of the request. Anything else
     * closes it, as wrapInTransaction() does, because the unit of work may
     * then hold half a decision.
     *
     * @param callable(): Submission $decision
     */
    private function refusable(callable $decision): Submission
    {
        $db = $this->em->getConnection();
        $db->beginTransaction();
        try {
            $submission = $decision();
            $this->em->flush();
            $db->commit();

            return $submission;
        } catch (DecisionRefusal $refused) {
            $db->rollBack();

            throw $refused;
        } catch (\Throwable $failed) {
            $this->em->close();
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }

            throw $failed;
        }
    }

    /**
     * @param list<string> $rejectMediaIds uuids of pending photos the curator
     *                                     unticked; only meaningful on approve
     *                                     (docs/specs/photo-uploads.md §5)
     */
    public function decide(int $submissionId, string $decision, User $curator, ?string $note, array $rejectMediaIds = []): Submission
    {
        if (!\in_array($decision, ['approve', 'reject', 'needs_info'], true)) {
            throw new \InvalidArgumentException(sprintf('Unknown decision "%s"', $decision));
        }
        // Needs-info is the question; a blank note is refused (docs/specs/moderation-and-contribution.md §5.3).
        if ('needs_info' === $decision && '' === trim((string) $note)) {
            throw new MissingQuestionException('A needs-info decision must carry the question to ask the rider.');
        }
        // A rejection's note is the facts of its statement of reasons (content-reports.md §7).
        if ('reject' === $decision && '' === trim((string) $note)) {
            throw new MissingReasonException('dsa_statement.desk.reject_note_required');
        }

        // A waiting drawn road surface links itself to the OSM roads under its line before the approval asks for an
        // OSM answer; outside the transaction, as it asks the routing engine (DrawnRoadLinker).
        if ('approve' === $decision && null !== $this->roads) {
            $waiting = $this->em->find(Submission::class, $submissionId);
            $road = null !== $waiting && SubmissionType::NewItem === $waiting->getType() && null !== $waiting->getItemId()
                && $this->scopeProvider->allowsRegion($this->scopeProvider->scopeFor($curator), $waiting->getRegionId())
                ? $this->em->find(Item::class, $waiting->getItemId()) : null;
            if (null !== $road) {
                $this->roads->linkWaiting($road);
            }
        }

        return $this->refusable(function () use ($submissionId, $decision, $curator, $note, $rejectMediaIds): Submission {
            // Pessimistic lock: two concurrent decides must not both apply.
            $submission = $this->em->find(Submission::class, $submissionId, LockMode::PESSIMISTIC_WRITE);
            if (null === $submission) {
                throw new \InvalidArgumentException(sprintf('Unknown submission %d', $submissionId));
            }
            if (!$this->scopeProvider->allowsRegion($this->scopeProvider->scopeFor($curator), $submission->getRegionId())) {
                throw new OutOfScopeException('Submission outside the curator\'s assigned areas.');
            }
            if (!\in_array($submission->getStatus(), [SubmissionStatus::Pending, SubmissionStatus::NeedsInfo], true)) {
                throw new AlreadyDecidedException(sprintf('Submission %d is already %s', $submissionId, $submission->getStatus()->value));
            }

            $item = null !== $submission->getItemId() ? $this->em->find(Item::class, $submission->getItemId()) : null;

            switch ($decision) {
                case 'approve':
                    // Bound item missing: fail loudly rather than approve with no effect.
                    if (null !== $submission->getItemId() && null === $item) {
                        throw new \InvalidArgumentException(sprintf('Cannot approve submission %d: its target item %d no longer exists', $submissionId, $submission->getItemId()));
                    }
                    // A new road on a stretch we already hold adds to that road, which keeps its own OSM answer.
                    $into = SubmissionType::NewItem === $submission->getType() && null !== $item ? $this->roadItLiesOn($item) : null;
                    // catalog-data-model.md §5b: a new place is not admitted
                    // until somebody has said which OSM object it is, or that
                    // there is none. Checked before the status changes so a
                    // refusal leaves the submission exactly as it was.
                    if (SubmissionType::NewItem === $submission->getType() && null !== $item && null === $into && !$item->osmAnswered()) {
                        throw new OsmUnansweredException('Link this place to OSM, or record that it has no OSM counterpart, before approving it.');
                    }
                    // moderation-and-contribution.md §3.1b: a text whose language
                    // has a Wikipedia article is approved only with the curator's
                    // decision on the credit, made on the text's own form.
                    if (SubmissionType::Text === $submission->getType() && $this->placeTexts->creditUndecided($submission)) {
                        throw new TextCreditUndecidedException('Decide whether the Wikipedia credit stays, on the text\'s own form, before approving it.');
                    }
                    // §3.1c: a history text's links that are not plainly fine
                    // are confirmed by the approving curator, on the same form.
                    if (SubmissionType::Text === $submission->getType() && $this->placeTexts->linksUnconfirmed($submission)) {
                        throw new TextLinksUnconfirmedException('Confirm the links that are not plainly fine, on the text\'s own form, before approving it.');
                    }
                    $submission->setStatus(SubmissionStatus::Approved);
                    if (null !== $item) {
                        match ($submission->getType()) {
                            SubmissionType::NewItem => null !== $into
                                ? $this->addToRoad($into, $item, $submission, $curator)
                                : $this->approveNew($item, $submission, $curator),
                            SubmissionType::Edit => $this->applyEdit($item, $submission, $curator),
                            SubmissionType::Hazard, SubmissionType::Photo, SubmissionType::Text => throw new \LogicException(sprintf('Approval of %s submissions is not supported yet', $submission->getType()->value)),
                        };
                    }
                    // A town or region text has no item: it goes to the card or
                    // the page it names (moderation-and-contribution.md §3.1b).
                    if (SubmissionType::Text === $submission->getType()) {
                        $this->placeTexts->apply($submission, (int) $curator->getId());
                    }
                    break;
                case 'reject':
                    $submission->setStatus(SubmissionStatus::Rejected);
                    if (null !== $item && SubmissionType::NewItem === $submission->getType()) {
                        $item->setState(ItemState::Rejected);
                    }
                    break;
                case 'needs_info':
                    $submission->setStatus(SubmissionStatus::NeedsInfo);
                    break;
            }

            // Photos ride the same decision transaction (docs/specs/photo-uploads.md §5, §5b).
            $photoChange = $this->mediaDecisions->apply($submission, $item, $decision, $curator, $note, $rejectMediaIds);
            if (null !== $photoChange && null !== $item) {
                $this->history($item, $submission, $curator, 'photos', $photoChange['old'], $photoChange['new']);
            }

            $submission->setDecisionNote($note)
                ->setDecidedBy((int) $curator->getId())
                ->setDecidedAt(new \DateTimeImmutable());

            $kind = match ($decision) {
                'approve' => UserMessageKind::SubmissionApproved,
                'reject' => UserMessageKind::SubmissionRejected,
                'needs_info' => UserMessageKind::SubmissionNeedsInfo,
            };
            // Outcome message rides the decision transaction; a deleted account hears nothing.
            // A rejection carries its statement of reasons (content-reports.md §7),
            // except to the curator who rejected their own submission.
            $riderId = $submission->getUserId();
            if (null !== $riderId) {
                $this->messages->sendSystem(
                    $riderId, $kind,
                    'submission', $submissionId, SubmissionRef::of($submission),
                    'messages.body.'.$kind->value, ['%title%' => $submission->getTitle()],
                    $note,
                    'reject' === $decision && $riderId !== $curator->getId() ? new StatementOfReasons(
                        StatementDecision::NotPublished,
                        StatementGround::NotAccepted,
                        trim((string) $note),
                        SubmissionRef::of($submission),
                        $submission->getTitle(),
                        fromReport: $this->followsReport($submission),
                    ) : null,
                );
            }

            return $submission;
        });
    }

    /**
     * Approves a rider's "Still there" on an OpenStreetMap place we never held, decided by nobody.
     *
     * @see docs/specs/osm-data-architecture.md §6
     */
    public function admitUnchangedOsmPlace(int $submissionId): bool
    {
        $admitted = false;
        $this->refusable(function () use ($submissionId, &$admitted): Submission {
            $submission = $this->em->find(Submission::class, $submissionId, LockMode::PESSIMISTIC_WRITE);
            if (null === $submission) {
                throw new \InvalidArgumentException(sprintf('Unknown submission %d', $submissionId));
            }
            $item = null !== $submission->getItemId() ? $this->em->find(Item::class, $submission->getItemId()) : null;
            if (SubmissionType::NewItem !== $submission->getType() || SubmissionStatus::Pending !== $submission->getStatus()
                || null === $item || ItemState::Submitted !== $item->getState()
                || null === $item->getOsmRef() || $item->getOsmRef() !== $item->getSourceRef()) {
                return $submission;
            }
            $submission->setStatus(SubmissionStatus::Approved)->setDecidedAt(new \DateTimeImmutable());
            $this->approveNew($item, $submission, null);
            $admitted = true;

            return $submission;
        });

        return $admitted;
    }

    /**
     * Rider takes back their own undecided submission (docs/specs/moderation-and-contribution.md §3.4).
     *
     * @throws AlreadyDecidedException  when the submission is already settled or under legal hold
     * @throws NotTheSubmitterException when it is somebody else's
     */
    public function withdraw(int $submissionId, User $rider): Submission
    {
        return $this->em->wrapInTransaction(function () use ($submissionId, $rider): Submission {
            $submission = $this->em->find(Submission::class, $submissionId, LockMode::PESSIMISTIC_WRITE);
            if (null === $submission) {
                throw new \InvalidArgumentException(sprintf('Unknown submission %d', $submissionId));
            }
            if ($submission->getUserId() !== (int) $rider->getId()) {
                throw new NotTheSubmitterException(sprintf('Submission %d is not %d\'s to withdraw', $submissionId, (int) $rider->getId()));
            }
            if (!\in_array($submission->getStatus(), [SubmissionStatus::Pending, SubmissionStatus::NeedsInfo], true)) {
                throw new AlreadyDecidedException(sprintf('Submission %d is already %s', $submissionId, $submission->getStatus()->value));
            }
            // Legal hold is beyond every change (docs/specs/photo-uploads.md §6d).
            // The rider hears what a decided submission tells them, nothing about a hold.
            if ($submission->isEscalated()) {
                throw new AlreadyDecidedException(sprintf('Submission %d is under legal hold', $submissionId));
            }

            $item = null !== $submission->getItemId() ? $this->em->find(Item::class, $submission->getItemId()) : null;

            $submission->setStatus(SubmissionStatus::Withdrawn);
            if (null !== $item && SubmissionType::NewItem === $submission->getType()) {
                $item->setState(ItemState::Rejected);
            }
            $this->mediaDecisions->apply($submission, $item, 'reject', $rider, null);

            $submission->setDecidedBy((int) $rider->getId())
                ->setDecidedAt(new \DateTimeImmutable());

            return $submission;
        });
    }

    /**
     * Move a submission in any status to Trash: hidden from every list, map
     * and inbox, kept with its photos, its new place and its message thread
     * for TrashBin::TRASH_DAYS days, then purged (TrashBin). Audited
     * content-free first, ground included.
     *
     * Spam tells the rider nothing (DSA Article 17(2)). Abuse sends them a
     * statement of reasons with the curator's facts, on its own channel so the
     * bin does not hide it with the thread.
     *
     * @throws MissingReasonException when the ground is not one Trash takes, or abuse comes without facts
     *
     * @see docs/specs/moderation-and-contribution.md §6
     */
    public function trashSubmission(int $id, User $curator, StatementGround $ground, ?string $facts = null): void
    {
        $facts = self::trashFacts($ground, $facts);

        $this->em->wrapInTransaction(function () use ($id, $curator, $ground, $facts): void {
            $submission = $this->em->find(Submission::class, $id, LockMode::PESSIMISTIC_WRITE);
            if (null === $submission || $submission->isTrashed()) {
                throw new \InvalidArgumentException(sprintf('Unknown submission %d', $id));
            }
            if (!$this->scopeProvider->allowsRegion($this->scopeProvider->scopeFor($curator), $submission->getRegionId())) {
                throw new OutOfScopeException('Submission outside the curator\'s assigned areas.');
            }
            // Legal hold is beyond every deletion path (docs/specs/photo-uploads.md §6d).
            if ($submission->isEscalated()) {
                throw new \LogicException(sprintf('SUB-%d is under legal hold and cannot be trashed.', $id));
            }

            $this->adminLog->log($curator, TrashActions::TrashSubmission, null, sprintf('SUB-%d · type=%s · ground=%s', $id, $submission->getType()->value, $ground->value));
            $now = $this->clock->now();
            $submission->moveToTrash((int) $curator->getId(), $now);
            // A new place still waiting on the queue leaves the map with it.
            $item = $this->newPlaceOf($submission);
            if (null !== $item && ItemState::Submitted === $item->getState()) {
                $item->setState(ItemState::Trashed);
            }
            $this->messages->trashThread('submission', $id, $now);

            $riderId = $submission->getUserId();
            // Nobody explains a decision to themselves.
            if (null !== $riderId && $riderId !== $curator->getId() && $ground->owesStatement()) {
                $this->messages->sendStatement($riderId, $id, new StatementOfReasons(
                    StatementDecision::Removed,
                    $ground,
                    $facts,
                    SubmissionRef::of($submission),
                    $submission->getTitle(),
                    fromReport: $this->followsReport($submission),
                    factsKey: 'dsa_statement.facts.trashed',
                ));
            }
        });
    }

    /**
     * The facts a Trash decision carries: none for spam, the curator's own
     * words for abuse. Shared with the route desk's Trash.
     *
     * @throws MissingReasonException
     */
    public static function trashFacts(StatementGround $ground, ?string $facts): string
    {
        if (!\in_array($ground, StatementGround::forTrash(), true)) {
            throw new MissingReasonException('dsa_statement.desk.trash_needs_ground');
        }
        $facts = trim((string) $facts);
        if ($ground->owesStatement() && '' === $facts) {
            throw new MissingReasonException('dsa_statement.desk.trash_needs_facts');
        }
        if (mb_strlen($facts) > StatementOfReasons::FACTS_MAX) {
            throw new MissingReasonException('moderate.error.note_too_long');
        }

        return $ground->owesStatement() ? $facts : '';
    }

    /**
     * Take a submission out of Trash, back to exactly what it was: its
     * status, its new place's pin, its thread in both inboxes. Photos never
     * left. No message to the rider.
     *
     * @throws \InvalidArgumentException when it is not in the bin (restored already, or purged)
     * @throws OutOfScopeException       outside the curator's areas
     *
     * @see docs/specs/moderation-and-contribution.md §6
     */
    public function restoreSubmission(int $id, User $curator): Submission
    {
        return $this->em->wrapInTransaction(function () use ($id, $curator): Submission {
            $submission = $this->em->find(Submission::class, $id, LockMode::PESSIMISTIC_WRITE);
            if (null === $submission || !$submission->isTrashed()) {
                throw new \InvalidArgumentException(sprintf('SUB-%d is not in Trash', $id));
            }
            if (!$this->scopeProvider->allowsRegion($this->scopeProvider->scopeFor($curator), $submission->getRegionId())) {
                throw new OutOfScopeException('Submission outside the curator\'s assigned areas.');
            }

            $submission->restoreFromTrash();
            $item = $this->newPlaceOf($submission);
            if (null !== $item && ItemState::Trashed === $item->getState()) {
                $item->setState(ItemState::Submitted);
            }
            $this->messages->restoreThread('submission', $id);
            $this->adminLog->log($curator, TrashActions::RestoreSubmission, null, sprintf('SUB-%d', $id));

            return $submission;
        });
    }

    /** The place a NEW-place submission created, if it still exists. */
    /**
     * A report led to a decision on this submission: one on the new place it
     * put on the map, or on what its rider wrote in its thread. An edit is
     * not public before it is approved, so a report on its place is about
     * somebody else's text.
     */
    private function followsReport(Submission $submission): bool
    {
        $newPlace = SubmissionType::NewItem === $submission->getType() ? $submission->getItemId() : null;

        return $this->reported->followsReport(
            null !== $newPlace ? ReportTarget::Item : null,
            null !== $newPlace ? (string) $newPlace : null,
            'submission',
            (int) $submission->getId(),
            $submission->getUserId(),
        );
    }

    private function newPlaceOf(Submission $submission): ?Item
    {
        if (SubmissionType::NewItem !== $submission->getType() || null === $submission->getItemId()) {
            return null;
        }

        return $this->em->find(Item::class, $submission->getItemId());
    }

    private function approveNew(Item $item, Submission $submission, ?User $curator): void
    {
        $item->setState(ItemState::Unverified);
        $this->history($item, $submission, $curator, 'state', ItemState::Submitted->value, ItemState::Unverified->value);
        $this->carryOwnAnswer($item, $submission);
        // A curator who confirmed the place while it waited settles it now, as their confirmation would on a live place.
        $this->confirmations->verifyIfVouched($item);

        // One place, one row: what this place replaces (the same OSM point
        // held by another row, and the similar places the rider left ticked)
        // is retired now, and not before (catalog-data-model.md §5a).
        $retired = $this->replacedPlaces->apply(
            $item,
            ReplacedPlaces::ticks($submission->getPayload()['_replaces'] ?? null),
            fn (Item $changed, string $field, mixed $old, mixed $new) => $this->history($changed, $submission, $curator, $field, $old, $new),
        );

        // A rider whose place was replaced by somebody else's is told why
        // (content-reports.md §7); replacing your own place tells you nothing,
        // and neither does approving the place that replaces your own.
        foreach ($retired as $old) {
            $author = $this->placeAuthor->of((int) $old->getId());
            if (null !== $author && $author !== $submission->getUserId() && $author !== $curator?->getId()) {
                $this->messages->sendStatement($author, (int) $old->getId(), self::retiredStatement($old, null));
            }
        }
    }

    /**
     * The place an approved submission left on the map: its own item, or, for a new road added to the road it lies
     * on, that road (the `replaced_by` its approval recorded on the new road, while the new road stays retired).
     */
    public function placeOf(Submission $submission): ?int
    {
        $id = $submission->getItemId();
        if (null === $id) {
            return null;
        }
        $into = $this->em->getConnection()->fetchOne(
            "SELECT h.new_value FROM change_history h JOIN item i ON i.id = h.item_id AND i.state = :retired
              WHERE h.item_id = :item AND h.submission_id = :submission AND h.field = 'replaced_by' ORDER BY h.id DESC LIMIT 1",
            ['item' => $id, 'submission' => (int) $submission->getId(), 'retired' => ItemState::Retired->value],
        );

        return is_numeric($into) ? (int) $into : $id;
    }

    /** The served road a waiting new road surface lies on, or null (SameStretchRoad). */
    private function roadItLiesOn(Item $item): ?Item
    {
        if (null === $this->stretches || ItemState::Submitted !== $item->getState() || ItemType::RoadSurface->letter() !== $item->getLetter()) {
            return null;
        }
        $id = $this->stretches->servedIdFor((int) $item->getId());

        return null === $id ? null : $this->em->find(Item::class, $id);
    }

    /**
     * Approve a new road that lies on a road we hold (edit-items/A-road-surface.md, "A road on a stretch we hold
     * adds to it"): the values it brings go onto the road on the map, each a history row of this submission, and the
     * new road is closed into it, retired and pointing to it, so a revoke puts both back. The road keeps its line and
     * its OSM answer. A confirmation given on the new road while it waited counts for the road.
     */
    private function addToRoad(Item $road, Item $new, Submission $submission, User $curator): void
    {
        $attributes = $road->getAttributes();
        $added = SameStretchRoad::additions($road->getName(), $attributes, $new->getName(), $new->getAttributes());
        foreach ($added as $field => $pair) {
            if (Item::NAME_FIELD === $field) {
                $road->setName((string) $pair['now']);
            } else {
                $attributes[$field] = $pair['now'];
            }
            $this->history($road, $submission, $curator, $field, $pair['was'], $pair['now']);
        }
        if ([] !== $added) {
            $road->setAttributes($attributes);
        }

        $new->setState(ItemState::Retired);
        $this->history($new, $submission, $curator, 'state', ItemState::Submitted->value, ItemState::Retired->value);
        $this->history($new, $submission, $curator, 'replaced_by', null, (int) $road->getId());
        $this->confirmations->carryVouches($new, $road);
    }

    /**
     * The statement of reasons for a place taken off the map because another
     * entry describes the same place. Shared with the duplicates desk.
     */
    public static function retiredStatement(Item $place, ?string $note, bool $fromReport = false): StatementOfReasons
    {
        return new StatementOfReasons(
            StatementDecision::Retired,
            StatementGround::Duplicate,
            mb_substr(trim((string) $note), 0, StatementOfReasons::FACTS_MAX),
            'place-'.(int) $place->getId(),
            $place->getName(),
            fromReport: $fromReport,
            factsKey: 'dsa_statement.facts.retired_duplicate',
        );
    }

    /**
     * Record the submitter's own form answer as form-sourced, not a confirmation
     * (docs/specs/moderation-and-contribution.md §6.3).
     */
    private function carryOwnAnswer(Item $item, Submission $submission): void
    {
        $stance = self::stanceFromAnswer($submission->getChanges()['potable']['now'] ?? null);
        $riderId = $submission->getUserId();
        // A rider whose account is deleted stands behind no answer any more.
        if (null === $stance || null === $riderId || ItemType::WaterFood !== ItemType::fromParam($item->getLetter())) {
            return;
        }

        $this->confirmations->recordFromSubmission($item, $riderId, $stance);
    }

    /** Potability answer as a stance, or null when it is not a claim either way. */
    private static function stanceFromAnswer(mixed $answer): ?ConfirmationStance
    {
        if (!\is_string($answer)) {
            return null;
        }

        return match (true) {
            str_starts_with($answer, 'Yes') => ConfirmationStance::Potable,
            str_starts_with($answer, 'No') => ConfirmationStance::NotPotable,
            default => null,
        };
    }

    private function applyEdit(Item $item, Submission $submission, User $curator): void
    {
        $attributes = $item->getAttributes();
        $changed = false;
        foreach ($submission->getChanges() as $field => $pair) {
            $now = $pair['now'] ?? null;
            if (Item::LOCATION_FIELD !== $field) {
                $actualOld = Item::NAME_FIELD === $field ? $item->getName() : ($attributes[$field] ?? null);
                if ($actualOld === $now) {
                    continue; // nothing left to apply for this field
                }
            } else {
                $actualOld = null;
            }
            if (Item::LOCATION_FIELD === $field) {
                /* Apply the pin the curator approved; only POINT items move this way. */
                $parts = array_map('trim', explode(',', (string) $now));
                if (2 === \count($parts) && is_numeric($parts[0]) && is_numeric($parts[1])) {
                    $item->setGeom(json_encode([
                        'type' => 'Point',
                        'coordinates' => [(float) $parts[1], (float) $parts[0]],
                    ], \JSON_THROW_ON_ERROR));
                    // The place moved: its stored OSM-candidate list is stale
                    // (catalog-data-model.md §5b). Recompute at the new point,
                    // answered or not: the old answer was about the old spot.
                    $this->osmCandidates->refreshAt((int) $item->getId(), $item->getLetter(), (float) $parts[0], (float) $parts[1]);
                    // And if it now sits on top of an OSM object nobody claims,
                    // it IS that object: link it, so the raw pin under it goes
                    // (owner 2026-09-05, every letter). A row already linked to
                    // something else keeps its link only while that object is
                    // still the one it sits on.
                    $twin = $this->osmLinker->onTopOf($item->getLetter(), (float) $parts[0], (float) $parts[1], (int) $item->getId());
                    if (null !== $twin && $twin !== $item->getOsmRef()) {
                        $this->history($item, $submission, $curator, 'osmRef', $item->getOsmRef(), $twin);
                        $item->answerOsm($twin);
                    }
                    $changed = true;
                    $this->history($item, $submission, $curator, $field, $pair['was'] ?? null, $now);
                }
                continue;
            }
            $suggestedPhoto = PhotoAltSuggestion::photoOf($field);
            if (null !== $suggestedPhoto) {
                // A description somebody who did not upload the picture
                // suggested. It goes to the upload row AND to the gallery copy
                // the map reads, the same pair `MediaController::altText()`
                // writes, because the two must never disagree.
                $this->applyPhotoAlt($item, $suggestedPhoto, \is_string($now) ? $now : null, $attributes);
                $changed = true;
                $this->history($item, $submission, $curator, $field, $pair['was'] ?? null, $now);
                continue;
            }
            if (Item::NAME_FIELD === $field) {
                $item->setName((string) $now);
            } elseif (null === $now) {
                // Cleared field: remove the attribute rather than storing null.
                unset($attributes[$field]);
            } else {
                $attributes[$field] = $now;
                // A redrawn stretch updates geom too; the map reads the line from geom.
                if ('segment' === $field && \is_array($now) && isset($now['a'], $now['b'])) {
                    $path = \is_array($now['line'] ?? null) ? $now['line'] : [$now['a'], $now['b']];
                    $item->setGeom(json_encode(['type' => 'LineString', 'coordinates' => $path], \JSON_THROW_ON_ERROR));
                }
            }
            $changed = true;
            $this->history($item, $submission, $curator, $field, $actualOld, $now);
        }
        if ($changed) {
            $item->setAttributes($attributes); // also bumps updated_at
            // A climb's point is the foot of its line (ClimbFoot), after a redrawn line or a moved pin alike.
            $foot = ItemType::Climbs->letter() === $item->getLetter() ? ClimbFoot::of($attributes['route'] ?? null) : null;
            if (null !== $foot) {
                $item->setGeom(json_encode(['type' => 'Point', 'coordinates' => [$foot[1], $foot[0]]], \JSON_THROW_ON_ERROR));
            }
        }
    }

    /**
     * Write an approved description onto the photo and onto the gallery entry.
     *
     * `$attributes` is passed by reference because the caller writes it back
     * once at the end; touching the item twice would bump `updated_at` twice
     * for one decision.
     *
     * @param array<string, mixed> $attributes
     */
    private function applyPhotoAlt(Item $item, Uuid $photo, ?string $alt, array &$attributes): void
    {
        $upload = $this->em->find(MediaUpload::class, $photo);
        // Only a picture that is still on THIS item. A submission cannot be
        // used to retitle somebody else's photograph on another place.
        if (!$upload instanceof MediaUpload || $upload->getItemId() !== $item->getId()) {
            return;
        }

        $upload->setAltText($alt);

        $photos = $attributes['photos'] ?? null;
        if (!\is_array($photos)) {
            return;
        }
        foreach ($photos as $index => $entry) {
            if (!$this->mediaDecisions->isEntryFor($entry, $upload)) {
                continue;
            }
            if (null === $alt || '' === $alt) {
                unset($photos[$index]['alt']);
            } else {
                $photos[$index]['alt'] = $alt;
            }
        }
        $attributes['photos'] = array_values($photos);
    }

    private function history(Item $item, Submission $submission, ?User $curator, string $field, mixed $old, mixed $new): void
    {
        $this->em->persist((new ChangeHistory())
            ->setItemId((int) $item->getId())
            ->setSubmissionId($submission->getId())
            ->setField($field)
            ->setOldValue($old)
            ->setNewValue($new)
            /* Credit the submitter, not the approver (docs/specs/moderation-and-contribution.md §4.1). */
            ->setChangedBy($submission->getUserId()));
    }

    /**
     * Escalate as suspected illegal content (docs/specs/photo-uploads.md §6d).
     *
     * @throws \InvalidArgumentException on an unknown submission or an empty reason
     */
    public function escalateSubmission(int $id, User $curator, string $reason): void
    {
        $reason = trim($reason);
        if ('' === $reason) {
            throw new \InvalidArgumentException('moderate.escalate.error.reason_required');
        }
        if (mb_strlen($reason) > 2000) {
            throw new \InvalidArgumentException('moderate.escalate.error.reason_too_long');
        }

        $submission = $this->em->find(Submission::class, $id);
        // A row in Trash is off every desk; the escalate button lives there.
        if (null === $submission || $submission->isTrashed()) {
            throw new \InvalidArgumentException(sprintf('Unknown submission %d', $id));
        }
        // Same write-guard as decide()/trash() above. Escalation is the
        // HEAVIEST action a curator has: it puts a row in legal hold, hides
        // its photos and mails a human, so it is the last one that should
        // have been reachable outside a curator's areas (security scan
        // 2026-08-25). The endpoint takes a bare submission id, so the queue
        // being scoped is not a guard.
        if (!$this->scopeProvider->allowsRegion($this->scopeProvider->scopeFor($curator), $submission->getRegionId())) {
            throw new OutOfScopeException('Submission outside the curator\'s assigned areas.');
        }
        if ($submission->isEscalated()) {
            return;   // idempotent: a double-submit must not re-alert
        }

        $submission->escalate((int) $curator->getId(), $reason);
        $uploads = $this->em->getRepository(MediaUpload::class)->findBy(['submissionId' => $id]);
        foreach ($uploads as $upload) {
            if (!$upload->isEscalated()) {
                $upload->escalate((int) $curator->getId(), $reason);
            }
        }
        // Content-free: the audit records that SUB-N was escalated, never what it said.
        $this->adminLog->log($curator, self::ACTION_ESCALATE, null, sprintf('SUB-%d', $id));
        $this->em->flush();
        foreach ($uploads as $upload) {
            $this->mediaEscalations->withholdObjects($upload);
        }

        $this->escalationAlert->escalated('submission', sprintf('SUB-%d', $id), $reason, '/admin/escalated');
    }

    /**
     * An admin lifts the hold; the submission returns to the queue it left.
     *
     * @throws HeldPhotoNotRestored when a photo could not go back to its public key; the hold stays
     */
    public function releaseSubmission(int $id, User $admin, ?string $note = null): bool
    {
        $submission = $this->em->find(Submission::class, $id);
        if (null === $submission || !$submission->isEscalated()) {
            return false;
        }

        $uploads = $this->em->getRepository(MediaUpload::class)->findBy(['submissionId' => $id]);
        // Objects first: if one cannot go back, the whole hold stays. A
        // published photo keeps its objects private and goes to the takedown
        // desk instead (MediaEscalationService::handBack()).
        foreach ($uploads as $upload) {
            $this->mediaEscalations->handBack($upload);
        }
        $submission->releaseEscalation();
        $this->adminLog->log($admin, self::ACTION_ESCALATE_RELEASE, null, sprintf('SUB-%d%s', $id, null !== $note ? ' · '.$note : ''));
        $this->em->flush();

        return true;
    }

    /**
     * Held submissions for the admin area, newest first.
     *
     * Each carries the DSA Art. 18 record, as MediaEscalationService::held() does.
     *
     * @return list<array{id: int, title: string, reason: string, escalatedAt: \DateTimeImmutable, escalatedBy: string, notifiedAt: ?\DateTimeImmutable, notifiedBy: string, authority: ?string, reference: ?string, overdue: bool}>
     */
    public function heldSubmissions(int $page = 1, int $perPage = self::HELD_PER_PAGE): array
    {
        /** @var list<Submission> $rows */
        $rows = $this->em->createQuery(
            'SELECT s FROM '.Submission::class.' s WHERE s.escalatedAt IS NOT NULL ORDER BY s.escalatedAt DESC',
        )
            ->setFirstResult(max(0, (max(1, $page) - 1) * max(1, $perPage)))
            ->setMaxResults(max(1, $perPage))
            ->getResult();

        $out = [];
        foreach ($rows as $submission) {
            $at = $submission->getEscalatedAt();
            if (null === $at) {
                continue;
            }
            $by = $submission->getEscalatedById();
            $curator = null !== $by ? $this->em->find(User::class, $by) : null;
            $out[] = [
                'id' => (int) $submission->getId(),
                'title' => $submission->getTitle(),
                'reason' => $submission->getEscalatedReason() ?? '',
                'escalatedAt' => $at,
                'escalatedBy' => $curator?->getDisplayName() ?? '',
                'notifiedAt' => $submission->getAuthorityNotifiedAt(),
                'notifiedBy' => (null !== ($admin = $submission->getAuthorityNotifiedById()) ? $this->em->find(User::class, $admin) : null)?->getDisplayName() ?? '',
                'authority' => $submission->getAuthorityName(),
                'reference' => $submission->getAuthorityReference(),
                'overdue' => AuthorityNotifications::isOverdue($at, $submission->getAuthorityNotifiedAt()),
            ];
        }

        return $out;
    }

    /** How many submissions are under hold, for the pager. */
    public function heldSubmissionCount(): int
    {
        return (int) $this->em->createQuery(
            'SELECT COUNT(s.id) FROM '.Submission::class.' s WHERE s.escalatedAt IS NOT NULL',
        )->getSingleScalarResult();
    }
}
