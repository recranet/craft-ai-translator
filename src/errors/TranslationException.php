<?php

namespace recranet\aitranslator\errors;

class TranslationException extends \Exception
{
    /**
     * Whether retrying the request may succeed (rate limits, timeouts, flaky
     * model output). Configuration errors (missing API key) are not retryable.
     */
    public bool $retryable;

    public function __construct(string $message = '', bool $retryable = true, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->retryable = $retryable;
    }
}
