<?php

namespace App\Modules\POS\Services;

class PosPermissions
{
    public const VIEW = 'pos.view';

    public const CHECKOUT = 'pos.checkout';

    public const DEVICES_MANAGE = 'pos.devices.manage';

    public const SHIFTS_OPEN = 'pos.shifts.open';

    public const SHIFTS_CLOSE = 'pos.shifts.close';

    public const SHIFTS_APPROVE = 'pos.shifts.approve';

    public const RETURNS = 'pos.returns';

    public const CASH_MOVEMENTS = 'pos.cash_movements';

    public const STOCK_EXPLORER_VIEW = 'pos.stock_explorer.view';

    public const STOCK_EXPLORER_LOCATION_VIEW = 'pos.stock_explorer.location.view';

    public const STOCK_EXPLORER_CROSS_LOCATION_VIEW = 'pos.stock_explorer.cross_location.view';

    public const STOCK_EXPLORER_ALL_LOCATIONS_VIEW = 'pos.stock_explorer.all_locations.view';

    /** @deprecated Replenishment administration is owned by Inventory permissions. */
    public const STOCK_REQUESTS_MANAGE = 'pos.stock_requests.manage';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::VIEW, self::CHECKOUT, self::DEVICES_MANAGE, self::SHIFTS_OPEN, self::SHIFTS_CLOSE, self::SHIFTS_APPROVE, self::RETURNS, self::CASH_MOVEMENTS,
            self::STOCK_EXPLORER_VIEW, self::STOCK_EXPLORER_LOCATION_VIEW, self::STOCK_EXPLORER_CROSS_LOCATION_VIEW,
            self::STOCK_EXPLORER_ALL_LOCATIONS_VIEW, self::STOCK_REQUESTS_MANAGE];
    }
}
