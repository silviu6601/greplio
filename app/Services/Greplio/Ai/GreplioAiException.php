<?php

namespace App\Services\Greplio\Ai;

use RuntimeException;
use Throwable;

/**
 * Normalized, customer-safe AI provider failure.
 *
 * The message is safe to show in internal UI/logs and never contains keys,
 * tokens, or raw provider auth configuration.
 */
class GreplioAiException extends RuntimeException
{
    public const CATEGORY_NOT_CONFIGURED = 'not_configured';

    public const CATEGORY_UNSUPPORTED_TASK = 'unsupported_task';

    public const CATEGORY_NETWORK_ERROR = 'network_error';

    public const CATEGORY_AUTH_ERROR = 'auth_error';

    public const CATEGORY_RATE_LIMIT = 'rate_limit';

    public const CATEGORY_INSUFFICIENT_BALANCE = 'insufficient_balance';

    public const CATEGORY_MODEL_NOT_FOUND = 'model_not_found';

    public const CATEGORY_BAD_REQUEST = 'bad_request';

    public const CATEGORY_SERVER_ERROR = 'server_error';

    public const CATEGORY_EMPTY_RESPONSE = 'empty_response';

    public const CATEGORY_INVALID_PAYLOAD = 'invalid_payload';

    public const CATEGORY_UNKNOWN = 'unknown';

    public function __construct(
        public readonly string $errorCategory,
        string $safeMessage,
        ?Throwable $previous = null,
    ) {
        parent::__construct($safeMessage, 0, $previous);
    }

    public static function notConfigured(string $provider): self
    {
        return new self(
            self::CATEGORY_NOT_CONFIGURED,
            "AI provider '{$provider}' is not configured.",
        );
    }

    public static function unsupportedTask(string $task): self
    {
        return new self(
            self::CATEGORY_UNSUPPORTED_TASK,
            "Unsupported AI task '{$task}'.",
        );
    }

    public static function unsupportedProtocol(string $protocol): self
    {
        return new self(
            self::CATEGORY_BAD_REQUEST,
            "Unsupported AI protocol '{$protocol}'.",
        );
    }
}
