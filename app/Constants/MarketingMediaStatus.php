<?php

namespace App\Constants;

enum MarketingMediaStatus: string
{
    case PENDING = 'pending';
    case READY = 'ready';
    case UPLOADED = 'uploaded';
    case FAILED = 'failed';
}
