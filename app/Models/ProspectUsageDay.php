<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProspectUsageDay extends Model
{
    protected $fillable = ['usage_date', 'reserved_usd', 'spent_usd'];

    protected function casts(): array
    {
        return ['usage_date' => 'date'];
    }
}
