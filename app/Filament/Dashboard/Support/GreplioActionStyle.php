<?php

namespace App\Filament\Dashboard\Support;

use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteBulkAction;

class GreplioActionStyle
{
    public static function primary(Action $action): Action
    {
        return $action->color('primary');
    }

    public static function secondary(Action $action): Action
    {
        return $action->color('gray');
    }

    public static function tertiary(Action $action): Action
    {
        return $action->color('gray');
    }

    public static function danger(Action|BulkAction $action, ?string $modalHeading = null): Action|BulkAction
    {
        $action
            ->color('danger')
            ->requiresConfirmation();

        if ($modalHeading !== null) {
            $action->modalHeading($modalHeading);
        }

        return $action;
    }

    public static function deleteBulk(DeleteBulkAction $action, ?string $modalHeading = null): DeleteBulkAction
    {
        $action->color('danger');

        if ($modalHeading !== null) {
            $action->modalHeading($modalHeading);
        }

        return $action;
    }
}
