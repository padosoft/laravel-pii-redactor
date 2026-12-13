<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Dictionary;

use Padosoft\PiiRedactor\Exceptions\DetectorException;

/**
 * Token-level phrase index over a dictionary — the hot path of the
 * DictionaryDetector.
 *
 * Build: every entry is expanded into its normalised phrase keys
 * («mario rossi», «rossi mario», «rossi», «mario» for a person; the value and
 * its aliases for a term) and stored in ONE hash map `phrase → entries`, plus
 * a `first token → longest phrase length` map.
 *
 * Scan: the text is tokenised ONCE (one preg_match_all). For each token whose
 * normalised form starts a known phrase, the index extends the key token by
 * token (only across whitespace / apostrophes / hyphens) up to the longest
 * phrase length for that first token and keeps the longest hit. Cost is
 * O(tokens × longest phrase) hash look-ups, independent of the dictionary
 * size — no regex per entry, no Aho-Corasick automaton to compile.
 *
 * Matches never start or end inside a word: tokens are whole words, so
 * «Rossini» never matches «Rossi».
 */
final class DictionaryIndex
{
    private const RANK = [
        DictionaryCandidate::MATCH_FULL => 0,
        DictionaryCandidate::MATCH_LAST_NAME => 1,
        DictionaryCandidate::MATCH_FIRST_NAME => 2,
    ];

    /** @var list<DictionaryEntry> */
    private array $entries = [];

    /**
     * phrase key → list of [entry index, match kind], best first.
     *
     * @var array<string, list<array{0: int, 1: string}>>
     */
    private array $phrases = [];

    /**
     * first token → longest phrase length (in tokens) starting with it.
     *
     * @var array<string, int>
     */
    private array $maxLen = [];

    private function __construct(private readonly DictionaryOptions $options) {}

    /**
     * @param  iterable<DictionaryEntry|array<string, mixed>>  $entries
     */
    public static function build(iterable $entries, ?DictionaryOptions $options = null): self
    {
        $index = new self($options ?? new DictionaryOptions);

        /** @var array<string, array<int, string>> $raw phrase → [entry idx → kind] */
        $raw = [];
        foreach ($entries as $entry) {
            if (is_array($entry)) {
                $entry = DictionaryEntry::fromArray($entry);
            }
            if (! $entry instanceof DictionaryEntry) {
                throw new DetectorException(sprintf(
                    'Dictionary entries must be %s or arrays, got %s.',
                    DictionaryEntry::class,
                    get_debug_type($entry),
                ));
            }
            $idx = count($index->entries);
            $index->entries[] = $entry;

            foreach ($index->keysFor($entry) as [$tokens, $kind]) {
                if ($tokens === []) {
                    continue;
                }
                if (count($tokens) === 1 && ! $index->singleTokenAllowed($tokens[0])) {
                    continue;
                }
                $key = implode(' ', $tokens);
                $prev = $raw[$key][$idx] ?? null;
                if ($prev === null || self::RANK[$kind] < self::RANK[$prev]) {
                    $raw[$key][$idx] = $kind;
                }
                $len = count($tokens);
                if (($index->maxLen[$tokens[0]] ?? 0) < $len) {
                    $index->maxLen[$tokens[0]] = $len;
                }
            }
        }

        $priority = array_flip($index->options->typePriority);
        foreach ($raw as $key => $byEntry) {
            $list = [];
            foreach ($byEntry as $idx => $kind) {
                $list[] = [$idx, $kind];
            }
            if (count($list) > 1) {
                $entriesRef = $index->entries;
                usort($list, static function (array $a, array $b) use ($priority, $entriesRef): int {
                    return [self::RANK[$a[1]], $priority[$entriesRef[$a[0]]->type] ?? PHP_INT_MAX, $a[0]]
                        <=> [self::RANK[$b[1]], $priority[$entriesRef[$b[0]]->type] ?? PHP_INT_MAX, $b[0]];
                });
            }
            $index->phrases[$key] = $list;
        }

        return $index;
    }

    public function options(): DictionaryOptions
    {
        return $this->options;
    }

    public function entryCount(): int
    {
        return count($this->entries);
    }

    public function phraseCount(): int
    {
        return count($this->phrases);
    }

    /**
     * Scan $text and return the non-overlapping, left-to-right, longest
     * matches.
     *
     * @return list<array{offset: int, length: int, candidates: list<DictionaryCandidate>}>
     */
    public function find(string $text): array
    {
        if ($text === '' || $this->phrases === []) {
            return [];
        }
        if (preg_match_all(TextNormalizer::TOKEN_PATTERN, $text, $m, PREG_OFFSET_CAPTURE) === false || $m[0] === []) {
            return [];
        }

        $tokens = $m[0];
        $n = count($tokens);
        /** @var array<int, string> $norm */
        $norm = [];
        $out = [];

        for ($i = 0; $i < $n; $i++) {
            $first = $norm[$i] ??= TextNormalizer::token($tokens[$i][0]);
            $max = $this->maxLen[$first] ?? 0;
            if ($max === 0) {
                continue;
            }
            $max = min($max, $n - $i);

            $bestLen = isset($this->phrases[$first]) ? 1 : 0;
            $bestKey = $bestLen === 1 ? $first : null;
            $key = $first;
            for ($l = 2; $l <= $max; $l++) {
                $j = $i + $l - 1;
                if (! $this->joinable($text, $tokens[$j - 1], $tokens[$j])) {
                    break;
                }
                $key .= ' '.($norm[$j] ??= TextNormalizer::token($tokens[$j][0]));
                if (isset($this->phrases[$key])) {
                    $bestLen = $l;
                    $bestKey = $key;
                }
            }
            if ($bestKey === null) {
                continue;
            }

            $candidates = $this->candidatesFor($bestKey, $bestLen, $text, $tokens[$i]);
            if ($candidates === []) {
                continue;
            }

            $start = $tokens[$i][1];
            $last = $tokens[$i + $bestLen - 1];
            $out[] = [
                'offset' => $start,
                'length' => $last[1] + strlen($last[0]) - $start,
                'candidates' => $candidates,
            ];
            $i += $bestLen - 1;
        }

        return $out;
    }

