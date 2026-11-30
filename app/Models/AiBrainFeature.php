<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiBrainFeature extends Model
{
    protected $fillable = [
        'key',
        'name',
        'description',
        'status',
        'owner',
        'sort',
    ];

    protected function casts(): array
    {
        return [
            'sort' => 'integer',
        ];
    }

    public function prompts(): HasMany
    {
        return $this->hasMany(AiBrainPrompt::class);
    }
}
