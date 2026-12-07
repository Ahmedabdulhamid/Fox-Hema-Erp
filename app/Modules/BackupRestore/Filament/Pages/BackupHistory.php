<?php

namespace App\Modules\BackupRestore\Filament\Pages;

use App\Filament\ActionMenu;
use App\Modules\BackupRestore\Filament\BackupPage;
use App\Modules\BackupRestore\Models\BackupRestoreRun;
use App\Modules\BackupRestore\Models\BackupRun;
use App\Modules\BackupRestore\Services\BackupAccess;
use App\Modules\BackupRestore\Services\BackupCoordinator;
use App\Modules\BackupRestore\Services\BackupFailure;
use App\Modules\BackupRestore\Services\BackupMonitoring;
use App\Modules\BackupRestore\Services\BackupNameFormatter;
use App\Modules\BackupRestore\Services\BackupPermissions;
use App\Modules\BackupRestore\Services\BackupReadiness;
use App\Modules\BackupRestore\Services\RecoveryPackageSigning;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;

class BackupHistory extends BackupPage
{
    use WithPagination;

    protected const TITLE = 'backup_history';

    protected const PERMISSION = BackupPermissions::VIEW;

    protected string $view = 'backup-restore::backup-history';

    protected static ?string $slug = 'backup-history';

    public string $status = '';

    #[Locked]
    public string $requestToken = '';

    #[Locked]
    public ?string $detailsUuid = null;

    #[Locked]
    public bool $pollingOperations = false;

    public function mount(): void
    {
        $this->actor();
        $this->requestToken = (string) Str::uuid();
        $this->pollingOperations = app(BackupMonitoring::class)->hasActiveOperations();
    }

    public function refreshStatus(): void
    {
        $this->actor();

        $wasPollingOperations = $this->pollingOperations;
        $this->pollingOperations = app(BackupMonitoring::class)->hasActiveOperations();
        if (! $wasPollingOperations && ! $this->pollingOperations) {
            $this->skipRender();

            return;
        }

        $this->clearHistoryComputed();
    }

    public function refreshHistory(): void
    {
        $this->actor();
        $this->pollingOperations = app(BackupMonitoring::class)->hasActiveOperations();
        $this->clearHistoryComputed();
    }

    #[Computed]
    public function blockers(): array
    {
        $this->actor();

        return app(BackupReadiness::class)->displayBlockers();
    }

    #[Computed]
    public function monitoring(): array
    {
        $this->actor();

        return app(BackupMonitoring::class)->snapshot();
    }

    /** @return array<string, string> */
    #[Computed]
    public function displayNames(): array
    {
        $this->actor();
        $monitoring = $this->monitoring;

        return app(BackupNameFormatter::class)->labels(collect($this->runs->items())
            ->concat([$monitoring['last_verified'], $monitoring['last_failed']])
            ->filter());
    }

    #[Computed]
    public function coverage(): array
    {
        $this->actor();

        return app(BackupReadiness::class)->coverage();
    }

    protected function getHeaderActions(): array
    {
        return [ActionMenu::forHeader([
            Action::make('manualFullBackup')->label(__('backup_restore.create_backup'))->icon('heroicon-o-plus')
                ->visible(fn (): bool => app(BackupAccess::class)->allows(auth()->user(), 'backups.run'))
                ->disabled(fn (): bool => $this->blockers !== [])
                ->tooltip(fn (): ?string => $this->blockers !== [] ? __('backup_restore.engine_blocked') : null)
                ->requiresConfirmation()->modalDescription(config('backup-restore.zip_enabled') === true
                    ? __('backup_restore.manual_confirmation_zip')
                    : __('backup_restore.manual_confirmation'))
                ->action(fn () => $this->requestManualBackup()),
            Action::make('downloadLatestBackup')->label(__('backup_restore.download_archive'))
                ->icon('heroicon-o-arrow-down-tray')
                ->visible(fn (): bool => $this->latestVerifiedBackup() !== null && ! $this->isLegacyBackup($this->latestVerifiedBackup()) && $this->canDownload)
                ->url(fn (): string => route('backups.download', ['uuid' => $this->latestVerifiedBackup()->uuid])),
            Action::make('downloadLatestLegacyBackup')->label(__('backup_restore.download_legacy_backup'))
                ->icon('heroicon-o-arrow-down-tray')
                ->visible(fn (): bool => $this->latestVerifiedBackup() !== null && $this->isLegacyBackup($this->latestVerifiedBackup()) && $this->canDownload)
                ->url(fn (): string => route('backups.download', ['uuid' => $this->latestVerifiedBackup()->uuid])),
            Action::make('verifyLatestBackup')->label(__('backup_restore.verify_backup'))
                ->icon('heroicon-o-shield-check')->color('gray')
                ->visible(fn (): bool => $this->canVerify)
                ->url(fn (): string => RestoreCenter::getUrl()),
            Action::make('refreshHistory')->label(__('backup_restore.refresh'))->icon('heroicon-o-arrow-path')
                ->color('gray')->action(fn () => $this->refreshHistory()),
        ])];
    }

    public function latestVerifiedBackup(): ?BackupRun
    {
        return $this->monitoring['last_verified'];
    }

    public function isLegacyBackup(BackupRun $run): bool
    {
        return $run->archive_format !== 'zip-v1';
    }

    #[Computed]
    public function canVerify(): bool
    {
        return app(BackupAccess::class)->allows($this->actor(), 'backups.verify');
    }

