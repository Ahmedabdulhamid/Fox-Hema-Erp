<?php

namespace App\Http\Controllers;

use App\Modules\AccessManagement\Models\User;
use App\Modules\MasterData\Models\MasterDataOperation;
use App\Modules\MasterData\Services\MasterDataManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class MasterDataRetryController extends Controller
{
    public function __invoke(Request $request, MasterDataManager $manager, string $uuid): RedirectResponse
    {
        abort_unless(auth()->check(), 403);
        /** @var User $actor */
        $actor = auth()->user();
        $operation = MasterDataOperation::where('uuid', $uuid)->firstOrFail();
        $manager->retry($actor, $operation);

        return back()->with('status', __('master_data.queued'));
    }
}
