<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessTwinVersion extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['identity' => 'array', 'public_profile' => 'array', 'review_summary' => 'array', 'changes' => 'array', 'profile_observed_at' => 'datetime'];
    }
}
