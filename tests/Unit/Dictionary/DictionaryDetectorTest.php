<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Tests\Unit\Dictionary;

use Padosoft\PiiRedactor\Detectors\Detection;
use Padosoft\PiiRedactor\Detectors\DictionaryDetector;
use Padosoft\PiiRedactor\Dictionary\DictionaryCandidate;
use Padosoft\PiiRedactor\Dictionary\DictionaryEntry;
use Padosoft\PiiRedactor\Dictionary\DictionaryIndex;
use Padosoft\PiiRedactor\Dictionary\DictionaryOptions;
use Padosoft\PiiRedactor\Dictionary\DictionaryProvider;
use Padosoft\PiiRedactor\Exceptions\DetectorException;
use PHPUnit\Framework\TestCase;

/**
 * Italian, real-life cases for the application dictionary: people, sites,
 * departments, homonyms, accents, apostrophes, word order — and the false
 * positives a chat about shifts and holidays must NOT produce.
 */
final class DictionaryDetectorTest extends TestCase
{
    /**
     * @return list<DictionaryEntry>
     */
    private function anagrafica(): array
    {
        return [
            DictionaryEntry::person(12, 'Mario', 'Rossi'),
            DictionaryEntry::person(13, 'Luca', 'Rossi'),
            DictionaryEntry::person(14, 'Niccolò', "D'Angelo"),
            DictionaryEntry::person(15, 'Rosa', 'Bianchi'),
            DictionaryEntry::person(16, 'Maria Grazia', 'De Luca'),
            DictionaryEntry::person(17, 'Domenica', 'Esposito'),
            DictionaryEntry::person(18, 'Giulia', 'Costa'),
            DictionaryEntry::person(19, 'Andrea', 'Del Bianco'),
            DictionaryEntry::person(20, 'Mario', 'Verdi'),
            DictionaryEntry::term('sede', 1, 'Firenze Centro'),
            DictionaryEntry::term('sede', 2, 'Magazzino Prato Nord'),
            DictionaryEntry::term('reparto', 3, 'Logistica'),
            DictionaryEntry::term('azienda', 4, 'Acme Servizi', ['Acme']),
        ];
    }

    /**
     * @return list<Detection>
     */
    private function detect(string $text, ?DictionaryOptions $options = null): array
    {
        return (new DictionaryDetector($this->anagrafica(), $options))->detect($text);
    }

    /**
     * @param  list<Detection>  $hits
     * @return list<string>
     */
    private function values(array $hits): array
    {
        return array_map(static fn (Detection $d): string => $d->value, $hits);
    }

    /**
     * @return list<string|int>
     */
    private function ids(Detection $d): array
    {
        return array_map(static fn (DictionaryCandidate $c): string|int => $c->id, $d->candidates);
    }

    public function test_full_name_in_both_orders_resolves_to_one_person(): void
    {
        $hits = $this->detect('Mario Rossi chiede le ferie, Rossi Mario le conferma.');

        $this->assertSame(['Mario Rossi', 'Rossi Mario'], $this->values($hits));
        $this->assertSame([12], $this->ids($hits[0]));
        $this->assertSame([12], $this->ids($hits[1]));
        $this->assertSame('persona', $hits[0]->type());
        $this->assertSame('dictionary', $hits[0]->detector);
        $this->assertSame(DictionaryCandidate::MATCH_FULL, $hits[0]->candidates[0]->match);
    }

    public function test_offsets_point_to_the_original_text(): void
    {
        $text = 'Turno di sabato: chiedi a MARIO ROSSI.';
        $hits = $this->detect($text);

        $this->assertCount(1, $hits);
        $this->assertSame(strpos($text, 'MARIO ROSSI'), $hits[0]->offset);
        $this->assertSame(strlen('MARIO ROSSI'), $hits[0]->length);
    }

    public function test_case_and_accents_are_ignored(): void
    {
        $this->assertSame([[14]], array_map($this->ids(...), $this->detect('ho sentito niccolo d\'angelo ieri')));
        $this->assertSame([[14]], array_map($this->ids(...), $this->detect('NICCOLÒ D’ANGELO è in ferie')));
        // apostrophe typed in place of the accent
        $this->assertSame(["Niccolo' D'Angelo"], $this->values($this->detect("Niccolo' D'Angelo arriva alle 9")));
    }

    public function test_multi_word_first_and_last_names(): void
    {
        $hits = $this->detect('Il permesso di Maria Grazia De Luca e quello di De Luca Maria Grazia.');

        $this->assertSame(['Maria Grazia De Luca', 'De Luca Maria Grazia'], $this->values($hits));
        $this->assertSame([16], $this->ids($hits[1]));
    }

    public function test_bare_surname_shared_by_two_people_lists_both_candidates(): void
    {
        $hits = $this->detect('Quando arriva Rossi?');

        $this->assertCount(1, $hits);
        $this->assertSame([12, 13], $this->ids($hits[0]));
        $this->assertSame(DictionaryCandidate::MATCH_LAST_NAME, $hits[0]->candidates[0]->match);
    }

