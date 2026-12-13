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

        $protected = null;
        $detections = [];
        $cursor = 0;
        $textLength = strlen($text);

        // Manual scan instead of preg_match_all: when a raw match is trimmed
        // (two numbers separated only by spaces glued into one run) or
        // rejected by the guard, scanning RESUMES right after the kept phone
        // (or one byte after the rejected start), so the following number is
        // still examined on its own.
        while ($cursor < $textLength && preg_match(self::PATTERN, $text, $m, PREG_OFFSET_CAPTURE, $cursor) === 1) {
            $offset = (int) $m[0][1];
            $value = $this->trimToLength((string) $m[0][0]);
            $protected ??= $this->guard->protectedSpans($text);

            if ($value === null || NumericContextGuard::overlaps($protected, $offset, strlen($value))) {
                $cursor = $offset + 1;

                continue;
            }

            $detections[] = new Detection(
                detector: $this->name(),
                value: $value,
                offset: $offset,
                length: strlen($value),
            );
            $cursor = $offset + strlen($value);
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
