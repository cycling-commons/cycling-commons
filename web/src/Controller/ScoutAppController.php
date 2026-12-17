<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Media\ConsentService;
use App\Media\PhotoIntake;
use App\Media\PhotoProcessor;
use App\Media\PhotoRefused;
use App\Scout\Inbox\DraftRefused;
use App\Scout\Inbox\ScoutInbox;
use App\Scout\Link\AccessContext;
use App\Scout\Link\Idempotency;
use App\Scout\Link\OAuthClients;
use App\Traffic\TrafficIntake;
use App\Traffic\TrafficPayloadRefused;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What a signed-in Scout app may do: say who is signed in, upload a photo,
 * send a draft to the rider's Scout inbox, and send a ride's traffic lines.
 * Never a ride, never a read or change of a draft. Stateless: the `scout_api` firewall signs each request
 * in from its bearer token.
 *
 * @see docs/specs/scout-app-link.md §2, §4
 * @see docs/specs/traffic-measurements.md §12.1
 *
 * @api
 */
final class ScoutAppController extends AbstractController
{
    /** The largest draft body; a 3000-point stretch fits with room to spare. */
    private const int MAX_DRAFT_BYTES = 131072;
    /** The largest traffic body: 2000 lines and 10,000 codes fit in about 1.5 MB. */
    private const int MAX_TRAFFIC_BYTES = 4194304;
    /** The line version the app must send (traffic-measurements.md §4.1). */
    private const int TRAFFIC_LINE_VERSION = 2;

