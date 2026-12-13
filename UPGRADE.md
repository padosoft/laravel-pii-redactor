# Upgrading from v1.x to v2.0

`padosoft/laravel-pii-redactor` 2.0 keeps the **same package name** and the
same public entry points (`Pii::redact()`, `Pii::scan()`, `RedactorEngine`,
`Detector`, `RedactionStrategy`, packs, token stores, NER, YAML rules). The
major version exists because the Italian pack now redacts **differently**
by default, and because one strategy contract detail changed.

```diff
  "require": {
-     "padosoft/laravel-pii-redactor": "^1.5"
+     "padosoft/laravel-pii-redactor": "^2.0"
  }
```

No migration, no new table. If you published the config, copy the new
`phone_it`, `address_it`, `dictionary` and `placeholders` blocks from
`config/pii-redactor.php` (missing keys fall back to the defaults below).

---

## Breaking changes

### 1. `address_it` needs a civic number by default

Every Italian address match now has a confidence score and matches below
`pii-redactor.address_it.min_confidence` (default **0.5**) are dropped.

| Match | Score | v1 | v2 default |
|---|---:|---|---|
| `piazza della Signoria` (street + name, lower-case type) | 0.3 | redacted | **kept** |
| `Piazza della Signoria` (capitalised type) | 0.4 | redacted | **kept** |
| `V.le Mazzini`, `Loc. Castelnuovo` (address-only forms) | 0.6 | redacted | redacted |
| `via Roma 12` | 0.7 | redacted | redacted |
| `Via Roma 12` | 0.8 | redacted | redacted |
| `Via Roma 12 - 50100 Firenze` | 1.0 | redacted | redacted |

**Restore v1:** `PII_REDACTOR_ADDRESS_MIN_CONFIDENCE=0` (or
`'address_it' => ['min_confidence' => 0.0]`), or
`new AddressItalianDetector(minConfidence: 0.0)` when you build it yourself.
`Detection::$confidence` exposes the score.

### 2. `phone_it` finds more numbers — and never dates

- **New formats:** `333 123 4567` (3-3-4), `333 123 456`, `333 12 34 567`,
  `055 123 4567`, `02 1234 5678`, with or without `+39` / `0039`.
- **Never a phone:** dates (`12/03/2026`, `01 02 2026`, `12-03-2026`,
  `01.02.2026`, `2026-03-12`, two-digit years), times (`08.30`, `17:45`),
  amounts (`€ 1.250,00`, `300 euro`), `CAP 50100`, and numbers introduced by
  a keyword (`badge`, `matricola`, `protocollo`, `pratica`, `tessera`…).
- Landlines can no longer start with `00` (`badge 004512398` is not a phone).
- A number glued to letters (`X0551234567`, `0551234567abc`) is no longer
  matched.
- An over-long run of digit groups is trimmed from the right to the longest
  valid phone instead of being dropped entirely.

Tune it in `config('pii-redactor.phone_it')`: `exclude_dates`,
`exclude_times`, `exclude_amounts`, `exclude_postal_codes`,
`exclude_keywords` (replaces the list), `extra_exclude_keywords`,
`exclude_patterns` (your badge regex). Programmatic:
`new PhoneItalianDetector(new NumericContextGuard(...))`.

### 3. Custom strategies: replacements are computed left-to-right

`RedactorEngine::redact()` used to call `RedactionStrategy::apply()` from the
last match to the first. It now computes every replacement in **reading
order** and then applies them right-to-left. Pure strategies (all the
bundled ones) are unaffected; a custom *stateful* strategy that numbered or
counted matches will now see them in text order — which is what you wanted.

Strategies may additionally implement the new
`Strategies\DetectionAwareStrategy::applyDetection(Detection $d)` to receive
the whole detection (entity type, dictionary candidates).

### 4. `RedactionStrategyFactory::names()` lists `numbered`

`['mask', 'hash', 'tokenise', 'drop', 'numbered']`. If you validate a
strategy name against a hard-coded list (admin UI, API), add it.
`make('numbered')` returns a **fresh** stateful strategy every time.

### 5. Smaller signature additions (backward compatible)

- `Detection` gained optional constructor arguments `entityType`,
  `candidates`, `confidence` and the `type()` method. Existing
  `new Detection($detector, $value, $offset, $length)` calls keep working.
- `ItalyPack` gained optional constructor arguments
  (`addressMinConfidence`, `phoneGuard`); the service provider binds it from
  config with `bindIf`, so a host binding wins.

---

## New in 2.0 (opt-in)

### Application dictionary

```php
$detector = new DictionaryDetector(
    fn () => Employee::query()->get()->map(fn ($e) => DictionaryEntry::person($e->id, $e->first_name, $e->last_name)),
    app(DictionaryOptions::class),
);
```

Sources: iterable, Closure (lazy, once), `DictionaryProvider`, or a
prebuilt `DictionaryIndex` (share it across requests of the same tenant).
Register it **per call**, never on the singleton in a multi-tenant host:

```php
Pii::withDetector($detector)->redactWithPlaceholders($text, $previousMap);
```

### Numbered placeholders and the session map

`Pii::redactWithPlaceholders(string $text, PlaceholderMap|array|null $map = null): RedactionResult`
returns `->text`, `->map` (`PlaceholderMap`, `toArray()` / `fromArray()`),
`->report`. The package never stores the map. Prefixes and format:
`config('pii-redactor.placeholders')` or `->withPlaceholderOptions()`.

> **Security — where the map lives.** The map contains the per-session HMAC `secret`. Whoever holds both the map and a guess can confirm low-entropy values (a phone number, an e-mail) by recomputing the fingerprint. Keep it server-side, in the conversation state. If your app stores it client-side (cookie, hidden field, browser storage, mobile app), **encrypt** it (e.g. Laravel `Crypt::encryptString()`), don't just sign it: a signature stops tampering but leaves the secret and the candidate ids readable. Treat a decrypted map as confidential as the conversation itself.

With `pii-redactor.strategy = numbered`, each `Pii::redact()` call starts an
isolated session; the container never shares the stateful strategy.

### Per-call detector sets

`withDetector()`, `withoutDetectors(...)`, `onlyDetectors(...)` return
clones — e.g. `Pii::onlyDetectors('email', 'iban', 'codice_fiscale', 'p_iva', 'phone_it', 'credit_card')`.

---

## Companion admin package

`padosoft/laravel-pii-redactor-admin` 1.x passes its test suite against 2.0
unchanged; it only needs its Composer constraint widened to accept `^2.0`.
