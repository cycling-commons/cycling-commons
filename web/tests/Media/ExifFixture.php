<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Tests\Media;

/** A photo's EXIF block with a date and a GPS position, for tests that need real metadata. */
trait ExifFixture
{
    /** A little-endian rational, as EXIF stores them. */
    private static function rational(int $numerator, int $denominator): string
    {
        return pack('VV', $numerator, $denominator);
    }

    /**
     * A minimal but genuine EXIF APP1 payload: IFD0 pointing at an Exif IFD
     * (DateTimeOriginal) and a GPS IFD (50°29'30"N 5°51'12"E). Offsets are
     * relative to the start of the TIFF header, so they are fixed constants:
     * IFD0 at 8 (2 entries = 30 bytes), Exif IFD at 38 (1 entry = 18 bytes),
     * GPS IFD at 56 (4 entries = 54 bytes), then the out-of-line data.
     */
    private static function exifProfile(?int $directionHundredths = null): string
    {
        $extra = null === $directionHundredths ? 0 : 12;
        $dateTimeOriginal = "2025:10:04 09:12:33\0";                                        // 20 bytes
        $latitude = self::rational(50, 1).self::rational(29, 1).self::rational(3000, 100);  // 24 bytes
        $longitude = self::rational(5, 1).self::rational(51, 1).self::rational(1200, 100);  // 24 bytes

        $ifd0At = 8;
        $exifIfdAt = 38;
        $gpsIfdAt = 56;
        $dateAt = 110 + $extra;
        $latAt = 130 + $extra;
        $lngAt = 154 + $extra;
        $directionAt = 178 + $extra;

        $tiff = 'II'.pack('v', 42).pack('V', $ifd0At);
        $tiff .= pack('v', 2)
            .pack('vvVV', 0x8769, 4, 1, $exifIfdAt)   // ExifIFDPointer
            .pack('vvVV', 0x8825, 4, 1, $gpsIfdAt)    // GPSInfoIFDPointer
            .pack('V', 0);
        $tiff .= pack('v', 1)
            .pack('vvVV', 0x9003, 2, 20, $dateAt)     // DateTimeOriginal
            .pack('V', 0);
        $tiff .= pack('v', 0 === $extra ? 4 : 5)
            .pack('vvV', 0x0001, 2, 2)."N\0\0\0"      // GPSLatitudeRef (inline)
            .pack('vvVV', 0x0002, 5, 3, $latAt)       // GPSLatitude
            .pack('vvV', 0x0003, 2, 2)."E\0\0\0"      // GPSLongitudeRef (inline)
            .pack('vvVV', 0x0004, 5, 3, $lngAt)       // GPSLongitude
            .(0 === $extra ? '' : pack('vvVV', 0x0011, 5, 1, $directionAt)) // GPSImgDirection
            .pack('V', 0);
        $tiff .= $dateTimeOriginal.$latitude.$longitude;
        if (null !== $directionHundredths) {
            $tiff .= self::rational($directionHundredths, 100);
        }

        return "Exif\0\0".$tiff;
    }
}
