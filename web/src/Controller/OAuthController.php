<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\EventSubscriber\CspSubscriber;
use App\Media\ConsentService;
use App\Scout\Link\OAuthClients;
use App\Scout\Link\OAuthServer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * OAuth 2.0 for the Scout phone app: Authorization Code with PKCE (S256) for
 * public clients, refresh tokens that rotate, and RFC 7009 revocation.
 *
 * The rider signs in on the ordinary login page (access_control sends an
 * anonymous visitor there and back), so the throttling and the two-factor
 * step apply unchanged.
 *
 * @see docs/specs/scout-app-link.md §3
 *
 * @api
 */
final class OAuthController extends AbstractController
{
    private const string CSRF_ID = 'oauth-authorize';

    public function __construct(
        private readonly OAuthClients $clients,
        private readonly OAuthServer $oauth,
        private readonly ConsentService $photoConsent,
    ) {
    }

    #[Route('/oauth/authorize', name: 'oauth_authorize', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_USER')]
    public function authorize(Request $request): Response
    {
        $params = $request->isMethod('POST') ? $request->request : $request->query;
        $clientId = $params->getString('client_id');
        $redirectUri = $params->getString('redirect_uri');

        // RFC 6749 §4.1.2.1: a bad client or redirect is never redirected to.
        if (!$this->clients->allowsRedirect($clientId, $redirectUri)) {
            return $this->render('oauth/error.html.twig', [], new Response('', Response::HTTP_BAD_REQUEST));
        }

        $state = $params->getString('state');
        $back = static function (array $query) use ($redirectUri, $state): RedirectResponse {
            $query['state'] = $state;

            return new RedirectResponse($redirectUri.(str_contains($redirectUri, '?') ? '&' : '?').http_build_query($query));
        };

        if ('code' !== $params->getString('response_type')) {
            return $back(['error' => 'unsupported_response_type']);
        }
        if ('' === $state || \strlen($state) > 500) {
            return $back(['error' => 'invalid_request', 'error_description' => 'state is required']);
        }
        $challenge = $params->getString('code_challenge');
        if ('S256' !== $params->getString('code_challenge_method') || 1 !== preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge)) {
            return $back(['error' => 'invalid_request', 'error_description' => 'PKCE with S256 is required']);
        }
        $scopes = OAuthClients::parseScopes($params->getString('scope'));
        if (null === $scopes) {
            return $back(['error' => 'invalid_scope']);
        }

        /** @var User $user */
        $user = $this->getUser();
        $userId = (int) $user->getId();

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::CSRF_ID, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }
            if ('allow' !== $request->request->getString('decision')) {
                return $back(['error' => 'access_denied']);
            }
            $this->oauth->recordConsent($userId, $clientId, $scopes);
            // The photo licence, ticked on this page, so the app's first upload goes through (§3.1).
            if ('1' === $request->request->getString('photo_licence') && $this->asksPhotoLicence($user, $scopes)) {
                $this->photoConsent->record($user);
            }
        } elseif (!$this->oauth->consentCovers($userId, $clientId, $scopes)) {
            $response = $this->render('oauth/authorize.html.twig', [
                'app_name' => $this->clients->name($clientId),
                'scopes' => $scopes,
                'fields' => [
                    'client_id' => $clientId,
                    'redirect_uri' => $redirectUri,
                    'response_type' => 'code',
                    'scope' => implode(' ', $scopes),
                    'state' => $state,
                    'code_challenge' => $challenge,
                    'code_challenge_method' => 'S256',
                ],
                'csrf_id' => self::CSRF_ID,
                'photo_licence' => $this->asksPhotoLicence($user, $scopes),
            ]);
            // The page is a decision: never framed, never cached.
            $response->headers->set('X-Frame-Options', 'DENY');
            $response->headers->set('Cache-Control', 'no-store');
            $request->attributes->set(CspSubscriber::FORM_ACTION_ATTRIBUTE, [parse_url($redirectUri, \PHP_URL_SCHEME).':']);

            return $response;
        }

        return $back(['code' => $this->oauth->issueCode($userId, $clientId, $scopes, $redirectUri, $challenge)]);
    }

    /** @param list<string> $scopes */
    private function asksPhotoLicence(User $user, array $scopes): bool
    {
        return \in_array(OAuthClients::SCOPE_PHOTOS, $scopes, true) && null === $this->photoConsent->current($user);
    }

    #[Route('/oauth/token', name: 'oauth_token', methods: ['POST'])]
    public function token(Request $request, RateLimiterFactoryInterface $oauthTokenLimiter): JsonResponse
    {
        if (!$oauthTokenLimiter->create('ip-'.(string) $request->getClientIp())->consume()->isAccepted()) {
            return self::tokenError('slow_down', Response::HTTP_TOO_MANY_REQUESTS);
        }
        $clientId = $request->request->getString('client_id');
        if (!$this->clients->exists($clientId)) {
            return self::tokenError('invalid_client', Response::HTTP_UNAUTHORIZED);
        }

        $pair = match ($request->request->getString('grant_type')) {
            'authorization_code' => $this->oauth->exchangeCode(
                $request->request->getString('code'),
                $clientId,
                $request->request->getString('redirect_uri'),
                $request->request->getString('code_verifier'),
            ),
            'refresh_token' => $this->oauth->refresh($request->request->getString('refresh_token'), $clientId),
            default => false,
        };
        if (false === $pair) {
            return self::tokenError('unsupported_grant_type', Response::HTTP_BAD_REQUEST);
        }
        if (null === $pair) {
            return self::tokenError('invalid_grant', Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse($pair->toResponse(), Response::HTTP_OK, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    /** RFC 7009: always 200, so the answer tells nobody whether a token existed. */
    #[Route('/oauth/revoke', name: 'oauth_revoke', methods: ['POST'])]
    public function revoke(Request $request, RateLimiterFactoryInterface $oauthTokenLimiter): Response
    {
        if (!$oauthTokenLimiter->create('ip-'.(string) $request->getClientIp())->consume()->isAccepted()) {
            return self::tokenError('slow_down', Response::HTTP_TOO_MANY_REQUESTS);
        }
        $clientId = $request->request->getString('client_id');
        if (!$this->clients->exists($clientId)) {
            return self::tokenError('invalid_client', Response::HTTP_UNAUTHORIZED);
        }
        $this->oauth->revokeToken($request->request->getString('token'), $clientId);

        return new Response('', Response::HTTP_OK, ['Cache-Control' => 'no-store']);
    }

    private static function tokenError(string $error, int $status): JsonResponse
    {
        return new JsonResponse(['error' => $error], $status, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }
}
