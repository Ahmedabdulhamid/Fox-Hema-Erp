<?php

namespace App\Http\Controllers;

use App\Modules\BackupRestore\Services\RecoveryPackageDownload;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DownloadRecoveryPackageController extends Controller
{
    public function __invoke(Request $request, string $uuid, RecoveryPackageDownload $download): StreamedResponse
    {
        return $download->response($request->user(), $uuid);
    }
}