    public function test_bare_first_name_unique_and_ambiguous(): void
    {
        $this->assertSame([[18]], array_map($this->ids(...), $this->detect('Avvisa Giulia del cambio turno')));
        $this->assertSame([[12, 20]], array_map($this->ids(...), $this->detect('Avvisa Mario del cambio turno')));
    }

    public function test_unique_policy_drops_ambiguous_bare_tokens(): void
    {
        $options = new DictionaryOptions(singleToken: DictionaryOptions::SINGLE_TOKEN_UNIQUE);

        $this->assertSame([], $this->detect('Avvisa Mario del cambio turno', $options));
        $this->assertSame(['Giulia'], $this->values($this->detect('Avvisa Giulia del cambio turno', $options)));
        // full names are never affected by the policy
        $this->assertSame(['Mario Verdi'], $this->values($this->detect('Avvisa Mario Verdi', $options)));
    }

    public function test_off_policy_matches_only_full_names_and_terms(): void
    {
        $options = new DictionaryOptions(singleToken: DictionaryOptions::SINGLE_TOKEN_OFF);

        $this->assertSame(['Mario Rossi', 'Logistica'], $this->values($this->detect('Rossi, cioè Mario Rossi della Logistica', $options)));
        // multi-word bare surnames are bare parts too
        $this->assertSame([], $this->detect('chiedi a De Luca', $options));
    }

    public function test_terms_sites_departments_and_aliases(): void
    {
        $hits = $this->detect('Sposta Luca da firenze centro al Magazzino Prato Nord, reparto logistica di Acme.');

        $this->assertSame(['Luca', 'firenze centro', 'Magazzino Prato Nord', 'logistica', 'Acme'], $this->values($hits));
        $this->assertSame(['persona', 'sede', 'sede', 'reparto', 'azienda'], array_map(static fn (Detection $d): string => $d->type(), $hits));
        $this->assertSame([4], $this->ids($hits[4]));
    }

    public function test_longest_match_wins(): void
    {
        // «Mario Rossi» must not be split into «Mario» + «Rossi».
        $hits = $this->detect('Mario Rossi');
        $this->assertCount(1, $hits);
        $this->assertSame([12], $this->ids($hits[0]));
    }

    public function test_no_match_inside_longer_words(): void
    {
        $this->assertSame([], $this->detect('Il Rossini e il Mariotti non sono in anagrafica, neanche Costantino.'));
    }

    public function test_tokens_do_not_join_across_punctuation(): void
    {
        $hits = $this->detect('Chiama Rossi. Mario arriva dopo.');

        // two separate ambiguous matches, never «Rossi Mario» → id 12
        $this->assertSame(['Rossi', 'Mario'], $this->values($hits));
        $this->assertSame([12, 13], $this->ids($hits[0]));
    }

    public function test_stopwords_are_never_bare_names(): void
    {
        // «Domenica» is a first name in the dictionary, «Del Bianco» a surname.
        $this->assertSame([], $this->detect('Domenica lavoro di mattina, poi del bianco non so nulla.'));
        // ...but inside a full name they still match
        $this->assertSame(['Domenica Esposito', 'Andrea Del Bianco'], $this->values($this->detect('Domenica Esposito e Andrea Del Bianco')));
    }

    public function test_common_words_need_a_capital_letter_mid_sentence(): void
    {
        // «rosa» and «costa» are ordinary words AND names in the dictionary.
        $this->assertSame([], $this->detect('La maglietta rosa costa poco.'));
        $this->assertSame([], $this->detect('Costa troppo questo turno.'), 'capital at sentence start is not a name');
        $hits = $this->detect('Il turno di Costa è cambiato, chiedi a Rosa.');
        $this->assertSame(['Costa', 'Rosa'], $this->values($hits));
        $this->assertSame([18], $this->ids($hits[0]));
    }

    public function test_hours_dates_and_holiday_words_are_left_alone(): void
    {
        $this->assertSame([], $this->detect('Ferie dal 12/03/2026 al 15/03/2026, entrata alle 08.30 di lunedì, uscita alle 17.'));
    }

    public function test_extra_stopwords_from_options(): void
    {
        $options = new DictionaryOptions(extraStopwords: ['Giulia']);

        $this->assertSame([], $this->detect('Avvisa Giulia', $options));
        $this->assertSame(['Giulia Costa'], $this->values($this->detect('Avvisa Giulia Costa', $options)));
    }

    public function test_single_token_requires_capital_option(): void
    {
        $options = new DictionaryOptions(singleTokenRequiresCapital: true);

        $this->assertSame([], $this->detect('chiedi a giulia', $options));
        $this->assertSame(['Giulia'], $this->values($this->detect('chiedi a Giulia', $options)));
        $this->assertSame(['mario rossi'], $this->values($this->detect('chiedi a mario rossi', $options)));
    }

    public function test_min_token_length_applies_to_bare_tokens(): void
    {
        $detector = new DictionaryDetector([DictionaryEntry::person(1, 'Ed', 'Wu')]);

        $this->assertSame([], $detector->detect('Ed è arrivato, Wu no.'));
        $this->assertSame(['Ed Wu'], $this->values($detector->detect('Ed Wu è arrivato.')));
    }

