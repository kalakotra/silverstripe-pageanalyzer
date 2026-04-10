<?php

declare(strict_types=1);

namespace Kalakotra\PageAnalyzer\Exceptions;

use RuntimeException;

/**
 * Thrown by PageAnalysisService when analysis fails.
 *
 * Separate from AIProviderException so callers can distinguish between
 * "AI gateway failed" and "AI returned unparseable output".
 */
final class PageAnalysisException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly string $reason = 'unknown',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Short machine-readable reason code.
     * Values: 'json_parse', 'json_schema', 'gateway_error', 'no_active_provider', 'unknown'
     */
    public function getReason(): string
    {
        return $this->reason;
    }
}
