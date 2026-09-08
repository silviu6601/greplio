<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Step 21A — raised before any potentially external write from a demo
 * workspace. The customer-facing message never pretends the action ran.
 */
class GreplioDemoWriteBlockedException extends RuntimeException
{
    public const MESSAGE = 'This is sample data. Connect your real business to use this action.';

    public function __construct(string $feature = 'action')
    {
        parent::__construct(self::MESSAGE.' (blocked: '.$feature.')');
    }
}
