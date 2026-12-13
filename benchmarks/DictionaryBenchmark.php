<?php

declare(strict_types=1);

/*
 * Dictionary + placeholder benchmark (v2.0).
 *
 *   php benchmarks/DictionaryBenchmark.php            # default 300 iterations
 *   php benchmarks/DictionaryBenchmark.php 1000       # more iterations
 *
 * Synthetic, deterministic data (seeded): dictionaries of 100 / 2,000 /
 * 20,000 entries (90% people, 10% sites/departments), Italian chat
 * messages of ~300 and ~3,000 characters with names, an e-mail, a phone,
 * dates and times. Prints a Markdown table (median and p95 per message).
 */

use Padosoft\PiiRedactor\Detectors\AddressItalianDetector;
use Padosoft\PiiRedactor\Detectors\CodiceFiscaleDetector;
use Padosoft\PiiRedactor\Detectors\CreditCardDetector;
use Padosoft\PiiRedactor\Detectors\DictionaryDetector;
use Padosoft\PiiRedactor\Detectors\EmailDetector;
use Padosoft\PiiRedactor\Detectors\IbanDetector;
use Padosoft\PiiRedactor\Detectors\PartitaIvaDetector;
use Padosoft\PiiRedactor\Detectors\PhoneItalianDetector;
use Padosoft\PiiRedactor\Dictionary\DictionaryEntry;
use Padosoft\PiiRedactor\Dictionary\DictionaryIndex;
use Padosoft\PiiRedactor\RedactorEngine;
use Padosoft\PiiRedactor\Strategies\MaskStrategy;

require __DIR__.'/../vendor/autoload.php';

$iterations = max(10, (int) ($argv[1] ?? 300));

const FIRST = ['Mario', 'Luca', 'Giulia', 'Francesca', 'Marco', 'Alessandro', 'Sara', 'Chiara', 'Paolo', 'Elena', 'Andrea', 'Federica', 'Matteo', 'Valentina', 'Davide', 'Martina', 'Simone', 'Silvia', 'Stefano', 'Laura', 'Niccolò', 'Ilaria', 'Lorenzo', 'Anna', 'Gabriele', 'Beatrice', 'Riccardo', 'Elisa', 'Tommaso', 'Giorgia'];
const LAST = ['Rossi', 'Russo', 'Ferrari', 'Esposito', 'Bianchi', 'Romano', 'Colombo', 'Ricci', 'Marino', 'Greco', 'Bruno', 'Gallo', 'Conti', 'De Luca', 'Mancini', 'Costa', 'Giordano', 'Rizzo', 'Lombardi', 'Moretti', 'Barbieri', 'Fontana', 'Santoro', 'Mariani', 'Rinaldi', 'Caruso', 'Ferrara', 'Galli', 'Martini', 'Leone', "D'Angelo", 'Longo', 'Gentile', 'Martinelli', 'Vitale', 'Lombardo', 'Serra', 'Coppola', 'De Santis', 'Marchetti'];

/**
 * @return list<DictionaryEntry>
 */
function dictionary(int $size): array
{
    mt_srand(42);
    $out = [];
    for ($i = 1; $i <= $size; $i++) {
        if ($i % 10 === 0) {
            $out[] = DictionaryEntry::term($i % 20 === 0 ? 'sede' : 'reparto', $i, 'Sede '.LAST[mt_rand(0, count(LAST) - 1)].' '.$i);

            continue;
        }
        // unique surnames beyond the common list, like a real registry
        $last = $i <= 400 ? LAST[mt_rand(0, count(LAST) - 1)] : LAST[mt_rand(0, count(LAST) - 1)].'ini'.base_convert((string) $i, 10, 36);
        $out[] = DictionaryEntry::person($i, FIRST[mt_rand(0, count(FIRST) - 1)], $last);
    }

    return $out;
}

function message(int $chars): string
{
    $base = 'Ciao, domani Mario Rossi e Giulia Bianchi coprono il turno delle 08.30 a Sede Conti 20. '
        .'Ferie di De Luca dal 12/03/2026 al 15/03/2026, scrivile a giulia.bianchi@example.it o chiama il 333 123 4567. '
        .'Lunedì riunione alle 14:00 con Rossi e il responsabile del reparto. ';
    $out = '';
    while (strlen($out) < $chars) {
        $out .= $base;
    }

    return substr($out, 0, $chars);
}

/**
 * @param  callable(): mixed  $fn
 * @return array{0: float, 1: float} [median ms, p95 ms]
 */
function measure(callable $fn, int $iterations): array
{
    for ($i = 0; $i < 20; $i++) {
        $fn(); // warm-up
    }
    $t = [];
    for ($i = 0; $i < $iterations; $i++) {
        $s = hrtime(true);
        $fn();
        $t[] = (hrtime(true) - $s) / 1e6;
    }
    sort($t);

    return [$t[intdiv(count($t), 2)], $t[(int) floor(count($t) * 0.95)]];
}

$patternEngine = new RedactorEngine(new MaskStrategy);
foreach ([new IbanDetector, new EmailDetector, new CreditCardDetector, new CodiceFiscaleDetector, new PartitaIvaDetector, new PhoneItalianDetector, new AddressItalianDetector] as $d) {
    $patternEngine->register($d);
}

printf("PHP %s, %d iterations per cell, %s\n\n", PHP_VERSION, $iterations, php_uname('s').' '.php_uname('m'));
echo "| Entries | Index build | Text | Dictionary scan (median / p95) | Full redactWithPlaceholders, all detectors (median / p95) |\n";
echo "|---:|---:|---:|---:|---:|\n";

foreach ([100, 2000, 20000] as $size) {
    $entries = dictionary($size);
    $s = hrtime(true);
    $index = DictionaryIndex::build($entries);
    $build = (hrtime(true) - $s) / 1e6;
    $detector = new DictionaryDetector($index);
    $engine = $patternEngine->withDetector($detector);

    foreach ([300, 3000] as $chars) {
        $text = message($chars);
        [$dMed, $dP95] = measure(static fn () => $detector->detect($text), $iterations);
        [$fMed, $fP95] = measure(static fn () => $engine->redactWithPlaceholders($text), $iterations);
        printf(
            "| %s | %.1f ms | %s chars | %.3f / %.3f ms | %.3f / %.3f ms |\n",
            number_format($size), $build, number_format($chars), $dMed, $dP95, $fMed, $fP95,
        );
    }
}
