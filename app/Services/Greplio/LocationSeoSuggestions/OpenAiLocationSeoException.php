<?php

namespace App\Services\Greplio\LocationSeoSuggestions;

use RuntimeException;

class OpenAiLocationSeoException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $diagnostics
     */
    public function __construct(
        public readonly string $safeReason,
        public readonly array $diagnostics = [],
        string $message = '',
    ) {
        parent::__construct($message !== '' ? $message : $safeReason);
    }
}
