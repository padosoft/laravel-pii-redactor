<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Tests\Unit\Robustness;

use Padosoft\PiiRedactor\Detectors\DictionaryDetector;
use Padosoft\PiiRedactor\Detectors\EmailDetector;
use Padosoft\PiiRedactor\Detectors\PhoneItalianDetector;
use Padosoft\PiiRedactor\Dictionary\DictionaryEntry;
use Padosoft\PiiRedactor\Dictionary\DictionaryIndex;
use Padosoft\PiiRedactor\RedactorEngine;
use Padosoft\PiiRedactor\Strategies\MaskStrategy;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * v2.0 budget: a typical chat message (~300 chars) against a 2,000-entry
 * dictionary must be scanned in < 1 ms. Excluded from CI (`perf` group),
 * see benchmarks/DictionaryBenchmark.php for the full matrix.
 */
#[Group('perf')]
final class DictionaryPerfTest extends TestCase
{
    public function test_typical_message_with_two_thousand_entries_is_under_one_millisecond(): void
    {
        $entries = [];
        for ($i = 1; $i <= 2000; $i++) {
            $entries[] = DictionaryEntry::person($i, 'Nome'.base_convert((string) ($i % 97), 10, 36), 'Cognome'.base_convert((string) $i, 10, 36));
        }
        $entries[] = DictionaryEntry::person(9001, 'Mario', 'Rossi');
        $detector = new DictionaryDetector(DictionaryIndex::build($entries));
        $engine = (new RedactorEngine(new MaskStrategy))
            ->withDetector($detector)
            ->withDetector(new EmailDetector)
            ->withDetector(new PhoneItalianDetector);

        $text = str_pad('Domani Mario Rossi copre il turno delle 08.30, ferie dal 12/03/2026, chiama il 333 123 4567 o scrivi a mario@example.it. ', 300, 'Lorem ipsum dolor sit amet. ');

        for ($i = 0; $i < 20; $i++) {
            $engine->redactWithPlaceholders($text);
        }
        $times = [];
        for ($i = 0; $i < 200; $i++) {
            $s = hrtime(true);
            $engine->redactWithPlaceholders($text);
            $times[] = (hrtime(true) - $s) / 1e6;
        }
        sort($times);
        $median = $times[100];

        $this->assertLessThan(1.0, $median, sprintf('median %.3f ms', $median));
    }
}
