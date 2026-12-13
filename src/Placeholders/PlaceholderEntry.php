<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Placeholders;

use Padosoft\PiiRedactor\Dictionary\DictionaryCandidate;

/**
 * One row of a PlaceholderMap: what a numbered placeholder stands for.
 *
 * - candidates: for dictionary matches, the entries (type + id) the
 *   placeholder may refer to (more than one = ambiguous). Empty for pattern
 *   detectors (email, phone, IBAN…).
 * - key: the stable identity used to re-use the same placeholder within a
 *   session. Dictionary matches: the sorted candidate ids. Pattern matches:
 *   a keyed HMAC of the normalised value (never the value itself).
 * - original: the matched text, ONLY when the strategy was built with
 *   `includeOriginals: true`. Null by default.
 */
final class PlaceholderEntry
{
    /**
     * @param  list<DictionaryCandidate>  $candidates
     */
    public function __construct(
        public readonly string $placeholder,
        public readonly string $type,
        public readonly string $prefix,
        public readonly int $number,
        public readonly string $detector,
        public readonly string $key,
        public readonly array $candidates = [],
        public readonly ?string $original = null,
    ) {}

    public function isAmbiguous(): bool
    {
        return count($this->candidates) > 1;
    }

    /**
     * @return array{type: string, prefix: string, number: int, detector: string, key: string, candidates: list<array<string, mixed>>, original?: string}
     */
    public function toArray(): array
    {
        $out = [
            'type' => $this->type,
            'prefix' => $this->prefix,
            'number' => $this->number,
            'detector' => $this->detector,
            'key' => $this->key,
            'candidates' => array_map(static fn (DictionaryCandidate $c): array => $c->toArray(), $this->candidates),
        ];
        if ($this->original !== null) {
            $out['original'] = $this->original;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromArray(string $placeholder, array $row): self
    {
        $candidates = [];
        foreach (is_array($row['candidates'] ?? null) ? $row['candidates'] : [] as $c) {
            if (is_array($c)) {
                $candidates[] = DictionaryCandidate::fromArray($c);
            }
        }
        $str = static fn (string $k): string => is_string($row[$k] ?? null) ? $row[$k] : '';

        return new self(
            placeholder: $placeholder,
            type: $str('type'),
            prefix: $str('prefix'),
            number: is_int($row['number'] ?? null) ? $row['number'] : (int) (is_numeric($row['number'] ?? null) ? $row['number'] : 0),
            detector: $str('detector'),
            key: $str('key'),
            candidates: $candidates,
            original: is_string($row['original'] ?? null) ? $row['original'] : null,
        );
    }
}
