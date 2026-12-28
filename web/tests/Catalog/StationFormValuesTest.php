<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Tests\Catalog;

use App\Catalog\StationFormValues;
use App\Coverage\TrainBikeRules;
use PHPUnit\Framework\TestCase;

final class StationFormValuesTest extends TestCase
{
    public function testParkingKindsTickTheirChoicesInTheFormsOrder(): void
    {
        self::assertSame(
            ['bikeParking' => ['Open racks', 'Indoor storage', 'Guarded storage', 'Lockers']],
            StationFormValues::of(['cc:bike_parking_kinds' => 'open;indoor;guarded;lockers;nonsense'], null),
        );
        self::assertSame([], StationFormValues::of(['cc:bike_parking' => '2'], null), 'no kinds: nothing ticked, never None');
    }

    public function testTheRailRuleAnswersBikesOnBoardAndTheTicket(): void
    {
        self::assertSame(['bikesOnBoard' => 'Restricted at peak', 'bikeTicket' => 'Yes'], StationFormValues::of([], 'nl_ns'));
        self::assertSame(['bikesOnBoard' => 'Allowed, free', 'bikeTicket' => 'No'], StationFormValues::of([], 'lu_cfl'));
        self::assertSame([], StationFormValues::of([], 'fr_sncf'), 'a rule that differs by train fills in nothing');
        foreach (['cz_cd', 'hu_mav', 'no_vy', 'hr_hzpp', 'lv_vivi', 'sk_zssk'] as $id) {
            self::assertSame(['bikesOnBoard' => 'Allowed with supplement', 'bikeTicket' => 'Yes'], StationFormValues::of([], $id), $id);
        }
        foreach (['pl_ic', 'se_sj', 'dk_dsb', 'gr_ht', 'ee_elron', 'fi_vr', 'us_amtrak', 'us_mbta'] as $id) {
            self::assertArrayHasKey($id, TrainBikeRules::RULES);
            self::assertSame([], StationFormValues::of([], $id), $id);
        }
    }

    public function testARuleWithoutAWordOnTicketsFillsInTheRushHourOnly(): void
    {
        self::assertSame(['bikesOnBoard' => 'Restricted at peak'], StationFormValues::of([], 'us_lirr'));
        self::assertSame(['bikesOnBoard' => 'Restricted at peak'], StationFormValues::of([], 'us_mnr'));
    }

    public function testAnOsmAnswerWinsOverTheRuleAsInTheDrawer(): void
    {
        self::assertSame(['bikesOnBoard' => 'Allowed with supplement', 'bikeTicket' => 'Yes'],
            StationFormValues::of(['bicycle' => 'yes', 'bicycle:fee' => 'yes'], 'nl_ns'));
        self::assertSame(['bikesOnBoard' => 'Allowed, free', 'bikeTicket' => 'No'],
            StationFormValues::of(['cc:bicycle_from_route' => 'designated', 'cc:bicycle:fee_from_route' => 'no'], null));
        self::assertSame(['bikesOnBoard' => 'Not allowed'], StationFormValues::of(['bicycle' => 'no'], 'nl_ns'));
        // Allowed with no fee tag, or walk your bike: no choice says it, and the rule is not shown either.
        self::assertSame([], StationFormValues::of(['bicycle' => 'yes'], 'nl_ns'));
        self::assertSame([], StationFormValues::of(['bicycle' => 'dismount'], 'nl_ns'));
        // A value the drawer cannot word leaves the rule in charge.
        self::assertSame(['bikesOnBoard' => 'Restricted at peak', 'bikeTicket' => 'Yes'], StationFormValues::of(['bicycle' => 'maybe'], 'nl_ns'));
    }

    public function testEveryRuleAnswerIsAChoiceTheFormOffers(): void
    {
        foreach (array_keys(TrainBikeRules::RULES) as $id) {
            [$onBoard, $ticket] = TrainBikeRules::formAnswers($id);
            self::assertTrue(null === $onBoard || \in_array($onBoard, StationFormValues::ON_BOARD_CHOICES, true), $id);
            self::assertTrue(null === $ticket || \in_array($ticket, ['Yes', 'No'], true), $id);
        }
    }
}
