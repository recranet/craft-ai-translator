<?php

namespace recranet\aitranslator\errors;

class TranslationException extends \Exception
{
    /**
     * Whether retrying the request may succeed (rate limits, timeouts, flaky
     * model output). Configuration errors (missing API key) are not retryable.
     */
    public bool $retryable;

    /**
     * The provider answered, but not with one translation per text (wrong
     * count, unparseable JSON). Worth retrying in smaller batches.
     */
    public bool $malformedResponse = false;

    public function __construct(string $message = '', bool $retryable = true, ?\Throwable $previous = null, bool $malformedResponse = false)
    {
        parent::__construct($message, 0, $previous);
        $this->retryable = $retryable;
        $this->malformedResponse = $malformedResponse;
    }
}
