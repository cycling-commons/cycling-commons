<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Scout\Link\AccessContext;
use App\Scout\Link\OAuthServer;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Signs a Scout app request in from its access token, statelessly: no session,
 * no cookie. Every request on the `scout_api` firewall needs one; a missing,
 * expired or revoked token, or a suspended account, answers a JSON 401.
 *
 * @see docs/specs/scout-app-link.md §3.3
 *
 * @api
 */
final class ScoutTokenAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    /** @see docs/specs/scout-app-link.md §3.3 */
    public const string FALLBACK_HEADER = 'X-Scout-Token';

    public function __construct(
        private readonly OAuthServer $oauth,
        private readonly UserRepository $users,
        private readonly ClockInterface $clock,
    ) {
    }

    #[\Override]
    public function supports(Request $request): ?bool
    {
        return true;
    }

    #[\Override]
    public function authenticate(Request $request): Passport
    {
        $token = self::token($request);
        $context = null === $token ? null : $this->oauth->authenticate($token);
        if (null === $context) {
            throw new CustomUserMessageAuthenticationException('invalid_token');
        }
        $request->attributes->set(AccessContext::ATTRIBUTE, $context);

        return new SelfValidatingPassport(new UserBadge((string) $context->userId, function (string $id): User {
            $user = $this->users->find((int) $id);
            if (!$user instanceof User || $user->isSuspendedAt($this->clock->now()) || !$user->isEmailVerified()) {
                throw new CustomUserMessageAuthenticationException('invalid_token');
            }

            return $user;
        }));
    }

    /** The Bearer token, or X-Scout-Token where a staging password holds the Authorization header. */
    private static function token(Request $request): ?string
    {
        if (1 === preg_match('~^Bearer\s+(\S+)$~i', (string) $request->headers->get('Authorization', ''), $m)) {
            return $m[1];
        }
        $fallback = trim((string) $request->headers->get(self::FALLBACK_HEADER, ''));

        return 1 === preg_match('~^\S+$~', $fallback) ? $fallback : null;
    }

    #[\Override]
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    #[\Override]
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return self::unauthorized();
    }

    #[\Override]
    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return self::unauthorized();
    }

    private static function unauthorized(): JsonResponse
    {
        return new JsonResponse(
            ['error' => 'invalid_token', 'message' => 'Sign in to Cycling Commons again.'],
            Response::HTTP_UNAUTHORIZED,
            ['WWW-Authenticate' => 'Bearer error="invalid_token"', 'Cache-Control' => 'no-store'],
        );
    }
}
