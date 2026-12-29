<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessPublicReview extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['rating' => 'integer', 'published_at' => 'datetime', 'observed_at' => 'datetime', 'owner_replied_at' => 'datetime', 'highlights' => 'array'];
    }
}
