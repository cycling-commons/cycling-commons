<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Content;

/**
 * The changelog: every release and its notes, and the three groups the
 * roadmap uses.
 *
 * - **One file.** A release's notes are written with the release, by pull
 *   request, so they get the same review as the rest of the site and keep a
 *   history for free.
 * - **Text lives in the catalogue like all other copy.** Every note is a
 *   translation key, so the page reads in five languages the day it ships.
 * - **Shipped is not repeated.** The roadmap (in the database, App\Roadmap)
 *   shows what is coming; what landed is here, and the roadmap links to it.
 *
 * @see docs/specs/roadmap-and-changelog.md
 *
 * @api
 */
final class ReleaseNotes
{
    /**
     * The roadmap's four groups, in display order. `progress` is work partly
     * on the site and still growing, such as new countries; `now` is being
     * built and not on the site yet.
     */
    public const array STATUSES = ['progress', 'now', 'next', 'later'];

    /**
     * The groups a release's notes sit in, in display order, from 0.9.4-beta
     * on (owner 2026-10-04): what everyone sees on the site, what a rider's
     * account gains, and what curators gain. Each has its heading,
     * `changelog.section_<name>`. An older release keeps its flat `keys`.
     */
    public const array SECTIONS = ['public', 'rider', 'curator'];

    /**
     * What kind of change a note is, shown as a small label beside it
     * (owner 2026-10-13): something that was not there before, something that
     * works better, or something that was broken.
     */
    public const array KINDS = ['new', 'improved', 'fixed'];