    /**
     * @param  array{0: string, 1: int}  $token
     * @return list<DictionaryCandidate>
     */
    private function candidatesFor(string $key, int $len, string $text, array $token): array
    {
        $list = $this->phrases[$key];

        // Bare first name / surname (no full-value candidate): policy check.
        if ($list[0][1] !== DictionaryCandidate::MATCH_FULL) {
            if ($this->options->singleToken === DictionaryOptions::SINGLE_TOKEN_OFF) {
                return [];
            }
            if ($this->options->singleToken === DictionaryOptions::SINGLE_TOKEN_UNIQUE && count($list) > 1) {
                return [];
            }
        }

        if ($len === 1) {
            $upper = TextNormalizer::startsUpper($token[0]);
            if ($this->options->singleTokenRequiresCapital && ! $upper) {
                return [];
            }
            if (isset($this->options->commonWords[$key]) && (! $upper || $this->atSentenceStart($text, $token[1]))) {
                return [];
            }
        } elseif ($list[0][1] !== DictionaryCandidate::MATCH_FULL && $this->onlyOrdinaryWords($key)) {
            // A bare multi-word surname made only of ordinary words
            // («Del Bianco», «Della Rosa»): same rule as a common word.
            if (! TextNormalizer::startsUpper($token[0]) || $this->atSentenceStart($text, $token[1])) {
                return [];
            }
        }

        $out = [];
        foreach ($list as [$idx, $kind]) {
            $e = $this->entries[$idx];
            $out[] = new DictionaryCandidate($e->type, $e->id, $kind, $e->meta);
            if (count($out) >= $this->options->maxCandidates) {
                break;
            }
        }

        return $out;
    }

    private function onlyOrdinaryWords(string $key): bool
    {
        foreach (explode(' ', $key) as $t) {
            if (! isset($this->options->stopwords[$t]) && ! isset($this->options->commonWords[$t])) {
                return false;
            }
        }

        return true;
    }

    private function singleTokenAllowed(string $token): bool
    {
        return mb_strlen($token, 'UTF-8') >= $this->options->minTokenLength
            && ! isset($this->options->stopwords[$token])
            && ! ctype_digit($token);
    }

    /**
     * Two adjacent tokens belong to the same phrase only when separated by
     * whitespace, apostrophes or hyphens («Mario Rossi», «D'Angelo»,
     * «Rossi-Bianchi») — never across punctuation («Rossi. Mario arriva»).
     *
     * @param  array{0: string, 1: int}  $prev
     * @param  array{0: string, 1: int}  $next
     */
    private function joinable(string $text, array $prev, array $next): bool
    {
        $from = $prev[1] + strlen($prev[0]);
        $gap = substr($text, $from, $next[1] - $from);
        if ($gap === '') {
            return true;
        }
        if (strlen($gap) > 8) {
            return false;
        }
        $gap = str_replace(["\u{2019}", "\u{00A0}", "\u{2010}", "\u{2011}"], ["'", ' ', '-', '-'], $gap);

        return strspn($gap, " \t\r\n'-") === strlen($gap);
    }

    private function atSentenceStart(string $text, int $offset): bool
    {
        $before = rtrim(substr($text, 0, $offset), " \t\"'«(\u{00A0}");
        if ($before === '') {
            return true;
        }
        $c = $before[strlen($before) - 1];

        return $c === '.' || $c === '!' || $c === '?' || $c === "\n" || $c === ':';
    }

    /**
     * @return list<array{0: list<string>, 1: string}>
     */
    private function keysFor(DictionaryEntry $e): array
    {
        $keys = [];
        foreach ($e->aliases as $alias) {
            $keys[] = [TextNormalizer::tokens($alias), DictionaryCandidate::MATCH_FULL];
        }

        if (! $e->isPerson()) {
            $keys[] = [TextNormalizer::tokens((string) $e->value), DictionaryCandidate::MATCH_FULL];

            return $keys;
        }

        $first = TextNormalizer::tokens((string) $e->firstName);
        $last = TextNormalizer::tokens((string) $e->lastName);
        if ($first === [] || $last === []) {
            // Only one part known: it IS the full name.
            $keys[] = [$first === [] ? $last : $first, DictionaryCandidate::MATCH_FULL];

            return $keys;
        }

        $keys[] = [array_merge($first, $last), DictionaryCandidate::MATCH_FULL];
        $keys[] = [array_merge($last, $first), DictionaryCandidate::MATCH_FULL];
        if ($this->options->matchLastNameAlone) {
            $keys[] = [$last, DictionaryCandidate::MATCH_LAST_NAME];
        }
        if ($this->options->matchFirstNameAlone) {
            $keys[] = [$first, DictionaryCandidate::MATCH_FIRST_NAME];
        }

        return $keys;
    }
}
