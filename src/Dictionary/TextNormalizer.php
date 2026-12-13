<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Dictionary;

/**
 * Deterministic token normaliser shared by the dictionary index and the
 * dictionary detector: lower-case + accent folding, no intl dependency.
 *
 * `Niccolò`, `NICCOLÒ`, `Niccolo` and `Niccolo'` (apostrophe typed in place of
 * the accent, very common on Italian keyboards) all normalise to `niccolo`;
 * the trailing apostrophe is dropped by the tokenizer, which splits on every
 * non-letter/non-digit character (apostrophes and hyphens included), so
 * `D'Angelo` → `d angelo` and `Rossi-Bianchi` → `rossi bianchi`.
 */
final class TextNormalizer
{
    /**
     * Word tokens: a letter or digit followed by letters, combining marks or
     * digits. Byte offsets are captured with PREG_OFFSET_CAPTURE.
     */
    public const TOKEN_PATTERN = '/[\p{L}\p{N}][\p{L}\p{M}\p{N}]*/u';

    private const FOLD = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a', 'ā' => 'a', 'ă' => 'a', 'ą' => 'a',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ē' => 'e', 'ę' => 'e', 'ě' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ī' => 'i', 'ı' => 'i',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'ø' => 'o', 'ō' => 'o', 'ő' => 'o',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ū' => 'u', 'ů' => 'u', 'ű' => 'u',
        'ç' => 'c', 'ć' => 'c', 'č' => 'c', 'ñ' => 'n', 'ń' => 'n', 'ň' => 'n', 'ß' => 'ss',
        'ý' => 'y', 'ÿ' => 'y', 'š' => 's', 'ś' => 's', 'ş' => 's', 'ș' => 's', 'ž' => 'z', 'ź' => 'z', 'ż' => 'z',
        'ł' => 'l', 'ř' => 'r', 'ť' => 't', 'ț' => 't', 'ď' => 'd', 'đ' => 'd', 'ğ' => 'g', 'æ' => 'ae', 'œ' => 'oe',
    ];

    /**
     * Normalise ONE token (no whitespace inside).
     */
    public static function token(string $token): string
    {
        // ASCII fast path — the overwhelming majority of Italian tokens.
        if (! preg_match('/[\x80-\xFF]/', $token)) {
            return strtolower($token);
        }

        $lower = mb_strtolower($token, 'UTF-8');
        // Strip combining marks (decomposed input such as "e\u{0301}").
        if (preg_match('/\p{M}/u', $lower) === 1) {
            $lower = (string) preg_replace('/\p{M}+/u', '', $lower);
        }

        return strtr($lower, self::FOLD);
    }

    /**
     * Split a phrase into normalised tokens.
     *
     * @return list<string>
     */
    public static function tokens(string $phrase): array
    {
        if ($phrase === '' || preg_match_all(self::TOKEN_PATTERN, $phrase, $m) === false) {
            return [];
        }

        $out = [];
        foreach ($m[0] as $t) {
            $n = self::token($t);
            if ($n !== '') {
                $out[] = $n;
            }
        }

        return $out;
    }

    /**
     * Normalised phrase key: tokens joined by a single space.
     */
    public static function phrase(string $phrase): string
    {
        return implode(' ', self::tokens($phrase));
    }

    /**
     * True when the token's first character is an upper-case letter.
     */
    public static function startsUpper(string $token): bool
    {
        if ($token === '') {
            return false;
        }
        $c = $token[0];
        if ($c >= 'A' && $c <= 'Z') {
            return true;
        }
        if (ord($c) < 0x80) {
            return false;
        }
        $first = mb_substr($token, 0, 1, 'UTF-8');

        return mb_strtolower($first, 'UTF-8') !== $first;
    }
}
