<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Catalog;

use App\Coverage\TrainBikeRules;

/**
 * What the Getting there form opens with for an OpenStreetMap place: the
 * values the drawer showed, in the form's own choices (edit-items/F-getting-there.md).
 *
 * An answer the choices cannot hold stays empty, never guessed.
 *
 * @api
 */
final class StationFormValues
{
    /** @var list<string> */
    public const array PARKING_CHOICES = ['Open racks', 'Covered racks', 'Indoor storage', 'Guarded storage', 'Lockers', 'None'];

    /** @var list<string> */
    public const array ON_BOARD_CHOICES = ['Allowed with supplement', 'Allowed, free', 'Restricted at peak', 'Not allowed'];

    /** `cc:bike_parking_kinds` kind => the parking choice it ticks. */
    private const array KIND_CHOICE = [
        'open' => 'Open racks', 'covered' => 'Covered racks', 'indoor' => 'Indoor storage',
        'guarded' => 'Guarded storage', 'lockers' => 'Lockers',
    ];

    /** OSM `bicycle` values the drawer words, as in osm-tags.js. */
    private const array ALLOWED = ['yes', 'designated', 'permissive'];

    private const array WORDED = ['yes', 'designated', 'permissive', 'no', 'dismount'];

    /**
     * @param array<string, mixed> $tags   the place's served tags
     * @param string|null          $ruleId the TrainBikeRules::forPoint() rule id
     *
     * @return array<string, string|list<string>>
     */
    public static function of(array $tags, ?string $ruleId): array
    {
        $out = [];
        $kinds = array_map(trim(...), explode(';', self::str($tags['cc:bike_parking_kinds'] ?? null)));
        $parking = array_values(array_filter(self::KIND_CHOICE, static fn (string $kind): bool => \in_array($kind, $kinds, true), \ARRAY_FILTER_USE_KEY));
        if ([] !== $parking) {
            $out['bikeParking'] = $parking;
        }

        [$onBoard, $ticket] = self::bikeAnswer($tags, $ruleId);
        if (null !== $onBoard) {
            $out['bikesOnBoard'] = $onBoard;
        }
        if (null !== $ticket) {
            $out['bikeTicket'] = $ticket;
        }

        return $out;
    }

    /**
     * Bikes on board and Bike ticket needed?, from the same source the drawer
     * uses: the place's own `bicycle` tag, else its ferry routes' answer, else
     * the rail company's rule.
     *
     * @param array<string, mixed> $tags
     *
     * @return array{0: string|null, 1: string|null}
     */
    private static function bikeAnswer(array $tags, ?string $ruleId): array
    {
        $own = strtolower(self::str($tags['bicycle'] ?? null));
        if ('' !== $own) {
            $access = $own;
            $fee = strtolower(self::str($tags['bicycle:fee'] ?? null));
        } else {
            $access = strtolower(self::str($tags['cc:bicycle_from_route'] ?? null));
            $fee = strtolower(self::str($tags['cc:bicycle:fee_from_route'] ?? null));
        }
        if (\in_array($access, self::WORDED, true)) {
            return match (true) {
                'no' === $access => ['Not allowed', null],
                !\in_array($access, self::ALLOWED, true) => [null, null],
                'yes' === $fee => ['Allowed with supplement', 'Yes'],
                'no' === $fee => ['Allowed, free', 'No'],
                default => [null, null],
            };
        }

        return null === $ruleId ? [null, null] : TrainBikeRules::formAnswers($ruleId);
    }

    private static function str(mixed $v): string
    {
        return \is_string($v) ? trim($v) : '';
    }
}
