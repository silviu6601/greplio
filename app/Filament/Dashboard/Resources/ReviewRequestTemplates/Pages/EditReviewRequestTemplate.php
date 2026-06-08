<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestTemplates\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestTemplates\ReviewRequestTemplateResource;
use App\Services\Greplio\ReviewRequestComplianceValidator;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditReviewRequestTemplate extends EditRecord
{
    protected static string $resource = ReviewRequestTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $result = app(ReviewRequestComplianceValidator::class)->validateTemplate((string) $data['body'], $data['subject'] ?? null, null, $data['channel'] ?? null);

        if (! $result['valid']) {
            throw new \InvalidArgumentException(implode(' ', $result['errors']));
        }

        $record->update($data);

        return $record;
    }
}
