<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Dictionary;

/**
 * Italian word lists used by the dictionary detector to avoid false
 * positives. All values are already normalised (lower-case, no accents).
 *
 * - STOPWORDS: never matched as a stand-alone token, even if someone in the
 *   dictionary is called «Domenica», «Del» or «Sabato». They are still
 *   allowed INSIDE a multi-token match («Maria Del Bianco»).
 * - COMMON_WORDS: ordinary words that are also frequent first names or
 *   surnames («rosa», «costa», «bruno», «chiara»). Matched alone only when
 *   written with a capital letter AND not at the start of a sentence.
 *
 * Hosts extend both lists through DictionaryOptions / config.
 */
final class ItalianWordLists
{
    public const STOPWORDS = [
        // articles, prepositions, conjunctions, pronouns
        'il', 'lo', 'la', 'le', 'gli', 'un', 'uno', 'una', 'di', 'da', 'de', 'del', 'dei', 'della', 'delle', 'dello', 'degli',
        'dal', 'dai', 'dalla', 'dalle', 'dallo', 'dagli', 'al', 'ai', 'alla', 'alle', 'allo', 'agli', 'nel', 'nei', 'nella',
        'nelle', 'nello', 'negli', 'sul', 'sui', 'sulla', 'sulle', 'sullo', 'sugli', 'col', 'coi', 'con', 'per', 'tra', 'fra',
        'che', 'chi', 'cui', 'non', 'piu', 'meno', 'come', 'dove', 'quando', 'se', 'poi', 'anche', 'solo', 'sola', 'ma', 'pero',
        'tutti', 'tutte', 'tutto', 'tutta', 'ogni', 'qualcuno', 'nessuno', 'questo', 'questa', 'quello', 'quella', 'mio', 'mia',
        'suo', 'sua', 'loro', 'noi', 'voi', 'lui', 'lei', 'io', 'tu', 'gia', 'ancora', 'sempre', 'mai', 'prima', 'dopo', 'oltre',
        'ciao', 'grazie', 'buongiorno', 'buonasera', 'salve', 'gentile', 'caro', 'cara', 'egregio', 'spettabile',
        // calendar
        'lunedi', 'martedi', 'mercoledi', 'giovedi', 'venerdi', 'sabato', 'domenica', 'festivo', 'festivi', 'oggi', 'domani',
        'ieri', 'gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre',
        'novembre', 'dicembre', 'giorno', 'giorni', 'mese', 'mesi', 'settimana', 'anno', 'anni', 'ore', 'ora', 'minuti',
        'mattina', 'pomeriggio', 'sera', 'notte', 'natale', 'pasqua', 'ferragosto', 'capodanno', 'epifania',
        // work / HR vocabulary
        'ferie', 'permesso', 'permessi', 'malattia', 'richiesta', 'richieste', 'responsabile', 'capo', 'turno', 'turni',
        'entrata', 'uscita', 'ritardo', 'straordinario', 'straordinari', 'nota', 'note', 'spese', 'busta', 'paga', 'contratto',
        'dipendente', 'dipendenti', 'persona', 'persone', 'collega', 'colleghi', 'ufficio', 'azienda', 'sede', 'reparto',
        'cliente', 'clienti', 'fornitore', 'apertura', 'chiusura', 'riunione', 'pausa', 'pranzo', 'cena', 'lavoro',
        'signor', 'signore', 'signora', 'signorina', 'dott', 'dottor', 'dottore', 'dottoressa', 'ing', 'avv', 'geom', 'rag',
        'prof', 'sig', 'sigra', 'spa', 'srl', 'snc', 'sas',
    ];

    public const COMMON_WORDS = [
        'rosa', 'bianco', 'bianca', 'bianchi', 'neri', 'nero', 'rossa', 'rosso', 'bruno', 'bruna', 'moro', 'mora', 'biondo',
        'sole', 'stella', 'luce', 'aurora', 'fiore', 'fiori', 'viola', 'celeste', 'serena', 'sereno', 'chiara', 'chiaro',
        'franco', 'franca', 'fortunato', 'fortunata', 'giusto', 'giusta', 'felice', 'gioia', 'speranza', 'vittoria', 'pace',
        'grazia', 'primo', 'prima', 'santo', 'santa', 'angelo', 'benedetto', 'marino', 'marina', 'allegra', 'allegro',
        'costa', 'conte', 'monti', 'fontana', 'ferro', 'riva', 'valle', 'longo', 'lungo', 'greco', 'russo', 'leone', 'lupo',
        'gallo', 'colombo', 'porta', 'piazza', 'villa', 'serra', 'basso', 'bassi', 'grasso', 'grassi', 'rizzo', 'testa',
        'carta', 'sala', 'salvo', 'fabbri', 'ferrari', 'marchi', 'bello', 'bella', 'parisi', 'galli', 'pia', 'mancini',
        'martino', 'romano', 'romana', 'fiorentino', 'napoli', 'genova', 'milano', 'torino', 'roma', 'italia', 'europa',
        'cara', 'caro', 'amato', 'amata', 'dolce', 'vivo', 'viva', 'nobile', 'savio', 'sacco', 'mazza', 'campo', 'monte',
    ];
}