    #[Computed]
    public function latestSuccessfulIsolatedVerification(): bool
    {
        $backup = $this->latestVerifiedBackup();
        if ($backup === null) {
            return false;
        }

        return BackupRestoreRun::query()->where('backup_run_id', $backup->id)
            ->where('mode', 'verify_only')
            ->where('status', 'verified')
            ->whereNotNull('completed_at')
            ->where('artifact_checksum', $backup->ciphertext_checksum)
            ->where('verification_findings->archive_integrity_verified', true)
            ->where('verification_findings->isolated_restoration_completed', true)
            ->where('verification_findings->isolated_restoration_verified', true)
            ->exists();
    }

    public function requestManualBackup(): void
    {
        $actor = $this->actor();
        app(BackupAccess::class)->authorize($actor, 'backups.run');
        try {
            app(BackupCoordinator::class)->request($actor, $this->requestToken);
            $this->requestToken = (string) Str::uuid();
            $this->pollingOperations = app(BackupMonitoring::class)->hasActiveOperations();
            $this->clearHistoryComputed();
            Notification::make()->success()->title(__('backup_restore.manual_requested'))->send();
        } catch (BackupFailure $failure) {
            $message = 'backup_restore.errors.'.$failure->getMessage();
            Notification::make()->danger()->title(Lang::has($message) ? __($message) : __('backup_restore.errors.backup_failed'))->send();
        }
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
        $this->closeDetails();
    }

    private function clearHistoryComputed(): void
    {
        unset($this->runs, $this->monitoring, $this->blockers, $this->coverage, $this->displayNames, $this->detailsRun);
    }

    public function showDetails(string $uuid): void
    {
        $this->actor();
        BackupRun::query()->where('uuid', $uuid)->firstOrFail(['uuid']);
        $this->detailsUuid = $uuid;
        unset($this->detailsRun);
    }

    public function closeDetails(): void
    {
        $this->detailsUuid = null;
        unset($this->detailsRun);
    }

    #[Computed]
    public function detailsRun(): ?BackupRun
    {
        if ($this->detailsUuid === null) {
            return null;
        }

        $this->actor();

        return BackupRun::query()->where('uuid', $this->detailsUuid)
            ->select(['id', 'uuid', 'trigger', 'status', 'verification_status', 'created_at', 'started_at', 'completed_at', 'verified_at', 'failure_code',
                'application_version', 'size_bytes', 'file_count', 'legal_hold', 'ciphertext_checksum', 'archive_format', 'destination_id'])
            ->selectSub($this->verifiedRestoreEvidenceQuery(), 'has_verified_isolated_recovery')
            ->with('destination:id,name,bucket')
            ->with(['restores' => fn ($query) => $query->where('mode', 'verify_only')->latest('id')->limit(1)])
            ->first();
    }

    #[Computed]
    public function canDownload(): bool
    {
        return app(BackupAccess::class)->allows($this->actor(), BackupPermissions::DOWNLOAD);
    }

    #[Computed]
    public function recoveryPackageSigningAvailable(): bool
    {
        $this->actor();

        return app(RecoveryPackageSigning::class)->isConfigured();
    }

    public function isolatedRecoveryVerified(BackupRun $run): bool
    {
        return (bool) $run->getAttribute('has_verified_isolated_recovery');
    }

    public function latestRestoreAttemptStatus(BackupRun $run): ?string
    {
        $status = $run->getAttribute('latest_restore_attempt_status');

        return is_string($status) && in_array($status, ['requested', 'verifying', 'verified', 'failed', 'cancelled'], true)
            ? $status
            : null;
    }

    #[Computed]
    public function runs(): LengthAwarePaginator
    {
        $this->actor();
        $this->validate(['status' => ['nullable', Rule::in(['queued', 'capturing', 'encrypting', 'uploading', 'verifying', 'available', 'failed', 'cancelled', 'deleting', 'deletion_failed', 'deleted'])]]);

        return BackupRun::query()->select(['id', 'uuid', 'status', 'verification_status', 'trigger', 'created_at', 'started_at', 'captured_at', 'completed_at', 'verified_at', 'failure_code', 'application_version', 'size_bytes', 'file_count', 'legal_hold', 'ciphertext_checksum', 'archive_format', 'destination_id'])
            ->selectSub($this->verifiedRestoreEvidenceQuery(), 'has_verified_isolated_recovery')
            ->selectSub($this->latestRestoreAttemptStatusQuery(), 'latest_restore_attempt_status')
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(destination_snapshot, '$.cleanup_required')) AS cleanup_required")
            ->with('destination:id,name,bucket')
            ->when($this->status !== '', fn ($query) => $query->where('status', $this->status))
            ->latest('id')->paginate(20);
    }

    private function verifiedRestoreEvidenceQuery(): Builder
    {
        return BackupRestoreRun::query()->selectRaw('1')
            ->whereColumn('backup_run_id', 'backup_runs.id')
            ->where('mode', 'verify_only')
            ->where('status', 'verified')
            ->whereNotNull('completed_at')
            ->whereColumn('artifact_checksum', 'backup_runs.ciphertext_checksum')
            ->where('verification_findings->archive_integrity_verified', true)
            ->where('verification_findings->isolated_restoration_completed', true)
            ->where('verification_findings->isolated_restoration_verified', true)
            ->limit(1);
    }

    private function latestRestoreAttemptStatusQuery(): Builder
    {
        return BackupRestoreRun::query()->select('status')
            ->whereColumn('backup_run_id', 'backup_runs.id')
            ->where('mode', 'verify_only')
            ->latest('id')
            ->limit(1);
    }
}
