<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Tests\Unit\Placeholders;

use Illuminate\Support\Facades\Event;
use Padosoft\PiiRedactor\Detectors\CodiceFiscaleDetector;
use Padosoft\PiiRedactor\Detectors\DictionaryDetector;
use Padosoft\PiiRedactor\Detectors\EmailDetector;
use Padosoft\PiiRedactor\Detectors\IbanDetector;
use Padosoft\PiiRedactor\Detectors\PhoneItalianDetector;
use Padosoft\PiiRedactor\Dictionary\DictionaryEntry;
use Padosoft\PiiRedactor\Events\PiiRedactionPerformed;
use Padosoft\PiiRedactor\Placeholders\PlaceholderMap;
use Padosoft\PiiRedactor\RedactorEngine;
use Padosoft\PiiRedactor\Strategies\MaskStrategy;
use Padosoft\PiiRedactor\Tests\TestCase;

/**
 * Conversation scenarios: numbered placeholders, stable across messages,
 * map returned (never stored), ambiguous candidates.
 */
final class RedactWithPlaceholdersTest extends TestCase
{
    private function engine(): RedactorEngine
    {
        $dictionary = new DictionaryDetector([
            DictionaryEntry::person(12, 'Mario', 'Rossi'),
            DictionaryEntry::person(13, 'Luca', 'Rossi'),
            DictionaryEntry::person(14, 'Giulia', 'Neri'),
            DictionaryEntry::term('sede', 1, 'Firenze Centro'),
            DictionaryEntry::term('reparto', 2, 'Cucina'),
        ]);

        return (new RedactorEngine(new MaskStrategy))
            ->withDetector(new EmailDetector)
            ->withDetector(new IbanDetector)
            ->withDetector(new CodiceFiscaleDetector)
            ->withDetector(new PhoneItalianDetector)
            ->withDetector($dictionary);
    }

    public function test_first_message_numbers_in_reading_order(): void
    {
        $r = $this->engine()->redactWithPlaceholders(
            'Metti Mario Rossi e Giulia Neri di turno a Firenze Centro, in Cucina. Avvisa Mario Rossi al 333 123 4567.',
        );

        $this->assertSame(
            'Metti [persona-1] e [persona-2] di turno a [sede-1], in [reparto-1]. Avvisa [persona-1] al [telefono-1].',
            $r->text,
        );
        $this->assertSame(['[persona-1]', '[persona-2]', '[sede-1]', '[reparto-1]', '[telefono-1]'], array_keys($r->map->all()));
        $this->assertSame(12, $r->map->candidates('[persona-1]')[0]->id);
        $this->assertSame(1, $r->map->candidates('[sede-1]')[0]->id);
        $this->assertSame([], $r->map->candidates('[telefono-1]'));
        $this->assertSame(6, $r->report->total());
    }

    public function test_numbering_is_stable_across_messages_of_the_same_conversation(): void
    {
        $engine = $this->engine();
        $first = $engine->redactWithPlaceholders('Scrivi a giulia.neri@acme.it per Giulia Neri.');
        $this->assertSame('Scrivi a [email-1] per [persona-1].', $first->text);

        // the map travels with the conversation state as a plain array
        $state = json_decode((string) json_encode($first->map->toArray()), true);
        $second = $engine->redactWithPlaceholders('Anche Mario Rossi, e ricontrolla GIULIA.NERI@acme.it di Giulia Neri.', $state);

        $this->assertSame('Anche [persona-2], e ricontrolla [email-1] di [persona-1].', $second->text);
        $this->assertSame(3, $second->map->count());
        $this->assertSame($first->map->secret(), $second->map->secret());
    }

    public function test_ambiguous_surname_gets_its_own_placeholder_with_all_candidates(): void
    {
        $r = $this->engine()->redactWithPlaceholders('Mario Rossi ha chiesto ferie. Rossi le ha già fatte?');

        $this->assertSame('[persona-1] ha chiesto ferie. [persona-2] le ha già fatte?', $r->text);
        $entry = $r->map->get('[persona-2]');
        $this->assertNotNull($entry);
        $this->assertTrue($entry->isAmbiguous());
        $this->assertSame([12, 13], array_map(static fn ($c) => $c->id, $entry->candidates));
    }

