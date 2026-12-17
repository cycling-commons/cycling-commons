<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Api\V1\ApiResponder;
use App\Api\V1\CategoryTable;
use App\Api\V1\PublicRegionsProvider;
use App\Settings\SettingsProviderInterface;
use App\Settings\SettingsRegistry;
use App\Traffic\TrafficDisclosure;
use App\Traffic\TrafficView;
use App\Vote\BallotRegions;
use App\Vote\BestOfResults;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Regions, what they hold, and their best-of lists.
 *
 * @see docs/specs/public-api.md §2.2
 *
 * @api
 */
final class RegionApiController extends AbstractController
{
    /** A region slug, as /regions/{slug} uses it. */
    private const string SLUG = '[a-z0-9]+(?:-[a-z0-9]+)*';
    /** The most roads one traffic page holds. */
    private const int TRAFFIC_LIMIT_MAX = 1000;

    public function __construct(private readonly ApiResponder $api)
    {
    }

    #[Route('/v1/regions', name: 'api_v1_regions', methods: ['GET'])]
    public function list(Request $request, PublicRegionsProvider $regions): Response
    {
        if (null !== ($limited = $this->api->rateLimited($request))) {
            return $limited;
        }
        $query = $request->query->all();

        $country = $query['country'] ?? null;
        if (null !== $country && (!\is_string($country) || 1 !== preg_match('~^[A-Za-z]{2}$~', $country))) {
            return $this->api->error('invalid_country', 'country must be a two-letter ISO 3166-1 code, or absent for all');
        }
        $after = ApiResponder::after($query['cursor'] ?? null);
        if ([] === $after || (null !== $after && !\is_string($after['s'] ?? null))) {
            return $this->api->error('invalid_cursor', 'cursor must be the next_cursor of a previous page');
        }

        $limit = $this->api->limit($query['limit'] ?? null);
        $features = $regions->list($limit + 1, null !== $after ? (string) $after['s'] : null, null !== $country ? strtoupper($country) : null);
        $payload = [
            'type' => 'FeatureCollection',
            'features' => \array_slice($features, 0, $limit),
            'licence' => 'ODbL-1.0',
            'attribution' => CategoryTable::ATTRIBUTION,
        ];
        if (\count($features) > $limit) {
            $payload['next_cursor'] = ApiResponder::cursor(['s' => (string) $features[$limit - 1]['id']]);
        }

        return $this->api->cacheable($request, $payload, 3600, 'application/geo+json');
    }

    #[Route('/v1/regions/{id}', name: 'api_v1_region', requirements: ['id' => self::SLUG], methods: ['GET'])]
    public function region(Request $request, string $id, PublicRegionsProvider $regions): Response
    {
        if (null !== ($limited = $this->api->rateLimited($request))) {
            return $limited;
        }
        $region = $regions->region($id);
        if (null === $region) {
            return $this->api->notFound(\sprintf('no region %s; /v1/regions lists them', $id));
        }

        return $this->api->cacheable($request, $region + [
            'licence' => 'ODbL-1.0',
            'attribution' => CategoryTable::ATTRIBUTION,
        ], 3600, 'application/geo+json');
    }

    /**
     * The region's current best-of lists: what riders voted best in each
     * votable category for the season under way, from the round that has
     * closed (route-domain.md §8b, §8d). Nothing while community voting is
     * off: the /best page then shows a preview with made-up tallies, which
     * is never data.
     */
    #[Route('/v1/regions/{id}/best', name: 'api_v1_region_best', requirements: ['id' => self::SLUG], methods: ['GET'])]
    public function best(Request $request, string $id, BallotRegions $ballotRegions, BestOfResults $results, SettingsProviderInterface $settings): Response
    {
        if (null !== ($limited = $this->api->rateLimited($request))) {
            return $limited;
        }
        $region = $ballotRegions->bySlug($id);
        if (null === $region) {
            return $this->api->notFound(\sprintf('no region %s; /v1/regions lists them', $id));
        }

        $live = 1 === $settings->get(SettingsRegistry::COMMUNITY_VOTING_LIVE);
        $lists = [];
        foreach ($live ? $results->standings($region) : [] as $standing) {
            $lists[] = [
                'letter' => $standing['type']->letter(),
                'category' => $standing['type']->value,
                'season' => $standing['round']->season->value,
                'year' => $standing['round']->yearLabel(),
                'ranked' => $standing['ranked'],
                'entries' => array_map(static fn (array $e): array => [
                    'id' => $e['id'],
                    'letter' => $e['letter'],
                    'name' => $e['name'],
                    'place' => $e['place'],
                    'shared' => $e['shared'],
                    'points' => $e['points'],
                    'on_map' => $e['onMap'],
                ], $standing['top']),
            ];
        }

        return $this->api->cacheable($request, [
            'region_id' => $region['slug'],
            'voting' => $live,
            'lists' => $lists,
            'licence' => 'ODbL-1.0',
            'attribution' => CategoryTable::ATTRIBUTION,
        ], 3600);
    }

