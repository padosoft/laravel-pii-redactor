<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Dictionary;

/**
 * One entry a dictionary match may refer to. Carries only what the host
 * supplied (type, id, meta) plus how it matched — never the matched text.
 */
final class DictionaryCandidate
{
    /** Whole value, alias, or "Nome Cognome" / "Cognome Nome". */
    public const MATCH_FULL = 'full';

    /** Bare surname of a person. */
    public const MATCH_LAST_NAME = 'last_name';

    /** Bare first name of a person. */
    public const MATCH_FIRST_NAME = 'first_name';

    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly string $type,
        public readonly string|int $id,
        public readonly string $match,
        public readonly array $meta = [],
    ) {}

    /**
     * @return array{type: string, id: string|int, match: string, meta?: array<string, mixed>}
     */
    public function toArray(): array
    {
        $out = ['type' => $this->type, 'id' => $this->id, 'match' => $this->match];
        if ($this->meta !== []) {
            $out['meta'] = $this->meta;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromArray(array $row): self
    {
        $id = $row['id'] ?? '';

        return new self(
            type: is_string($row['type'] ?? null) ? $row['type'] : '',
            id: is_int($id) || is_string($id) ? $id : '',
            match: is_string($row['match'] ?? null) ? $row['match'] : self::MATCH_FULL,
            meta: isset($row['meta']) && is_array($row['meta']) ? $row['meta'] : [],
        );
    }
}
