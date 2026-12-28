<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Catalog;

use Doctrine\DBAL\Connection;

/**
 * Inline SVG country outline, with a region filled or alone. Uses `region.silhouette`
 * (as detailed as this drawing shows, RegionDerivations::silhouetteSql()), else
 * `region.outline` for a row not derived since; not a slippy map.
 *
 * A region's drawing also carries the country's other regions, each its own
 * path with its slug, so the page can light one under the pointer and link
 * it to its own page (map-and-search.md §4.6).
 *
 * @api
 */
final class RegionSilhouette
{
    /** Drawing box in SVG user units. The viewBox scales it to any rendered size. */
    public const float W = 160.0;
    public const float H = 120.0;
    public const float PAD = 6.0;

    /** The path's decimals in user units; the silhouette is simplified at this step. */
    public const int DECIMALS = 1;

    /** A region drawn smaller than this, in user units, gets a ring around it (Ceuta in Spain). */
    public const float MARK_BELOW = 3.0;

    /** The least longitude shrink, so a frame near a pole still has a width. */
    public const float MIN_K = 0.15;

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * `others` are the country's other regions at the level its pages are
     * (OperationalRegions), by slug. Null when neither shape is usable, so
     * the template can omit the figure entirely rather than render an empty
     * box. `mark` is the centre of a region too small to see, for a ring.
     *
     * @return array{country: string, region: string, mark: array{x: float, y: float}|null, others: list<array{slug: string, d: string}>, width: float, height: float}|null
     */
    public function forRegion(int $regionId, string $countryCode): ?array
    {
        // One query for the three shapes: this region, the country's outline
        // (admin_level=2 for the same country, not any row of it, which could
        // be a province) and the country's other regions.
        $rows = $this->db->fetchAllAssociative(
            'SELECT r.id, r.slug, r.admin_level, COALESCE(r.silhouette, r.outline) AS shape,
                    (r.geom IS NOT NULL AND '.OperationalRegions::predicate('r').') AS sibling
               FROM region r
              WHERE r.id = :id
                 OR (r.country_code = :cc AND (r.admin_level = 2 OR (r.geom IS NOT NULL AND '.OperationalRegions::predicate('r').')))
              ORDER BY r.slug',
            ['id' => $regionId, 'cc' => $countryCode],
        );
        $regionRings = [];
        $countryRings = null;
        $siblings = [];
        foreach ($rows as $row) {
            if ((int) $row['id'] === $regionId) {
                $regionRings = self::decode($row['shape']);
            } elseif ($row['sibling']) {
                $siblings[] = $row;
            }
            if (2 === (int) $row['admin_level'] && null === $countryRings) {
                $countryRings = self::decode($row['shape']);
            }
        }
        $countryRings ??= [];

        if ([] === $regionRings && [] === $countryRings) {
            return null;
        }

        // Frame on the country so every region of it is drawn at the same scale.
        $frame = [] !== $countryRings ? $countryRings : $regionRings;
        $box = self::bbox($frame);
        if (null === $box) {
            return null;
        }

        $others = [];
        foreach ($siblings as $row) {
            $d = self::path(self::decode($row['shape']), $box);
            if ('' !== $d) {
                $others[] = ['slug' => (string) $row['slug'], 'd' => $d];
            }
        }

        return [
            'country' => self::path($countryRings, $box),
            'region' => self::path($regionRings, $box),
            'mark' => self::mark($regionRings, $box),
            'others' => $others,
            'width' => self::W,
            'height' => self::H,
        ];
    }

