<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Placeholders;

use Padosoft\PiiRedactor\Dictionary\DictionaryCandidate;
use Padosoft\PiiRedactor\Exceptions\StrategyException;

/**
 * Immutable map `placeholder → PlaceholderEntry` produced by the numbered
 * placeholder strategy.
 *
 * The package NEVER persists it: it is returned to the caller, who decides
 * where it lives (typically the conversation state, next to the messages).
 * Pass it back on the next message of the same conversation to keep the
 * numbering stable: the same person / e-mail gets the same placeholder.
 *
 * `secret` is a random per-map key used to fingerprint pattern matches
 * (e-mail, phone…) so a repeated value maps to the same placeholder without
 * the map holding the value. Keep the map as confidential as the
 * conversation itself: low-entropy values (a phone number) can be
 * brute-forced from a fingerprint by whoever also holds the secret.
 *
 * Array shape (toArray / fromArray):
 *
 *     [
 *         'version' => 1,
 *         'secret'  => '32 hex chars',
 *         'entries' => [
 *             '[persona-1]' => [
 *                 'type' => 'persona', 'prefix' => 'persona', 'number' => 1,
 *                 'detector' => 'dictionary', 'key' => 'c:persona:persona#12',
 *                 'candidates' => [['type' => 'persona', 'id' => 12, 'match' => 'full']],
 *             ],
 *             '[email-1]' => [
 *                 'type' => 'email', 'prefix' => 'email', 'number' => 1,
 *                 'detector' => 'email', 'key' => 'v:email:…', 'candidates' => [],
 *             ],
 *         ],
 *     ]
 */
final class PlaceholderMap
{
    public const VERSION = 1;

    /**
     * @param  array<string, PlaceholderEntry>  $entries
     */
    public function __construct(
        private readonly array $entries,
        private readonly string $secret,
    ) {
        if ($secret === '') {
            throw new StrategyException('PlaceholderMap secret must not be empty.');
        }
    }

    public static function empty(): self
    {
        return new self([], bin2hex(random_bytes(16)));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        if ($data === []) {
            return self::empty();
        }
        $secret = is_string($data['secret'] ?? null) && $data['secret'] !== '' ? $data['secret'] : bin2hex(random_bytes(16));
        $entries = [];
        foreach (is_array($data['entries'] ?? null) ? $data['entries'] : [] as $placeholder => $row) {
            if (is_string($placeholder) && is_array($row)) {
                $entries[$placeholder] = PlaceholderEntry::fromArray($placeholder, $row);
            }
        }

        return new self($entries, $secret);
    }

    /**
     * @return array{version: int, secret: string, entries: array<string, array<string, mixed>>}
     */
    public function toArray(): array
    {
        $entries = [];
        foreach ($this->entries as $placeholder => $entry) {
            $entries[$placeholder] = $entry->toArray();
        }

        return ['version' => self::VERSION, 'secret' => $this->secret, 'entries' => $entries];
    }

    public function secret(): string
    {
        return $this->secret;
    }

    /**
     * @return array<string, PlaceholderEntry>
     */
    public function all(): array
    {
        return $this->entries;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    public function isEmpty(): bool
    {
        return $this->entries === [];
    }

    public function has(string $placeholder): bool
    {
        return isset($this->entries[$placeholder]);
    }

    public function get(string $placeholder): ?PlaceholderEntry
    {
        return $this->entries[$placeholder] ?? null;
    }

    /**
     * @return list<DictionaryCandidate>
     */
    public function candidates(string $placeholder): array
    {
        return $this->entries[$placeholder]->candidates ?? [];
    }

    /**
     * The known placeholders that appear in $text (e.g. an AI answer), in
     * order of first appearance.
     *
     * @return list<string>
     */
    public function placeholdersIn(string $text): array
    {
        $found = [];
        foreach (array_keys($this->entries) as $placeholder) {
            $pos = strpos($text, $placeholder);
            if ($pos !== false) {
                $found[$placeholder] = $pos;
            }
        }
        asort($found);

        return array_keys($found);
    }
}
