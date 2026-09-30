<?php

namespace App\Constants;

enum MarketingPostVariantStatus: string
{
    case DRAFT = 'draft';
    case READY = 'ready';
    case SCHEDULED = 'scheduled';
    case PUBLISHED = 'published';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';
}
