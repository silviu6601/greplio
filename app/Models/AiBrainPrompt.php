<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class AiBrainPrompt extends Model
{
    protected $fillable = [
        'ai_brain_feature_id',
        'key',
        'version',
        'title',
        'body',
        'is_active',
        'purpose',
        'system_template',
        'user_template',
        'variables',
        'model_settings',
        'output_schema',
        'status',
        'approved_by',
        'approved_at',
        'checksum',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'is_active' => 'boolean',
            'variables' => 'array',
            'model_settings' => 'array',
            'output_schema' => 'array',
            'approved_at' => 'datetime',
        ];
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function feature(): BelongsTo
    {
        return $this->belongsTo(AiBrainFeature::class, 'ai_brain_feature_id');
    }

    protected static function booted(): void
    {
        static::updating(function (self $prompt): void {
            if ($prompt->getOriginal('status') !== 'draft' && $prompt->isDirty([
                'system_template',
                'user_template',
                'variables',
                'model_settings',
                'output_schema',
                'body',
            ])) {
                throw new LogicException('Approved or active prompt versions are immutable.');
            }
        });

        static::deleting(function (self $prompt): void {
            if (in_array($prompt->status, ['active', 'approved'], true)) {
                throw new LogicException('Active or approved prompt versions cannot be deleted.');
            }
        });

        static::saving(function (self $prompt): void {
            $prompt->checksum = self::checksumFor([
                $prompt->system_template,
                $prompt->user_template,
                $prompt->variables,
                $prompt->model_settings,
                $prompt->output_schema,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $content
     */
    public static function checksumFor(array $content): string
    {
        $canonicalize = function (mixed $value) use (&$canonicalize): mixed {
            if (! is_array($value)) {
                return $value;
            }

            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map(fn (mixed $item): mixed => $canonicalize($item), $value);
        };

        return hash('sha256', json_encode($canonicalize($content), JSON_THROW_ON_ERROR));
    }
}
