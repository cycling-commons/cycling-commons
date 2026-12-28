<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Coverage;

/**
 * Which rail company's bike rule a station's drawer shows (docs/specs/coverage-provider.md §5).
 *
 * OpenStreetMap does not say whether a bike may board a train, so a station
 * shows the rule of its country's main rail company, or of the company its
 * `operator` tag names when that company has its own rule. Each rule links the
 * company page that states it; the words are `map.train_rule.<id>` in the
 * translations. Metro, tram and funicular stops get none. Rules checked against
 * the companies' own pages on 2026-12-15 (CZ, PL, HU,
 * SE, DK and NO on 2026-12-25; HR, GR, EE, LV, FI, SK and US on 2026-12-28).
 *
 * @api
 */
final class TrainBikeRules
{
    /** @var array<string, array{by: string, url: string}> */
    public const array RULES = [
        'nl_ns' => ['by' => 'NS', 'url' => 'https://www.ns.nl/en/travel-information/bikes-on-the-train.html'],
        'nl_arriva' => ['by' => 'Arriva', 'url' => 'https://www.arriva.nl/over-je-reis/met-de-fiets/'],
        'nl_keolis' => ['by' => 'Keolis', 'url' => 'https://klantenservice.keolis.nl/hc/nl/articles/360000631558-Fiets-in-de-trein'],
        'be_sncb' => ['by' => 'SNCB', 'url' => 'https://www.belgiantrain.be/en/tickets-and-railcards/bike-ticket'],
        'de_db' => ['by' => 'Deutsche Bahn', 'url' => 'https://www.bahn.de/angebot/zusatzticket/fahrrad'],
        'fr_sncf' => ['by' => 'SNCF', 'url' => 'https://www.sncf-connect.com/aide/transport-de-votre-velo'],
        'lu_cfl' => ['by' => 'CFL', 'url' => 'https://www.cfl.lu/en-gb/customerservices/detail/services-a-bord-du-train'],
        'gb_nr' => ['by' => 'National Rail', 'url' => 'https://www.nationalrail.co.uk/on-the-train/train-travel-with-bicycles/'],
        'ie_ir' => ['by' => 'Irish Rail', 'url' => 'https://www.irishrail.ie/en-ie/travel-information/bicycle-information-for-rail-travel'],
        'ch_sbb' => ['by' => 'SBB', 'url' => 'https://www.sbb.ch/en/offers/bike-day-pass'],
        'at_oebb' => ['by' => 'ÖBB', 'url' => 'https://www.oebb.at/en/reiseplanung-services/im-zug/fahrradmitnahme'],
        'it_trenitalia' => ['by' => 'Trenitalia', 'url' => 'https://www.trenitalia.com/en/services/travelling-with-your-bike.html'],
        'es_renfe' => ['by' => 'Renfe', 'url' => 'https://www.renfe.com/es/es/viajar/informacion-util/equipajes/bicicletas-y-patines'],
        'pt_cp' => ['by' => 'CP', 'url' => 'https://www.cp.pt/info/en/w/transport-bicycles'],
        'si_sz' => ['by' => 'Slovenske železnice', 'url' => 'https://potniski.sz.si/en/useful-information/take-your-bike-on-the-train/'],
        'cz_cd' => ['by' => 'České dráhy', 'url' => 'https://www.cd.cz/en/dalsi-sluzby/psi-kola-a-jina-zavazadla/-27973/'],
        'pl_ic' => ['by' => 'PKP Intercity', 'url' => 'https://www.intercity.pl/pl/site/dla-pasazera/oferty/krajowe/przewoz-rowerow.html'],
        'hu_mav' => ['by' => 'MÁV', 'url' => 'https://www.mavcsoport.hu/mav-szemelyszallitas/szolgaltatasok/kerekparszallitas/belfold/szallitasi-feltetelek-jegyarak'],
        'se_sj' => ['by' => 'SJ', 'url' => 'https://www.sj.se/om-sj/regler-och-villkor/bagageregler'],
        'dk_dsb' => ['by' => 'DSB', 'url' => 'https://www.dsb.dk/en/all-about-the-journey/on-the-train/bike'],
        'no_vy' => ['by' => 'Vy', 'url' => 'https://www.vy.no/en/travelling-with-vy/on-board-the-train/bikes-on-trains'],
        'hr_hzpp' => ['by' => 'HŽPP', 'url' => 'https://www.hzpp.hr/en/before-the-trip/bikes'],
        'gr_ht' => ['by' => 'Hellenic Train', 'url' => 'https://www.hellenictrain.gr/en/plan-your-trip/bicycle-transport/'],
        'ee_elron' => ['by' => 'Elron', 'url' => 'https://elron.ee/en/piletiinfo/piletid'],
        'lv_vivi' => ['by' => 'Vivi', 'url' => 'https://www.vivi.lv/en/information-for-passengers/cycling-and-cyclists/'],
        'fi_vr' => ['by' => 'VR', 'url' => 'https://www.vr.fi/en/facilities-and-services/bikes-on-trains'],
        'sk_zssk' => ['by' => 'ZSSK', 'url' => 'https://predaj.zssk.sk/sietove-listky-bicykel-batozina'],
        'us_amtrak' => ['by' => 'Amtrak', 'url' => 'https://www.amtrak.com/bring-your-bicycle-onboard'],
        'us_mbta' => ['by' => 'MBTA', 'url' => 'https://www.mbta.com/bikes/bringing-your-bike-the-train'],
        'us_lirr' => ['by' => 'Long Island Rail Road', 'url' => 'https://www.mta.info/guides/bikes/bike-regulations-lirr'],
        'us_mnr' => ['by' => 'Metro-North', 'url' => 'https://www.mta.info/guides/bikes/bike-regulations-mnr'],
    ];

