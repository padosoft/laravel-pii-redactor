<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Dictionary;

use Padosoft\PiiRedactor\Exceptions\DetectorException;

/**
 * Tuning knobs of the dictionary match. Immutable.
 *
 * - singleToken: what to do with a match made of ONE token that came from a
 *   person's bare first name / surname:
 *     `candidates` (default) — match it, listing every candidate;
 *     `unique` — match it only when exactly one entry owns that token;
 *     `off` — never match bare first names / surnames.
 * - matchFirstNameAlone / matchLastNameAlone: index the bare parts at all.
 * - minTokenLength: bare tokens shorter than this are never matched.
 * - singleTokenRequiresCapital: when true, a bare token matches only if
 *   written with a capital letter («Rossi» yes, «rossi» no). Default false:
 *   chat users often type in lower case.
 * - stopwords: never matched as a bare token (allowed inside phrases).
 * - commonWords: matched as a bare token only when capitalised and not at
 *   the start of a sentence.
 * - maxCandidates: cap on the candidate list of one match.
 * - typePriority: candidate ordering across types (earlier = first).
 */
final class DictionaryOptions
{
    public const SINGLE_TOKEN_CANDIDATES = 'candidates';

    public const SINGLE_TOKEN_UNIQUE = 'unique';

    public const SINGLE_TOKEN_OFF = 'off';

    /** @var array<string, true> */
    public readonly array $stopwords;

    /** @var array<string, true> */
    public readonly array $commonWords;

    /**
     * @param  list<string>|null  $stopwords  null = Italian defaults.
     * @param  list<string>  $extraStopwords  appended to $stopwords.
     * @param  list<string>|null  $commonWords  null = Italian defaults.
     * @param  list<string>  $extraCommonWords
     * @param  list<string>  $typePriority
     */
    public function __construct(
        public readonly string $singleToken = self::SINGLE_TOKEN_CANDIDATES,
        public readonly bool $matchFirstNameAlone = true,
        public readonly bool $matchLastNameAlone = true,
        public readonly int $minTokenLength = 3,
        public readonly bool $singleTokenRequiresCapital = false,
        ?array $stopwords = null,
        array $extraStopwords = [],
        ?array $commonWords = null,
        array $extraCommonWords = [],
        public readonly int $maxCandidates = 50,
        public readonly array $typePriority = [],
    ) {
        if (! in_array($singleToken, [self::SINGLE_TOKEN_CANDIDATES, self::SINGLE_TOKEN_UNIQUE, self::SINGLE_TOKEN_OFF], true)) {
            throw new DetectorException(sprintf(
                'Invalid dictionary single_token policy [%s]. Valid: candidates, unique, off.',
                $singleToken,
            ));
        }
        if ($maxCandidates < 1) {
            throw new DetectorException('Dictionary max_candidates must be >= 1.');
        }

        $this->stopwords = self::set(array_merge($stopwords ?? ItalianWordLists::STOPWORDS, $extraStopwords));
        $this->commonWords = self::set(array_merge($commonWords ?? ItalianWordLists::COMMON_WORDS, $extraCommonWords));
    }

    /**
     * Build from the `pii-redactor.dictionary` config array.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        $list = static fn (mixed $v): array => is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
        $nullableList = static fn (mixed $v): ?array => is_array($v) ? array_values(array_filter($v, 'is_string')) : null;

        return new self(
            singleToken: is_string($config['single_token'] ?? null) ? $config['single_token'] : self::SINGLE_TOKEN_CANDIDATES,
            matchFirstNameAlone: (bool) ($config['match_first_name_alone'] ?? true),
            matchLastNameAlone: (bool) ($config['match_last_name_alone'] ?? true),
            minTokenLength: (int) ($config['min_token_length'] ?? 3),
            singleTokenRequiresCapital: (bool) ($config['single_token_requires_capital'] ?? false),
            stopwords: $nullableList($config['stopwords'] ?? null),
            extraStopwords: $list($config['extra_stopwords'] ?? []),
            commonWords: $nullableList($config['common_words'] ?? null),
            extraCommonWords: $list($config['extra_common_words'] ?? []),
            maxCandidates: (int) ($config['max_candidates'] ?? 50),
            typePriority: $list($config['type_priority'] ?? []),
        );
    }

    /**
     * @param  list<string>  $words
     * @return array<string, true>
     */
    private static function set(array $words): array
    {
        $out = [];
        foreach ($words as $w) {
            $n = TextNormalizer::phrase($w);
            if ($n !== '') {
                $out[$n] = true;
            }
        }

        return $out;
    }
}
