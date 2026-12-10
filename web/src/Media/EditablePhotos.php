<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Media;

use App\Media\Entity\MediaUpload;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The rider photos the edit form can show and change: those waiting with the
 * rider's own open change, and those already on the place that the rider may
 * write to (their own, or any in a curator's own areas).
 *
 * @see docs/specs/photo-uploads.md §5e
 *
 * @api
 */
final readonly class EditablePhotos
{
    public function __construct(
        private EntityManagerInterface $em,
        private MediaStorage $storage,
    ) {
    }

    /**
     * Photos the rider sent with a change that still waits for a curator.
     *
     * @return list<array{id: string, sm: string, lg: string, alt: ?string, bearing: ?int}>
     */
    public function waiting(int $submissionId, int $userId): array
    {
        /** @var list<MediaUpload> $rows */
        $rows = $this->em->createQuery(
            'SELECT m FROM '.MediaUpload::class.' m WHERE m.submissionId = :sub AND m.userId = :uid AND m.status != :rejected ORDER BY m.createdAt ASC',
        )->setParameters(['sub' => $submissionId, 'uid' => $userId, 'rejected' => MediaStatus::Rejected])->getResult();

        $out = [];
        foreach ($rows as $row) {
            if ($row->hasPublishedObjects()) {
                $out[] = $this->entry($row);
            }
        }

        return $out;
    }

    /**
     * The place's published rider photos this person may write to.
     *
     * @param list<mixed> $gallery the item's `photos` entries
     *
     * @return list<array{id: string, sm: string, lg: string, alt: ?string, bearing: ?int}>
     */
    public function onPlace(array $gallery, int $userId, bool $curatorWritesHere): array
    {
        $ids = [];
        foreach ($gallery as $photo) {
            if (\is_array($photo) && \is_string($photo['id'] ?? null) && Uuid::isValid($photo['id'])) {
                $ids[] = Uuid::fromString($photo['id']);
            }
        }
        if ([] === $ids) {
            return [];
        }

        /** @var list<MediaUpload> $rows */
        $rows = $this->em->createQuery('SELECT m FROM '.MediaUpload::class.' m WHERE m.id IN (:ids)')
            ->setParameter('ids', $ids)->getResult();
        $byId = [];
        foreach ($rows as $row) {
            $byId[$row->getId()->toRfc4122()] = $row;
        }

        $out = [];
        foreach ($ids as $id) {
            $row = $byId[$id->toRfc4122()] ?? null;
            if (null !== $row && $row->hasPublishedObjects() && ($row->getUserId() === $userId || $curatorWritesHere)) {
                $out[] = $this->entry($row);
            }
        }

        return $out;
    }

    /** @return array{id: string, sm: string, lg: string, alt: ?string, bearing: ?int} */
    private function entry(MediaUpload $row): array
    {
        return [
            'id' => $row->getId()->toRfc4122(),
            'sm' => $this->storage->url($row->getStorageBucket(), $row->getPathPrefix(), 'sm'),
            'lg' => $this->storage->url($row->getStorageBucket(), $row->getPathPrefix(), 'lg'),
            'alt' => $row->getAltText(),
            'bearing' => $row->getBearingDeg(),
        ];
    }
}
