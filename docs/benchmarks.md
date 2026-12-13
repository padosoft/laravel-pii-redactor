# Benchmarks — v2.0 dictionary + numbered placeholders

Script: [`benchmarks/DictionaryBenchmark.php`](../benchmarks/DictionaryBenchmark.php) (not shipped in the dist
tarball). Deterministic synthetic data (seed 42).

```bash
composer install
php benchmarks/DictionaryBenchmark.php 500   # iterations per cell (default 300)
```

## Setup

- **Dictionaries**: 100 / 2,000 / 20,000 entries — 90% people (Italian first names × surnames, homonyms
  in the first 400 entries, unique surnames after that, like a real registry), 10% sites / departments.
- **Messages**: ~300 and ~3,000 characters of Italian chat with full names, a bare surname, an e-mail,
  a 3-3-4 mobile number, dates (`12/03/2026`) and times (`08.30`, `14:00`).
- **Dictionary scan**: `DictionaryDetector::detect()` alone, with a prebuilt `DictionaryIndex`.
- **Full pipeline**: `RedactorEngine::redactWithPlaceholders()` with IBAN, e-mail, credit card,
  codice fiscale, partita IVA, `phone_it` (with the date guard), `address_it` **and** the dictionary.
- Median and p95 over N iterations after 20 warm-up runs, `hrtime()`.

## Results (PHP 8.5.13, Apple M-series, macOS arm64, 500 iterations)

| Entries | Index build (once) | Text | Dictionary scan (median / p95) | Full pipeline (median / p95) |
|---:|---:|---:|---:|---:|
| 100 | 0.7 ms | 300 chars | 0.020 / 0.022 ms | 0.065 / 0.073 ms |
| 100 | 0.7 ms | 3,000 chars | 0.164 / 0.168 ms | 0.609 / 0.626 ms |
| 2,000 | 4.0 ms | 300 chars | 0.034 / 0.034 ms | 0.090 / 0.093 ms |
| 2,000 | 4.0 ms | 3,000 chars | 0.304 / 0.318 ms | 0.815 / 0.870 ms |
| 20,000 | 44.0 ms | 300 chars | 0.034 / 0.035 ms | 0.091 / 0.095 ms |
| 20,000 | 44.0 ms | 3,000 chars | 0.308 / 0.325 ms | 0.813 / 0.852 ms |

Target «< 1 ms per typical message with 2,000 entries»: **met** (0.09 ms full pipeline for 300 chars,
0.82 ms even for 3,000 chars).

## Reading the numbers

- The scan is O(tokens × longest phrase) hash look-ups: it does **not** grow with the dictionary
  (2,000 and 20,000 entries cost the same).
- The only cost that grows with the dictionary is the **index build** (linear: ~2.2 µs per entry).
  Build it once per request, or once per tenant per worker process, and pass the `DictionaryIndex`
  to every `DictionaryDetector` (`new DictionaryDetector($index)`).
- Most of the full-pipeline time on long texts is the regex detectors (address and phone), not the
  dictionary.
- CI does not run timing assertions (shared runners are noisy). The budget is pinned locally by
  `tests/Unit/Robustness/DictionaryPerfTest.php` (`vendor/bin/phpunit --group perf`).
