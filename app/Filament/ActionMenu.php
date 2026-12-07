<?php

namespace App\Filament;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;

final class ActionMenu
{
    /**
     * @param  array<Action | ActionGroup>  $actions
     */
    public static function forTable(array $actions): ActionGroup
    {
        return self::make($actions)->iconButton()->tooltip(__('More actions'));
    }

    /**
     * @param  array<Action | ActionGroup>  $actions
     */
    public static function forHeader(array $actions): ActionGroup
    {
        return self::make($actions)->button();
    }

    /**
     * @param  array<Action | ActionGroup>  $actions
     */
    private static function make(array $actions): ActionGroup
    {
        return ActionGroup::make($actions)
            ->label(__('More actions'))
            ->icon('heroicon-m-ellipsis-vertical')
            ->color('gray')
            ->size('sm')
            ->dropdownPlacement('bottom-end');
    }
}
