<?php

namespace App\Models;

use App\Constants\BrandVoiceTone;
use App\Constants\GreplioVisual;
use Database\Factories\BrandVoiceSettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class BrandVoiceSetting extends Model implements HasMedia
{
    /** @use HasFactory<BrandVoiceSettingFactory> */
    use HasFactory;

    use InteractsWithMedia;

    protected $fillable = [
        'tenant_id',
        'tone',
        'response_length_preference',
        'approved_phrases',
        'forbidden_phrases',
        'compliance_notes',
        'default_apology_style',
        'visual_style',
        'preferred_subjects',
        'people_policy',
        'environment_policy',
        'brand_color_hints',
        'image_tone',
        'preferred_composition',
        'avoid_list',
        'custom_visual_instructions',
        'ai_image_policy',
    ];

    protected $attributes = [
        'tone' => BrandVoiceTone::CALM_WARM_CASUAL_PROFESSIONAL,
        'response_length_preference' => 'medium',
    ];

    protected function casts(): array
    {
        return [
            'approved_phrases' => 'array',
            'forbidden_phrases' => 'array',
            'preferred_subjects' => 'array',
            'brand_color_hints' => 'array',
            'avoid_list' => 'array',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(GreplioVisual::COLLECTION_BUSINESS_IMAGES);
        $this->addMediaCollection(GreplioVisual::COLLECTION_BUSINESS_LOGO)
            ->singleFile();
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function summary(): string
    {
        $parts = [
            'tone: '.$this->tone,
        ];

        if (filled($this->default_apology_style)) {
            $parts[] = 'apology style: '.$this->default_apology_style;
        }

        if (filled($this->compliance_notes)) {
            $parts[] = 'compliance notes: '.$this->compliance_notes;
        }

        if ($this->approved_phrases !== null && $this->approved_phrases !== []) {
            $parts[] = 'approved phrases: '.implode(', ', $this->approved_phrases);
        }

        if ($this->forbidden_phrases !== null && $this->forbidden_phrases !== []) {
            $parts[] = 'avoid phrases: '.implode(', ', $this->forbidden_phrases);
        }

        return implode('; ', $parts);
    }
}
