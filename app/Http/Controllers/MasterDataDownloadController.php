<?php

namespace App\Http\Controllers;

use App\Modules\AccessManagement\Models\User;
use App\Modules\MasterData\Models\MasterDataOperation;
use App\Modules\MasterData\Services\MasterDataManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MasterDataDownloadController extends Controller
{
    public function __invoke(Request $request, MasterDataManager $manager, string $resource, string $kind, ?string $uuid = null): BinaryFileResponse
    {
        abort_unless(auth()->check(), 403);
        /** @var User $actor */
        $actor = auth()->user();
        abort_unless(in_array($resource, array_keys(MasterDataManager::RESOURCES), true), 404);
        $manager->authorize($actor, $resource, $kind === 'errors' ? 'import' : $kind);

        if ($kind === 'template') {
            $localeQuery = $request->query('locale');
            $locale = in_array($localeQuery, ['ar', 'en'], true) ? $localeQuery : app()->getLocale();
            $locale = in_array($locale, ['ar', 'en'], true) ? $locale : 'en';
            $path = $manager->template($actor, $resource, $locale);

            abort_unless($manager->isPrivateFile($path), 404);
            $downloadName = $localeQuery === null
                ? $resource.'-template.xlsx'
                : $resource.'-'.$locale.'-template.xlsx';

            return response()->download($path, $downloadName, [
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        abort_unless($uuid !== null, 404);
        $operation = MasterDataOperation::where('uuid', $uuid)->firstOrFail();
        abort_unless($operation->resource === $resource, 404);
        $manager->authorizeDownload($actor, $operation, $kind);

        $path = $kind === 'errors'
            ? $manager->errorPath($operation)
            : ($kind === 'export' ? $manager->exportPath($operation) : $manager->importPath($operation));
        abort_unless($manager->isPrivateFile($path), 404);
        $name = $kind === 'errors'
            ? $resource.'-import-errors.xlsx'
            : ($kind === 'export'
                ? $resource.'-export.xlsx'
                : $resource.'-'.$operation->operation.'.xlsx');

        return response()->download($path, $name, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
