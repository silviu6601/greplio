<?php

namespace App\Services\Greplio\LocationSeoSuggestions;

use RuntimeException;

class OpenAiLocationSeoException extends RuntimeException
{
    public function __construct(
        public readonly string $safeReason,
        string $message = '',
    ) {
        parent::__construct($message !== '' ? $message : $safeReason);
    }
}
