<?php

namespace recranet\aitranslator\tests;

use PHPUnit\Framework\TestCase;
use recranet\aitranslator\services\ExampleService;

class ExampleServiceTest extends TestCase
{
    private function call(string $method, ...$args): mixed
    {
        $service = (new \ReflectionClass(ExampleService::class))->newInstanceWithoutConstructor();

        $reflection = new \ReflectionMethod($service, $method);

        return $reflection->isStatic() ? $reflection->invoke(null, ...$args) : $reflection->invoke($service, ...$args);
    }

    public function testHtmlIsFlattenedToPlainText(): void
    {
        $this->assertSame(
            "Welkom & fijn dat je er bent\nRuime plaatsen\nWifi",
            $this->call('plain', '<h2>Welkom &amp; fijn dat je er bent</h2><ul><li>Ruime plaatsen</li><li>Wifi</li></ul>'),
        );
    }

    public function testUntranslatedAndTooShortTextsAreNoExamples(): void
    {
        $this->assertNull($this->call('pair', '<p>Zelfde tekst hier</p>', 'Zelfde tekst hier'));
        $this->assertNull($this->call('pair', 'Kort', 'Short'));
        $this->assertNull($this->call('pair', 'Een langere brontekst', ''));
        $this->assertSame(
            ['source' => 'Een langere brontekst', 'target' => 'A longer source text'],
            $this->call('pair', '<p>Een langere brontekst</p>', '<p>A longer source text</p>'),
        );
    }
}
