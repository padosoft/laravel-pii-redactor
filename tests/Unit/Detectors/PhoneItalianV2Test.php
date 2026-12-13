<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Tests\Unit\Detectors;

use Padosoft\PiiRedactor\Detectors\Detection;
use Padosoft\PiiRedactor\Detectors\PhoneItalianDetector;
use Padosoft\PiiRedactor\Detectors\Support\NumericContextGuard;
use Padosoft\PiiRedactor\Exceptions\DetectorException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * v2.0: 3-3-4 grouping and the date / time / amount / badge / CAP guard.
 */
final class PhoneItalianV2Test extends TestCase
{
    /**
     * @return list<string>
     */
    private function values(string $text, ?PhoneItalianDetector $d = null): array
    {
        return array_map(static fn (Detection $x): string => $x->value, ($d ?? new PhoneItalianDetector)->detect($text));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function phones(): array
    {
        return [
            '3-3-4 dettato' => ['chiamami al 333 123 4567 dopo pranzo', '333 123 4567'],
            '3-3-4 con prefisso' => ['cell. +39 333 123 4567', '+39 333 123 4567'],
            '3-3-4 con 0039' => ['0039 333 123 4567', '0039 333 123 4567'],
            '3-3-4 con punti' => ['333.123.4567', '333.123.4567'],
            '3-3-4 con trattini' => ['333-123-4567', '333-123-4567'],
            '3-3-3 vecchio' => ['tel 347 123 456', '347 123 456'],
            '3-7 classico' => ['tel 333 1234567', '333 1234567'],
            'tutto attaccato' => ['tel 3331234567', '3331234567'],
            '3-2-2-3' => ['tel 333 12 34 567', '333 12 34 567'],
            'fisso Firenze 3-3-4' => ['ufficio 055 123 4567', '055 123 4567'],
            'fisso Milano 2-4-4' => ['ufficio 02 1234 5678', '02 1234 5678'],
            'fisso a coppie con punti' => ['tel 055.12.34.567', '055.12.34.567'],
            'fisso con prefisso' => ['+39 06 1234 5678', '+39 06 1234 5678'],
        ];
    }

    #[DataProvider('phones')]
    public function test_detects_italian_phone_formats(string $text, string $expected): void
    {
        $this->assertSame([$expected], $this->values($text));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notPhones(): array
    {
        return [
            'date slash' => ['ferie dal 12/03/2026 al 15/03/2026'],
            'date spazi' => ['ferie dal 01 02 2026 al 03 02 2026'],
            'date punti' => ['assunto il 01.02.2026'],
            'date trattini' => ['dal 01-02-2026 al 12-03-2026'],
            'date anno corto' => ['dal 01 02 26 al 03 02 26'],
            'date ISO' => ['dal 2026-03-12 al 2026-03-15'],
            'date ISO spazi' => ['dal 2026 03 12'],
            'data e ora a gruppi' => ['turno 01 02 2026 08 30'],
            'date più orari' => ['turno 01/02/2026 08:30-17:30, poi 02 02 2026 09.00'],
            'badge con zeri' => ['badge 004512398'],
            'badge che sembra un fisso' => ['badge 0551234567'],
            'matricola che sembra un cellulare' => ['matricola n. 3331234567'],
            'protocollo' => ['protocollo 0612345678'],
            'importo euro prima' => ['rimborso di € 333.123.456'],
            'importo euro dopo' => ['totale 333.123.456,00 euro'],
            'CAP' => ['CAP 00184 Roma'],
            'CAP isolato' => ['50122 Firenze'],
            'orario' => ['dalle 08.30 alle 17.45'],
            'IBAN' => ['IT60 X054 2811 1010 0000 0123 456'],
            'numero corto' => ['stanza 333'],
            // «06.12.34» is also a valid date (6 Dec 1934): ambiguity resolves in favour of the date.
            'ambiguo data prima di tutto' => ['tel 06.12.34.567'],
        ];
    }

    #[DataProvider('notPhones')]
    public function test_does_not_steal_dates_badges_amounts(string $text): void
    {
        $this->assertSame([], $this->values($text));
    }

    public function test_phone_next_to_a_date_keeps_both(): void
    {
        $this->assertSame(['333 123 4567'], $this->values('Il 01 02 2026 chiamami al 333 123 4567, entro il 03/02/2026.'));
    }

    public function test_two_phones_separated_only_by_spaces_are_both_found(): void
    {
        $this->assertSame(['02 12345678', '06 87654321'], $this->values('02 12345678 06 87654321'));
        $this->assertSame(['333 123 4567', '055 1234567'], $this->values('333 123 4567 055 1234567'));
    }

    public function test_over_long_digit_run_is_trimmed_to_the_phone(): void
    {
        $this->assertSame(['055 1234567'], $this->values('055 1234567 12345678'));
    }

    public function test_guard_can_be_switched_off_and_extended(): void
    {
        $noDates = new PhoneItalianDetector(new NumericContextGuard(dates: false));
        // date + hour without separators: 10+ digits in a row of groups.
        $this->assertSame([], $this->values('turno 01 02 2026 08 30'));
        $this->assertSame(['01 02 2026 08'], $this->values('turno 01 02 2026 08 30', $noDates));

        $custom = new PhoneItalianDetector(new NumericContextGuard(keywords: ['tessera sanitaria'], patterns: ['/\bID-\d+/']));
        $this->assertSame([], $this->values('tessera sanitaria 3331234567', $custom));
        $this->assertSame([], $this->values('ID-3331234567', $custom));
        $this->assertSame(['3331234567'], $this->values('badge 3331234567', $custom), 'keywords list replaced');
    }

    public function test_invalid_exclusion_pattern_is_rejected(): void
    {
        $this->expectException(DetectorException::class);
        new NumericContextGuard(patterns: ['/(unclosed/']);
    }
}
