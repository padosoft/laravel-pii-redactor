<?php

declare(strict_types=1);

namespace Padosoft\PiiRedactor\Tests\Unit\Dictionary;

use Padosoft\PiiRedactor\Dictionary\TextNormalizer;
use PHPUnit\Framework\TestCase;

final class TextNormalizerTest extends TestCase
{
    public function test_folds_case_and_accents(): void
    {
        $this->assertSame('niccolo', TextNormalizer::token('NICCOLÒ'));
        $this->assertSame('jose', TextNormalizer::token('José'));
        $this->assertSame('francois', TextNormalizer::token('François'));
        $this->assertSame('cafe', TextNormalizer::token("cafe\u{0301}"), 'combining marks are stripped');
    }

    public function test_phrase_splits_on_apostrophes_hyphens_and_spaces(): void
    {
        $this->assertSame('d angelo', TextNormalizer::phrase("D'Angelo"));
        $this->assertSame('dell acqua', TextNormalizer::phrase('Dell’Acqua'));
        $this->assertSame('rossi bianchi', TextNormalizer::phrase('Rossi-Bianchi'));
        $this->assertSame('maria grazia', TextNormalizer::phrase("  Maria \t Grazia "));
        $this->assertSame('nicolo', TextNormalizer::phrase("Nicolo'"));
    }

    public function test_starts_upper(): void
    {
        $this->assertTrue(TextNormalizer::startsUpper('Rossi'));
        $this->assertTrue(TextNormalizer::startsUpper('Èrica'));
        $this->assertFalse(TextNormalizer::startsUpper('rossi'));
        $this->assertFalse(TextNormalizer::startsUpper('èrica'));
        $this->assertFalse(TextNormalizer::startsUpper('123'));
        $this->assertFalse(TextNormalizer::startsUpper(''));
    }
}
