<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Tests\Scout;

use App\Entity\User;
use App\Media\ConsentService;
use App\Media\Entity\MediaUpload;
use App\Media\MediaDecisionService;
use App\Media\Message\ScanAndReleaseUpload;
use App\Scout\Inbox\ScoutInbox;
use App\Scout\Link\OAuthServer;
use App\Scout\Link\ScoutLinkDeletionHook;
use App\Tests\Media\ExifFixture;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The Scout app link: sign-in, the two app routes and the inbox.
 *
 * @see docs/specs/scout-app-link.md
 */
final class ScoutAppLinkTest extends WebTestCase
{
    use ExifFixture;

    private const string CLIENT = 'scout-android-staging';
    private const string REDIRECT = 'org.cyclingcommons.scout.staging://oauth/callback';
    private const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk-long-enough';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function rider(string $tag): User
    {
        $c = static::getContainer();
        $user = new User();
        $user->setEmail("app-{$tag}@example.com");
        $user->setDisplayName('App Rider');
        $user->setEmailVerified(true);
        $user->setEmailVerifiedAt(new \DateTimeImmutable());
        $user->setRoles([]);
        $user->setPassword($c->get(UserPasswordHasherInterface::class)->hashPassword($user, 'securepass12345!'));
        $em = $c->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();

        return $user;
    }

