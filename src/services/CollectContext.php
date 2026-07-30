<?php

namespace recranet\aitranslator\services;

/**
 * Mutable state shared by the unit collectors during one translateElement run.
 */
final class CollectContext
{
    /** @var array[] Units: ['key' => string, 'item' => TranslationItem, 'apply' => \Closure] */
    public array $units = [];

    /** @var \Closure[] Run after all applies (e.g. push assembled Matrix data) */
    public array $finalizers = [];

    public int $skipped = 0;

    /** @var array<string, string> sha1 per unit key for every non-empty source value seen */
    public array $sourceHashes = [];

    /**
     * @param array<string, string> $storedHashes Hashes from the previous translation run
     */
    public function __construct(
        public readonly array $storedHashes,
        public readonly bool $overwrite,
    ) {
    }
}
