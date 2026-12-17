<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Tests\Traffic;

use App\Entity\User;
use App\Scout\Link\OAuthServer;
use App\Settings\SettingsRegistry;
use App\Settings\SystemSettingsWriter;
use App\Tests\Api\ApiSeeding;
use App\Traffic\TrafficStore;
use App\Traffic\TrafficView;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The traffic API: the Scout app sends lines, anyone reads the shown bands
 * of a region's roads.
 *
 * @see docs/specs/traffic-measurements.md §12
 */
final class TrafficApiTest extends WebTestCase
{
    use ApiSeeding;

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
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())->setEmail("traffic-api-{$tag}@example.com");
        $user->setPassword('x');
        $user->setDisplayName('Radar rider');
        $user->setEmailVerified(true);
        $user->setEmailVerifiedAt(new \DateTimeImmutable());
        $em->persist($user);
        $em->flush();

        return $user;
    }

    /** @param list<string> $scopes */
    private function token(User $user, array $scopes = ['traffic:create']): string
    {
        $oauth = static::getContainer()->get(OAuthServer::class);
        $code = $oauth->issueCode((int) $user->getId(), self::CLIENT, $scopes, self::REDIRECT, OAuthServer::challengeOf(self::VERIFIER));
        $this->client->request('POST', '/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => self::CLIENT, 'code' => $code,
            'redirect_uri' => self::REDIRECT, 'code_verifier' => self::VERIFIER,
        ]);
        self::assertResponseIsSuccessful();

        return (string) $this->json()['access_token'];
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function send(string $token, array $body): array
    {
        $this->client->request('POST', '/v1/scout/traffic', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_SCOUT_CLIENT' => 'android/1.0.0',
        ], json_encode($body, \JSON_THROW_ON_ERROR));

        return $this->json();
    }

    /**
     * A line of this quarter with a fresh block code.
     *
     * @param array<string, mixed> $over
     *
     * @return array<string, mixed>
     */
    private static function line(array $over = []): array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $over + TrafficLineTest::line([
            'quarter' => $now->format('Y').'-Q'.(intdiv((int) $now->format('n') - 1, 3) + 1),
            'blocks' => [bin2hex(random_bytes(32))],
        ]);
    }

    private function waiting(): int
    {
        return (int) $this->db()->fetchOne('SELECT COUNT(*) FROM traffic_pool');
    }

    private function setPublic(int $value): void
    {
        static::getContainer()->get(SystemSettingsWriter::class)->set(SettingsRegistry::TRAFFIC_PUBLIC_API_LIVE, $value, null);
    }

    public function testDiscoveryNamesTheTrafficRouteAndScope(): void
    {
        $this->client->request('GET', '/.well-known/scout-upload.json');
        $doc = $this->json();

        self::assertContains('traffic:create', $doc['scopes_supported']);
        self::assertStringEndsWith('/v1/scout/traffic', (string) $doc['traffic_endpoint']);
        self::assertSame(2, $doc['traffic_line_version']);
    }

    public function testTheAppSendsLinesThatCountOnce(): void
    {
        $token = $this->token($this->rider('send'));
        $payload = ['v' => 2, 'lines' => [self::line()]];

        self::assertSame(['ok' => true, 'added' => 1, 'duplicate' => 0, 'dropped' => 0], $this->send($token, $payload));
        self::assertSame(['ok' => true, 'added' => 0, 'duplicate' => 1, 'dropped' => 0], $this->send($token, $payload), 'a retry adds nothing');
        self::assertSame(1, $this->waiting());
    }

    public function testATrackOrABadBodyIsRefusedInTheRidersWords(): void
    {
        $token = $this->token($this->rider('refuse'));

        $body = $this->send($token, ['v' => 2, 'lines' => [self::line()], 'track' => [[4.35, 50.84], [4.36, 50.85]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('track_not_accepted', $body['error']);
        self::assertNotSame('', $body['message']);

        $body = $this->send($token, ['v' => 1, 'lines' => [self::line()]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('invalid_field', $body['error']);
        self::assertSame('lines', $body['field']);

        self::assertSame(0, $this->waiting());
    }

    public function testATokenWithoutTheScopeCannotSend(): void
    {
        $token = $this->token($this->rider('scope'), ['tags:create', 'photos:create']);
        $body = $this->send($token, ['v' => 2, 'lines' => [self::line()]]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('insufficient_scope', $body['error']);
        self::assertSame(0, $this->waiting());
    }

    public function testNoTokenIs401AndNoBrowserMayCall(): void
    {
        $this->client->request('POST', '/v1/scout/traffic', [], [], ['CONTENT_TYPE' => 'application/json'], '{"v":2,"lines":[]}');
        self::assertResponseStatusCodeSame(401);

        $this->client->request('OPTIONS', '/v1/scout/traffic', [], [], ['HTTP_ORIGIN' => 'https://example.org', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST']);
        self::assertFalse($this->client->getResponse()->headers->has('Access-Control-Allow-Origin'));
    }

    public function testTheAppAndTheWebsiteShareOneLimit(): void
    {
        // The sign-in skips the token route: a request before the send would reset the limiter's store.
        $user = $this->rider('budget');
        $oauth = static::getContainer()->get(OAuthServer::class);
        $code = $oauth->issueCode((int) $user->getId(), self::CLIENT, ['traffic:create'], self::REDIRECT, OAuthServer::challengeOf(self::VERIFIER));
        $pair = $oauth->exchangeCode($code, self::CLIENT, self::REDIRECT, self::VERIFIER);
        self::assertNotNull($pair);
        $token = $pair->accessToken;
        $limiter = static::getContainer()->get('limiter.traffic_submit')->create('user-'.(string) $user->getId());
        $limiter->consume($limiter->consume(0)->getRemainingTokens());

        $body = $this->send($token, ['v' => 2, 'lines' => [self::line()]]);

        self::assertResponseStatusCodeSame(429);
        self::assertSame('rate_limited', $body['error']);
    }

    public function testMapConfigCarriesTheRoadPieces(): void
    {
        $config = $this->getJson($this->client, '/v1/map-config');

        self::assertSame('roadpieces_{cc}', $config['roadpieces']['sourceLayers']['lines']);
        self::assertArrayHasKey('tiles', $config['roadpieces']);
    }

    public function testWhileTheSwitchIsOffNothingIsPublic(): void
    {
        $this->seedCatalog($this->client);
        $this->setPublic(0);

        self::assertSame('not_found', $this->getJson($this->client, '/v1/regions/test-square/traffic', 404)['error']);
    }

    public function testARegionShowsOnlyItsOwnRoadsPastTheRulesAsBands(): void
    {
        $this->seedCatalog($this->client);
        $square = (int) $this->db()->fetchOne("SELECT id FROM region WHERE slug = 'test-square'");
        $store = static::getContainer()->get(TrafficStore::class);
        $total = static fn (array $over): array => $over + [
            'way' => 4521877, 'dir' => 'f', 'label' => 'r', 'band' => 3, 'dayType' => 'workday',
            'quarter' => self::line()['quarter'], 'region' => $square,
            'dayGroup' => 0, 'distanceM' => 1000, 'timeS' => 150, 'passes' => 4, 'nearby' => 0,
            'avgSpeedKmh' => 24.0, 'carSpeedBins' => null,
        ];
        for ($g = 0; $g < 5; ++$g) {
            $store->addToTotal($total(['dayGroup' => $g]));
            $store->addToTotal($total(['dayGroup' => $g, 'way' => 777, 'region' => $square + 1000]));
        }
        // Four lines: below the rules, so absent.
        for ($g = 0; $g < 4; ++$g) {
            $store->addToTotal($total(['dayGroup' => $g, 'way' => 888]));
        }
        static::getContainer()->get(TrafficView::class)->invalidate();

        $this->setPublic(1);
        try {
            $page = $this->getJson($this->client, '/v1/regions/test-square/traffic');
        } finally {
            $this->setPublic(0);
        }

        self::assertSame('test-square', $page['region_id']);
        self::assertSame(['workday', 'weekend'], $page['groups']);
        self::assertSame([[
            'way' => 4521877, 'dir' => 'f', 'label' => 'r', 'group' => 'workday',
            'traffic' => 'busy', 'nearby' => null, 'car_speed_band' => null, 'days' => '3-9',
        ]], $page['roads'], 'only the road of this region past the rules, as bands');
        self::assertSame('ODbL-1.0', $page['licence']);
        self::assertStringContainsString('public', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame('*', $this->client->getResponse()->headers->get('Access-Control-Allow-Origin'));
    }

    public function testTheRoadsPageByWay(): void
    {
        $this->seedCatalog($this->client);
        $square = (int) $this->db()->fetchOne("SELECT id FROM region WHERE slug = 'test-square'");
        $store = static::getContainer()->get(TrafficStore::class);
        foreach ([30, 10, 20] as $way) {
            for ($g = 0; $g < 5; ++$g) {
                $store->addToTotal([
                    'way' => $way, 'dir' => 'b', 'label' => 'p', 'band' => 2, 'dayType' => 'weekend',
                    'quarter' => self::line()['quarter'], 'region' => $square, 'dayGroup' => $g % 4,
                    'distanceM' => 1000, 'timeS' => 150, 'passes' => 0, 'nearby' => 2,
                    'avgSpeedKmh' => 24.0, 'carSpeedBins' => null,
                ]);
            }
        }
        static::getContainer()->get(TrafficView::class)->invalidate();

        $this->setPublic(1);
        try {
            $ways = [];
            $url = '/v1/regions/test-square/traffic?limit=2';
            for ($guard = 0; $guard < 10; ++$guard) {
                $page = $this->getJson($this->client, $url);
                $ways = [...$ways, ...array_column($page['roads'], 'way')];
                if (!isset($page['next_cursor'])) {
                    break;
                }
                $url = '/v1/regions/test-square/traffic?limit=2&cursor='.$page['next_cursor'];
            }
            self::assertSame('moderate', $page['roads'][0]['nearby'], 'a cycle path keeps the cars beside it as a band');
            self::assertSame('invalid_cursor', $this->getJson($this->client, '/v1/regions/test-square/traffic?cursor=nope', 400)['error']);
        } finally {
            $this->setPublic(0);
        }

        self::assertSame([10, 20, 30], $ways);
    }
}
