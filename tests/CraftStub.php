<?php

// Unit tests run without a Craft app; logging calls are no-ops here
if (!class_exists('Craft', false)) {
    class Craft
    {
        public static function warning(mixed $message, ?string $category = null): void
        {
        }
    }
}
