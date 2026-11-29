<?php

namespace App\Http\Controllers;

use App\Modules\AccessManagement\Models\User;
use App\Modules\Purchasing\Models\PurchaseOrderExcelOperation;
use App\Modules\Purchasing\Services\PurchaseOrderExcelManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PurchaseOrderExcelDownloadController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, PurchaseOrderExcelManager $manager, string $kind, ?string $uuid = null): BinaryFileResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if ($kind === 'template') {
            $locale = in_array($request->query('locale'), ['ar', 'en'], true) ? $request->query('locale') : 'en';
            $path = $manager->template($actor, $locale);

            return response()->download($path, 'purchase-orders-'.$locale.'-template.xlsx', ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        }
        $operation = PurchaseOrderExcelOperation::where('uuid', $uuid)->firstOrFail();
        $manager->authorizeDownload($actor, $operation);
        abort_unless($kind === 'export' && $operation->status === 'completed' && $operation->result_path, 404);
        $path = Storage::disk(config('purchase-order-excel.disk'))->path($operation->result_path);

        $locale = in_array($operation->selection['locale'] ?? null, ['ar', 'en'], true)
            ? $operation->selection['locale']
            : 'en';

        return response()->download($path, 'purchase-orders-'.$locale.'-export.xlsx', ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
