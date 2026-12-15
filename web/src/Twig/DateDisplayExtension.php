<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Twig;

use App\Account\DateFormat;
use App\Account\TimeFormat;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Dates in the reader's format (docs/specs/account-and-auth.md §9). `|date('c')` stays ISO for `<time>`.
 *
 * @api
 */
final class DateDisplayExtension extends AbstractExtension
{
    public function __construct(
        private readonly Security $security,
        private readonly RequestStack $requestStack,
    ) {
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new TwigFilter('cc_date', $this->date(...)),
            new TwigFilter('cc_datetime', $this->dateTime(...)),
            new TwigFilter('cc_month', $this->month(...)),
        ];
    }

    #[\Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction('cc_user_date_format', fn (): string => $this->staffPage() ? $this->preference()->numericValue() : $this->preference()->value),
            new TwigFunction('cc_user_time_format', fn (): string => $this->timePreference()->value),
        ];
    }

    /** `$short` (a row in a list) writes a Long preference with the short month name: 22 Oct 2026. */
    public function date(\DateTimeInterface|string|int|null $value, bool $short = false): string
    {
        $when = self::coerce($value);
        if (null === $when) {
            return '';
        }

        return $this->formatter(\IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE, $this->datePattern($short))
            ->format($when) ?: '';
    }

    /** `$short` as for {@see self::date()}. */
    public function dateTime(\DateTimeInterface|string|int|null $value, bool $short = false): string
    {
        $when = self::coerce($value);
        if (null === $when) {
            return '';
        }

        $time = $this->timePreference();
        // A moment in time reads in the reader's zone; a visitor reads UTC.
        $user = $this->security->getUser();
        $zone = $user instanceof User ? $user->effectiveTimeZone() : 'UTC';
        $datePattern = $this->datePattern($short);
        $timePattern = $time->pattern();

        if (null === $datePattern && null === $timePattern) {
            return $this->formatter(\IntlDateFormatter::MEDIUM, \IntlDateFormatter::SHORT, null, $zone)->format($when) ?: '';
        }

        $datePart = null !== $datePattern
            ? $this->formatter(\IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $datePattern, $zone)->format($when)
            : $this->formatter(\IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE, null, $zone)->format($when);

        $timePart = null !== $timePattern
            ? $this->formatter(\IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $timePattern, $zone)->format($when)
            : $this->formatter(\IntlDateFormatter::NONE, \IntlDateFormatter::SHORT, null, $zone)->format($when);

        return trim(($datePart ?: '').' '.($timePart ?: ''));
    }

    /**
     * A moment soon, as a refusal names when to try again: the time alone
     * while that is today in the reader's zone, else the short date and time.
     */
    public function moment(\DateTimeInterface $when): string
    {
        $user = $this->security->getUser();
        $zone = $user instanceof User ? $user->effectiveTimeZone() : 'UTC';
        $tz = new \DateTimeZone($zone);
        if (\DateTimeImmutable::createFromInterface($when)->setTimezone($tz)->format('Y-m-d') !== (new \DateTimeImmutable('now', $tz))->format('Y-m-d')) {
            return $this->dateTime($when, true);
        }
        $pattern = $this->timePreference()->pattern();

        return (null !== $pattern
            ? $this->formatter(\IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $pattern, $zone)
            : $this->formatter(\IntlDateFormatter::NONE, \IntlDateFormatter::SHORT, null, $zone))->format($when) ?: '';
    }

    /** Month and year for "member since". */
    public function month(\DateTimeInterface|string|int|null $value): string
    {
        $when = self::coerce($value);

        return null === $when
            ? ''
            : ($this->formatter(\IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'LLLL yyyy')->format($when) ?: '');
    }

    /** On a staff page a date is always numbers, in the order the reader chose. */
    private function datePattern(bool $short): ?string
    {
        $format = $this->preference();

        return $this->staffPage() ? $format->numericPattern($this->locale()) : $format->pattern($short);
    }

    /** The admin and curator pages: their route names start with `admin` or `moderate`. */
    private function staffPage(): bool
    {
        $route = $this->requestStack->getCurrentRequest()?->attributes->get('_route');

        return \is_string($route) && (str_starts_with($route, 'admin') || str_starts_with($route, 'moderate'));
    }

    private function preference(): DateFormat
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user->getDateFormat() : DateFormat::Auto;
    }

    private function timePreference(): TimeFormat
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user->getTimeFormat() : TimeFormat::Auto;
    }

    private function formatter(int $dateStyle, int $timeStyle, ?string $pattern, ?string $zone = null): \IntlDateFormatter
    {
        $formatter = new \IntlDateFormatter($this->locale(), $dateStyle, $timeStyle, $zone);
        if (null !== $pattern) {
            $formatter->setPattern($pattern);
        }

        return $formatter;
    }

    /** Page language, not the rider's stored locale. */
    private function locale(): string
    {
        return $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en';
    }

    private static function coerce(\DateTimeInterface|string|int|null $value): ?\DateTimeInterface
    {
        if ($value instanceof \DateTimeInterface) {
            return $value;
        }
        if (null === $value || '' === $value) {
            return null;
        }

        try {
            return \is_int($value)
                ? (new \DateTimeImmutable())->setTimestamp($value)
                : new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