    public function test_map_holds_no_plain_text_by_default(): void
    {
        $text = 'Mario Rossi, mario.rossi@acme.it, IBAN IT60 X054 2811 1010 0000 0123 456, CF RSSMRA85T10A562S, tel 3331234567';
        $r = $this->engine()->redactWithPlaceholders($text);
        $json = (string) json_encode($r->map->toArray());

        foreach (['Mario', 'Rossi', 'mario.rossi', 'IT60', 'RSSMRA85T10A562S', '3331234567'] as $plain) {
            $this->assertStringNotContainsStringIgnoringCase($plain, $json);
            $this->assertStringNotContainsString($plain, $r->text);
        }
        $this->assertSame('[persona-1], [email-1], IBAN [iban-1], CF [codice-fiscale-1], tel [telefono-1]', $r->text);
    }

    public function test_include_originals_option_and_custom_prefixes(): void
    {
        $engine = $this->engine()->withPlaceholderOptions(['persona' => 'dipendente', 'phone_it' => 'cell'], '{{%s_%d}}', true);
        $r = $engine->redactWithPlaceholders('Mario Rossi 3331234567');

        $this->assertSame('{{dipendente_1}} {{cell_1}}', $r->text);
        $this->assertSame('Mario Rossi', $r->map->get('{{dipendente_1}}')?->original);
    }

    public function test_same_value_in_different_formats_shares_the_placeholder(): void
    {
        $r = $this->engine()->redactWithPlaceholders('Chiama il 333 123 4567 oppure il 3331234567.');

        $this->assertSame('Chiama il [telefono-1] oppure il [telefono-1].', $r->text);
    }

    public function test_dates_survive_next_to_placeholders(): void
    {
        $r = $this->engine()->redactWithPlaceholders('Ferie di Giulia Neri dal 01 02 2026 al 15/02/2026, entra alle 08.30.');

        $this->assertSame('Ferie di [persona-1] dal 01 02 2026 al 15/02/2026, entra alle 08.30.', $r->text);
    }

    public function test_placeholders_in_an_ai_answer(): void
    {
        $r = $this->engine()->redactWithPlaceholders('Mario Rossi e Giulia Neri');
        $answer = 'Ho spostato [persona-2] prima di [persona-1]; [persona-9] non esiste.';

        $this->assertSame(['[persona-2]', '[persona-1]'], $r->map->placeholdersIn($answer));
    }

    public function test_disabled_engine_returns_text_and_map_unchanged(): void
    {
        $map = PlaceholderMap::empty();
        $r = $this->engine()->withEnabled(false)->redactWithPlaceholders('Mario Rossi', $map);

        $this->assertSame('Mario Rossi', $r->text);
        $this->assertTrue($r->map->isEmpty());
        $this->assertSame($map->secret(), $r->map->secret());
    }

    public function test_with_detector_does_not_mutate_the_original_engine(): void
    {
        $base = new RedactorEngine(new MaskStrategy);
        $tenant = $base->withDetector(new DictionaryDetector([DictionaryEntry::person(1, 'Sara', 'Galli')]));

        $this->assertSame([], $base->detectors());
        $this->assertSame(['dictionary'], array_keys($tenant->detectors()));
        $this->assertSame(['email'], array_keys($this->engine()->onlyDetectors('email', 'unknown')->detectors()));
        $this->assertArrayNotHasKey('phone_it', $this->engine()->withoutDetectors('phone_it')->detectors());
    }

    public function test_audit_event_carries_counts_only(): void
    {
        Event::fake([PiiRedactionPerformed::class]);
        $this->engine()->withAuditTrail(true)->redactWithPlaceholders('Mario Rossi, 3331234567');

        Event::assertDispatched(PiiRedactionPerformed::class, static function (PiiRedactionPerformed $e): bool {
            return $e->strategyName === 'numbered' && $e->total === 2;
        });
    }

    public function test_classic_redact_keeps_working_with_dictionary_detections(): void
    {
        $this->assertSame('[REDACTED] e [REDACTED]', $this->engine()->redact('Mario Rossi e mario.rossi@acme.it'));
    }
}
