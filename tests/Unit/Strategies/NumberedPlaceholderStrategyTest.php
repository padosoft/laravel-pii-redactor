<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Tests\Unit\Strategies;

use Padosoft\PiiRedactor\Detectors\Detection;
use Padosoft\PiiRedactor\Dictionary\DictionaryCandidate;
use Padosoft\PiiRedactor\Exceptions\StrategyException;
use Padosoft\PiiRedactor\Placeholders\PlaceholderMap;
use Padosoft\PiiRedactor\Strategies\NumberedPlaceholderStrategy;
use PHPUnit\Framework\TestCase;

final class NumberedPlaceholderStrategyTest extends TestCase
{
    private function person(int ...$ids): Detection
    {
        $candidates = array_map(static fn (int $id): DictionaryCandidate => new DictionaryCandidate('persona', $id, DictionaryCandidate::MATCH_FULL), $ids);

        return new Detection('dictionary', 'x', 0, 1, 'persona', $candidates);
    }

    public function test_numbers_per_prefix_and_reuses_same_identity(): void
    {
        $s = new NumberedPlaceholderStrategy;

        $this->assertSame('[persona-1]', $s->applyDetection($this->person(1)));
        $this->assertSame('[persona-2]', $s->applyDetection($this->person(2)));
        $this->assertSame('[persona-1]', $s->applyDetection($this->person(1)));
        $this->assertSame('[persona-3]', $s->applyDetection($this->person(2, 1)), 'a candidate SET is its own identity');
        $this->assertSame('[persona-3]', $s->applyDetection($this->person(1, 2)), 'candidate order does not matter');
        $this->assertSame('[email-1]', $s->apply('a@b.it', 'email'));
        $this->assertSame('[email-1]', $s->apply(' A@B.IT ', 'email'));
        $this->assertSame('[codice-fiscale-1]', $s->apply('RSSMRA85T10A562S', 'codice_fiscale'));
        $this->assertSame('[custom-rule-1]', $s->apply('X', 'custom_rule'));
        $this->assertSame('numbered', $s->name());
    }

    public function test_seeded_map_continues_numbering(): void
    {
        $first = new NumberedPlaceholderStrategy;
        $first->applyDetection($this->person(7));
        $first->apply('333 1234567', 'phone_it');

        $map = PlaceholderMap::fromArray($first->map()->toArray());
        $next = new NumberedPlaceholderStrategy($map);

        $this->assertSame('[persona-1]', $next->applyDetection($this->person(7)));
        $this->assertSame('[telefono-1]', $next->apply('3331234567', 'phone_it'));
        $this->assertSame('[persona-2]', $next->applyDetection($this->person(8)));
        $this->assertSame('[telefono-2]', $next->apply('3471234567', 'phone_it'));
    }

    public function test_map_round_trip_keeps_candidates_and_meta(): void
    {
        $s = new NumberedPlaceholderStrategy;
        $s->applyDetection(new Detection('dictionary', 'Prato', 0, 5, 'sede', [
            new DictionaryCandidate('sede', 9, DictionaryCandidate::MATCH_FULL, ['azienda' => 2]),
            new DictionaryCandidate('persona', 'p-7', DictionaryCandidate::MATCH_LAST_NAME),
        ]));
        $array = $s->map()->toArray();
        $restored = PlaceholderMap::fromArray($array);

        $this->assertSame($array, $restored->toArray());
        $this->assertSame(1, $array['version']);
        $candidates = $restored->candidates('[sede-1]');
        $this->assertSame(['azienda' => 2], $candidates[0]->meta);
        $this->assertSame('p-7', $candidates[1]->id);
        $this->assertSame(DictionaryCandidate::MATCH_LAST_NAME, $candidates[1]->match);
    }

    public function test_two_sessions_do_not_share_fingerprints(): void
    {
        $a = new NumberedPlaceholderStrategy;
        $b = new NumberedPlaceholderStrategy;
        $a->apply('mario@acme.it', 'email');
        $b->apply('mario@acme.it', 'email');

        $this->assertNotSame($a->map()->get('[email-1]')?->key, $b->map()->get('[email-1]')?->key);
    }

    public function test_empty_array_starts_a_new_session(): void
    {
        $this->assertTrue(PlaceholderMap::fromArray([])->isEmpty());
    }

    public function test_invalid_format_is_rejected(): void
    {
        $this->expectException(StrategyException::class);
        new NumberedPlaceholderStrategy(format: '[%d-%s]');
    }

    public function test_invalid_prefix_is_rejected(): void
    {
        $this->expectException(StrategyException::class);
        new NumberedPlaceholderStrategy(prefixes: ['persona' => 'per sona']);
    }
}
