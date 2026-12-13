<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Placeholders;

use Padosoft\PiiRedactor\Reports\DetectionReport;

/**
 * Output of RedactorEngine::redactWithPlaceholders(): the redacted text, the
 * (updated) placeholder map, and the scan report. Nothing here is persisted
 * by the package.
 */
final class RedactionResult
{
    public function __construct(
        public readonly string $text,
        public readonly PlaceholderMap $map,
        public readonly DetectionReport $report,
    ) {}
}
