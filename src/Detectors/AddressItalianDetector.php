<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Detectors;

/**
 * Detects Italian street addresses via a deterministic regex heuristic.
 *
 * Recognised forms:
 *  - `Via Roma 12`
 *  - `Via Roma, 12` / `Via Roma 12/A` / `Via Roma 12bis` / `Via Roma 12 ter`
 *  - `Via dei Mille 5` / `Via della Repubblica 22` / `Via d'Annunzio 1`
 *  - `Via dell'Università 1` / `Via nell'Orto 3` / `Via sull'Arno 5` /
 *    `Via all'Adige 7` / `Via coll'Aniene 9` (apostrophe-elided
 *    connectives — `dell'` from `della` + open vowel, etc.; standard
 *    Italian elision per Treccani / Accademia della Crusca).
 *  - `Piazza Cavalieri di Vittorio Veneto 1`
 *  - `Via Roma 12 - 50100 Firenze` (CAP + city, only when a civic number
 *    has already been consumed)
 *  - Bare `Via Roma` (no civic number) is still detected.
 *
 * Supported street-type prefixes (case-insensitive at the prefix only):
 *  Via, Viale, V.le, Piazza, P.zza, Piazzetta, Corso, C.so, Largo, L.go,
 *  Strada, Vicolo, Vico, Calle, Salita, Lungomare, Località, Loc.
 *
 * The name token immediately following the prefix MUST start with an
 * uppercase letter (proper-noun anchor) — so `via roma` does NOT match.
 * The prefix is anchored on a `\b` word boundary so embedded substrings
 * like `lavia roma 12` do NOT match.
 *
 * v2.0 — confidence threshold. Every match gets a score:
 *  - street type + name only (`piazza della Signoria`): 0.3, or 0.4 when the
 *    street type is capitalised (`Piazza della Signoria`); 0.6 when the
 *    street type is an address-only form — an abbreviation (`V.le`, `P.zza`,
 *    `C.so`, `L.go`, `Loc.`) or `Località` — that prose does not use;
 *  - with a civic number (`via Roma 12`): 0.7 / 0.8 capitalised;
 *  - with civic number + CAP + city (`Via Roma 12 - 50100 Firenze`): 1.0.
 * Matches below `$minConfidence` are dropped. The default (0.5) requires a
 * civic number, so prose like «ci vediamo in piazza della Signoria alle 14»
 * is left alone. Pass `minConfidence: 0.0` (or config
 * `pii-redactor.address_it.min_confidence`) to restore the v1 behaviour.
 *
 * This is a heuristic — there is no postal-code checksum and no street
 * gazetteer lookup. False positives are possible on prose like
 * `Via Crucis Sabato` (where the second token is also capitalised). The
 * cost-benefit tilts toward over-redaction, which is the safe default
 * for a PII layer.
 */
final class AddressItalianDetector implements Detector
{
    public const DEFAULT_MIN_CONFIDENCE = 0.5;

    public const CONFIDENCE_STREET_ONLY = 0.3;

    public const CONFIDENCE_STREET_ONLY_CAPITALISED = 0.4;

    public const CONFIDENCE_STREET_ONLY_ADDRESS_FORM = 0.6;

    public const CONFIDENCE_WITH_CIVIC = 0.7;

    public const CONFIDENCE_WITH_CIVIC_CAPITALISED = 0.8;

    public const CONFIDENCE_WITH_CAP_AND_CITY = 1.0;

