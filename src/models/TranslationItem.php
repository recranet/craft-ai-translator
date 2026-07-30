<?php

namespace recranet\aitranslator\models;

/**
 * A single piece of text to translate.
 */
class TranslationItem
{
    public const FORMAT_TEXT = 'text';
    public const FORMAT_HTML = 'html';

    public function __construct(
        public string $text,
        public string $format = self::FORMAT_TEXT,
    ) {
    }
}