    /**
     * Rule id => [Bikes on board, Bike ticket needed?] in the Getting there
     * form's choices. Null where the rule differs by train, so no one choice is true.
     */
    private const array FORM_ANSWERS = [
        'nl_ns' => ['Restricted at peak', 'Yes'],
        'nl_arriva' => ['Restricted at peak', 'Yes'],
        'nl_keolis' => ['Restricted at peak', 'Yes'],
        'be_sncb' => ['Allowed with supplement', 'Yes'],
        'de_db' => ['Allowed with supplement', 'Yes'],
        'fr_sncf' => [null, null],
        'lu_cfl' => ['Allowed, free', 'No'],
        'gb_nr' => [null, null],
        'ie_ir' => [null, null],
        'ch_sbb' => ['Allowed with supplement', 'Yes'],
        'at_oebb' => ['Allowed with supplement', 'Yes'],
        'it_trenitalia' => ['Allowed with supplement', 'Yes'],
        'es_renfe' => [null, null],
        'pt_cp' => ['Allowed, free', 'No'],
        'si_sz' => ['Allowed with supplement', 'Yes'],
        'cz_cd' => ['Allowed with supplement', 'Yes'],
        'pl_ic' => [null, null],
        'hu_mav' => ['Allowed with supplement', 'Yes'],
        'se_sj' => [null, null],
        'dk_dsb' => [null, null],
        'no_vy' => ['Allowed with supplement', 'Yes'],
        'hr_hzpp' => ['Allowed with supplement', 'Yes'],
        'gr_ht' => [null, null],
        'ee_elron' => [null, null],
        'lv_vivi' => ['Allowed with supplement', 'Yes'],
        'fi_vr' => [null, null],
        'sk_zssk' => ['Allowed with supplement', 'Yes'],
        'us_amtrak' => [null, null],
        'us_mbta' => [null, null],
        'us_lirr' => ['Restricted at peak', null],
        'us_mnr' => ['Restricted at peak', null],
    ];

    /** Country code => the rule of its main rail company. Liechtenstein's line is ÖBB's, Monaco's is SNCF's. */
    private const array COUNTRY = [
        'NL' => 'nl_ns', 'BE' => 'be_sncb', 'DE' => 'de_db', 'FR' => 'fr_sncf', 'MC' => 'fr_sncf', 'LU' => 'lu_cfl',
        'GB' => 'gb_nr', 'IE' => 'ie_ir', 'CH' => 'ch_sbb', 'AT' => 'at_oebb', 'LI' => 'at_oebb',
        'IT' => 'it_trenitalia', 'ES' => 'es_renfe', 'PT' => 'pt_cp', 'SI' => 'si_sz',
        'CZ' => 'cz_cd', 'PL' => 'pl_ic', 'HU' => 'hu_mav', 'SE' => 'se_sj', 'DK' => 'dk_dsb', 'NO' => 'no_vy',
        'HR' => 'hr_hzpp', 'GR' => 'gr_ht', 'EE' => 'ee_elron', 'LV' => 'lv_vivi', 'FI' => 'fi_vr', 'SK' => 'sk_zssk',
    ];

    /** Country code => lower-case `operator` fragment => the rule of a company with its own. */
    private const array OPERATOR = [
        'NL' => ['arriva' => 'nl_arriva', 'keolis' => 'nl_keolis', 'blauwnet' => 'nl_keolis'],
        'US' => [
            'amtrak' => 'us_amtrak', 'massachusetts bay' => 'us_mbta', 'mbta' => 'us_mbta',
            'long island rail road' => 'us_lirr', 'metro-north' => 'us_mnr',
        ],
    ];

    /** `station=` values of stops no main-line train calls at. */
    private const array NOT_A_TRAIN_STOP = ['subway', 'light_rail', 'monorail', 'funicular', 'tram', 'miniature'];

    /**
     * The rule for a coverage point, or null: only a railway station or halt
     * tagged `train=yes` in a country with a rule, never a metro, tram or
     * funicular stop. Without `train=yes` the stop's kind is unknown, so it
     * gets no rule rather than a wrong one.
     *
     * @param array<string, mixed> $tags
     *
     * @return array{id: string, by: string, url: string}|null
     */
    public static function forPoint(string $letter, ?string $countryCode, array $tags): ?array
    {
        $railway = $tags['railway'] ?? null;
        if ('F' !== $letter || null === $countryCode || !\in_array($railway, ['station', 'halt'], true)) {
            return null;
        }
        if ('yes' !== ($tags['train'] ?? null) || \in_array($tags['station'] ?? null, self::NOT_A_TRAIN_STOP, true)) {
            return null;
        }
        $cc = strtoupper($countryCode);
        $id = self::COUNTRY[$cc] ?? null;
        $operator = mb_strtolower(\is_string($tags['operator'] ?? null) ? $tags['operator'] : '');
        foreach (self::OPERATOR[$cc] ?? [] as $fragment => $rule) {
            if ('' !== $operator && str_contains($operator, $fragment)) {
                $id = $rule;
                break;
            }
        }

        return null === $id ? null : ['id' => $id] + self::RULES[$id];
    }

    /**
     * The country's main rail company's rule, or null where we have none.
     *
     * @return array{id: string, by: string, url: string}|null
     */
    public static function forCountry(string $countryCode): ?array
    {
        $id = self::COUNTRY[strtoupper($countryCode)] ?? null;

        return null === $id ? null : ['id' => $id] + self::RULES[$id];
    }

    /**
     * A rule as [Bikes on board, Bike ticket needed?] form answers.
     *
     * @return array{0: string|null, 1: string|null}
     */
    public static function formAnswers(string $id): array
    {
        return self::FORM_ANSWERS[$id] ?? [null, null];
    }
}
