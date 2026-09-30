<?php

namespace App\Constants;

enum MarketingGenerationStatus: string
{
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
    case SKIPPED = 'skipped';
}
