<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Tests\Catalog;

use App\Catalog\Entity\Region;
use App\Catalog\RegionDerivations;
use App\Catalog\RegionSilhouette;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Every region page marks its region in the country drawing
 * (map-and-search.md §4.6), also in a country with land on both sides of the
 * date line (the United States, New Zealand) and for a region too small to see.
 */
final class RegionSilhouetteFrameTest extends KernelTestCase
{
    public function testACountryOverTheDateLineIsMeasuredAcrossIt(): void
    {
        self::bootKernel();
        $country = $this->region('XS', 2, [
            self::box(168.0, -45.0, 10.0, 10.0),
            self::box(-178.0, -44.0, 1.0, 1.0),
            self::box(166.0, -40.0, 0.3, 0.3),
        ]);
        $region = $this->region('XS', 4, [self::box(172.0, -42.0, 2.0, 2.0)]);
        $this->draw();

        self::assertCount(3, $this->rings($country), 'the small island is over two drawing units wide');
        $shape = static::getContainer()->get(RegionSilhouette::class)->forRegion($region, 'XS');
        self::assertNotNull($shape);
        self::assertGreaterThan(100.0, self::span($shape['country'])[0], 'the country fills the drawing');
        self::assertGreaterThan(10.0, self::span($shape['region'])[0], 'the region is drawn at the same scale');
        self::assertNull($shape['mark']);
    }

    public function testARegionTooSmallToSeeIsKeptAndRinged(): void
    {
        self::bootKernel();
        $this->region('XT', 2, [self::box(0.0, 40.0, 20.0, 10.0)]);
        $region = $this->region('XT', 4, [self::box(5.0, 45.0, 0.05, 0.05), self::box(5.2, 45.0, 0.01, 0.01)]);
        $this->draw();

        self::assertCount(1, $this->rings($region), 'its largest part stays, the smaller one does not');
        $shape = static::getContainer()->get(RegionSilhouette::class)->forRegion($region, 'XT');
        self::assertNotNull($shape);
        self::assertNotSame('', $shape['region']);
        self::assertNotNull($shape['mark']);
        [, , $x, $y] = self::span($shape['region']);
        self::assertEqualsWithDelta($x, $shape['mark']['x'], 0.3);
        self::assertEqualsWithDelta($y, $shape['mark']['y'], 0.3);
    }

    private function draw(): void
    {
        static::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement(RegionDerivations::silhouetteSql());
    }

    /** @param list<list<array{0: float, 1: float}>> $polygons outer rings, closed */
    private function region(string $cc, int $level, array $polygons): int
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $region = (new Region())->setSlug('frame-'.bin2hex(random_bytes(4)))->setName('Frame '.$cc.' '.$level)
            ->setCountryCode($cc)->setAdminLevel($level)
            ->setGeom((string) json_encode(['type' => 'MultiPolygon', 'coordinates' => array_map(static fn (array $ring): array => [$ring], $polygons)]));
        $em->persist($region);
        $em->flush();

        return (int) $region->getId();
    }

    /** @return list<list<float>> */
    private function rings(int $id): array
    {
        $db = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        /** @var list<list<float>> $rings */
        $rings = json_decode((string) $db->fetchOne('SELECT silhouette FROM region WHERE id = :id', ['id' => $id]), true, 512, \JSON_THROW_ON_ERROR);

        return $rings;
    }

    /** @return list<array{0: float, 1: float}> */
    private static function box(float $west, float $south, float $w, float $h): array
    {
        return [[$west, $south], [$west + $w, $south], [$west + $w, $south + $h], [$west, $south + $h], [$west, $south]];
    }

    /** @return array{0: float, 1: float, 2: float, 3: float} width, height, centre x, centre y */
    private static function span(string $d): array
    {
        preg_match_all('/[ML](-?[\d.]+) (-?[\d.]+)/', $d, $m);
        $xs = array_map(floatval(...), $m[1]);
        $ys = array_map(floatval(...), $m[2]);
        self::assertNotEmpty($xs);
        self::assertNotEmpty($ys);

        return [max($xs) - min($xs), max($ys) - min($ys), (max($xs) + min($xs)) / 2, (max($ys) + min($ys)) / 2];
    }
}
