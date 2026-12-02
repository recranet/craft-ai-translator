<?php

namespace recranet\aitranslator\models;

/**
 * A single piece of text to translate.
 */
class TranslationItem
{
    public const FORMAT_TEXT = 'text';
    public const FORMAT_HTML = 'html';

    /**
     * @param string $label Human-readable field name (e.g. "Title", "Intro › Heading"), given to the model as context
     * @param int|null $maxLength Character limit the translation should respect (SEO fields, plain text char limits)
     */
    public function __construct(
        public string $text,
        public string $format = self::FORMAT_TEXT,
        public string $label = '',
        public ?int $maxLength = null,
    ) {
    }
}
