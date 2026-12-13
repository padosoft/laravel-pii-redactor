<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Tests\Unit\Detectors;

use Padosoft\PiiRedactor\Detectors\AddressItalianDetector;
use Padosoft\PiiRedactor\Detectors\Detection;
use PHPUnit\Framework\TestCase;

/**
 * v2.0: confidence score + configurable threshold (default 0.5 = civic
 * number required).
 */
final class AddressItalianConfidenceTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function values(string $text, float $min = AddressItalianDetector::DEFAULT_MIN_CONFIDENCE): array
    {
        return array_map(static fn (Detection $d): string => $d->value, (new AddressItalianDetector($min))->detect($text));
    }

    public function test_prose_without_civic_number_is_not_an_address_by_default(): void
    {
        $this->assertSame([], $this->values('Ci vediamo in piazza della Signoria alle 14.'));
        $this->assertSame([], $this->values('Il corteo passa da Piazza del Duomo e Corso Italia.'));
        $this->assertSame([], $this->values('Domani in Via Crucis Sabato.'));
    }

    public function test_addresses_with_civic_number_are_detected_by_default(): void
    {
        $this->assertSame(['via Roma 12'], $this->values('abito in via Roma 12, Firenze'));
        $this->assertSame(['Piazza della Signoria 1'], $this->values('ufficio in Piazza della Signoria 1'));
        $this->assertSame(['Via Roma 12 - 50100 Firenze'], $this->values('Via Roma 12 - 50100 Firenze'));
        $this->assertSame(['Loc. Castelnuovo'], $this->values('Casa in Loc. Castelnuovo.'), 'address-only form');
    }

    public function test_scores(): void
    {
        $score = static fn (string $t): float => (new AddressItalianDetector(0.0))->detect($t)[0]->confidence;

        $this->assertSame(0.3, $score('in piazza della Signoria alle 14'));
        $this->assertSame(0.4, $score('in Piazza della Signoria alle 14'));
        $this->assertSame(0.6, $score('in V.le Mazzini'));
        $this->assertSame(0.7, $score('in via Roma 12'));
        $this->assertSame(0.8, $score('in Via Roma 12'));
        $this->assertSame(1.0, $score('in Via Roma 12 - 50100 Firenze'));
    }

    public function test_threshold_is_configurable(): void
    {
        $this->assertSame(['piazza della Signoria'], $this->values('in piazza della Signoria alle 14', 0.0));
        $this->assertSame([], $this->values('in Via Roma 12', 0.9));
        $this->assertSame(['Via Roma 12 - 50100 Firenze'], $this->values('in Via Roma 12 - 50100 Firenze', 0.9));
    }
}
