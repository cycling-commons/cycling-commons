<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Onboarding;

use App\Coverage\TrainBikeRules;
use Doctrine\DBAL\Connection;

/**
 * What each onboarded country has of the base content, for the Countries desk
 * (docs/specs/moderation-and-contribution.md §5.7): map places, road surfaces,
 * elevation, the bikes-on-train rule, and per region its two texts: the first
 * one (the Wikipedia "About" text, or the geography text a person wrote in its
 * place) and the history, nature and culture text.
 *
 * @api
 */
final class CountryCoverage
{
    /** Where a region text came from, the weightiest first. */
    public const array ORIGINS = ['written', 'adapted', 'generated', 'wikipedia'];

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * One row per country, in code order. `regions` lists each region with,
     * per text, its languages and where each came from (ORIGINS). `origins`
     * counts the shown regions per text by the origin that weighs most.
     * `elevation` is true when the last check found heights, false when it
     * found none, null when no check was recorded.
     *
     * @return list<array{
     *     code: string, status: string, elevation: ?bool, elevationCheckedAt: ?string,
     *     places: int, placesLoadedAt: ?string, surfaceWays: ?int, surfaceLoadedAt: ?string,
     *     trainRule: ?array{id: string, by: string, url: string},
     *     regions: list<array{slug: string, name: string, pending: bool, geography: array<string, string>, story: array<string, string>}>,
     *     shown: int, geography: int, story: int, gaps: int,
     *     origins: array{geography: array<string, int>, story: array<string, int>}
     * }>
     */
    public function rows(): array
    {
        $places = $this->byCountry('coverage_count', 'SELECT country_code AS cc, SUM(n)::bigint AS v FROM coverage_count GROUP BY country_code');
        // The newest points load of the country's extract, or of a part of it (europe/germany/bayern).
        $placesAt = $this->byCountry(
            'coverage_run_step',
            "SELECT e.country_code AS cc, to_char(MAX(s.started_at), 'YYYY-MM-DD') AS v
               FROM country_extract e
               JOIN coverage_run_step s ON s.step = 'load' AND s.status = 'ok' AND (s.region = e.slug OR s.region LIKE e.slug || '/%')
              GROUP BY e.country_code",
        );
        $surfaceWays = $this->byCountry('coverage_way_surface_country', 'SELECT country_code AS cc, ways AS v FROM coverage_way_surface_country');
        $surfaceAt = $this->byCountry('coverage_way_surface_country', "SELECT country_code AS cc, to_char(loaded_at, 'YYYY-MM-DD') AS v FROM coverage_way_surface_country");
        $regions = $this->regions();

        $out = [];
        foreach ($this->db->fetchAllAssociative(
            "SELECT code, status, elevation_has_dem, to_char(elevation_checked_at, 'YYYY-MM-DD') AS elevation_checked_at
               FROM country ORDER BY code",
        ) as $c) {
            $cc = trim((string) $c['code']);
            $list = $regions[$cc] ?? [];
            $shown = array_values(array_filter($list, static fn (array $r): bool => !$r['pending']));
            $row = [
                'code' => $cc,
                'status' => (string) $c['status'],
                'elevation' => null === $c['elevation_has_dem'] ? null : (bool) $c['elevation_has_dem'],
                'elevationCheckedAt' => self::str($c['elevation_checked_at']),
                'places' => (int) ($places[$cc] ?? 0),
                'placesLoadedAt' => self::str($placesAt[$cc] ?? null),
                'surfaceWays' => isset($surfaceWays[$cc]) ? (int) $surfaceWays[$cc] : null,
                'surfaceLoadedAt' => self::str($surfaceAt[$cc] ?? null),
                'trainRule' => TrainBikeRules::forCountry($cc),
                'regions' => $list,
                'shown' => \count($shown),
                'geography' => \count(array_filter($shown, static fn (array $r): bool => [] !== $r['geography'])),
                'story' => \count(array_filter($shown, static fn (array $r): bool => [] !== $r['story'])),
                'origins' => [
                    'geography' => self::originCounts(array_column($shown, 'geography')),
                    'story' => self::originCounts(array_column($shown, 'story')),
                ],
            ];
            $row['gaps'] = self::gaps($row);
            $out[] = $row;
        }

        return $out;
    }

