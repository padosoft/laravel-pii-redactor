<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Detectors;

use Padosoft\PiiRedactor\Detectors\Support\NumericContextGuard;

/**
 * Detects Italian phone numbers — landline + mobile.
 *
 * Accepted forms (with optional `+39` / `0039` prefix; separators: space,
 * dot, hyphen):
 *  - mobile: `333 1234567` · `3331234567` · `333 123 4567` (3-3-4, the way
 *    numbers are dictated) · `333 123 456` · `333 12 34 567` · `+39 333 123 4567`
 *  - landline: `02 12345678` · `06-1234567` · `055 123 4567` · `055 12 34 567`
 *
 * v2.0 — false-positive guard (NumericContextGuard): a candidate that
 * overlaps a DATE (12/03/2026, 01 02 2026, 12-03-2026, 2026-03-12), a TIME
 * (08.30), a money AMOUNT (€ 333.123.456), a postal code introduced by «CAP»,
 * or an identifier introduced by a keyword (badge, matricola, protocollo…
 * configurable) or by a host regex is discarded. Landlines can never start
 * with `00` (that is the international prefix), so `badge 004512398` is not
 * a phone either.
 *
 * Length rules: at least 9 digits including the country prefix (as in v1)
 * and at most 11 national digits; an over-long run of digit groups is
 * trimmed group by group from the right before giving up, so a phone
 * followed by an unrelated number is still found.
 *
 * The pattern is bounded by a non-digit lookbehind / lookahead so it cannot
 * start in the middle of a longer numeric string.
 */
final class PhoneItalianDetector implements Detector
{
    private const PATTERN =
        '/(?<![0-9+A-Za-z])'.                                   // not inside a longer number / word.
        '(?:(?:\+|00)39[\s.\-]?)?'.                             // optional country prefix.
        '(?:'.
        '3\d{2}[\s.\-]?\d{3}[\s.\-]?\d{3,4}'.                   // mobile 3-7 / 3-6 / 3-3-4 / 3-3-3.
        '|'.
        '3\d{2}[\s.\-]?\d{2}[\s.\-]?\d{2}[\s.\-]?\d{2,3}'.      // mobile 3-2-2-3 / 3-2-2-2.
        '|'.
        '0[1-9]\d{0,2}[\s.\-]?\d{2,8}(?:[\s.\-]?\d{2,4}){0,3}'. // landline: area code + groups.
        ')'.
        '(?![\dA-Za-z])/';

    private const MAX_NATIONAL_DIGITS = 11;

    private readonly NumericContextGuard $guard;

    public function __construct(?NumericContextGuard $guard = null)
    {
        $this->guard = $guard ?? new NumericContextGuard;
    }

    public function name(): string
    {
        return 'phone_it';
    }

    public function detect(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $matches = [];
        if (preg_match_all(self::PATTERN, $text, $matches, PREG_OFFSET_CAPTURE) === false || $matches[0] === []) {
            return [];
        }

        $protected = $this->guard->protectedSpans($text);

        $detections = [];
        foreach ($matches[0] as $match) {
            $value = $this->trimToLength((string) $match[0]);
            if ($value === null) {
                continue;
            }
            $offset = (int) $match[1];
            if (NumericContextGuard::overlaps($protected, $offset, strlen($value))) {
                continue;
            }
            $detections[] = new Detection(
                detector: $this->name(),
                value: $value,
                offset: $offset,
                length: strlen($value),
            );
        }

        return $detections;
    }

    /**
     * Enforce the digit-count rules, dropping trailing groups when the run is
     * too long. Returns null when no valid prefix of the run is a phone.
     */
    private function trimToLength(string $value): ?string
    {
        while (true) {
            $digits = preg_replace('/\D/', '', $value) ?? '';
            $national = preg_replace('/^(?:\+39|0039)[\s.\-]?/', '', $value) ?? $value;
            $nationalDigits = strlen(preg_replace('/\D/', '', $national) ?? '');

            if ($nationalDigits <= self::MAX_NATIONAL_DIGITS) {
                return strlen($digits) >= 9 ? $value : null;
            }

            $cut = max((int) strrpos($value, ' '), (int) strrpos($value, '.'), (int) strrpos($value, '-'));
            if ($cut <= 0) {
                return null;
            }
            $value = rtrim(substr($value, 0, $cut), ' .-');
        }
    }
}
