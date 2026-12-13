<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor;

use Padosoft\PiiRedactor\Detectors\Detection;
use Padosoft\PiiRedactor\Detectors\Detector;
use Padosoft\PiiRedactor\Events\PiiRedactionPerformed;
use Padosoft\PiiRedactor\Exceptions\DetectorException;
use Padosoft\PiiRedactor\Ner\NerDriver;
use Padosoft\PiiRedactor\Placeholders\PlaceholderMap;
use Padosoft\PiiRedactor\Placeholders\RedactionResult;
use Padosoft\PiiRedactor\Reports\DetectionReport;
use Padosoft\PiiRedactor\Strategies\DetectionAwareStrategy;
use Padosoft\PiiRedactor\Strategies\NumberedPlaceholderStrategy;
use Padosoft\PiiRedactor\Strategies\RedactionStrategy;

/**
 * Core engine — orchestrates registered detectors against a strategy.
 *
 * The engine is stateful only with respect to the registered detector list,
 * the active default strategy, and the enabled flag. Calls to redact() /
 * scan() are pure functions of (text, registered detectors).
 *
 * Overlap policy: when two detectors match overlapping byte ranges, the
 * earlier (lower-offset) detection wins; ties are broken by longer match.
 * This is deterministic and predictable; callers can audit it via scan().
 *
 * Enabled flag: when false, redact() returns the original text unchanged
 * (scan() always runs regardless). Mirrors the pii-redactor.enabled config key.
 *
 * Audit trail: when $auditTrailEnabled is true, redact() fires a
 * PiiRedactionPerformed event after the substitution loop with detection
 * counts (no raw PII). Default is false to preserve v0.1 backward compat.
 *
 * NER driver: optional pluggable named-entity recognition driver. When set,
 * its detections are merged into the same overlap-resolution pipeline as
 * the registered Detector list. Default null preserves v0.1 behavior.
 *
 * v2.0: per-call detector sets (withDetector / withoutDetectors /
 * onlyDetectors return clones, so a tenant dictionary never lands on the
 * shared singleton), DetectionAwareStrategy support (replacements computed
 * left-to-right), and redactWithPlaceholders() returning the text plus the
 * numbered placeholder map.
 */
final class RedactorEngine
{
    /**
     * @var array<string, Detector>
     */
    private array $detectors = [];

    /**
     * @var array<string, string>
     */
    private array $placeholderPrefixes = [];

    private string $placeholderFormat = NumberedPlaceholderStrategy::DEFAULT_FORMAT;

    private bool $placeholderOriginals = false;

    public function __construct(
        private RedactionStrategy $strategy,
        private bool $enabled = true,
        private bool $auditTrailEnabled = false,
        private ?NerDriver $nerDriver = null,
    ) {}

    public function register(Detector $detector): void
    {
        $name = $detector->name();
        if ($name === '') {
            throw new DetectorException('Detector name must not be empty.');
        }
        $this->detectors[$name] = $detector;
    }

    /**
     * Sugar for the public Facade — alias of register().
     */
    public function extend(string $alias, Detector $detector): void
    {
        if ($alias !== $detector->name()) {
            throw new DetectorException(sprintf(
                'Detector alias [%s] does not match Detector::name() [%s]. The alias is the canonical id.',
                $alias,
                $detector->name(),
            ));
        }
        $this->register($detector);
    }

    /**
     * @return array<string, Detector>
     */
    public function detectors(): array
    {
        return $this->detectors;
    }

