<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Account;

/**
 * How a rider wants dates written. Independent of language; Auto follows the locale.
 *
 * @see docs/specs/account-and-auth.md §9
 *
 * @api
 */
enum DateFormat: string
{
    case Auto = 'auto';
    /** 2026-08-01 */
    case Ymd = 'ymd';
    /** 01-08-2026 */
    case Dmy = 'dmy';
    /** 08/01/2026 */
    case Mdy = 'mdy';
    /** 1 August 2026: a fixed order, the month name in the reader's language. */
    case Long = 'long';

    /** ICU pattern, or null when Auto should use the locale. `$short` (a row in a list) shortens the month name: 1 Aug 2026. */
    public function pattern(bool $short = false): ?string
    {
        return match ($this) {
            self::Auto => null,
            self::Long => $short ? 'd MMM y' : 'd MMMM y',
            self::Ymd => 'yyyy-MM-dd',
            self::Dmy => 'dd-MM-yyyy',
            self::Mdy => 'MM/dd/yyyy',
        };
    }

    /** The same date in numbers, for the staff pages (/admin, /moderate): Long keeps its day-first order. */
    public function numericPattern(string $locale): string
    {
        return match ($this) {
            self::Ymd, self::Dmy, self::Mdy => (string) $this->pattern(),
            self::Long => (string) self::Dmy->pattern(),
            self::Auto => self::localeNumericPattern($locale),
        };
    }

    /** {@see self::numericPattern()} as `js/cc-dates.js` names it; `num` is the language's own numeric form. */
    public function numericValue(): string
    {
        return match ($this) {
            self::Long => self::Dmy->value,
            self::Auto => 'num',
            default => $this->value,
        };
    }

    public function labelKey(): string
    {
        return match ($this) {
            self::Auto => 'form.date_format_auto',
            self::Ymd => 'form.date_format_ymd',
            self::Dmy => 'form.date_format_dmy',
            self::Mdy => 'form.date_format_mdy',
            self::Long => 'form.date_format_long',
        };
    }

    /** The language's short numeric date with two-digit day and month and a four-digit year: 01-08-2026 in Dutch, 08/01/2026 in English. */
    private static function localeNumericPattern(string $locale): string
    {
        $short = (new \IntlDateFormatter($locale, \IntlDateFormatter::SHORT, \IntlDateFormatter::NONE))->getPattern();

        return preg_replace(['/y+/', '/(?<!M)M(?!M)/', '/(?<!d)d(?!d)/'], ['yyyy', 'MM', 'dd'], $short) ?? 'yyyy-MM-dd';
    }
}
