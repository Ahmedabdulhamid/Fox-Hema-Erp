<div class="space-y-3" @if (collect($operations)->contains(fn ($operation) => in_array($operation->status, ['pending', 'queued', 'running'], true))) wire:poll.5s.visible @endif>
    @forelse ($operations as $operation)
        @php
            $manager = app(\App\Modules\MasterData\Services\MasterDataManager::class);
            $actor = auth()->user();
            $progress = $operation->total_rows > 0
                ? min(100, (int) round(($operation->processed_rows / $operation->total_rows) * 100))
                : ($operation->status === 'completed' ? 100 : 0);
            $status = $operation->status === 'running' ? 'processing' : $operation->status;
        @endphp
        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div class="flex items-center justify-between gap-3">
                <div>
                    <div class="font-medium">{{ __($operation->operation === 'import' ? 'Import Excel' : 'Export Excel') }}</div>
                    <div class="text-sm text-gray-500">{{ $operation->created_at?->format('Y-m-d H:i') }} - {{ __('master_data.statuses.'.$status) }}</div>
                </div>
                @if ($operation->operation === 'export' && $manager->canDownload($actor, $operation, 'export'))
                    <a class="fi-btn fi-btn-size-sm fi-btn-color-primary fi-btn-outlined" href="{{ $manager->downloadUrl($operation, 'export') }}">
                        {{ __('Download') }}
                    </a>
                @endif
            </div>
            <div class="mt-3">
                <div class="mb-1 flex justify-between text-xs text-gray-500">
                    <span>{{ __('master_data.progress') }}: {{ $progress }}%</span>
                    <span>{{ __('master_data.statuses.'.$status) }}</span>
                </div>
                <div class="h-2 overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700" role="progressbar" aria-valuenow="{{ $progress }}" aria-valuemin="0" aria-valuemax="100">
                    <div class="h-2 rounded-full bg-primary-600" style="width: {{ $progress }}%"></div>
                </div>
            </div>
            <div class="mt-2 text-sm">
                {{ __('Total') }}: {{ $operation->total_rows }}
                / {{ __('Processed') }}: {{ $operation->processed_rows }}
                / {{ __('Successful') }}: {{ $operation->successful_rows }}
                / {{ __('Failed') }}: {{ $operation->failed_rows }}
            </div>
            @if ($operation->operation === 'import' && $manager->canDownload($actor, $operation, 'errors'))
                <a class="text-sm underline" href="{{ $manager->downloadUrl($operation, 'errors') }}">{{ __('Download errors') }}</a>
            @endif
            @if ($manager->canRetry($actor, $operation))
                <form method="POST" action="{{ route('master-data.retry', ['uuid' => $operation->uuid]) }}" class="mt-2">
                    @csrf
                    <button type="submit" class="fi-btn fi-btn-size-sm fi-btn-color-primary fi-btn-outlined">{{ __('Retry') }}</button>
                </form>
            @endif
        </div>
    @empty
        <p class="text-sm text-gray-500">{{ __('No operations') }}</p>
    @endforelse
</div>