    /**
     * Compound prefixes ("Via dei", "Via della", ...) are matched as part
     * of the prefix step so the CAPITALIZED street-name anchor that
     * follows can still hold against `dei` / `della` / `del` / `di` /
     * `d'` / `degli` / `delle`, which start with lowercase.
     */
    private const PATTERN =
        '/\b'.
        // 1) Street-type prefix (case-insensitive via inline modifier
        //    around the alternation only — the proper-noun anchor that
        //    follows is intentionally case-sensitive).
        '(?i:'.
        'V\.le|Viale|Via|'.
        'P\.zza|Piazzetta|Piazza|'.
        'C\.so|Corso|'.
        'L\.go|Largo|'.
        'Strada|Vicolo|Vico|Calle|Salita|Lungomare|'.
        'Località|Loc\.'.
        ')'.
        // 2) Optional connective particles (lowercase) — `dei`, `della`,
        //    `del`, `di`, `d'`, `degli`, `delle` PLUS the apostrophe-
        //    elided forms `dell'`, `nell'`, `sull'`, `all'`, `coll'`
        //    (preposition + article elided before an open vowel — see
        //    Treccani/Accademia della Crusca). Multiple allowed.
        //    The longer forms (`dell'`, `nell'`, `sull'`, `coll'`) are
        //    listed BEFORE their shorter cousins (`del`, `di`, `d'`)
        //    so the regex engine prefers the elided variant when both
        //    could match — `di` would otherwise eat the `dell\'` head.
        '(?:\s+(?:dell\'|nell\'|sull\'|coll\'|all\'|dei|della|delle|degli|dello|del|di|d\'))*'.
        // 3) Mandatory separator + capitalized street-name word. The
        //    separator is whitespace, OR the lookbehind `(?<=\')` so the
        //    `d'Annunzio` form (apostrophe directly glued to the name)
        //    matches without an intervening space.
        '(?:\s+|(?<=\'))[A-ZÀ-Ý][A-Za-zÀ-ÿ\']*'.
        // 4) Optional additional name tokens (extra capitalized words or
        //    lowercase connectives). We deliberately allow whitespace +
        //    (capitalized | connective) repeated. Same elision-aware
        //    alternation as in step 2.
        '(?:\s+(?:[A-ZÀ-Ý][A-Za-zÀ-ÿ\']*|dell\'|nell\'|sull\'|coll\'|all\'|dei|della|delle|degli|dello|del|di|d\'))*'.
        // 5) Optional civic-number block. Comma optional; `n.` optional;
        //    civic suffix `/A`, `bis`, `ter` optional.
        '(?<civic>'.
        '\s*,?\s*(?:n\.?\s*)?\d+(?:\s*\/\s*[A-Z]|\s*bis|\s*ter)?'.
        // 6) Optional CAP + city — only when a civic number has been
        //    consumed (the alternative branch below has no civic and no
        //    CAP, so this restriction holds structurally).
        '(?<cap>\s*-?\s*\d{5}\s+[A-ZÀ-Ý][A-Za-zÀ-ÿ\']+(?:\s+[A-ZÀ-Ý][A-Za-zÀ-ÿ\']+)*)?'.
        ')?'.
        '/u';

    public function __construct(
        private readonly float $minConfidence = self::DEFAULT_MIN_CONFIDENCE,
    ) {}

    public function minConfidence(): float
    {
        return $this->minConfidence;
    }

    public function name(): string
    {
        return 'address_it';
    }

    public function detect(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $matches = [];
        if (preg_match_all(self::PATTERN, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        $detections = [];
        foreach ($matches[0] as $i => $match) {
            $value = (string) $match[0];
            $offset = (int) $match[1];

            $hasCivic = isset($matches['civic'][$i]) && $matches['civic'][$i][1] >= 0 && $matches['civic'][$i][0] !== '';
            $hasCap = isset($matches['cap'][$i]) && $matches['cap'][$i][1] >= 0 && $matches['cap'][$i][0] !== '';
            $capitalised = $value[0] >= 'A' && $value[0] <= 'Z';
            $confidence = match (true) {
                $hasCivic && $hasCap => self::CONFIDENCE_WITH_CAP_AND_CITY,
                $hasCivic => $capitalised ? self::CONFIDENCE_WITH_CIVIC_CAPITALISED : self::CONFIDENCE_WITH_CIVIC,
                preg_match('/^(?:V\.le|P\.zza|C\.so|L\.go|Loc\.|Località)/iu', $value) === 1 => self::CONFIDENCE_STREET_ONLY_ADDRESS_FORM,
                default => $capitalised ? self::CONFIDENCE_STREET_ONLY_CAPITALISED : self::CONFIDENCE_STREET_ONLY,
            };
            if ($confidence < $this->minConfidence) {
                continue;
            }

            $detections[] = new Detection(
                detector: $this->name(),
                value: $value,
                offset: $offset,
                length: strlen($value),
                confidence: $confidence,
            );
        }

        return $detections;
    }
}
