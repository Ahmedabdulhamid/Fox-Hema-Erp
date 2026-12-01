<?php

namespace Tests\Unit;

use App\Services\AppearanceSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Predis\Connection\Resource\Exception\StreamInitException;
use Tests\TestCase;

class AppearanceSettingsCacheTest extends TestCase
{
    public function test_get_uses_defaults_and_logs_when_redis_is_unavailable(): void
    {
        $settings = app(AppearanceSettings::class);
        $defaults = $settings->defaults();

        Cache::shouldReceive('rememberForever')
            ->once()
            ->andThrow(new StreamInitException('Redis is unavailable.'));
        Log::shouldReceive('warning')
            ->once()
            ->with('ERP appearance settings cache unavailable; using defaults.', [
                'exception' => StreamInitException::class,
            ]);

        $this->assertSame($defaults, $settings->get());
    }
}
