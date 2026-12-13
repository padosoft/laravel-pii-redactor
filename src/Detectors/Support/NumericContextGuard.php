<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Detectors\Support;

use Padosoft\PiiRedactor\Exceptions\DetectorException;

/**
 * Finds the numeric spans that must NEVER be taken for a phone number:
 * dates, times, money amounts, postal codes introduced by «CAP», and
 * identifiers introduced by a configurable keyword (badge, matricola…) or
 * matched by a configurable regex.
 *
 * Used by PhoneItalianDetector: a phone candidate that overlaps a protected
 * span is discarded, so «ferie dal 01 02 2026 al 15 02 2026» keeps its dates
 * and «badge 0551234567» keeps its badge number.
 *
 * Recognised dates (day 1-31, month 1-12, same separator on both sides):
 *  12/03/2026 · 12-03-2026 · 12.03.2026 · 01 02 2026 · 12/03/26 · 2026-03-12 · 2026/03/12 · 2026 03 12
 * Recognised times: 08:30 · 8.30 · 17:45:10 (hours 0-23, minutes 00-59).
 * Recognised amounts: € 1.250,00 · 1.250 € · EUR 300 · 300 euro.
 */
final class NumericContextGuard
{
    public const DEFAULT_KEYWORDS = [
        'badge', 'matricola', 'matr', 'tessera', 'cartellino', 'codice dipendente', 'cod dipendente', 'id dipendente',
        'numero dipendente', 'pratica', 'protocollo', 'prot', 'fattura', 'numero ordine', 'ticket', 'pin', 'otp',
        'lotto', 'seriale', 'serial', 'targa', 'polizza',
    ];

    private const DATE_DMY = '/(?<!\d)(?:0?[1-9]|[12]\d|3[01])([\/.\- ])(?:0?[1-9]|1[0-2])\1(?:\d{4}|\d{2})(?!\d)/';

    private const DATE_YMD = '/(?<!\d)(?:19|20)\d{2}([\/.\- ])(?:0?[1-9]|1[0-2])\1(?:0?[1-9]|[12]\d|3[01])(?!\d)/';

    private const TIME = '/(?<![\d.,:])(?:[01]?\d|2[0-3])[:.][0-5]\d(?::[0-5]\d)?(?![.:]?\d)/';

    private const AMOUNT_BEFORE = '/(?:€|\bEUR\b|\beuro\b)\s?\d{1,3}(?:[.\s\x{00A0}]\d{3})*(?:,\d{1,2})?(?!\d)|(?:€|\bEUR\b|\beuro\b)\s?\d+(?:[.,]\d{1,2})?(?!\d)/iu';

    private const AMOUNT_AFTER = '/(?<![\d.,])\d{1,3}(?:[.\s\x{00A0}]\d{3})*(?:,\d{1,2})?\s?(?:€|\bEUR\b|\beuro\b)|(?<![\d.,])\d+(?:[.,]\d{1,2})?\s?(?:€|\bEUR\b|\beuro\b)/iu';

    private const CAP = '/\b(?:CAP|C\.A\.P\.)\s*:?\s*\d{5}(?!\d)/i';

    private readonly ?string $keywordPattern;

    /**
     * @param  list<string>  $keywords  words that introduce an identifier (case-insensitive).
     * @param  list<string>  $patterns  extra PCRE patterns whose matches are protected.
     */
    public function __construct(
        private readonly bool $dates = true,
        private readonly bool $times = true,
        private readonly bool $amounts = true,
        private readonly bool $postalCodes = true,
        array $keywords = self::DEFAULT_KEYWORDS,
        private readonly array $patterns = [],
    ) {
        foreach ($patterns as $p) {
            if (! is_string($p) || @preg_match($p, '') === false) {
                throw new DetectorException(sprintf('Invalid exclusion pattern [%s].', is_string($p) ? $p : get_debug_type($p)));
            }
        }

        $words = [];
        foreach ($keywords as $k) {
            if (is_string($k) && trim($k) !== '') {
                $words[] = str_replace('\ ', '\s+', preg_quote(trim($k), '/'));
            }
        }
        usort($words, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        // keyword, optional "n." / "nr" / "numero" / "n°" / "#" / ":", then the identifier.
        $this->keywordPattern = $words === []
            ? null
            : '/\b(?:'.implode('|', $words).')\.?\s*(?:(?:n|nr|num|numero)\.?\s*|n°\s*|#\s*)?:?\s*([A-Za-z]{0,3}[\-\/]?\d[\d\-\/.]*\d|\d)/iu';
    }

    /**
     * @return list<array{0: int, 1: int}> [start, end) byte ranges.
     */
    public function protectedSpans(string $text): array
    {
        if ($text === '' || ! preg_match('/\d/', $text)) {
            return [];
        }

        $spans = [];
        if ($this->dates) {
            $this->collect(self::DATE_DMY, $text, $spans);
            $this->collect(self::DATE_YMD, $text, $spans);
        }
        if ($this->times) {
            $this->collect(self::TIME, $text, $spans);
        }
        if ($this->amounts) {
            $this->collect(self::AMOUNT_BEFORE, $text, $spans);
            $this->collect(self::AMOUNT_AFTER, $text, $spans);
        }
        if ($this->postalCodes) {
            $this->collect(self::CAP, $text, $spans);
        }
        if ($this->keywordPattern !== null) {
            $this->collect($this->keywordPattern, $text, $spans, 1);
        }
        foreach ($this->patterns as $p) {
            $this->collect($p, $text, $spans);
        }

        return $spans;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $spans
     */
    public static function overlaps(array $spans, int $offset, int $length): bool
    {
        $end = $offset + $length;
        foreach ($spans as [$s, $e]) {
            if ($offset < $e && $s < $end) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $spans
     */
    private function collect(string $pattern, string $text, array &$spans, int $group = 0): void
    {
        if (preg_match_all($pattern, $text, $m, PREG_OFFSET_CAPTURE) === false) {
            return;
        }
        foreach ($m[$group] as $hit) {
            if ($hit[1] < 0 || $hit[0] === '') {
                continue;
            }
            $spans[] = [$hit[1], $hit[1] + strlen($hit[0])];
        }
    }
}
