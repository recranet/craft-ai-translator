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

    /**
     * Assembled POST-style data per top-level Matrix field handle.
     *
     * Each handle owns a slot here so that its finalizer reads back its own
     * data. Using one local variable per loop iteration instead would make
     * every by-reference closure point at the last field's data — which
     * silently wrote one field's blocks into another and deleted the rest.
     *
     * @var array<string, array>
     */
    public array $matrixData = [];

    public int $skipped = 0;

    /** Nested entries copied from the source because the target had none */
    public int $created = 0;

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

    /**
     * Grows whenever the run will change the target: a translated value or
     * a copied nested entry. Used to decide whether a Matrix or Content Block
     * value needs writing back.
     */
    public function changeCount(): int
    {
        return count($this->units) + $this->created;
    }
}