    /**
     * Released versions, newest first.
     *
     * `version` is the git tag without the `v`, so the footer stamp and this
     * page agree: `BuildVersion` runs `git describe --tags --match 'v*'`, which
     * means tagging `v0.8.0-beta` is what makes both say the same thing.
     * `date` is the release date, ISO, and it is also the feed's timestamp.
     * `sections` holds the notes by {@see self::SECTIONS}; a release from
     * before sections has `keys`, one list without a heading. `kinds`
     * names each note's kind ({@see self::KINDS}).
     *
     * @var list<array{version: string, date: string, keys?: list<string>, sections?: array<string, list<string>>, kinds?: array<string, string>}>
     */
    public const array RELEASES = [
        [
            'version' => '0.9.20-beta',
            'date' => '2026-12-29',
            'sections' => [
                'public' => [
                    'changelog.v0920_train_rule',
                    'changelog.v0920_region_mark',
                ],
            ],
            'kinds' => [
                'changelog.v0920_train_rule' => 'improved',
                'changelog.v0920_region_mark' => 'fixed',
            ],
        ],
        [
            'version' => '0.9.19-beta',
            'date' => '2026-12-27',
            'sections' => [
                'public' => [
                    'changelog.v0919_countries',
                    'changelog.v0919_us_states',
                    'changelog.v0919_train_rule',
                ],
            ],
            'kinds' => [
                'changelog.v0919_countries' => 'new',
                'changelog.v0919_us_states' => 'new',
                'changelog.v0919_train_rule' => 'improved',
            ],
        ],
        [
            'version' => '0.9.18-beta',
            'date' => '2026-12-18',
            'sections' => [
                'public' => [
                    'changelog.v0918_scout_android',
                    'changelog.v0918_scout_page',
                    'changelog.v0918_countries',
                    'changelog.v0918_train_rule',
                    'changelog.v0918_station_parking',
                    'changelog.v0918_osm_confirm',
                    'changelog.v0918_votes_count',
                    'changelog.v0918_icons_zoom',
                    'changelog.v0918_contrast',
                    'changelog.v0918_privacy',
                ],
                'rider' => [
                    'changelog.v0918_vote_reminder',
                    'changelog.v0918_station_form',
                    'changelog.v0918_long_date',
                ],
                'curator' => [
                    'changelog.v0918_curator_countries',
                ],
            ],
            'kinds' => [
                'changelog.v0918_scout_android' => 'new',
                'changelog.v0918_scout_page' => 'improved',
                'changelog.v0918_countries' => 'new',
                'changelog.v0918_train_rule' => 'new',
                'changelog.v0918_station_parking' => 'new',
                'changelog.v0918_osm_confirm' => 'improved',
                'changelog.v0918_votes_count' => 'improved',
                'changelog.v0918_icons_zoom' => 'fixed',
                'changelog.v0918_contrast' => 'fixed',
                'changelog.v0918_privacy' => 'improved',
                'changelog.v0918_vote_reminder' => 'new',
                'changelog.v0918_station_form' => 'improved',
                'changelog.v0918_long_date' => 'fixed',
                'changelog.v0918_curator_countries' => 'new',
            ],
        ],
        [
            'version' => '0.9.17-beta',
            'date' => '2026-12-09',
            'sections' => [
                'public' => [
                    'changelog.v0917_scout_app',
                    'changelog.v0917_photo_direction',
                    'changelog.v0917_scenic_road',
                    'changelog.v0917_answer_curator',
                    'changelog.v0917_privacy_links',
                    'changelog.v0917_photos_kept',
                    'changelog.v0917_code_landing',
                ],
                'curator' => [
                    'changelog.v0917_curator_conversation',
                    'changelog.v0917_curator_kinds',
                ],
            ],
            'kinds' => [
                'changelog.v0917_scout_app' => 'new',
                'changelog.v0917_photo_direction' => 'new',
                'changelog.v0917_scenic_road' => 'new',
                'changelog.v0917_answer_curator' => 'new',
                'changelog.v0917_privacy_links' => 'fixed',
                'changelog.v0917_photos_kept' => 'fixed',
                'changelog.v0917_code_landing' => 'fixed',
                'changelog.v0917_curator_conversation' => 'new',
                'changelog.v0917_curator_kinds' => 'fixed',
            ],
        ],
        [
            'version' => '0.9.16-beta',
            'date' => '2026-11-20',
            'sections' => [
                'public' => [
                    'changelog.v0916_share_cards',
                    'changelog.v0916_icon',
                    'changelog.v0916_whats_new',
                ],
            ],
            'kinds' => [
                'changelog.v0916_share_cards' => 'new',
                'changelog.v0916_icon' => 'improved',
                'changelog.v0916_whats_new' => 'fixed',
            ],
        ],
        [
            'version' => '0.9.15-beta',
            'date' => '2026-11-08',
            'sections' => [
                'public' => [
                    'changelog.v0915_road_names',
                    'changelog.v0915_no_steps',
                ],
            ],
            'kinds' => [
                'changelog.v0915_road_names' => 'improved',
                'changelog.v0915_no_steps' => 'fixed',
            ],
        ],
        [
            'version' => '0.9.14-beta',
            'date' => '2026-11-08',
            'sections' => [
                'public' => [
                    'changelog.v0914_countries',
                    'changelog.v0914_plan_name',
                    'changelog.v0914_karoo_manual',
                    'changelog.v0914_road_safety_zoom',
                    'changelog.v0914_street_photo',
                ],
            ],
            'kinds' => [
                'changelog.v0914_countries' => 'new',
                'changelog.v0914_plan_name' => 'improved',
                'changelog.v0914_karoo_manual' => 'new',
                'changelog.v0914_road_safety_zoom' => 'improved',
                'changelog.v0914_street_photo' => 'fixed',
            ],
        ],
        [
            'version' => '0.9.13-beta',
            'date' => '2026-10-28',
            'sections' => [
                'public' => [
                    'changelog.v0913_road_safety',
                    'changelog.v0913_roads',
                    'changelog.v0913_road_editor',
                    'changelog.v0913_add_here',
                    'changelog.v0913_bike_chips',
                    'changelog.v0913_bike_friendly',
                    'changelog.v0913_population',
                    'changelog.v0913_fixes',
                ],
                'curator' => [
                    'changelog.v0913_curator_review',
                    'changelog.v0913_curator_roads',
                    'changelog.v0913_curator_fixes',
                ],
            ],
            'kinds' => [
                'changelog.v0913_road_safety' => 'new',
                'changelog.v0913_roads' => 'improved',
                'changelog.v0913_road_editor' => 'improved',
                'changelog.v0913_add_here' => 'new',
                'changelog.v0913_bike_chips' => 'improved',
                'changelog.v0913_bike_friendly' => 'improved',
                'changelog.v0913_population' => 'new',
                'changelog.v0913_fixes' => 'fixed',
                'changelog.v0913_curator_review' => 'improved',
                'changelog.v0913_curator_roads' => 'improved',
                'changelog.v0913_curator_fixes' => 'fixed',
            ],
        ],
        [
            'version' => '0.9.12-beta',
            'date' => '2026-10-26',
            'sections' => [
                'public' => [
                    'changelog.v0912_us_states',
                    'changelog.v0912_uncovered',
                    'changelog.v0912_region_map',
                    'changelog.v0912_gravel',
                    'changelog.v0912_sand',
                    'changelog.v0912_region_page',
                    'changelog.v0912_region_texts',
                    'changelog.v0912_calm_map',
                    'changelog.v0912_curated_ride',
                    'changelog.v0912_planner',
                    'changelog.v0912_bridges',
                    'changelog.v0912_fixes',
                ],
            ],
            'kinds' => [
                'changelog.v0912_us_states' => 'new',
                'changelog.v0912_uncovered' => 'new',
                'changelog.v0912_region_map' => 'new',
                'changelog.v0912_region_page' => 'improved',
                'changelog.v0912_region_texts' => 'improved',
                'changelog.v0912_gravel' => 'new',
                'changelog.v0912_sand' => 'new',
                'changelog.v0912_calm_map' => 'improved',
                'changelog.v0912_curated_ride' => 'improved',
                'changelog.v0912_planner' => 'improved',
                'changelog.v0912_bridges' => 'fixed',
                'changelog.v0912_fixes' => 'fixed',
            ],
        ],
        [
            'version' => '0.9.11-beta',
            'date' => '2026-10-24',
            'sections' => [
                'public' => [
                    'changelog.v0911_region_links',
                    'changelog.v0911_region_editor',
                    'changelog.v0911_translations',
                    'changelog.v0911_tough',
                ],
                'curator' => [
                    'changelog.v0911_curator_desk',
                ],
            ],
            'kinds' => [
                'changelog.v0911_region_links' => 'improved',
                'changelog.v0911_region_editor' => 'improved',
                'changelog.v0911_translations' => 'improved',
                'changelog.v0911_tough' => 'improved',
                'changelog.v0911_curator_desk' => 'improved',
            ],
        ],
        [
            'version' => '0.9.10-beta',
            'date' => '2026-10-23',
            'sections' => [
                'public' => [
                    'changelog.v0910_tough',
                    'changelog.v0910_forecast',
                    'changelog.v0910_fixes',
                ],
            ],
            'kinds' => [
                'changelog.v0910_tough' => 'improved',
                'changelog.v0910_forecast' => 'improved',
                'changelog.v0910_fixes' => 'fixed',
            ],
        ],
        [
            'version' => '0.9.9-beta',
            'date' => '2026-10-23',
            'sections' => [
                'public' => [
                    'changelog.v099_region_figures',
                    'changelog.v099_region_editor',
                    'changelog.v099_text_history',
                ],
                'rider' => [
                    'changelog.v099_limits',
                ],
                'curator' => [
                    'changelog.v099_curator_links',
                ],
            ],
            'kinds' => [
                'changelog.v099_region_figures' => 'new',
                'changelog.v099_region_editor' => 'improved',
                'changelog.v099_text_history' => 'new',
                'changelog.v099_limits' => 'improved',
                'changelog.v099_curator_links' => 'improved',
            ],
        ],
        [
            'version' => '0.9.8-beta',
            'date' => '2026-10-22',
            'sections' => [
                'public' => [
                    'changelog.v098_ireland',
                    'changelog.v098_wallonia_stays',
                    'changelog.v098_bike_friendly',
                    'changelog.v098_scale_bar',
                    'changelog.v098_cycling_history',
                    'changelog.v098_roadmap_done',
                    'changelog.v098_region_story',
                    'changelog.v098_translations',
                    'changelog.v098_region_page',
                    'changelog.v098_presets',
                    'changelog.v098_bike_types',
                    'changelog.v098_map_look',
                    'changelog.v098_fixes',
                ],
                'rider' => [
                    'changelog.v098_original_changed',
                    'changelog.v098_codes',
                    'changelog.v098_your_list',
                ],
                'curator' => [
                    'changelog.v098_curator_revoke',
                    'changelog.v098_curator_lang',
                    'changelog.v098_curator_links',
                    'changelog.v098_curator_codes',
                    'changelog.v098_curator_cards',
                ],
            ],
            'kinds' => [
                'changelog.v098_ireland' => 'new',
                'changelog.v098_wallonia_stays' => 'new',
                'changelog.v098_bike_friendly' => 'new',
                'changelog.v098_cycling_history' => 'new',
                'changelog.v098_scale_bar' => 'new',
                'changelog.v098_presets' => 'improved',
                'changelog.v098_bike_types' => 'improved',
                'changelog.v098_map_look' => 'improved',
                'changelog.v098_roadmap_done' => 'new',
                'changelog.v098_region_story' => 'new',
                'changelog.v098_translations' => 'new',
                'changelog.v098_region_page' => 'improved',
                'changelog.v098_fixes' => 'fixed',
                'changelog.v098_original_changed' => 'new',
                'changelog.v098_curator_revoke' => 'new',
                'changelog.v098_curator_lang' => 'new',
                'changelog.v098_curator_links' => 'new',
                'changelog.v098_codes' => 'new',
                'changelog.v098_your_list' => 'improved',
                'changelog.v098_curator_codes' => 'new',
                'changelog.v098_curator_cards' => 'improved',
            ],
        ],
        [
            'version' => '0.9.7-beta',
            'date' => '2026-10-20',
            'sections' => [
                'public' => [
                    'changelog.v097_planner',
                    'changelog.v097_roadmap',
                    'changelog.v097_karoo',
                    'changelog.v097_privacy',
                    'changelog.v097_grouped_pins',
                    'changelog.v097_presets',
                    'changelog.v097_websites',
                    'changelog.v097_map_polish',
                    'changelog.v097_map_keys',
                    'changelog.v097_route_roads',
                    'changelog.v097_road_safety',
                    'changelog.v097_map_look',
                    'changelog.v097_fixes',
                ],
                'rider' => [
                    'changelog.v097_proposals',
                    'changelog.v097_mail_why',
                ],
                'curator' => [
                    'changelog.v097_curator_proposals',
                ],
            ],
            'kinds' => [
                'changelog.v097_planner' => 'new',
                'changelog.v097_roadmap' => 'new',
                'changelog.v097_karoo' => 'new',
                'changelog.v097_privacy' => 'improved',
                'changelog.v097_grouped_pins' => 'new',
                'changelog.v097_presets' => 'new',
                'changelog.v097_websites' => 'improved',
                'changelog.v097_map_polish' => 'improved',
                'changelog.v097_map_keys' => 'improved',
                'changelog.v097_route_roads' => 'improved',
                'changelog.v097_road_safety' => 'new',
                'changelog.v097_map_look' => 'improved',
                'changelog.v097_fixes' => 'fixed',
                'changelog.v097_proposals' => 'new',
                'changelog.v097_mail_why' => 'fixed',
                'changelog.v097_curator_proposals' => 'new',
            ],
        ],
        [
            'version' => '0.9.6-beta',
            'date' => '2026-10-11',
            'sections' => [
                'public' => [
                    'changelog.v096_denmark',
                    'changelog.v096_scout',
                    'changelog.v096_tools',
                    'changelog.v096_next',
                    'changelog.v096_privacy',
                    'changelog.v096_security',
                    'changelog.v096_fixes',
                ],
                'rider' => [
                    'changelog.v096_country_live',
                ],
                'curator' => [
                    'changelog.v096_curator_areas',
                    'changelog.v096_takedowns',
                ],
            ],
            'kinds' => [
                'changelog.v096_denmark' => 'new',
                'changelog.v096_scout' => 'new',
                'changelog.v096_tools' => 'improved',
                'changelog.v096_next' => 'new',
                'changelog.v096_privacy' => 'improved',
                'changelog.v096_security' => 'improved',
                'changelog.v096_fixes' => 'fixed',
                'changelog.v096_country_live' => 'new',
                'changelog.v096_curator_areas' => 'improved',
                'changelog.v096_takedowns' => 'improved',
            ],
        ],
        [
            'version' => '0.9.5-beta',
            'date' => '2026-10-10',
            'sections' => [
                'public' => [
                    'changelog.v095_kinds',
                    'changelog.v095_map',
                    'changelog.v095_search',
                    'changelog.v095_privacy',
                    'changelog.v095_terms',
                    'changelog.v095_reasons',
                    'changelog.v095_export',
                    'changelog.v095_security',
                    'changelog.v095_fixes',
                ],
                'rider' => [
                    'changelog.v095_traffic',
                    'changelog.v095_rides',
                    'changelog.v095_scout_tags',
                    'changelog.v095_time_zone',
                    'changelog.v095_base',
                    'changelog.v095_hints',
                ],
                'curator' => [
                    'changelog.v095_traffic_desk',
                    'changelog.v095_curator_kinds',
                    'changelog.v095_grant',
                ],
            ],
            'kinds' => [
                'changelog.v095_kinds' => 'new',
                'changelog.v095_map' => 'improved',
                'changelog.v095_search' => 'improved',
                'changelog.v095_privacy' => 'improved',
                'changelog.v095_terms' => 'improved',
                'changelog.v095_reasons' => 'new',
                'changelog.v095_export' => 'new',
                'changelog.v095_security' => 'improved',
                'changelog.v095_fixes' => 'fixed',
                'changelog.v095_traffic' => 'new',
                'changelog.v095_rides' => 'new',
                'changelog.v095_scout_tags' => 'fixed',
                'changelog.v095_time_zone' => 'new',
                'changelog.v095_base' => 'improved',
                'changelog.v095_hints' => 'improved',
                'changelog.v095_traffic_desk' => 'new',
                'changelog.v095_curator_kinds' => 'improved',
                'changelog.v095_grant' => 'improved',
            ],
        ],
        [
            'version' => '0.9.4-beta',
            'date' => '2026-10-04',
            'sections' => [
                'public' => [
                    'changelog.v094_ballot',
                    'changelog.v094_best',
                    'changelog.v094_fair',
                    'changelog.v094_climbs',
                    'changelog.v094_map',
                    'changelog.v094_security',
                    'changelog.v094_fixes',
                ],
                'rider' => [
                    'changelog.v094_name',
                    'changelog.v094_confirmations',
                ],
                'curator' => [
                    'changelog.v094_bugs',
                    'changelog.v094_providers',
                    'changelog.v094_desk',
                ],
            ],
            'kinds' => [
                'changelog.v094_ballot' => 'new',
                'changelog.v094_best' => 'new',
                'changelog.v094_fair' => 'new',
                'changelog.v094_climbs' => 'new',
                'changelog.v094_map' => 'improved',
                'changelog.v094_security' => 'improved',
                'changelog.v094_fixes' => 'fixed',
                'changelog.v094_name' => 'new',
                'changelog.v094_confirmations' => 'improved',
                'changelog.v094_bugs' => 'improved',
                'changelog.v094_providers' => 'new',
                'changelog.v094_desk' => 'improved',
            ],
        ],
        [
            'version' => '0.9.3-beta',
            'date' => '2026-10-01',
            'keys' => [
                'changelog.v093_climbs',
                'changelog.v093_texts',
                'changelog.v093_contributions',
                'changelog.v093_signin',
                'changelog.v093_updates',
                'changelog.v093_privacy',
                'changelog.v093_messages',
                'changelog.v093_access',
                'changelog.v093_fixes',
                'changelog.v093_curators',
            ],
            'kinds' => [
                'changelog.v093_climbs' => 'improved',
                'changelog.v093_texts' => 'new',
                'changelog.v093_contributions' => 'improved',
                'changelog.v093_signin' => 'improved',
                'changelog.v093_updates' => 'new',
                'changelog.v093_privacy' => 'improved',
                'changelog.v093_messages' => 'improved',
                'changelog.v093_access' => 'improved',
                'changelog.v093_fixes' => 'fixed',
                'changelog.v093_curators' => 'improved',
            ],
        ],
        [
            'version' => '0.9.2-beta',
            'date' => '2026-09-29',
            'keys' => [
                'changelog.v092_area',
                'changelog.v092_search',
                'changelog.v092_fresh',
                'changelog.v092_key',
                'changelog.v092_similar',
                'changelog.v092_bugs',
                'changelog.v092_speed',
                'changelog.v092_confirm',
                'changelog.v092_strava',
            ],
            'kinds' => [
                'changelog.v092_area' => 'improved',
                'changelog.v092_search' => 'improved',
                'changelog.v092_fresh' => 'new',
                'changelog.v092_key' => 'improved',
                'changelog.v092_similar' => 'new',
                'changelog.v092_bugs' => 'improved',
                'changelog.v092_speed' => 'improved',
                'changelog.v092_confirm' => 'improved',
                'changelog.v092_strava' => 'new',
            ],
        ],
        [
            'version' => '0.9.1-beta',
            'date' => '2026-09-27',
            'keys' => [
                'changelog.v091_banner',
                'changelog.v091_climbs',
                'changelog.v091_languages',
                'changelog.v091_reset',
                'changelog.v091_bugs',
                'changelog.v091_safety',
            ],
            'kinds' => [
                'changelog.v091_banner' => 'new',
                'changelog.v091_climbs' => 'new',
                'changelog.v091_languages' => 'improved',
                'changelog.v091_reset' => 'improved',
                'changelog.v091_bugs' => 'improved',
                'changelog.v091_safety' => 'improved',
            ],
        ],
        [
            'version' => '0.9.0-beta',
            'date' => '2026-09-22',
            'keys' => [
                'changelog.v090_towns',
                'changelog.v090_fresh',
                'changelog.v090_surface',
                'changelog.v090_photos',
                'changelog.v090_accounts',
            ],
            'kinds' => [
                'changelog.v090_towns' => 'new',
                'changelog.v090_fresh' => 'improved',
                'changelog.v090_surface' => 'improved',
                'changelog.v090_photos' => 'improved',
                'changelog.v090_accounts' => 'improved',
            ],
        ],
        [
            'version' => '0.8.0-beta',
            'date' => '2026-08-28',
            'keys' => [
                'changelog.v080_map',
                'changelog.v080_photos',
                'changelog.v080_routes',
                'changelog.v080_contribute',
                'changelog.v080_accounts',
                'changelog.v080_languages',
                'changelog.v080_legal',
            ],
            'kinds' => [
                'changelog.v080_map' => 'new',
                'changelog.v080_photos' => 'new',
                'changelog.v080_routes' => 'new',
                'changelog.v080_contribute' => 'new',
                'changelog.v080_accounts' => 'new',
                'changelog.v080_languages' => 'new',
                'changelog.v080_legal' => 'new',
            ],
        ],
    ];

