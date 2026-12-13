<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Dictionary;

/**
 * Supplies the dictionary entries to a DictionaryDetector.
 *
 * Called lazily, at most once per detector instance (the built index is
 * memoised). Implementations typically read the host's address book /
 * employee registry for the current tenant.
 */
interface DictionaryProvider
{
    /**
     * @return iterable<DictionaryEntry|array<string, mixed>>
     */
    public function entries(): iterable;
}