    /**
     * @param list<string> $scopes
     *
     * @return array<string, mixed> the token response
     */
    private function signIn(User $user, array $scopes = ['photos:create', 'tags:create']): array
    {
        $oauth = static::getContainer()->get(OAuthServer::class);
        $code = $oauth->issueCode((int) $user->getId(), self::CLIENT, $scopes, self::REDIRECT, OAuthServer::challengeOf(self::VERIFIER));
        $this->client->request('POST', '/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => self::CLIENT, 'code' => $code,
            'redirect_uri' => self::REDIRECT, 'code_verifier' => self::VERIFIER,
        ]);
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** @param array<string, mixed> $body */
    private function postDraft(string $token, array $body, ?string $key = null): void
    {
        $raw = json_encode($body, \JSON_THROW_ON_ERROR);
        $this->client->request('POST', '/v1/scout/drafts', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_IDEMPOTENCY_KEY' => $key ?? hash('sha256', $raw),
            'HTTP_SCOUT_CLIENT' => 'android/1.0.0',
        ], $raw);
    }

    private function db(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function seedContinentChain(): void
    {
        $this->db()->executeStatement(<<<'SQL'
            INSERT INTO world_continent (id, code, name) VALUES (990, 'EU', 'Europe') ON CONFLICT DO NOTHING;
            INSERT INTO world_country (id, iso2, iso3, name, continent_id) VALUES (991, 'BE', 'BEL', 'Belgium', 990) ON CONFLICT DO NOTHING;
            INSERT INTO region (id, slug, name, geom, area_km2, created_at, updated_at, country_code, admin_level, default_map_mode)
            VALUES (992, 'upload-square', 'Upload Square', ST_SetSRID(ST_MakeEnvelope(5.0, 50.0, 6.5, 51.0), 4326), 100, now(), now(), 'BE', 4, 'auto')
            ON CONFLICT DO NOTHING;
            SQL);
    }

    private function photoFile(bool $withGps = false): UploadedFile
    {
        $image = new \Imagick();
        $image->newImage(1200, 900, 'green');
        $image->setImageFormat('jpeg');
        if ($withGps) {
            $image->profileImage('exif', self::exifProfile());
        }
        $path = tempnam(sys_get_temp_dir(), 'ccapp').'.jpeg';
        $image->writeImage($path);
        $image->clear();

        return new UploadedFile($path, 'ride.jpeg', 'image/jpeg', null, true);
    }

    public function testDiscoveryNamesTheEndpointsWithoutSignIn(): void
    {
        $this->client->request('GET', '/.well-known/scout-upload.json');

        self::assertResponseIsSuccessful();
        $doc = $this->json();
        self::assertSame(['authorization_code', 'refresh_token'], $doc['grant_types_supported']);
        self::assertSame(['S256'], $doc['code_challenge_methods_supported']);
        self::assertStringEndsWith('/oauth/authorize', (string) $doc['authorization_endpoint']);
        self::assertStringEndsWith('/v1/scout/drafts', (string) $doc['drafts_endpoint']);
        self::assertArrayNotHasKey('upload_endpoint', $doc);
        self::assertSame(3000, $doc['max_segment_points']);
    }

    public function testAnUnknownRedirectIsNeverFollowed(): void
    {
        $this->client->loginUser($this->rider('badredirect'));
        $this->client->request('GET', '/oauth/authorize', [
            'response_type' => 'code', 'client_id' => self::CLIENT, 'redirect_uri' => 'https://evil.example/cb',
            'state' => 'abc', 'code_challenge' => OAuthServer::challengeOf(self::VERIFIER), 'code_challenge_method' => 'S256',
        ]);

        self::assertResponseStatusCodeSame(400);
        self::assertFalse($this->client->getResponse()->headers->has('Location'));
    }

    public function testTheIPhoneAppIsKnownWithItsOwnName(): void
    {
        $this->client->loginUser($this->rider('ios'));
        $this->client->request('GET', '/oauth/authorize', [
            'response_type' => 'code', 'client_id' => 'scout-ios-staging', 'redirect_uri' => self::REDIRECT, 'state' => 's',
            'code_challenge' => OAuthServer::challengeOf(self::VERIFIER), 'code_challenge_method' => 'S256',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Scout for iPhone (staging)');
    }

    public function testTheRiderAllowsTheAppAndItSignsIn(): void
    {
        $user = $this->rider('flow');
        $this->client->loginUser($user);
        $query = [
            'response_type' => 'code', 'client_id' => self::CLIENT, 'redirect_uri' => self::REDIRECT,
            'scope' => 'tags:create photos:create', 'state' => 'st4te',
            'code_challenge' => OAuthServer::challengeOf(self::VERIFIER), 'code_challenge_method' => 'S256',
        ];
        $crawler = $this->client->request('GET', '/oauth/authorize', $query);
        self::assertResponseIsSuccessful();
        self::assertSame('DENY', $this->client->getResponse()->headers->get('X-Frame-Options'));

        $this->client->submit($crawler->filter('button[value=allow]')->form());
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::REDIRECT.'?', $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $back);
        self::assertSame('st4te', $back['state'] ?? null);
        self::assertIsString($back['code'] ?? null);

        $this->client->request('POST', '/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => self::CLIENT, 'code' => $back['code'],
            'redirect_uri' => self::REDIRECT, 'code_verifier' => 'wrong-verifier-wrong-verifier-wrong-verifier-x',
        ]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_grant', $this->json()['error']);

        // The code went with the failed try: a code is good for one exchange only.
        $this->client->request('POST', '/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => self::CLIENT, 'code' => $back['code'],
            'redirect_uri' => self::REDIRECT, 'code_verifier' => self::VERIFIER,
        ]);
        self::assertResponseStatusCodeSame(400);

        // A second visit after consent goes straight back with a code.
        $this->client->request('GET', '/oauth/authorize', $query);
        self::assertResponseRedirects();
        self::assertStringStartsWith(self::REDIRECT.'?code=', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testTheSignInPageLetsItsFormLandInTheApp(): void
    {
        // Chrome checks form-action on the redirect after Allow: the app's scheme must be in it.
        $this->client->loginUser($this->rider('csp'));
        $this->client->request('GET', '/oauth/authorize', [
            'response_type' => 'code', 'client_id' => self::CLIENT, 'redirect_uri' => self::REDIRECT, 'state' => 's',
            'code_challenge' => OAuthServer::challengeOf(self::VERIFIER), 'code_challenge_method' => 'S256',
        ]);
        self::assertStringContainsString("form-action 'self' org.cyclingcommons.scout.staging:", (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));

        $this->client->request('GET', '/privacy');
        self::assertStringContainsString("form-action 'self';", (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));
    }

    public function testThePhotoLicenceIsAskedAtSignIn(): void
    {
        $user = $this->rider('licence-at-sign-in');
        $this->client->loginUser($user);
        $query = [
            'response_type' => 'code', 'client_id' => self::CLIENT, 'redirect_uri' => self::REDIRECT, 'state' => 's',
            'scope' => 'tags:create photos:create',
            'code_challenge' => OAuthServer::challengeOf(self::VERIFIER), 'code_challenge_method' => 'S256',
        ];
        $crawler = $this->client->request('GET', '/oauth/authorize', $query);
        self::assertCount(1, $crawler->filter('input[name=photo_licence]'));

        $form = $crawler->filter('button[value=allow]')->form();
        $this->client->submit($form, ['photo_licence' => '1']);
        self::assertStringStartsWith(self::REDIRECT.'?code=', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertNotNull(static::getContainer()->get(ConsentService::class)->current($user));
    }

    public function testNoTickNoLicenceAndATagsOnlyAppIsNotAsked(): void
    {
        $user = $this->rider('no-tick');
        $this->client->loginUser($user);
        $base = [
            'response_type' => 'code', 'client_id' => self::CLIENT, 'redirect_uri' => self::REDIRECT, 'state' => 's',
            'code_challenge' => OAuthServer::challengeOf(self::VERIFIER), 'code_challenge_method' => 'S256',
        ];
        $crawler = $this->client->request('GET', '/oauth/authorize', $base + ['scope' => 'tags:create']);
        self::assertCount(0, $crawler->filter('input[name=photo_licence]'));

        $crawler = $this->client->request('GET', '/oauth/authorize', $base + ['scope' => 'tags:create photos:create']);
        $this->client->submit($crawler->filter('button[value=allow]')->form());
        self::assertResponseRedirects();
        self::assertNull(static::getContainer()->get(ConsentService::class)->current($user));
    }

    public function testCancelSendsAccessDenied(): void
    {
        $this->client->loginUser($this->rider('deny'));
        $crawler = $this->client->request('GET', '/oauth/authorize', [
            'response_type' => 'code', 'client_id' => self::CLIENT, 'redirect_uri' => self::REDIRECT, 'state' => 's',
            'code_challenge' => OAuthServer::challengeOf(self::VERIFIER), 'code_challenge_method' => 'S256',
        ]);
        $this->client->submit($crawler->filter('button[value=deny]')->form());

        self::assertStringContainsString('error=access_denied', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testRefreshRotatesAndAReusedRefreshEndsTheSignIn(): void
    {
        $user = $this->rider('refresh');
        $first = $this->signIn($user);
        self::assertSame('Bearer', $first['token_type']);

        $this->client->request('GET', '/v1/me', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$first['access_token']]);
        self::assertResponseIsSuccessful();
        self::assertSame('App Rider', $this->json()['display_name']);
        self::assertArrayNotHasKey('email', $this->json());

        $this->client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => self::CLIENT, 'refresh_token' => $first['refresh_token']]);
        self::assertResponseIsSuccessful();
        $second = $this->json();
        self::assertNotSame($first['refresh_token'], $second['refresh_token']);

        $this->client->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => self::CLIENT, 'refresh_token' => $first['refresh_token']]);
        self::assertResponseStatusCodeSame(400);

        $this->client->request('GET', '/v1/me', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$second['access_token']]);
        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('invalid_token', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testRevokeAndPasswordChangeSignTheAppOut(): void
    {
        $user = $this->rider('revoke');
        $a = $this->signIn($user);
        $this->client->request('POST', '/oauth/revoke', ['client_id' => self::CLIENT, 'token' => $a['refresh_token']]);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/v1/me', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$a['access_token']]);
        self::assertResponseStatusCodeSame(401);

        $b = $this->signIn($user);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $fresh = $em->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $fresh);
        $fresh->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($fresh, 'anotherpass12345!'));
        $em->flush();
        $this->client->request('GET', '/v1/me', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$b['access_token']]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testRemovingTheAppInSettingsAsksAllowAgain(): void
    {
        $user = $this->rider('remove');
        $oauth = static::getContainer()->get(OAuthServer::class);
        $oauth->recordConsent((int) $user->getId(), self::CLIENT, ['photos:create', 'tags:create']);
        $this->signIn($user);
        $this->client->loginUser($user);
        $authorize = '/oauth/authorize?'.http_build_query([
            'response_type' => 'code', 'client_id' => self::CLIENT, 'redirect_uri' => self::REDIRECT, 'state' => 's',
            'scope' => 'tags:create photos:create',
            'code_challenge' => OAuthServer::challengeOf(self::VERIFIER), 'code_challenge_method' => 'S256',
        ]);
        $this->client->request('GET', $authorize);
        self::assertResponseRedirects();

        $crawler = $this->client->request('GET', '/account/settings?tab=security');
        $this->client->submit($crawler->filter('form[action$="/sign-out"]')->form());
        self::assertSame([], $oauth->grantsFor((int) $user->getId()));
        $this->client->request('GET', $authorize);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form button[value="allow"]');

        $oauth->recordConsent((int) $user->getId(), self::CLIENT, ['photos:create', 'tags:create']);
        $oauth->revokeAllFor((int) $user->getId());
        self::assertFalse($oauth->consentCovers((int) $user->getId(), self::CLIENT, ['tags:create']));
    }

    public function testBehindAStagingPasswordTheTokenRidesInItsOwnHeader(): void
    {
        $token = (string) $this->signIn($this->rider('basic'))['access_token'];
        $basic = 'Basic '.base64_encode('staging:secret');

        $this->client->request('GET', '/v1/me', [], [], ['HTTP_AUTHORIZATION' => $basic, 'HTTP_X_SCOUT_TOKEN' => $token]);
        self::assertResponseIsSuccessful();
        self::assertSame('App Rider', $this->json()['display_name']);

        $raw = json_encode(['tag' => 'closure', 'detail' => 1, 'lat' => 50.8, 'lon' => 4.3], \JSON_THROW_ON_ERROR);
        $this->client->request('POST', '/v1/scout/drafts', [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => $basic,
            'HTTP_X_SCOUT_TOKEN' => $token, 'HTTP_IDEMPOTENCY_KEY' => hash('sha256', $raw),
        ], $raw);
        self::assertResponseStatusCodeSame(201);

        $this->client->request('GET', '/v1/me', [], [], ['HTTP_AUTHORIZATION' => $basic]);
        self::assertResponseStatusCodeSame(401);
        $this->client->request('GET', '/v1/me', [], [], ['HTTP_AUTHORIZATION' => $basic, 'HTTP_X_SCOUT_TOKEN' => 'cca_not-a-token']);
        self::assertResponseStatusCodeSame(401);
    }

    public function testNoTokenIs401AndNoBrowserMayCall(): void
    {
        $this->client->request('POST', '/v1/scout/drafts', [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
        self::assertResponseStatusCodeSame(401);
        self::assertSame('invalid_token', $this->json()['error']);

        $this->client->request('OPTIONS', '/v1/scout/drafts', [], [], ['HTTP_ORIGIN' => 'https://example.org', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST']);
        self::assertFalse($this->client->getResponse()->headers->has('Access-Control-Allow-Origin'));
    }

    public function testATagLandsInTheInboxWithItsDateOnly(): void
    {
        $user = $this->rider('draft');
        $token = (string) $this->signIn($user)['access_token'];
        $body = ['tag' => 'closure', 'detail' => 3, 'lat' => 50.8467, 'lon' => 4.3525, 'at' => (new \DateTimeImmutable('-2 days'))->format('Y-m-d').'T14:46:33Z', 'note' => 'Bridge closed, works'];

        $this->postDraft($token, $body);
        self::assertResponseStatusCodeSame(201);
        $made = $this->json();
        self::assertSame('draft', $made['status']);
        self::assertStringEndsWith('/scout/inbox#d-'.$made['id'], (string) $made['web_url']);

        $row = $this->db()->fetchAssociative('SELECT * FROM scout_draft WHERE id = :id', ['id' => $made['id']]);
        self::assertIsArray($row);
        self::assertSame((new \DateTimeImmutable('-2 days'))->format('Y-m-d'), $row['observed_on']);
        self::assertSame('android/1.0.0', $row['client']);

        $this->postDraft($token, $body);
        self::assertResponseStatusCodeSame(409);
        self::assertSame($made['id'], $this->json()['id']);
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM scout_draft WHERE user_id = :u', ['u' => $user->getId()]));
    }

    public function testDraftsAreRefusedForTracksAndBadShapes(): void
    {
        $token = (string) $this->signIn($this->rider('refuse'))['access_token'];
        $line = [[4.3525, 50.8467], [4.3540, 50.8471], [4.3611, 50.8502]];

        $cases = [
            'track' => [['tag' => 'closure', 'detail' => 1, 'lat' => 50.8, 'lon' => 4.3, 'track' => $line], 422, 'track_not_accepted'],
            'no segment' => [['tag' => 'surface', 'detail' => 6, 'lat' => 50.8, 'lon' => 4.3], 422, 'segment_required'],
            'no surface' => [['tag' => 'surface', 'lat' => 50.8, 'lon' => 4.3, 'segment' => ['a' => $line[0], 'b' => $line[2], 'line' => $line]], 400, 'bad_tag'],
            'unknown key' => [['tag' => 'closure', 'detail' => 1, 'lat' => 50.8, 'lon' => 4.3, 'speed' => 31], 422, 'invalid_field'],
            'no place' => [['tag' => 'closure', 'detail' => 1], 422, 'missing_location'],
            'stranger photo' => [['lat' => 50.8, 'lon' => 4.3, 'photo_ids' => [Uuid::v4()->toRfc4122()]], 422, 'unknown_photo'],
        ];
        foreach ($cases as $name => [$body, $status, $error]) {
            $this->postDraft($token, $body);
            self::assertResponseStatusCodeSame($status, $name);
            self::assertSame($error, $this->json()['error'], $name);
            self::assertNotSame('', $this->json()['message'], $name);
        }

        $this->postDraft($token, ['tag' => 'surface', 'detail' => 6, 'lat' => 50.8467, 'lon' => 4.3525, 'segment' => ['a' => $line[0], 'b' => $line[2], 'line' => $line]]);
        self::assertResponseStatusCodeSame(201);
    }

    public function testAPhotoTokenCannotSendTags(): void
    {
        $token = (string) $this->signIn($this->rider('scope'), ['photos:create'])['access_token'];
        $this->postDraft($token, ['tag' => 'closure', 'detail' => 1, 'lat' => 50.8, 'lon' => 4.3]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('insufficient_scope', $this->json()['error']);
    }

    public function testAPhotoNeedsTheLicenceFirstThenWaitsWithItsDraft(): void
    {
        $this->seedContinentChain();
        $user = $this->rider('photo');
        $token = (string) $this->signIn($user)['access_token'];
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_IDEMPOTENCY_KEY' => str_repeat('a', 64)];

        $this->client->request('POST', '/v1/photos', ['lat' => '50.47', 'lon' => '5.86'], ['photo' => $this->photoFile()], $headers);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('photo_consent_required', $this->json()['error']);
        self::assertStringContainsString('/scout/inbox?consent=1', (string) $this->json()['url']);

        static::getContainer()->get(ConsentService::class)->record($user);
        $this->client->request('POST', '/v1/photos', ['lat' => '50.47', 'lon' => '5.86', 'bearing_deg' => '271.6'], ['photo' => $this->photoFile()], $headers);
        self::assertResponseStatusCodeSame(202);
        $photoId = (string) $this->json()['id'];

        $this->postDraft($token, ['lat' => 50.47, 'lon' => 5.86, 'title' => 'Old mill', 'description' => 'From the towpath', 'photo_ids' => [$photoId]]);
        self::assertResponseStatusCodeSame(201);
        $draftId = (string) $this->json()['id'];

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $photo = $em->find(MediaUpload::class, Uuid::fromString($photoId));
        self::assertInstanceOf(MediaUpload::class, $photo);
        self::assertSame($draftId, $photo->getScoutDraftId()?->toRfc4122());
        self::assertSame(272, $photo->getBearingDeg());
        self::assertSame('From the towpath', $photo->getAltText());

        // The inbox card gets the photo's description and camera direction.
        $this->client->loginUser($em->find(User::class, $user->getId()) ?? $user);
        $this->client->request('GET', '/scout/inbox');
        $page = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('"alt":"From the towpath"', $page);
        self::assertStringContainsString('"bearing":272', $page);

        // The rider deletes the draft on the website: its unsent photo goes with it.
        $this->client->loginUser($em->find(User::class, $user->getId()) ?? $user);
        $csrf = static::getContainer()->get(CsrfTokenManagerInterface::class)->getToken('scout-tags')->getValue();
        $this->client->request('DELETE', '/scout/inbox/'.$draftId, [], [], ['HTTP_X_CC_TOKEN' => $csrf, 'HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseIsSuccessful();
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM scout_draft WHERE id = :id', ['id' => $draftId]));
        $em->clear();
        self::assertNull($em->find(MediaUpload::class, Uuid::fromString($photoId)));
    }

    public function testAnAppPhotoKeepsOnlyItsDistanceAfterTheCheck(): void
    {
        $this->seedContinentChain();
        $user = $this->rider('appgps');
        static::getContainer()->get(ConsentService::class)->record($user);
        $token = (string) $this->signIn($user)['access_token'];
        $this->client->request('POST', '/v1/photos', ['lat' => '50.47', 'lon' => '5.86', 'bearing_deg' => '90'], ['photo' => $this->photoFile(true)],
            ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_IDEMPOTENCY_KEY' => str_repeat('b', 64)]);
        self::assertResponseStatusCodeSame(202);
        $photoId = (string) $this->json()['id'];

        $transport = static::getContainer()->get('messenger.transport.async');
        foreach ($transport->get() as $envelope) {
            $message = $envelope->getMessage();
            self::assertInstanceOf(ScanAndReleaseUpload::class, $message);
            self::assertTrue($message->fromApp);
            static::getContainer()->get('test.media.release_handler')($message);
            $transport->ack($envelope);
        }

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $photo = $em->find(MediaUpload::class, Uuid::fromString($photoId));
        self::assertInstanceOf(MediaUpload::class, $photo);
        self::assertNull($photo->getGpsLat(), 'the coordinates never wait in the inbox');
        self::assertNull($photo->getGpsLng());
        self::assertGreaterThan(2000, $photo->getGpsDistanceM());
        self::assertLessThan(3000, $photo->getGpsDistanceM());
        // An approved photo's entry carries the direction, for the map's photo pin.
        self::assertSame(90, static::getContainer()->get(MediaDecisionService::class)->describe($photo)['bearing'] ?? null);

        // A photo-only draft keeps the distance: a scenic view needs it to show the photo.
        $distance = $photo->getGpsDistanceM();
        $this->postDraft($token, ['lat' => 50.47, 'lon' => 5.86, 'title' => 'Wood', 'photo_ids' => [$photoId]]);
        self::assertResponseStatusCodeSame(201);
        $em->clear();
        $photo = $em->find(MediaUpload::class, Uuid::fromString($photoId));
        self::assertInstanceOf(MediaUpload::class, $photo);
        self::assertSame($distance, $photo->getGpsDistanceM());
    }

    public function testOldDraftsAreSweptAndAccountRemovalForgetsAll(): void
    {
        $user = $this->rider('sweep');
        $token = (string) $this->signIn($user)['access_token'];
        $this->postDraft($token, ['tag' => 'closure', 'detail' => 1, 'lat' => 50.8, 'lon' => 4.3]);
        $old = (string) $this->json()['id'];
        $this->postDraft($token, ['tag' => 'closure', 'detail' => 2, 'lat' => 50.8, 'lon' => 4.3]);
        $this->db()->executeStatement("UPDATE scout_draft SET created_at = now() - interval '15 days' WHERE id = :id", ['id' => $old]);

        static::getContainer()->get(ScoutInbox::class)->sweep();
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM scout_draft WHERE user_id = :u', ['u' => $user->getId()]));

        static::getContainer()->get(ScoutLinkDeletionHook::class)->preDelete($user);
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM scout_draft WHERE user_id = :u', ['u' => $user->getId()]));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM oauth_grant WHERE user_id = :u', ['u' => $user->getId()]));
        $this->client->request('GET', '/v1/me', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testTheInboxPageShowsTheDrafts(): void
    {
        $user = $this->rider('page');
        $token = (string) $this->signIn($user)['access_token'];
        $this->postDraft($token, ['tag' => 'closure', 'detail' => 3, 'lat' => 50.8, 'lon' => 4.3, 'note' => 'Bridge out']);

        $this->client->loginUser($user);
        $this->client->request('GET', '/scout/inbox');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Bridge out', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('window.CC_SCOUT_INBOX', (string) $this->client->getResponse()->getContent());
    }

    public function testTheInboxCanAskForThePhotoLicence(): void
    {
        // photo_consent_required sends the rider to /scout/inbox?consent=1: the question needs its box on the page.
        $this->client->loginUser($this->rider('licence'));
        $crawler = $this->client->request('GET', '/scout/inbox', ['consent' => 1]);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#modal.modal #modal-box'));
        self::assertCount(1, $crawler->filter('#scoutInboxConsent[hidden]'));
    }
}
