<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Detectors;

use Closure;
use Padosoft\PiiRedactor\Dictionary\DictionaryEntry;
use Padosoft\PiiRedactor\Dictionary\DictionaryIndex;
use Padosoft\PiiRedactor\Dictionary\DictionaryOptions;
use Padosoft\PiiRedactor\Dictionary\DictionaryProvider;
use Padosoft\PiiRedactor\Exceptions\DetectorException;

/**
 * Detects the entries of an application-supplied dictionary — people (first
 * name + surname), sites, departments, companies, address-book labels.
 *
 * The source can be:
 *  - an iterable of DictionaryEntry (or plain arrays, see DictionaryEntry::fromArray());
 *  - a Closure returning such an iterable (invoked lazily, once);
 *  - a DictionaryProvider (invoked lazily, once);
 *  - a pre-built DictionaryIndex (share one index across many detectors / requests).
 *
 * Every Detection carries `entityType` (the entry type of the best candidate,
 * e.g. `persona`) and the full `candidates` list (type + id + how it matched).
 * Ambiguous matches — homonyms, a bare first name owned by several people —
 * carry more than one candidate.
 *
 * The detector is a pure function of (text, dictionary): it never logs, caches
 * outside the instance, or persists anything. In a multi-tenant host build ONE
 * detector per tenant/request and pass it per call
 * (`$engine->withDetector($detector)`), never register a tenant dictionary on
 * the shared singleton engine.
 */
final class DictionaryDetector implements Detector
{
    private ?DictionaryIndex $index = null;

    /**
     * @var iterable<DictionaryEntry|array<string, mixed>>|Closure|DictionaryProvider|null
     */
    private mixed $source;

    /**
     * @param  iterable<DictionaryEntry|array<string, mixed>>|Closure(): iterable<DictionaryEntry|array<string, mixed>>|DictionaryProvider|DictionaryIndex  $source
     */
    public function __construct(
        iterable|Closure|DictionaryProvider|DictionaryIndex $source,
        private readonly ?DictionaryOptions $options = null,
        private readonly string $name = 'dictionary',
    ) {
        if ($name === '') {
            throw new DetectorException('DictionaryDetector name must not be empty.');
        }
        if ($source instanceof DictionaryIndex) {
            $this->index = $source;
            $this->source = null;
        } else {
            $this->source = $source;
        }
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * The built index (builds it on first call).
     */
    public function index(): DictionaryIndex
    {
        if ($this->index !== null) {
            return $this->index;
        }

        $source = $this->source;
        if ($source instanceof Closure) {
            $source = $source();
        } elseif ($source instanceof DictionaryProvider) {
            $source = $source->entries();
        }
        if (! is_iterable($source)) {
            throw new DetectorException('DictionaryDetector source must yield an iterable of entries.');
        }

        $this->index = DictionaryIndex::build($source, $this->options);
        $this->source = null; // release the raw rows

        return $this->index;
    }

    public function detect(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $out = [];
        foreach ($this->index()->find($text) as $hit) {
            $out[] = new Detection(
                detector: $this->name,
                value: substr($text, $hit['offset'], $hit['length']),
                offset: $hit['offset'],
                length: $hit['length'],
                entityType: $hit['candidates'][0]->type,
                candidates: $hit['candidates'],
            );
        }

        return $out;
    }
}