    /**
     * The measured traffic of the region's roads: per road, direction and
     * group of the active scheme, a band, never a number of cars or rides.
     * Only what passed the disclosure rules, from the six-hour view curators
     * see; the totals table is never read here. Not found while the system
     * setting traffic.public_api_live is 0.
     *
     * @see docs/specs/traffic-measurements.md §12.2
     */
    #[Route('/v1/regions/{id}/traffic', name: 'api_v1_region_traffic', requirements: ['id' => self::SLUG], methods: ['GET'])]
    public function traffic(Request $request, string $id, BallotRegions $ballotRegions, TrafficView $view, SettingsProviderInterface $settings, ClockInterface $clock): Response
    {
        if (null !== ($limited = $this->api->rateLimited($request))) {
            return $limited;
        }
        if (1 !== $settings->get(SettingsRegistry::TRAFFIC_PUBLIC_API_LIVE)) {
            return $this->api->notFound('measured traffic is not public yet');
        }
        $region = $ballotRegions->bySlug($id);
        if (null === $region) {
            return $this->api->notFound(\sprintf('no region %s; /v1/regions lists them', $id));
        }
        $query = $request->query->all();
        $after = ApiResponder::after($query['cursor'] ?? null);
        if ([] === $after || (null !== $after && (!\is_int($after['w'] ?? null) || !\is_string($after['d'] ?? null) || !\is_string($after['g'] ?? null)))) {
            return $this->api->error('invalid_cursor', 'cursor must be the next_cursor of a previous page');
        }
        $limit = $this->api->limit($query['limit'] ?? null, self::TRAFFIC_LIMIT_MAX);

        $roads = $view->shownInRegion($region['id']);
        usort($roads, static fn (array $a, array $b): int => [$a['way'], $a['dir'], $a['group']] <=> [$b['way'], $b['dir'], $b['group']]);
        if (null !== $after) {
            $from = [(int) $after['w'], (string) $after['d'], (string) $after['g']];
            $roads = array_values(array_filter($roads, static fn (array $r): bool => [$r['way'], $r['dir'], $r['group']] > $from));
        }
        $page = \array_slice($roads, 0, $limit);

        $payload = [
            'region_id' => $region['slug'],
            'scheme' => $view->scheme(),
            'groups' => TrafficDisclosure::groupsOf($view->scheme()),
            'built_at' => $view->builtAt()->format(\DATE_ATOM),
            'roads' => array_map(static fn (array $r): array => [
                'way' => $r['way'],
                'dir' => $r['dir'],
                'label' => $r['label'],
                'group' => $r['group'],
                'traffic' => $r['traffic'],
                // Cars beside a cycle path: the only car figure a path has.
                'nearby' => 'p' === $r['label'] ? $r['nearby'] : null,
                'car_speed_band' => $r['carSpeedBand'],
                'days' => $r['days'],
            ], $page),
            'licence' => 'ODbL-1.0',
            'attribution' => CategoryTable::ATTRIBUTION,
        ];
        if (\count($roads) > $limit) {
            $last = $page[$limit - 1];
            $payload['next_cursor'] = ApiResponder::cursor(['w' => $last['way'], 'd' => $last['dir'], 'g' => $last['group']]);
        }
        $now = $clock->now()->getTimestamp();
        $untilNextBuild = (intdiv($now, TrafficView::CADENCE) + 1) * TrafficView::CADENCE - $now;

        return $this->api->cacheable($request, $payload, max(60, $untilNextBuild));
    }
}
