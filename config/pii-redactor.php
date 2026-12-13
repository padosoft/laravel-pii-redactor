<?php

declare(strict_types=1);

use Padosoft\PiiRedactor\Detectors\CreditCardDetector;
use Padosoft\PiiRedactor\Detectors\EmailDetector;
use Padosoft\PiiRedactor\Detectors\IbanDetector;
use Padosoft\PiiRedactor\Ner\HuggingFaceNerDriver;
use Padosoft\PiiRedactor\Ner\SpaCyNerDriver;
use Padosoft\PiiRedactor\Ner\StubNerDriver;
use Padosoft\PiiRedactor\Packs\Italy\ItalyPack;

return [

    /*
    |--------------------------------------------------------------------------
    | Master switch
    |--------------------------------------------------------------------------
    |
    | When false the facade still resolves but redact() returns the input
    | unchanged. Useful for staging environments that need to disable
    | redaction temporarily without code changes.
    |
    */
    'enabled' => env('PII_REDACTOR_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Default redaction strategy
    |--------------------------------------------------------------------------
    |
    | One of: 'mask', 'hash', 'tokenise', 'drop', 'numbered'. The default
    | strategy is applied when callers do not pass an override to
    | Pii::redact(). For numbered placeholders WITH the session map, call
    | Pii::redactWithPlaceholders() instead (see 'placeholders' below).
    |
    */
    'strategy' => env('PII_REDACTOR_STRATEGY', 'mask'),

    /*
    |--------------------------------------------------------------------------
    | Pseudonymisation salt
    |--------------------------------------------------------------------------
    |
    | REQUIRED when strategy is 'hash' or 'tokenise'. A non-empty value
    | seeds the deterministic pseudonymisation so cross-record joins on
    | redacted output remain possible without leaking the original PII.
    | Treat this value like an APP_KEY: rotate it carefully — every previous
    | hash / token will become unjoinable after rotation.
    |
    */
    'salt' => env('PII_REDACTOR_SALT', ''),

    /*
    |--------------------------------------------------------------------------
    | Mask token
    |--------------------------------------------------------------------------
    |
    | The literal replacement used when the active strategy is 'mask'.
    |
    */
    'mask_token' => env('PII_REDACTOR_MASK_TOKEN', '[REDACTED]'),

    /*
    |--------------------------------------------------------------------------
    | Hash strategy hex length
    |--------------------------------------------------------------------------
    |
    | Number of hex chars from the SHA-256 prefix to emit inside
    | `[hash:...]` substitutions. Must be between 4 and 64. The 16-char
    | default gives a 64-bit namespace, comfortably above the birthday
    | bound for any realistic corpus (collisions stay theoretical until
    | tens of millions of distinct values). Drop to 8 only if you
    | accept that downstream joins on `[hash:...]` may collapse
    | unrelated records once the dataset crosses ~30k uniques.
    |
    */
    'hash_hex_length' => (int) env('PII_REDACTOR_HASH_LENGTH', 16),

    /*
    |--------------------------------------------------------------------------
    | Tokenise strategy hex length
    |--------------------------------------------------------------------------
    |
    | Number of hex chars in the deterministic id portion of
    | `[tok:<detector>:<id>]`. Must be between 8 and 64. Defaults to 16
    | (= 64-bit namespace) so the reverse-map collision risk is
    | negligible for any realistic corpus. Bump higher when working
    | against a very large unique-value space; never drop below 8.
    |
    */
    'token_hex_length' => (int) env('PII_REDACTOR_TOKEN_LENGTH', 16),

    /*
    |--------------------------------------------------------------------------
    | Enabled detectors — multi-country / international only
    |--------------------------------------------------------------------------
    |
    | Whitelist of detector class names that the ServiceProvider should
    | register at boot. These are international / multi-jurisdiction detectors
    | that are NOT tied to any specific country:
    |
    |  - IbanDetector   — ISO 13616 IBAN (39 countries)
    |  - EmailDetector  — RFC-5321 email addresses
    |  - CreditCardDetector — Luhn-validated card numbers (Visa / MC / Amex /
    |    Discover / UnionPay)
    |
    | Country-specific detectors (e.g. Codice Fiscale, Partita IVA, Italian
    | phone/address) are managed by the `packs` array below. To disable a
    | country's detection, remove its pack from that list rather than touching
    | this array.
    |
    | Custom detectors registered via Pii::extend() bypass this list entirely.
    |
    */
    'detectors' => [
        IbanDetector::class,
        EmailDetector::class,
        CreditCardDetector::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Audit-trail toggle (v0.1 backward-compat flat key)
    |--------------------------------------------------------------------------
    |
    | v0.1 published this as a flat boolean. v0.2 promotes it to the
    | structured `audit_trail.enabled` block below; the flat key is preserved
    | for existing hosts upgrading without republishing the config. The SP
    | ORs this value with `audit_trail.enabled` — setting EITHER key to true
    | is sufficient to enable the audit trail. New deployments should use only
    | the structured key; leave this entry untouched until a future major drops
    | it.
    |
    */
    'audit_trail_enabled' => env('PII_REDACTOR_AUDIT_TRAIL', false),

    /*
    |--------------------------------------------------------------------------
    | Audit-trail (v0.2 structured)
    |--------------------------------------------------------------------------
    |
    | When enabled, RedactorEngine fires a PiiRedactionPerformed event after
    | any redact() call that produced at least one detection, carrying ONLY
    | counts (never raw PII). The SP ORs this key with the v0.1 flat key above
    | so EITHER being truthy enables the trail — existing hosts upgrading from
    | v0.1 without republishing the config are honoured automatically.
    |
    */
    'audit_trail' => [
        'enabled' => env('PII_REDACTOR_AUDIT_TRAIL_V2', env('PII_REDACTOR_AUDIT_TRAIL', false)),
    ],

    /*
    |--------------------------------------------------------------------------
    | NER (named-entity recognition) driver
    |--------------------------------------------------------------------------
    |
    | Pluggable scaffold for v0.3 HuggingFace + spaCy drivers. v0.2 ships only
    | the `stub` driver (no-op) so the surface is stable. To enable real NER
    | in v0.3+ flip `enabled => true` and select a `driver` whose FQCN appears
    | in the `drivers` map.
    |
    */
    'ner' => [
        'enabled' => env('PII_REDACTOR_NER_ENABLED', false),
        'driver' => env('PII_REDACTOR_NER_DRIVER', 'stub'),
        'drivers' => [
            'stub' => StubNerDriver::class,
            'huggingface' => HuggingFaceNerDriver::class,
            'spacy' => SpaCyNerDriver::class,
        ],

        /*
        |----------------------------------------------------------------------
        | HuggingFace Inference API driver
        |----------------------------------------------------------------------
        |
        | Reads at construction time when the SP resolves the
        | HuggingFaceNerDriver via $app->make(...). `api_key` MUST be set
        | (the constructor throws StrategyException on empty). The default
        | model `Davlan/bert-base-multilingual-cased-ner-hrl` covers Italian
        | + 9 other languages; swap via PII_REDACTOR_HUGGINGFACE_MODEL when
        | you want a more specialised model. Cold-start latency on the free
        | inference endpoint can exceed 20s — bump the timeout if you see
        | spurious empty returns.
        |
        */
        'huggingface' => [
            'api_key' => env('PII_REDACTOR_HUGGINGFACE_API_KEY', ''),
            'model' => env('PII_REDACTOR_HUGGINGFACE_MODEL', 'Davlan/bert-base-multilingual-cased-ner-hrl'),
            'base_url' => env('PII_REDACTOR_HUGGINGFACE_BASE_URL', 'https://api-inference.huggingface.co'),
            'timeout' => (int) env('PII_REDACTOR_HUGGINGFACE_TIMEOUT', 30),
        ],

        /*
        |----------------------------------------------------------------------
        | spaCy HTTP server driver
        |----------------------------------------------------------------------
        |
        | Generic JSON contract: POST <server_url> { "text": "..." } responds
        | { "entities": [ { "label": ..., "start_char": ..., "end_char": ...,
        | "text": ... }, ... ] }. That is exactly the shape
        | `spacy.tokens.Doc.to_json()` emits, so any spaCy server returning a
        | serialised Doc is compatible. The constructor throws
        | StrategyException on empty `server_url`.
        |
        | `api_key` is OPTIONAL — the protocol allows anonymous servers (a
        | trusted self-hosted Flask/FastAPI on a private VPC). When set, the
        | driver attaches `Authorization: Bearer <key>`. Set `entity_map` to
        | null (default) to use the built-in spaCy → detector mapping
        | (PERSON/PER → person, ORG → organisation, GPE/LOC → location, NORP
        | → group, FAC → facility); pass an array to override.
        |
        */
        'spacy' => [
            'server_url' => env('PII_REDACTOR_SPACY_SERVER_URL', ''),
            'api_key' => env('PII_REDACTOR_SPACY_API_KEY'),
            'timeout' => (int) env('PII_REDACTOR_SPACY_TIMEOUT', 30),
            'entity_map' => null,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | TokenStore (v0.2 persistent reverse map)
    |--------------------------------------------------------------------------
    |
    | Backs the reversible TokeniseStrategy. The default `memory` driver is
    | process-local — a queue worker restart discards every mapping, which
    | is fine for short-lived ad-hoc redactions but useless when the same
    | token must detokenise across deploys / multiple workers.
    |
    | Set `driver => 'database'` to persist the map into the
    | `pii_token_maps` table. Run the migration first:
    |
    |     php artisan vendor:publish --tag=pii-redactor-migrations
    |     php artisan migrate
    |
    | The `connection` knob lets you isolate the table on a dedicated
    | DB connection (recommended for hosts that already partition PII
    | from operational data).
    |
    */
    'token_store' => [
        'driver' => env('PII_REDACTOR_TOKEN_STORE', 'memory'),
        'database' => [
            'connection' => env('PII_REDACTOR_TOKEN_STORE_CONNECTION', null),
            'table' => env('PII_REDACTOR_TOKEN_STORE_TABLE', 'pii_token_maps'),
        ],
        'cache' => [
            'store' => env('PII_REDACTOR_TOKEN_STORE_CACHE_STORE'),  // null = host's default cache
            'prefix' => env('PII_REDACTOR_TOKEN_STORE_CACHE_PREFIX', 'pii_token:'),
            'ttl' => (int) env('PII_REDACTOR_TOKEN_STORE_CACHE_TTL', 0),  // 0 = forever
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenancy (v1.4)
    |--------------------------------------------------------------------------
    |
    | The reversible token vault is tenant-aware: the database driver scopes
    | every row by tenant id (UNIQUE(tenant_id, token)) and the tokenise
    | strategy namespaces its salt per tenant, so the same PII yields a
    | different token per tenant and a token only ever resolves within its
    | own tenant. Single-tenant hosts keep using the constant id below; a
    | multi-tenant host binds its own Padosoft\PiiRedactor\Contracts\TenantResolver
    | (e.g. over its TenantContext) and this value is ignored.
    |
    */
    'tenant' => [
        'default_id' => env('PII_REDACTOR_DEFAULT_TENANT_ID', 'default'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom-rule YAML packs (v0.3 — manual registration; auto-register lands in v1.0)
    |--------------------------------------------------------------------------
    |
    | Per-tenant detector packs loaded from YAML files. Each pack registers
    | as a named detector through `Pii::extend()` at the host's convenience —
    | see README "Custom rule packs" section.
    |
    | v0.3 ships the loader + exception + model + detector classes
    | (`YamlCustomRuleLoader`, `CustomRule`, `CustomRuleSet`,
    | `CustomRuleDetector`, `CustomRuleException`). Hosts wire packs
    | explicitly in their own bootstrap code:
    |
    |     $loader = new YamlCustomRuleLoader();
    |     $set = $loader->load(storage_path('app/pii-rules/it-albo.yaml'));
    |     Pii::extend('custom_it_albo', new CustomRuleDetector('custom_it_albo', $set));
    |
    | The `auto_register` switch + `packs` list shape below are RESERVED
    | for v1.0 — the ServiceProvider walk that consumes them lands then.
    | In v0.3 these keys are documented but not yet read by the SP.
    | Setting `auto_register => true` today is a no-op; safe to leave at
    | the default `false` until the v1.0 upgrade lands.
    |
    */
    'custom_rules' => [
        // RESERVED — read by v1.0 SP, ignored by v0.3.
        'auto_register' => env('PII_REDACTOR_CUSTOM_RULES_AUTO_REGISTER', false),
        // RESERVED shape for v1.0 auto-register loop:
        //   [ 'name' => 'custom_it_albo', 'path' => storage_path('app/pii-rules/it-albo.yaml') ]
        'packs' => [
            //
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | EU country packs (v1.0)
    |--------------------------------------------------------------------------
    |
    | List of `PackContract`-implementing FQCNs whose detectors are registered
    | with the engine at boot. Each pack aggregates the jurisdiction-specific
    | detectors for one country / region — e.g. `ItalyPack` ships codice
    | fiscale + P.IVA + Italian phone + Italian address.
    |
    | Multi-country detectors (Email, IBAN, CreditCard) are NOT pack members;
    | they live in the top-level `pii-redactor.detectors` list above and run
    | regardless of which packs are enabled.
    |
    | To enable additional jurisdictions, install the corresponding community
    | pack (or write your own per `CONTRIBUTING-PACKS.md`) and add the FQCN
    | here. To disable a default pack (e.g. an English-only deployment that
    | doesn't redact Italian fiscal codes), remove its entry.
    |
    | Shipped (v1.1): GermanyPack, SpainPack — opt-in via the commented-out
    | lines below. v1.2+ candidates: FrancePack, NetherlandsPack, PortugalPack.
    |
    */
    'packs' => [
        ItalyPack::class,
        // Uncomment to enable German PII detection (Steuer-ID, USt-IdNr, German phone/address):
        // \Padosoft\PiiRedactor\Packs\Germany\GermanyPack::class,
        // Uncomment to enable Spanish PII detection (DNI, NIE, CIF, Spanish phone/address):
        // \Padosoft\PiiRedactor\Packs\Spain\SpainPack::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Italian phone numbers — false-positive guard (v2.0)
    |--------------------------------------------------------------------------
    |
    | A phone candidate overlapping a date (12/03/2026, 01 02 2026,
    | 2026-03-12), a time (08.30), an amount (€ 1.250,00), a «CAP 50100», or
    | an identifier introduced by one of the keywords (badge, matricola…) is
    | discarded. `exclude_keywords` REPLACES the default list;
    | `extra_exclude_keywords` appends to it. `exclude_patterns` are extra
    | PCRE patterns (e.g. your badge format '/\bB\d{8}\b/').
    |
    */
    'phone_it' => [
        'exclude_dates' => true,
        'exclude_times' => true,
        'exclude_amounts' => true,
        'exclude_postal_codes' => true,
        // 'exclude_keywords' => [...],   // default: NumericContextGuard::DEFAULT_KEYWORDS
        'extra_exclude_keywords' => [],
        'exclude_patterns' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Italian addresses — confidence threshold (v2.0)
    |--------------------------------------------------------------------------
    |
    | 0.3 street name only (lower-case type) · 0.4 street name only
    | (capitalised) · 0.7 / 0.8 with civic number · 1.0 with civic + CAP +
    | city. Default 0.5 = a civic number is required, so «piazza della
    | Signoria alle 14» is NOT an address. Set 0.0 for the v1 behaviour.
    |
    */
    'address_it' => [
        'min_confidence' => (float) env('PII_REDACTOR_ADDRESS_MIN_CONFIDENCE', 0.5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Application dictionary (v2.0)
    |--------------------------------------------------------------------------
    |
    | Defaults for DictionaryDetector instances built with
    | app(DictionaryOptions::class). The dictionary itself (people, sites,
    | departments…) is supplied by the host per request/tenant — never here.
    |
    | single_token: 'candidates' (match a bare first name / surname listing
    |   every candidate), 'unique' (only when one entry owns it), 'off'.
    | stopwords / common_words: null = Italian defaults
    |   (Dictionary\ItalianWordLists); extra_* append to them.
    |
    */
    'dictionary' => [
        'single_token' => 'candidates',
        'match_first_name_alone' => true,
        'match_last_name_alone' => true,
        'min_token_length' => 3,
        'single_token_requires_capital' => false,
        'stopwords' => null,
        'extra_stopwords' => [],
        'common_words' => null,
        'extra_common_words' => [],
        'max_candidates' => 50,
        'type_priority' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Numbered placeholders (v2.0)
    |--------------------------------------------------------------------------
    |
    | Used by Pii::redactWithPlaceholders() and the 'numbered' strategy:
    | [persona-1], [sede-2], [email-1], [telefono-1]. `prefixes` maps a type
    | (detector name or dictionary entry type) to its prefix and is merged
    | over the defaults. `include_originals` puts the matched text in the
    | returned map (off by default: the map then holds only ids and keyed
    | fingerprints). The map is returned to the caller and never persisted.
    |
    */
    'placeholders' => [
        'format' => '[%s-%d]',
        'prefixes' => [
            // 'phone_it' => 'telefono',
            // 'sede' => 'luogo',
        ],
        'include_originals' => false,
    ],

];
