<?php

namespace App\Filament\Dashboard\Resources\ReviewReplyApprovals;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewReplyApprovals\Pages\CreateReviewReplyApproval;
use App\Filament\Dashboard\Resources\ReviewReplyApprovals\Pages\EditReviewReplyApproval;
use App\Filament\Dashboard\Resources\ReviewReplyApprovals\Pages\ListReviewReplyApprovals;
use App\Filament\Dashboard\Resources\ReviewReplyApprovals\Schemas\ReviewReplyApprovalForm;
use App\Filament\Dashboard\Resources\ReviewReplyApprovals\Tables\ReviewReplyApprovalsTable;
use App\Models\ReviewReplyApproval;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ReviewReplyApprovalResource extends Resource
{
    protected static ?string $model = ReviewReplyApproval::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static bool $shouldRegisterNavigation = false;

    public static function form(Schema $schema): Schema
    {
        return ReviewReplyApprovalForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ReviewReplyApprovalsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviewReplyApprovals::route('/'),
            'create' => CreateReviewReplyApproval::route('/create'),
            'edit' => EditReviewReplyApproval::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['review', 'location'])
            ->where('tenant_id', Filament::getTenant()?->getKey());
    }

    public static function canAccess(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        );
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Review Management');
    }

    public static function getNavigationLabel(): string
    {
        return __('Review Reply Approvals');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Review Reply Approvals');
    }

    public static function getModelLabel(): string
    {
        return __('Review Reply Approval');
    }
}
