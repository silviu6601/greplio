<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestTemplates\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestTemplates\ReviewRequestTemplateResource;
use App\Services\Greplio\ReviewRequestComplianceValidator;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateReviewRequestTemplate extends CreateRecord
{
    protected static string $resource = ReviewRequestTemplateResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $result = app(ReviewRequestComplianceValidator::class)->validateTemplate((string) $data['body'], $data['subject'] ?? null, null, $data['channel'] ?? null);

        if (! $result['valid']) {
            throw new \InvalidArgumentException(implode(' ', $result['errors']));
        }

        return static::getModel()::query()->create([
            ...$data,
            'tenant_id' => Filament::getTenant()->id,
        ]);
    }
}
