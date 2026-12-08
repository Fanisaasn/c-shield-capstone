<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A knowledge base entry could not be indexed. The message is shown to the
 * administrator (knowledge_entries.index_error).
 */
class KnowledgeIndexingException extends RuntimeException
{
    /**
     * @param  bool  $retryable  Whether trying again later can succeed (timeout, quota, server error)
     */
    public function __construct(string $message, public readonly bool $retryable = false, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