    /**
     * Notes about a feature that waits behind a system setting: What's new
     * leaves them out until the feature is switched on, so it never names a
     * page that answers not found (cycling-history.md §5).
     */
    public const array CYCLING_HISTORY_NOTES = ['changelog.v098_cycling_history'];

    /**
     * Every release with its notes grouped, newest first. A release from
     * before sections is one group without a heading (`''`); a sectioned
     * one lists its groups in {@see self::SECTIONS} order and leaves out an
     * empty one.
     *
     * @param list<string> $hidden notes to leave out, such as {@see self::CYCLING_HISTORY_NOTES} while that switch is off
     *
     * @return list<array{version: string, date: string, sections: array<string, list<string>>, kinds: array<string, string>}>
     */
    public static function releases(array $hidden = []): array
    {
        $releases = array_map(self::grouped(...), self::RELEASES);
        if ([] === $hidden) {
            return $releases;
        }
        foreach ($releases as &$release) {
            foreach ($release['sections'] as $name => $notes) {
                $notes = array_values(array_diff($notes, $hidden));
                if ([] === $notes) {
                    unset($release['sections'][$name]);
                } else {
                    $release['sections'][$name] = $notes;
                }
            }
        }
        unset($release);

        return $releases;
    }

    /**
     * One release with its notes grouped. A parameter rather than a loop over
     * the constant, so static analysis reads the declared shape and not the
     * entries the list happens to hold today.
     *
     * @param array{version: string, date: string, keys?: list<string>, sections?: array<string, list<string>>, kinds?: array<string, string>} $release
     *
     * @return array{version: string, date: string, sections: array<string, list<string>>, kinds: array<string, string>}
     */
    private static function grouped(array $release): array
    {
        $sections = [];
        if (!isset($release['sections'])) {
            $sections[''] = $release['keys'] ?? [];
        } else {
            foreach (self::SECTIONS as $name) {
                if ([] !== ($release['sections'][$name] ?? [])) {
                    $sections[$name] = $release['sections'][$name];
                }
            }
        }

        return ['version' => $release['version'], 'date' => $release['date'], 'sections' => $sections, 'kinds' => $release['kinds'] ?? []];
    }

    /**
     * The newest release.
     *
     * Static analysis can see that `RELEASES` is never empty and so reads any
     * null branch here as dead code. It is dead only for as long as the
     * constant has an entry in it, which is why the caller still treats the
     * result as optional and the template guards on it.
     *
     * @return array{version: string, date: string, keys?: list<string>, sections?: array<string, list<string>>, kinds?: array<string, string>}
     */
    public static function latestRelease(): array
    {
        return self::RELEASES[0];
    }
}
