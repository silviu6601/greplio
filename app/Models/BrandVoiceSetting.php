<?php

namespace App\Models;

use App\Constants\BrandVoiceResponseLength;
use App\Constants\BrandVoiceTone;
use Database\Factories\BrandVoiceSettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BrandVoiceSetting extends Model
{
    /** @use HasFactory<BrandVoiceSettingFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'tone',
        'response_length_preference',
        'approved_phrases',
        'forbidden_phrases',
        'compliance_notes',
        'default_apology_style',
    ];

    protected $attributes = [
        'tone' => BrandVoiceTone::CALM_WARM_CASUAL_PROFESSIONAL,
        'response_length_preference' => BrandVoiceResponseLength::MEDIUM,
    ];

    protected function casts(): array
    {
        return [
            'approved_phrases' => 'array',
            'forbidden_phrases' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function summary(): string
    {
        $parts = [
            'tone: '.$this->tone,
            'length: '.$this->response_length_preference,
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
