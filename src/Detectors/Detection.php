<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Detectors;

use Padosoft\PiiRedactor\Dictionary\DictionaryCandidate;

/**
 * Single detection emitted by a Detector. Immutable value object.
 *
 * - $detector: the Detector::name() that produced the match.
 * - $value: the literal substring matched in the source text.
 * - $offset: byte offset into the source string (0-indexed).
 * - $length: byte length of the match.
 *
 * v2.0 additions (all optional, so every v1 constructor call keeps working):
 *
 * - $entityType: the semantic type of the match when it differs from the
 *   detector name — e.g. a DictionaryDetector emits `persona`, `sede`,
 *   `reparto`. Null means "same as the detector name".
 * - $candidates: for dictionary matches, the entries (type + id) the
 *   matched text may refer to. More than one candidate = ambiguous match
 *   (homonyms, a bare first name shared by several people).
 * - $confidence: 0.0–1.0. Deterministic checksum detectors emit 1.0;
 *   heuristic detectors (addresses) emit a lower score.
 */
final class Detection
{
    /**
     * @param  list<DictionaryCandidate>  $candidates
     */
    public function __construct(
        public readonly string $detector,
        public readonly string $value,
        public readonly int $offset,
        public readonly int $length,
        public readonly ?string $entityType = null,
        public readonly array $candidates = [],
        public readonly float $confidence = 1.0,
    ) {}

    public function endOffset(): int
    {
        return $this->offset + $this->length;
    }

    /**
     * The semantic type used for placeholders: `$entityType` when set,
     * otherwise the detector name.
     */
    public function type(): string
    {
        return $this->entityType ?? $this->detector;
    }
}
