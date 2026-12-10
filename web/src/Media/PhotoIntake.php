<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Media;

use App\Entity\User;
use App\Media\Entity\ConsentRecord;
use App\Media\Entity\MediaUpload;
use App\Media\Message\ScanAndReleaseUpload;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The one photo intake, for the site's uploader and the Scout app alike:
 * the web tier checks what it can, writes the raw bytes to quarantine, and
 * hands the rest to the worker. It never decodes or publishes.
 *
 * @see docs/specs/photo-uploads.md §3
 * @see docs/specs/media-storage-architecture.md §3
 *
 * @api
 */
final readonly class PhotoIntake
{
    /**
     * Leading-byte sniff only; the worker's decode is the real gate. The same
     * formats PhotoProcessor decodes (JPEG, PNG, WebP, HEIC/HEIF), so a file
     * the worker would refuse for its format is refused here first.
     */
    private const array SNIFFED_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'];

    public function __construct(
        private MediaStorage $storage,
        private ContinentResolver $continents,
        private MediaEventLog $events,
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private RateLimiterFactoryInterface $mediaUploadLimiter,
    ) {
    }

    /**
     * Quarantine one photo. Checks run cheapest first; the first that fails
     * throws with the error code the caller answers.
     *
     * @throws PhotoRefused
     */
    public function accept(User $user, ConsentRecord $consent, mixed $file, ?float $pinLat, ?float $pinLng, ?float $bearingDeg = null, bool $fromApp = false): MediaUpload
    {
        if (!$file instanceof UploadedFile) {
            throw new PhotoRefused('missing_file');
        }
        if (\in_array($file->getError(), [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true)
            || $file->getSize() > PhotoProcessor::MAX_BYTES
        ) {
            throw new PhotoRefused('photo_too_large');
        }
        if (!$file->isValid()) {
            throw new PhotoRefused('missing_file');
        }

        if (!$this->mediaUploadLimiter->create('user-'.(string) $user->getId())->consume()->isAccepted()) {
            throw new PhotoRefused('rate_limited');
        }

        if (!\in_array((string) $file->getMimeType(), self::SNIFFED_TYPES, true)) {
            throw new PhotoRefused('photo_format');
        }

        // docs/specs/photo-uploads.md §3 — pin locates the shard; EXIF is verification only.
        if (null === $pinLat || null === $pinLng || abs($pinLat) > 90.0 || abs($pinLng) > 180.0) {
            throw new PhotoRefused('missing_location');
        }
        $continent = $this->continents->resolve($pinLat, $pinLng);
        if (null === $continent) {
            // docs/specs/photo-uploads.md §1 — no default continent.
            throw new PhotoRefused('location_unresolvable');
        }
        try {
            $bucket = $this->storage->bucketFor($continent);
        } catch (ShardUnavailable) {
            // docs/specs/photo-uploads.md §1 — never borrow another continent's bucket.
            throw new PhotoRefused('storage_unavailable');
        }

        // docs/specs/photo-uploads.md §1 — uuid first so the rights packet can name the photo page.
        $mediaId = Uuid::v4();
        $upload = MediaUpload::quarantined(
            $mediaId,
            (int) $user->getId(),
            $consent->getId(),
            $continent,
            $bucket,
            (int) $file->getSize(),
        );

        // docs/specs/media-storage-architecture.md §3 — bytes first, row second.
        $upload->setBearingDeg($bearingDeg);
        $this->storage->writeQuarantine($upload->getQuarantineKey(), (string) file_get_contents($file->getPathname()));
        $this->em->persist($upload);
        $this->events->append($upload->getId(), (int) $user->getId(), MediaAction::Uploaded);
        $this->em->flush();

        // After flush: dispatch before commit races a worker that cannot find the row.
        $this->bus->dispatch(new ScanAndReleaseUpload($mediaId->toRfc4122(), $pinLat, $pinLng, $fromApp));

        return $upload;
    }
}
