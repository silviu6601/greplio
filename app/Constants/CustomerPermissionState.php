<?php

namespace App\Constants;

/**
 * Explicit communication permission state supplied by an ingestion source.
 *
 * GRANTED: the source attests explicit permission for the channel.
 * NOT_PROVIDED: no permission evidence was supplied (never SMS-eligible).
 * DENIED: the customer explicitly declined the channel (treated as no
 * permission for that channel).
 */
class CustomerPermissionState
{
    public const GRANTED = 'granted';

    public const NOT_PROVIDED = 'not_provided';

    public const DENIED = 'denied';
}
