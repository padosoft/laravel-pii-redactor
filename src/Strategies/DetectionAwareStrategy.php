<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Strategies;

use Padosoft\PiiRedactor\Detectors\Detection;

/**
 * Optional extension of RedactionStrategy (v2.0): strategies that need the
 * whole Detection (entity type, dictionary candidates) instead of just
 * (value, detector name).
 *
 * The engine calls applyDetection() in LEFT-TO-RIGHT order of the text, so
 * stateful strategies (numbered placeholders) number matches in reading
 * order.
 */
interface DetectionAwareStrategy extends RedactionStrategy
{
    public function applyDetection(Detection $detection): string;
}
