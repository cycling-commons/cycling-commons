<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Tests\Coverage;

use App\Coverage\TrainBikeRules;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * A station's drawer shows its country's or company's bikes-on-train rule
 * (docs/specs/coverage-provider.md §5).
 */
final class TrainBikeRulesTest extends TestCase
{
    public function testAStationTakesItsCountrysRule(): void
    {
        $rule = TrainBikeRules::forPoint('F', 'NL', ['railway' => 'station', 'train' => 'yes']);
        self::assertSame(['id' => 'nl_ns', 'by' => 'NS', 'url' => 'https://www.ns.nl/en/travel-information/bikes-on-the-train.html'], $rule);
        self::assertSame('de_db', TrainBikeRules::forPoint('F', 'de', ['railway' => 'halt', 'train' => 'yes', 'operator' => 'DB InfraGO AG'])['id'] ?? null);
        self::assertSame('at_oebb', TrainBikeRules::forPoint('F', 'LI', ['railway' => 'station', 'train' => 'yes'])['id'] ?? null);
    }

    public function testACompanyWithItsOwnRuleWinsOverTheCountrys(): void
    {
        $train = ['railway' => 'station', 'train' => 'yes'];
        self::assertSame('nl_arriva', TrainBikeRules::forPoint('F', 'NL', $train + ['operator' => 'Arriva'])['id'] ?? null);
        self::assertSame('nl_keolis', TrainBikeRules::forPoint('F', 'NL', $train + ['operator' => 'Keolis Nederland'])['id'] ?? null);
        self::assertSame('be_sncb', TrainBikeRules::forPoint('F', 'BE', $train + ['operator' => 'Arriva'])['id'] ?? null);
    }

    public function testCentralAndNorthernStationsTakeTheirCountrysRule(): void
    {
        $rules = [
            'CZ' => 'cz_cd', 'PL' => 'pl_ic', 'HU' => 'hu_mav', 'SE' => 'se_sj', 'DK' => 'dk_dsb', 'NO' => 'no_vy',
            'HR' => 'hr_hzpp', 'GR' => 'gr_ht', 'EE' => 'ee_elron', 'LV' => 'lv_vivi', 'FI' => 'fi_vr', 'SK' => 'sk_zssk',
        ];
        foreach ($rules as $cc => $id) {
            self::assertSame($id, TrainBikeRules::forPoint('F', $cc, ['railway' => 'halt', 'train' => 'yes'])['id'] ?? null, $cc);
            self::assertSame($id, TrainBikeRules::forCountry($cc)['id'] ?? null, $cc);
        }
    }

    public function testAnAmericanStationTakesItsOwnCompanysRuleOnly(): void
    {
        $train = ['railway' => 'station', 'train' => 'yes'];
        $operators = [
            'Amtrak' => 'us_amtrak', 'Massachusetts Bay Transportation Authority' => 'us_mbta', 'MBTA' => 'us_mbta',
            'Long Island Rail Road' => 'us_lirr', 'Metro-North Railroad' => 'us_mnr',
        ];
        foreach ($operators as $operator => $id) {
            self::assertSame($id, TrainBikeRules::forPoint('F', 'US', $train + ['operator' => $operator])['id'] ?? null, $operator);
        }
        self::assertNull(TrainBikeRules::forPoint('F', 'US', $train + ['operator' => 'Sound Transit']));
        self::assertNull(TrainBikeRules::forCountry('US'), 'no company speaks for the whole country');
    }

    public function testMetroTramFerryAndUnknownStopsAndCountriesGetNoRule(): void
    {
        $train = ['railway' => 'station', 'train' => 'yes'];
        self::assertNull(TrainBikeRules::forPoint('F', 'NL', ['railway' => 'station', 'station' => 'subway', 'operator' => 'GVB']));
        self::assertNull(TrainBikeRules::forPoint('F', 'NL', ['railway' => 'station', 'light_rail' => 'yes']));
        self::assertNull(TrainBikeRules::forPoint('F', 'NL', ['railway' => 'station']), 'a stop of unknown kind, as on a row harvested before `train` was stored');
        self::assertNull(TrainBikeRules::forPoint('F', 'NL', $train + ['station' => 'funicular']));
        self::assertNull(TrainBikeRules::forPoint('F', 'NL', ['amenity' => 'ferry_terminal', 'train' => 'yes']));
        self::assertNull(TrainBikeRules::forPoint('F', 'US', $train));
        self::assertNull(TrainBikeRules::forPoint('F', null, $train));
        self::assertNull(TrainBikeRules::forPoint('P', 'NL', $train));
        self::assertSame('nl_ns', TrainBikeRules::forPoint('F', 'NL', $train + ['station' => 'train;subway'])['id'] ?? null);
    }

    public function testEveryRuleLinksHttpsAndHasWordsInEveryLanguage(): void
    {
        foreach (['en', 'nl', 'fr', 'de', 'es'] as $lang) {
            /** @var array{map: array<string, string>} $messages */
            $messages = Yaml::parseFile(__DIR__.'/../../translations/messages.'.$lang.'.yaml');
            foreach (TrainBikeRules::RULES as $id => $rule) {
                self::assertStringStartsWith('https://', $rule['url']);
                self::assertNotSame('', trim($messages['map']['train_rule_'.$id] ?? ''), $lang.' lacks train_rule_'.$id);
            }
            self::assertStringContainsString('{by}', $messages['map']['d_train_rule_source'] ?? '');
        }
    }
}
