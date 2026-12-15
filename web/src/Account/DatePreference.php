<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Account;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The viewer's date and time formats, for code that writes a date outside
 * Twig. The templates use `cc_date`, `cc_datetime` and `cc_month`
 * ({@see \App\Twig\DateDisplayExtension}) and the browser uses
 * `js/cc-dates.js`; all three read the preference through this one answer, so
 * a rider who picks 01-08-2026 reads 01-08-2026 everywhere.
 *
 * The admin screens write dates in numbers ({@see DateFormat::numericPattern()}).
 *
 * @see docs/specs/account-and-auth.md §9
 *
 * @api
 */
final readonly class DatePreference
{
    public function __construct(private Security $security, private RequestStack $requestStack)
    {
    }

    public function dateFormat(): DateFormat
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user->getDateFormat() : DateFormat::Auto;
    }

    public function timeFormat(): TimeFormat
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user->getTimeFormat() : TimeFormat::Auto;
    }

    /** ICU date pattern for the admin screens: always numbers, in the order the viewer chose. */
    public function datePattern(): string
    {
        return $this->dateFormat()->numericPattern($this->requestStack->getCurrentRequest()?->getLocale() ?? 'en');
    }

    /** ICU time pattern, or null to leave it to the locale. */
    public function timePattern(): ?string
    {
        return $this->timeFormat()->pattern();
    }

    /** One ICU pattern for a date and a time together; an Auto clock takes the language's own. */
    public function dateTimePattern(): string
    {
        $time = $this->timePattern()
            ?? (new \IntlDateFormatter($this->requestStack->getCurrentRequest()?->getLocale() ?? 'en', \IntlDateFormatter::NONE, \IntlDateFormatter::SHORT))->getPattern();

        return $this->datePattern().' '.$time;
    }
}