    public function __construct(
        private readonly Idempotency $idempotency,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @see docs/specs/scout-app-link.md §2 */
    #[Route('/.well-known/scout-upload.json', name: 'scout_app_discovery', methods: ['GET'])]
    public function discovery(Request $request): JsonResponse
    {
        $url = fn (string $route): string => $this->generateUrl($route, [], UrlGeneratorInterface::ABSOLUTE_URL);
        $response = new JsonResponse([
            'spec_version' => 1,
            'name' => 'Cycling Commons',
            'terms_url' => $url('terms'),
            'privacy_url' => $url('privacy'),
            'contribution_license' => 'ODbL-1.0',
            'photo_license' => 'CC-BY-SA-4.0',
            'authorization_endpoint' => $url('oauth_authorize'),
            'token_endpoint' => $url('oauth_token'),
            'revocation_endpoint' => $url('oauth_revoke'),
            'userinfo_endpoint' => $url('scout_app_me'),
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'scopes_supported' => OAuthClients::SCOPES,
            'drafts_endpoint' => $url('scout_app_drafts'),
            'photo_upload_endpoint' => $url('scout_app_photos'),
            'traffic_endpoint' => $url('scout_app_traffic'),
            'traffic_line_version' => self::TRAFFIC_LINE_VERSION,
            'max_photo_bytes' => PhotoProcessor::MAX_BYTES,
            'max_photos_per_draft' => ScoutInbox::MAX_PHOTOS,
            'max_segment_points' => ScoutInbox::MAX_SEGMENT_POINTS,
        ]);
        $response->setPublic();
        $response->setMaxAge(86400);
        $response->setEtag(hash('sha256', (string) $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }

    /** @see docs/specs/scout-app-link.md §3.3 */
    #[Route('/v1/me', name: 'scout_app_me', methods: ['GET'])]
    public function me(): JsonResponse
    {
        $user = $this->rider();

        return new JsonResponse(['id' => 'u_'.($user->getUuid()?->toBase58() ?? (string) $user->getId()), 'display_name' => $user->getDisplayName()], Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
    }

    /** @see docs/specs/scout-app-link.md §4.1 */
    #[Route('/v1/photos', name: 'scout_app_photos', methods: ['POST'])]
    public function photo(Request $request, ConsentService $consent, PhotoIntake $intake): JsonResponse
    {
        $user = $this->rider();
        if (!$this->access($request)->allows(OAuthClients::SCOPE_PHOTOS)) {
            return $this->fail($user, 'insufficient_scope', Response::HTTP_FORBIDDEN);
        }
        $key = (string) $request->headers->get('Idempotency-Key', '');
        if (!Idempotency::valid($key)) {
            return $this->fail($user, 'invalid_field', Response::HTTP_BAD_REQUEST, ['field' => 'Idempotency-Key']);
        }
        $record = $consent->current($user);
        if (null === $record) {
            // docs/specs/photo-uploads.md §3: fail-closed, the licence is agreed on the website first.
            return $this->fail($user, 'photo_consent_required', Response::HTTP_FORBIDDEN, ['url' => $this->generateUrl('scout_inbox', ['consent' => 1], UrlGeneratorInterface::ABSOLUTE_URL)]);
        }

        $userId = (int) $user->getId();
        $earlier = $this->idempotency->claim($userId, 'photo', $key);
        if (null !== $earlier) {
            return $this->duplicate($user, $earlier);
        }
        $bearing = $request->request->get('bearing_deg');
        if (null !== $bearing && (!is_numeric($bearing) || (float) $bearing < 0.0 || (float) $bearing > 360.0)) {
            $this->idempotency->release($userId, 'photo', $key);

            return $this->fail($user, 'invalid_field', Response::HTTP_UNPROCESSABLE_ENTITY, ['field' => 'bearing_deg']);
        }

        try {
            $upload = $intake->accept($user, $record, $request->files->get('photo'), self::number($request, 'lat'), self::number($request, 'lon'), self::number($request, 'bearing_deg'), true);
        } catch (PhotoRefused $refused) {
            $this->idempotency->release($userId, 'photo', $key);

            return match ($refused->reason) {
                'rate_limited' => $this->fail($user, 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS, [], ['Retry-After' => '3600']),
                'photo_too_large' => $this->fail($user, 'payload_too_large', Response::HTTP_REQUEST_ENTITY_TOO_LARGE),
                'photo_format' => $this->fail($user, 'unsupported_media_type', Response::HTTP_UNSUPPORTED_MEDIA_TYPE),
                'missing_file' => $this->fail($user, 'invalid_field', Response::HTTP_UNPROCESSABLE_ENTITY, ['field' => 'photo']),
                'storage_unavailable' => $this->fail($user, 'storage_unavailable', Response::HTTP_SERVICE_UNAVAILABLE, [], ['Retry-After' => '600']),
                default => $this->fail($user, $refused->reason, Response::HTTP_UNPROCESSABLE_ENTITY),
            };
        }

        $body = ['id' => $upload->getId()->toRfc4122(), 'status' => $upload->getStatus()->value];
        $this->idempotency->store($userId, 'photo', $key, Response::HTTP_ACCEPTED, $body);
        $this->logger->info('Scout app photo', ['media' => $body['id'], 'user' => $userId, 'client' => self::client($request)]);

        return new JsonResponse($body, Response::HTTP_ACCEPTED, ['Cache-Control' => 'no-store']);
    }

    /** @see docs/specs/scout-app-link.md §4.2 */
    #[Route('/v1/scout/drafts', name: 'scout_app_drafts', methods: ['POST'])]
    public function draft(Request $request, ScoutInbox $inbox, RateLimiterFactoryInterface $scoutDraftLimiter): JsonResponse
    {
        $user = $this->rider();
        if (!$this->access($request)->allows(OAuthClients::SCOPE_TAGS)) {
            return $this->fail($user, 'insufficient_scope', Response::HTTP_FORBIDDEN);
        }
        if (!str_starts_with((string) $request->headers->get('Content-Type', ''), 'application/json')) {
            return $this->fail($user, 'unsupported_media_type', Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }
        $raw = $request->getContent();
        if (\strlen($raw) > self::MAX_DRAFT_BYTES) {
            return $this->fail($user, 'payload_too_large', Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        $key = (string) $request->headers->get('Idempotency-Key', '');
        if (!Idempotency::valid($key)) {
            return $this->fail($user, 'invalid_field', Response::HTTP_BAD_REQUEST, ['field' => 'Idempotency-Key']);
        }
        $payload = json_decode($raw, true);
        if (!\is_array($payload) || array_is_list($payload) && [] !== $payload) {
            return $this->fail($user, 'bad_request', Response::HTTP_BAD_REQUEST);
        }

        $userId = (int) $user->getId();
        $earlier = $this->idempotency->claim($userId, 'draft', $key);
        if (null !== $earlier) {
            return $this->duplicate($user, $earlier);
        }
        if (!$scoutDraftLimiter->create('user-'.$userId)->consume()->isAccepted()) {
            $this->idempotency->release($userId, 'draft', $key);

            return $this->fail($user, 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS, [], ['Retry-After' => '3600']);
        }

        try {
            $draft = $inbox->create($user, $payload, self::client($request));
        } catch (DraftRefused $refused) {
            $this->idempotency->release($userId, 'draft', $key);
            $status = 'bad_tag' === $refused->reason ? Response::HTTP_BAD_REQUEST : Response::HTTP_UNPROCESSABLE_ENTITY;

            return $this->fail($user, $refused->reason, $status, ['field' => $refused->field]);
        }

        $body = $draft + ['web_url' => $this->generateUrl('scout_inbox', [], UrlGeneratorInterface::ABSOLUTE_URL).'#d-'.$draft['id']];
        $this->idempotency->store($userId, 'draft', $key, Response::HTTP_CREATED, $body);
        $this->logger->info('Scout app draft', ['draft' => $draft['id'], 'user' => $userId, 'client' => self::client($request)]);

        return new JsonResponse($body, Response::HTTP_CREATED, ['Cache-Control' => 'no-store']);
    }

    /**
     * A ride's traffic lines, matched to roads on the phone: the same body,
     * checks and intake as the website's /scout/traffic, and the same limiter
     * pool per account. The block codes make a retry count once, so no
     * Idempotency-Key is needed. The account limits the rate and is never
     * written next to a line, nor logged with the send.
     *
     * @see docs/specs/traffic-measurements.md §12.1
     */
    #[Route('/v1/scout/traffic', name: 'scout_app_traffic', methods: ['POST'])]
    public function traffic(Request $request, TrafficIntake $intake, RateLimiterFactoryInterface $trafficSubmitLimiter): JsonResponse
    {
        $user = $this->rider();
        if (!$this->access($request)->allows(OAuthClients::SCOPE_TRAFFIC)) {
            return $this->fail($user, 'insufficient_scope', Response::HTTP_FORBIDDEN);
        }
        if (!str_starts_with((string) $request->headers->get('Content-Type', ''), 'application/json')) {
            return $this->fail($user, 'unsupported_media_type', Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }
        $raw = $request->getContent();
        if (\strlen($raw) > self::MAX_TRAFFIC_BYTES) {
            return $this->fail($user, 'payload_too_large', Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        $payload = json_decode($raw, true);
        if (!\is_array($payload) || array_is_list($payload) && [] !== $payload) {
            return $this->fail($user, 'bad_request', Response::HTTP_BAD_REQUEST);
        }
        $userId = (int) $user->getId();
        if (!$trafficSubmitLimiter->create('user-'.$userId)->consume()->isAccepted()) {
            return $this->fail($user, 'rate_limited', Response::HTTP_TOO_MANY_REQUESTS, [], ['Retry-After' => '3600']);
        }

        try {
            $result = $intake->receive($payload);
        } catch (TrafficPayloadRefused $refused) {
            $error = match ($refused->getMessage()) {
                'track_not_accepted', 'too_many_codes' => $refused->getMessage(),
                default => 'invalid_field',
            };

            return $this->fail($user, $error, Response::HTTP_UNPROCESSABLE_ENTITY, 'invalid_field' === $error ? ['field' => 'lines'] : []);
        }

        return new JsonResponse(['ok' => true] + $result, Response::HTTP_OK, ['Cache-Control' => 'no-store']);
    }

    private function rider(): User
    {
        $user = $this->getUser();
        \assert($user instanceof User);

        return $user;
    }

    private function access(Request $request): AccessContext
    {
        $context = $request->attributes->get(AccessContext::ATTRIBUTE);
        \assert($context instanceof AccessContext);

        return $context;
    }

    /** @param array<string, mixed> $earlier */
    private function duplicate(User $user, array $earlier): JsonResponse
    {
        if (isset($earlier['pending'])) {
            return $this->fail($user, 'in_progress', Response::HTTP_SERVICE_UNAVAILABLE, [], ['Retry-After' => '5']);
        }

        return new JsonResponse(['error' => 'duplicate'] + $earlier, Response::HTTP_CONFLICT, ['Cache-Control' => 'no-store']);
    }

    /**
     * @param array<string, mixed>  $extra
     * @param array<string, string> $headers
     */
    private function fail(User $user, string $error, int $status, array $extra = [], array $headers = []): JsonResponse
    {
        $message = $this->translator->trans('scout_app.error.'.$error, [], 'messages', $user->getLocale() ?? 'en');

        return new JsonResponse(['error' => $error, 'message' => $message] + $extra, $status, $headers + ['Cache-Control' => 'no-store']);
    }

    private static function number(Request $request, string $key): ?float
    {
        $raw = $request->request->get($key);

        return is_numeric($raw) ? (float) $raw : null;
    }

    private static function client(Request $request): ?string
    {
        $client = (string) $request->headers->get('Scout-Client', '');

        return 1 === preg_match('~^[a-z]{2,12}/[0-9A-Za-z.+-]{1,32}$~', $client) ? $client : null;
    }
}