    public function test_homonyms_on_full_name_are_both_candidates(): void
    {
        $detector = new DictionaryDetector([
            DictionaryEntry::person(1, 'Marco', 'Bruni'),
            DictionaryEntry::person(2, 'Marco', 'Bruni'),
        ]);
        $hits = $detector->detect('Marco Bruni ha timbrato.');

        $this->assertSame([1, 2], $this->ids($hits[0]));
    }

    public function test_full_match_candidates_come_before_partial_ones(): void
    {
        // «Prato» is a site AND the surname of a person.
        $detector = new DictionaryDetector([
            DictionaryEntry::person(7, 'Anna', 'Prato'),
            DictionaryEntry::term('sede', 9, 'Prato'),
        ]);
        $hits = $detector->detect('Domani vado a Prato.');

        $this->assertSame('sede', $hits[0]->type());
        $this->assertSame([9, 7], $this->ids($hits[0]));
    }

    public function test_type_priority_orders_candidates(): void
    {
        $detector = new DictionaryDetector([
            DictionaryEntry::term('reparto', 1, 'Vendite'),
            DictionaryEntry::term('sede', 2, 'Vendite'),
        ], new DictionaryOptions(typePriority: ['sede', 'reparto']));

        $this->assertSame('sede', $detector->detect('Vendite')[0]->type());
    }

    public function test_hyphenated_double_surname(): void
    {
        $detector = new DictionaryDetector([DictionaryEntry::person(5, 'Laura', 'Rossi-Bianchi')]);

        $this->assertSame(['Laura Rossi-Bianchi', 'Rossi Bianchi'], $this->values($detector->detect('Laura Rossi-Bianchi, cioè la Rossi Bianchi')));
    }

    public function test_max_candidates_caps_the_list(): void
    {
        $entries = [];
        for ($i = 1; $i <= 10; $i++) {
            $entries[] = DictionaryEntry::person($i, 'Paolo', 'Cognome'.$i);
        }
        $hits = (new DictionaryDetector($entries, new DictionaryOptions(maxCandidates: 3)))->detect('Chiama Paolo');

        $this->assertCount(3, $hits[0]->candidates);
    }

    public function test_meta_is_passed_through_to_candidates(): void
    {
        $detector = new DictionaryDetector([DictionaryEntry::person(1, 'Elena', 'Neri', meta: ['azienda' => 3])]);

        $this->assertSame(['azienda' => 3], $detector->detect('Elena Neri')[0]->candidates[0]->meta);
    }

    public function test_closure_source_is_called_once_lazily(): void
    {
        $calls = 0;
        $detector = new DictionaryDetector(function () use (&$calls): array {
            $calls++;

            return [['type' => 'persona', 'id' => 1, 'nome' => 'Sara', 'cognome' => 'Galli']];
        });
        $this->assertSame(0, $calls);

        $detector->detect('Sara Galli');
        $detector->detect('Galli Sara');
        $this->assertSame(1, $calls);
        $this->assertSame(['Galli Sara'], $this->values($detector->detect('Galli Sara')));
    }

    public function test_provider_and_prebuilt_index_sources(): void
    {
        $provider = new class implements DictionaryProvider
        {
            public function entries(): iterable
            {
                yield DictionaryEntry::term('sede', 'S1', 'Livorno Porto');
            }
        };
        $this->assertSame(['S1'], array_map(static fn (DictionaryCandidate $c): string|int => $c->id, (new DictionaryDetector($provider))->detect('al livorno porto')[0]->candidates));

        $index = DictionaryIndex::build($this->anagrafica());
        $this->assertSame(13, $index->entryCount());
        $this->assertSame(['Luca Rossi'], $this->values((new DictionaryDetector($index, name: 'anagrafica'))->detect('Luca Rossi')));
        $this->assertSame('anagrafica', (new DictionaryDetector($index, name: 'anagrafica'))->name());
    }

    public function test_empty_text_and_empty_dictionary(): void
    {
        $this->assertSame([], $this->detect(''));
        $this->assertSame([], (new DictionaryDetector([]))->detect('Mario Rossi'));
    }

    public function test_invalid_entries_are_rejected(): void
    {
        $this->expectException(DetectorException::class);
        (new DictionaryDetector([['type' => 'persona']]))->detect('x');
    }

    public function test_invalid_policy_is_rejected(): void
    {
        $this->expectException(DetectorException::class);
        new DictionaryOptions(singleToken: 'maybe');
    }

    public function test_options_from_config(): void
    {
        $options = DictionaryOptions::fromConfig([
            'single_token' => 'unique',
            'extra_stopwords' => ['Turnista'],
            'extra_common_words' => ['Pace'],
            'min_token_length' => 4,
        ]);

        $this->assertSame('unique', $options->singleToken);
        $this->assertArrayHasKey('turnista', $options->stopwords);
        $this->assertArrayHasKey('domenica', $options->stopwords, 'Italian defaults are kept');
        $this->assertSame(4, $options->minTokenLength);
    }
}
