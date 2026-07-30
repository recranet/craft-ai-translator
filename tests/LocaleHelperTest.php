<?php

namespace recranet\aitranslator\tests;

use PHPUnit\Framework\TestCase;
use recranet\aitranslator\helpers\LocaleHelper;

class LocaleHelperTest extends TestCase
{
    public function testDeepLTargetMapping(): void
    {
        $this->assertSame('NL', LocaleHelper::toDeepLTarget('nl-NL'));
        $this->assertSame('DE', LocaleHelper::toDeepLTarget('de'));
        $this->assertSame('EN-US', LocaleHelper::toDeepLTarget('en'));
        $this->assertSame('EN-GB', LocaleHelper::toDeepLTarget('en-GB'));
        $this->assertSame('PT-BR', LocaleHelper::toDeepLTarget('pt-BR'));
        $this->assertSame('FR', LocaleHelper::toDeepLTarget('fr-BE'));
        $this->assertSame('NL', LocaleHelper::toDeepLTarget('nl_NL'));
    }

    public function testDeepLSourceMapping(): void
    {
        $this->assertSame('NL', LocaleHelper::toDeepLSource('nl-NL'));
        $this->assertSame('EN', LocaleHelper::toDeepLSource('en-GB'));
        $this->assertSame('PT', LocaleHelper::toDeepLSource('pt-BR'));
    }
}