    /**
     * How many base-content columns a country lacks. The train rule is not
     * counted: a country without passenger trains has no rule to miss.
     *
     * @param array{places: int, surfaceWays: ?int, elevation: ?bool, shown: int, geography: int, story: int, ...} $row
     */
    public static function gaps(array $row): int
    {
        $missing = [
            0 === $row['places'],
            null === $row['surfaceWays'] || 0 === $row['surfaceWays'],
            true !== $row['elevation'],
            0 === $row['shown'] || $row['geography'] < $row['shown'],
            0 === $row['shown'] || $row['story'] < $row['shown'],
        ];

        return \count(array_filter($missing));
    }

    /**
     * Shown regions per origin of a text, each region counted once under its
     * weightiest origin: written beats adapted, adapted beats generated,
     * generated beats Wikipedia.
     *
     * @param list<array<string, string>> $texts one language => origin map per region
     *
     * @return array<string, int>
     */
    public static function originCounts(array $texts): array
    {
        $out = [];
        foreach ($texts as $langs) {
            foreach (self::ORIGINS as $origin) {
                if (\in_array($origin, $langs, true)) {
                    $out[$origin] = ($out[$origin] ?? 0) + 1;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * @return array<string, list<array{slug: string, name: string, pending: bool, geography: array<string, string>, story: array<string, string>}>>
     */
    private function regions(): array
    {
        // Language => origin. A local text by a person is `written`, or `adapted` when it carries Wikipedia over (`derived`); one with no person is `generated`.
        $origins = static fn (string $col, string $field, string $origin): string => "COALESCE((SELECT jsonb_object_agg(k, {$origin})
              FROM jsonb_each(CASE WHEN jsonb_typeof(r.{$col}) = 'object' THEN r.{$col} ELSE '{}'::jsonb END) AS e(k, v)
              WHERE jsonb_typeof(v) = 'object' AND COALESCE(v->>'{$field}', '') <> ''), '{}'::jsonb)";
        $local = "CASE WHEN v->>'derived' IN ('true', '1') THEN 'adapted' WHEN jsonb_typeof(v->'userId') = 'number' THEN 'written' ELSE 'generated' END";
        // The first text: the Wikipedia lead per language, replaced by a local one where a person wrote it (RegionLead).
        $rows = $this->db->fetchAllAssociative(
            'SELECT r.country_code, r.slug, r.name, r.pending, '
            .$origins('context', 'extract', "'wikipedia'").' || '.$origins('context_curated', 'text', $local).' AS geography, '
            .$origins('story', 'text', $local).' AS story
               FROM region r WHERE r.country_code IS NOT NULL ORDER BY r.country_code, r.name',
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['country_code']][] = [
                'slug' => (string) $r['slug'],
                'name' => (string) $r['name'],
                'pending' => (bool) $r['pending'],
                'geography' => self::langOrigins($r['geography']),
                'story' => self::langOrigins($r['story']),
            ];
        }

        return $out;
    }

    /**
     * Country code => value. Empty where the pipeline has not made the table
     * yet: asked first, because a failed query would end the open transaction.
     *
     * @return array<string, mixed>
     */
    private function byCountry(string $table, string $sql): array
    {
        if (null === $this->db->fetchOne('SELECT to_regclass(:t)', ['t' => $table])) {
            return [];
        }
        $out = [];
        foreach ($this->db->fetchAllAssociative($sql) as $r) {
            $out[trim((string) $r['cc'])] = $r['v'];
        }

        return $out;
    }

    /** @return array<string, string> language => origin, by language */
    private static function langOrigins(mixed $json): array
    {
        $decoded = \is_string($json) ? json_decode($json, true) : null;
        $out = [];
        foreach (\is_array($decoded) ? $decoded : [] as $lang => $origin) {
            if (\is_string($origin) && \in_array($origin, self::ORIGINS, true)) {
                $out[(string) $lang] = $origin;
            }
        }
        ksort($out);

        return $out;
    }

    private static function str(mixed $v): ?string
    {
        return \is_string($v) && '' !== $v ? $v : null;
    }
}
