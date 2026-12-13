<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Tests\Unit;

use Padosoft\PiiRedactor\Detectors\DictionaryDetector;
use Padosoft\PiiRedactor\Dictionary\DictionaryEntry;
use Padosoft\PiiRedactor\Dictionary\DictionaryOptions;
use Padosoft\PiiRedactor\Facades\Pii;
use Padosoft\PiiRedactor\RedactorEngine;
use Padosoft\PiiRedactor\Strategies\NumberedPlaceholderStrategy;
use Padosoft\PiiRedactor\Strategies\RedactionStrategyFactory;
use Padosoft\PiiRedactor\Tests\TestCase;

/**
 * v2.0 wiring: config → ItalyPack (address threshold, phone guard),
 * DictionaryOptions binding, placeholder settings, 'numbered' strategy.
 */
final class V2ServiceProviderTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('pii-redactor.placeholders.prefixes', ['phone_it' => 'tel']);
        $app['config']->set('pii-redactor.phone_it.extra_exclude_keywords', ['tessera sanitaria']);
        $app['config']->set('pii-redactor.dictionary.single_token', 'unique');
    }

    public function test_default_pack_uses_prudent_address_threshold_and_phone_guard(): void
    {
        $out = Pii::redact('Ferie dal 01 02 2026, ci vediamo in piazza della Signoria alle 14, abito in via Roma 12, tel 333 123 4567, tessera sanitaria 3471234567.');

        $this->assertSame('Ferie dal 01 02 2026, ci vediamo in piazza della Signoria alle 14, abito in [REDACTED], tel [REDACTED], tessera sanitaria 3471234567.', $out);
    }

    public function test_address_threshold_from_config(): void
    {
        $this->app['config']->set('pii-redactor.address_it.min_confidence', 0.0);
        $this->app->forgetInstance(RedactorEngine::class);
        $this->app->forgetInstance('pii-redactor');
        Pii::clearResolvedInstances();

        $this->assertSame('in [REDACTED] alle 14', Pii::redact('in piazza della Signoria alle 14'));
    }

    public function test_dictionary_options_come_from_config(): void
    {
        $options = $this->app->make(DictionaryOptions::class);
        $this->assertSame('unique', $options->singleToken);
    }

    public function test_facade_redact_with_placeholders_and_a_per_request_dictionary(): void
    {
        $dictionary = new DictionaryDetector(
            [DictionaryEntry::person(5, 'Paola', 'Ricci')],
            $this->app->make(DictionaryOptions::class),
        );
        $r = Pii::withDetector($dictionary)->redactWithPlaceholders('Paola Ricci, 333 123 4567, paola@acme.it');

        $this->assertSame('[persona-1], [tel-1], [email-1]', $r->text);
        // the singleton engine is untouched
        $this->assertArrayNotHasKey('dictionary', Pii::detectors());
    }

    public function test_numbered_strategy_from_factory_is_fresh_each_time(): void
    {
        $factory = $this->app->make(RedactionStrategyFactory::class);
        $a = $factory->make('numbered');
        $b = $factory->make('numbered');

        $this->assertInstanceOf(NumberedPlaceholderStrategy::class, $a);
        $this->assertNotSame($a, $b);
        $this->assertSame('[tel-1]', $a->apply('3331234567', 'phone_it'));
        $this->assertSame('[tel-1]', $b->apply('3471234567', 'phone_it'));
    }
}
