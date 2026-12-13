<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Strategies;

use Padosoft\PiiRedactor\Detectors\Detection;
use Padosoft\PiiRedactor\Dictionary\DictionaryCandidate;
use Padosoft\PiiRedactor\Exceptions\StrategyException;
use Padosoft\PiiRedactor\Placeholders\PlaceholderEntry;
use Padosoft\PiiRedactor\Placeholders\PlaceholderMap;

/**
 * Numbered placeholders stable within a session: `[persona-1]`, `[sede-2]`,
 * `[email-1]`, `[telefono-1]`.
 *
 * STATEFUL by design: the instance accumulates the session map while it
 * redacts. Build one instance per conversation turn (seeded with the map of
 * the previous turn) and read the updated map back with map(). Never bind it
 * as a container singleton. The map is returned, never persisted.
 *
 * Identity (when two matches share the same placeholder):
 *  - dictionary matches: same type + same candidate set;
 *  - pattern matches: same type + same normalised value (HMAC fingerprint
 *    with the map's secret — the value itself is not stored unless
 *    `includeOriginals` is true).
 *
 * Prefixes are configurable per type; an unknown type uses its own name
 * with `_` turned into `-` (`codice_fiscale` → `codice-fiscale`).
 */
final class NumberedPlaceholderStrategy implements DetectionAwareStrategy
{
    public const DEFAULT_FORMAT = '[%s-%d]';

    public const DEFAULT_PREFIXES = [
        'email' => 'email',
        'phone_it' => 'telefono',
        'phone_de' => 'telefono',
        'phone_es' => 'telefono',
        'iban' => 'iban',
        'credit_card' => 'carta',
        'codice_fiscale' => 'codice-fiscale',
        'p_iva' => 'partita-iva',
        'address_it' => 'indirizzo',
        'address_de' => 'indirizzo',
        'address_es' => 'indirizzo',
        'persona' => 'persona',
    ];

    /** @var array<string, PlaceholderEntry> */
    private array $entries;

    /** @var array<string, string> key → placeholder */
    private array $byKey = [];

    /** @var array<string, int> prefix → last number */
    private array $counters = [];

    private readonly string $secret;

    /** @var array<string, string> */
    private readonly array $prefixes;

    /**
     * @param  array<string, string>  $prefixes  type → prefix, merged over DEFAULT_PREFIXES.
     */
    public function __construct(
        ?PlaceholderMap $map = null,
        array $prefixes = [],
        private readonly string $format = self::DEFAULT_FORMAT,
        private readonly bool $includeOriginals = false,
    ) {
        if (substr_count($format, '%s') !== 1 || substr_count($format, '%d') !== 1 || strpos($format, '%s') > strpos($format, '%d')) {
            throw new StrategyException(sprintf(
                'Invalid placeholder format [%s]: it must contain exactly one %%s (prefix) followed by one %%d (number).',
                $format,
            ));
        }
        foreach ($prefixes as $type => $prefix) {
            if (! is_string($prefix) || $prefix === '' || preg_match('/[\[\]\s]/', $prefix) === 1) {
                throw new StrategyException(sprintf('Invalid placeholder prefix for type [%s].', (string) $type));
            }
        }
        $this->prefixes = array_merge(self::DEFAULT_PREFIXES, $prefixes);

        $map ??= PlaceholderMap::empty();
        $this->secret = $map->secret();
        $this->entries = $map->all();
        foreach ($this->entries as $placeholder => $entry) {
            $this->byKey[$entry->key] = $placeholder;
            $this->counters[$entry->prefix] = max($this->counters[$entry->prefix] ?? 0, $entry->number);
        }
    }

    public function name(): string
    {
        return 'numbered';
    }

    public function apply(string $original, string $detectorName): string
    {
        return $this->applyDetection(new Detection($detectorName, $original, 0, strlen($original)));
    }

    public function applyDetection(Detection $detection): string
    {
        $type = $detection->type();
        $key = $this->keyFor($detection, $type);
        if (isset($this->byKey[$key])) {
            return $this->byKey[$key];
        }

        $prefix = $this->prefixFor($type);
        $number = ($this->counters[$prefix] ?? 0) + 1;
        $placeholder = sprintf($this->format, $prefix, $number);
        while (isset($this->entries[$placeholder])) { // defensive: hand-edited maps
            $number++;
            $placeholder = sprintf($this->format, $prefix, $number);
        }
        $this->counters[$prefix] = $number;

        $this->entries[$placeholder] = new PlaceholderEntry(
            placeholder: $placeholder,
            type: $type,
            prefix: $prefix,
            number: $number,
            detector: $detection->detector,
            key: $key,
            candidates: $detection->candidates,
            original: $this->includeOriginals ? $detection->value : null,
        );
        $this->byKey[$key] = $placeholder;

        return $placeholder;
    }

    /**
     * A new, EMPTY session with the same prefixes / format / originals
     * setting. The engine uses it so a numbered DEFAULT strategy held by a
     * long-lived singleton (Octane, queue workers) never carries counters,
     * fingerprints, candidates or originals from one call to the next.
     */
    public function fresh(): self
    {
        return new self(null, $this->prefixes, $this->format, $this->includeOriginals);
    }

    /**
     * Snapshot of the session map (previous entries + the new ones).
     */
    public function map(): PlaceholderMap
    {
        return new PlaceholderMap($this->entries, $this->secret);
    }

    public function prefixFor(string $type): string
    {
        return $this->prefixes[$type] ?? str_replace('_', '-', $type);
    }

    private function keyFor(Detection $d, string $type): string
    {
        if ($d->candidates !== []) {
            $ids = array_map(static fn (DictionaryCandidate $c): string => $c->type.'#'.$c->id, $d->candidates);
            sort($ids, SORT_STRING);

            return 'c:'.$type.':'.implode('|', $ids);
        }

        $value = trim($d->value);
        $norm = str_contains($value, '@')
            ? mb_strtolower($value, 'UTF-8')
            : mb_strtolower((string) preg_replace('/[\s\-\/().]+/u', '', $value), 'UTF-8');

        return 'v:'.$type.':'.substr(hash_hmac('sha256', $norm, $this->secret), 0, 32);
    }
}
