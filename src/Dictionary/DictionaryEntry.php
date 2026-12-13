<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Dictionary;

use Padosoft\PiiRedactor\Exceptions\DetectorException;

/**
 * One entry of an application-supplied dictionary.
 *
 * Two shapes:
 *
 * - **person** — `DictionaryEntry::person(id, firstName, lastName)`. The index
 *   matches "Nome Cognome", "Cognome Nome", and — subject to the single-token
 *   rules of {@see DictionaryOptions} — the bare surname or the bare first name.
 * - **term** — `DictionaryEntry::term(type, id, value)` for anything else
 *   (a site, a department, a company, an address-book label). Only the whole
 *   value (and its aliases) is matched.
 *
 * `$type` becomes the placeholder family (`persona` → `[persona-1]`), `$id` is
 * the host's opaque identifier handed back in the candidate list. `$meta` is a
 * free-form payload passed through untouched to the candidates (the package
 * never reads, logs, or stores it).
 */
final class DictionaryEntry
{
    /**
     * @param  list<string>  $aliases
     * @param  array<string, mixed>  $meta
     */
    private function __construct(
        public readonly string $type,
        public readonly string|int $id,
        public readonly ?string $value,
        public readonly ?string $firstName,
        public readonly ?string $lastName,
        public readonly array $aliases,
        public readonly array $meta,
    ) {
        if ($type === '') {
            throw new DetectorException('DictionaryEntry type must not be empty.');
        }
    }

    /**
     * @param  list<string>  $aliases  extra spellings (nickname, maiden name…), matched as whole phrases.
     * @param  array<string, mixed>  $meta
     */
    public static function person(
        string|int $id,
        string $firstName,
        string $lastName,
        string $type = 'persona',
        array $aliases = [],
        array $meta = [],
    ): self {
        return new self($type, $id, null, trim($firstName), trim($lastName), array_values($aliases), $meta);
    }

    /**
     * @param  list<string>  $aliases
     * @param  array<string, mixed>  $meta
     */
    public static function term(
        string $type,
        string|int $id,
        string $value,
        array $aliases = [],
        array $meta = [],
    ): self {
        return new self($type, $id, trim($value), null, null, array_values($aliases), $meta);
    }

    /**
     * Build from a plain array — handy for closures that return DB rows.
     *
     * Accepted keys: `type`, `id`, and either `value` or `first_name` /
     * `last_name` (aliases: `nome` / `cognome`), plus optional `aliases`, `meta`.
     *
     * @param  array<string, mixed>  $row
     */
    public static function fromArray(array $row): self
    {
        $type = isset($row['type']) && is_string($row['type']) ? $row['type'] : '';
        $id = $row['id'] ?? null;
        if (! is_string($id) && ! is_int($id)) {
            throw new DetectorException('DictionaryEntry::fromArray() requires a string|int `id`.');
        }
        /** @var list<string> $aliases */
        $aliases = isset($row['aliases']) && is_array($row['aliases']) ? array_values(array_filter($row['aliases'], 'is_string')) : [];
        /** @var array<string, mixed> $meta */
        $meta = isset($row['meta']) && is_array($row['meta']) ? $row['meta'] : [];

        $first = $row['first_name'] ?? $row['nome'] ?? null;
        $last = $row['last_name'] ?? $row['cognome'] ?? null;
        if (is_string($first) || is_string($last)) {
            return self::person($id, is_string($first) ? $first : '', is_string($last) ? $last : '', $type !== '' ? $type : 'persona', $aliases, $meta);
        }

        $value = $row['value'] ?? null;
        if (! is_string($value)) {
            throw new DetectorException('DictionaryEntry::fromArray() requires `value` or `first_name`/`last_name`.');
        }

        return self::term($type, $id, $value, $aliases, $meta);
    }

    public function isPerson(): bool
    {
        return $this->value === null;
    }
}