    public function strategy(): RedactionStrategy
    {
        return $this->strategy;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function withStrategy(RedactionStrategy $strategy): self
    {
        $clone = clone $this;
        $clone->strategy = $strategy;

        return $clone;
    }

    public function withEnabled(bool $enabled): self
    {
        $clone = clone $this;
        $clone->enabled = $enabled;

        return $clone;
    }

    public function withAuditTrail(bool $enabled): self
    {
        $clone = clone $this;
        $clone->auditTrailEnabled = $enabled;

        return $clone;
    }

    public function withNerDriver(NerDriver $driver): self
    {
        $clone = clone $this;
        $clone->nerDriver = $driver;

        return $clone;
    }

    /**
     * Clone with one extra detector (replaces a detector with the same name).
     * The receiver is untouched — use it for per-request / per-tenant
     * detectors such as a DictionaryDetector.
     */
    public function withDetector(Detector $detector): self
    {
        $clone = clone $this;
        $clone->register($detector);

        return $clone;
    }

    /**
     * Clone without the named detectors.
     */
    public function withoutDetectors(string ...$names): self
    {
        $clone = clone $this;
        foreach ($names as $name) {
            unset($clone->detectors[$name]);
        }

        return $clone;
    }

    /**
     * Clone keeping only the named detectors (unknown names are ignored).
     */
    public function onlyDetectors(string ...$names): self
    {
        $clone = clone $this;
        $clone->detectors = array_intersect_key($clone->detectors, array_flip($names));

        return $clone;
    }

    /**
     * Clone with the numbered-placeholder settings used by
     * redactWithPlaceholders().
     *
     * @param  array<string, string>  $prefixes  type → prefix (merged over the defaults).
     */
    public function withPlaceholderOptions(array $prefixes = [], ?string $format = null, ?bool $includeOriginals = null): self
    {
        $clone = clone $this;
        $clone->placeholderPrefixes = array_merge($clone->placeholderPrefixes, $prefixes);
        $clone->placeholderFormat = $format ?? $clone->placeholderFormat;
        $clone->placeholderOriginals = $includeOriginals ?? $clone->placeholderOriginals;

        return $clone;
    }

    /**
     * Redact with numbered placeholders stable within a session.
     *
     * Pass the map returned by the previous call of the same conversation
     * (object or its toArray() form) to keep the numbering; null starts a new
     * session. The returned map is NEVER persisted by the package.
     *
     * When the engine is disabled the text is returned unchanged together
     * with the (unchanged) map.
     *
     * @param  PlaceholderMap|array<string, mixed>|null  $map
     */
    public function redactWithPlaceholders(string $text, PlaceholderMap|array|null $map = null): RedactionResult
    {
        if (is_array($map)) {
            $map = PlaceholderMap::fromArray($map);
        }
        $strategy = new NumberedPlaceholderStrategy(
            $map,
            $this->placeholderPrefixes,
            $this->placeholderFormat,
            $this->placeholderOriginals,
        );

        if (! $this->enabled || $text === '') {
            return new RedactionResult($text, $strategy->map(), new DetectionReport([]));
        }

        $detections = $this->collectDetections($text);
        $output = $this->substitute($text, $detections, $strategy);

        return new RedactionResult($output, $strategy->map(), new DetectionReport($detections));
    }

    public function scan(string $text): DetectionReport
    {
        return new DetectionReport($this->collectDetections($text));
    }

    public function redact(string $text, ?RedactionStrategy $override = null): string
    {
        if (! $this->enabled || $text === '') {
            return $text;
        }

        $strategy = $override ?? $this->strategy;
        if ($override === null && $strategy instanceof NumberedPlaceholderStrategy) {
            // Stateful default held by the (singleton) engine: one fresh,
            // isolated session per call — never state shared across requests.
            $strategy = $strategy->fresh();
        }
        $detections = $this->collectDetections($text);
        if ($detections === []) {
            return $text;
        }

        return $this->substitute($text, $detections, $strategy);
    }

    /**
     * @param  list<Detection>  $detections
     */
    private function substitute(string $text, array $detections, RedactionStrategy $strategy): string
    {
        // Replacements are COMPUTED left-to-right (stateful strategies number
        // in reading order) and APPLIED right-to-left so that earlier offsets
        // remain valid.
        $replacements = [];
        foreach ($detections as $i => $d) {
            $replacements[$i] = $strategy instanceof DetectionAwareStrategy
                ? $strategy->applyDetection($d)
                : $strategy->apply($d->value, $d->detector);
        }

        $output = $text;
        for ($i = count($detections) - 1; $i >= 0; $i--) {
            $d = $detections[$i];
            $output = substr_replace($output, $replacements[$i], $d->offset, $d->length);
        }

        if ($this->auditTrailEnabled && $detections !== []) {
            PiiRedactionPerformed::dispatch(
                $this->countsByDetector($detections),
                count($detections),
                $strategy->name(),
            );
        }

        return $output;
    }

    /**
     * @return list<Detection>
     */
    private function collectDetections(string $text): array
    {
        $all = [];
        foreach ($this->detectors as $detector) {
            foreach ($detector->detect($text) as $d) {
                $all[] = $d;
            }
        }

        if ($this->nerDriver !== null) {
            foreach ($this->nerDriver->detect($text) as $d) {
                $all[] = $d;
            }
        }

        return $this->resolveOverlaps($all);
    }

    /**
     * @param  list<Detection>  $detections
     * @return array<string, int>
     */
    private function countsByDetector(array $detections): array
    {
        $counts = [];
        foreach ($detections as $d) {
            $counts[$d->detector] = ($counts[$d->detector] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * @param  list<Detection>  $detections
     * @return list<Detection>
     */
    private function resolveOverlaps(array $detections): array
    {
        if (count($detections) <= 1) {
            return $detections;
        }

        usort($detections, static function (Detection $a, Detection $b): int {
            if ($a->offset !== $b->offset) {
                return $a->offset <=> $b->offset;
            }

            // Tie on offset: longer match wins.
            return $b->length <=> $a->length;
        });

        $kept = [];
        $cursor = -1;
        foreach ($detections as $d) {
            if ($d->offset < $cursor) {
                continue; // overlaps with a previously-kept detection.
            }
            $kept[] = $d;
            $cursor = $d->endOffset();
        }

        return $kept;
    }
}
