<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Tests\Unit;

use Padosoft\PiiRedactor\Facades\Pii;
use Padosoft\PiiRedactor\RedactorEngine;
use Padosoft\PiiRedactor\Strategies\RedactionStrategy;
use Padosoft\PiiRedactor\Tests\TestCase;

/**
 * `pii-redactor.strategy = numbered`: the singleton engine must never carry
 * session state from one call (request, job) to the next.
 */
final class NumberedDefaultStrategyIsolationTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('pii-redactor.strategy', 'numbered');
    }

    public function test_each_redact_call_is_an_isolated_session(): void
    {
        $this->assertSame('[email-1]', Pii::redact('mario@acme.it'));
        // a different request on the same long-lived worker
        $this->assertSame('[email-1]', Pii::redact('luca@acme.it'));
        $this->assertSame('[email-1] [email-2] [email-1]', Pii::redact('luca@acme.it anna@acme.it luca@acme.it'));
        $this->assertSame($this->app->make(RedactorEngine::class), $this->app->make(RedactorEngine::class));
    }

    public function test_container_never_shares_the_stateful_strategy(): void
    {
        $this->assertNotSame($this->app->make(RedactionStrategy::class), $this->app->make(RedactionStrategy::class));
    }
}