    /**
     * The country's outline alone, for the title on /best (owner 2026-10-03:
     * "also show the Belgian country outline").
     *
     * @return array{country: string, width: float, height: float}|null null without a usable outline
     */
    public function forCountry(string $countryCode): ?array
    {
        $rings = $this->rings(
            'SELECT COALESCE(silhouette, outline) FROM region WHERE country_code = :cc AND admin_level = 2 LIMIT 1',
            ['cc' => $countryCode],
        );
        $box = self::bbox($rings);
        if (null === $box) {
            return null;
        }

        return ['country' => self::path($rings, $box), 'width' => self::W, 'height' => self::H];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return list<list<float>> flat [x,y,x,y,…] rings, as `region.outline` stores them
     */
    private function rings(string $sql, array $params): array
    {
        return self::decode($this->db->fetchOne($sql, $params));
    }

    /**
     * @return list<list<float>> flat [x,y,x,y,…] rings, from a stored shape
     */
    private static function decode(mixed $raw): array
    {
        if (!\is_string($raw)) {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!\is_array($decoded)) {
            return [];
        }

        $rings = [];
        foreach ($decoded as $ring) {
            // A ring needs ≥3 points (≥6 values); shorter is a rounding artifact.
            if (\is_array($ring) && \count($ring) >= 6) {
                $rings[] = array_map(floatval(...), array_values($ring));
            }
        }

        return $rings;
    }

    /**
     * @param list<list<float>> $rings
     *
     * @return array{minX: float, maxX: float, minY: float, maxY: float, k: float, wrap: bool}|null
     */
    private static function bbox(array $rings, bool $wrap = false): ?array
    {
        $minX = $minY = \INF;
        $maxX = $maxY = -\INF;
        foreach ($rings as $ring) {
            for ($i = 0, $n = \count($ring) - 1; $i < $n; $i += 2) {
                $lon = self::lon($ring[$i], $wrap);
                $minX = min($minX, $lon);
                $maxX = max($maxX, $lon);
                $minY = min($minY, $ring[$i + 1]);
                $maxY = max($maxY, $ring[$i + 1]);
            }
        }
        if (\INF === $minX || $maxX <= $minX || $maxY <= $minY) {
            return null;
        }
        // Wider than half the world: land on both sides of the date line, so measure across it.
        if (!$wrap && $maxX - $minX > 180.0) {
            return self::bbox($rings, true);
        }

        // Longitude degrees shrink toward the poles; cos(mid-lat) keeps the silhouette recognizable.
        return [
            'minX' => $minX, 'maxX' => $maxX, 'minY' => $minY, 'maxY' => $maxY,
            'k' => max(self::MIN_K, cos(deg2rad(($minY + $maxY) / 2))),
            'wrap' => $wrap,
        ];
    }

    private static function lon(float $lon, bool $wrap): float
    {
        return $wrap && $lon < 0.0 ? $lon + 360.0 : $lon;
    }

    /**
     * The centre of a region drawn too small to see, else null.
     *
     * @param list<list<float>>                                                               $rings
     * @param array{minX: float, maxX: float, minY: float, maxY: float, k: float, wrap: bool} $box
     *
     * @return array{x: float, y: float}|null
     */
    private static function mark(array $rings, array $box): ?array
    {
        $own = self::bbox($rings, $box['wrap']);
        if (null === $own) {
            return null;
        }
        [$scale, $offX, $offY] = self::fit($box);
        if (max(($own['maxX'] - $own['minX']) * $box['k'], $own['maxY'] - $own['minY']) * $scale >= self::MARK_BELOW) {
            return null;
        }

        return [
            'x' => round($offX + (($own['minX'] + $own['maxX']) / 2 - $box['minX']) * $box['k'] * $scale, self::DECIMALS),
            'y' => round($offY + ($box['maxY'] - ($own['minY'] + $own['maxY']) / 2) * $scale, self::DECIMALS),
        ];
    }

    /**
     * Scale and offsets that centre the frame in the drawing box.
     *
     * @param array{minX: float, maxX: float, minY: float, maxY: float, k: float, wrap: bool} $box
     *
     * @return array{0: float, 1: float, 2: float}
     */
    private static function fit(array $box): array
    {
        $spanX = ($box['maxX'] - $box['minX']) * $box['k'];
        $spanY = $box['maxY'] - $box['minY'];
        $scale = min((self::W - 2 * self::PAD) / $spanX, (self::H - 2 * self::PAD) / $spanY);

        // Centre in the box so a wide country and a tall one both sit in the middle.
        return [$scale, (self::W - $spanX * $scale) / 2, (self::H - $spanY * $scale) / 2];
    }

    /**
     * @param list<list<float>>                                                               $rings
     * @param array{minX: float, maxX: float, minY: float, maxY: float, k: float, wrap: bool} $box
     */
    private static function path(array $rings, array $box): string
    {
        if ([] === $rings) {
            return '';
        }
        [$scale, $offX, $offY] = self::fit($box);

        $out = [];
        foreach ($rings as $ring) {
            $d = '';
            for ($i = 0, $n = \count($ring) - 1; $i < $n; $i += 2) {
                $x = $offX + (self::lon($ring[$i], $box['wrap']) - $box['minX']) * $box['k'] * $scale;
                // SVG y grows downward; latitude grows upward.
                $y = $offY + ($box['maxY'] - $ring[$i + 1]) * $scale;
                $d .= ('' === $d ? 'M' : 'L').round($x, self::DECIMALS).' '.round($y, self::DECIMALS);
            }
            if ('' !== $d) {
                $out[] = $d.'Z';
            }
        }

        return implode(' ', $out);
    }
}
