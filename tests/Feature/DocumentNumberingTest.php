<?php

namespace Tests\Feature;

use App\Modules\AccessManagement\Models\DocumentNumber;
use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\DocumentNumberService;
use App\Modules\Sales\Models\SalesOrder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\Concerns\DocumentTestSetup;
use Tests\TestCase;

class DocumentNumberingTest extends TestCase
{
    use DocumentTestSetup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDocuments();
    }

    private function allocate(Location $location, string $type = 'SO', ?string $uuid = null): string
    {
        return DB::transaction(fn () => app(DocumentNumberService::class)->allocate($location->id, $type, $uuid ?? (string) Str::uuid7()), 3);
    }

    public function test_locations_types_and_warehouse_have_independent_continuous_counters(): void
    {
        $other = Location::create(['name' => 'Second branch', 'type' => 'branch', 'is_active' => true]);
        $warehouse = Location::create(['name' => 'Central', 'type' => 'warehouse', 'is_active' => true]);
        foreach ([$this->documentBranch, $other, $warehouse] as $location) {
            foreach (['SO', 'PO', 'GRN', 'TRF'] as $type) {
                $this->assertSame($location->code.'-'.$type.'-'.now()->format('Y').'-000001', $this->allocate($location, $type));
            }
        }
        $this->assertStringEndsWith('-000002', $this->allocate($this->documentBranch));
        $this->assertSame(13, DocumentNumber::count());
    }

    public function test_replay_and_rollback_are_atomic_and_identity_cannot_move_locations(): void
    {
        $uuid = (string) Str::uuid7();
        $first = $this->allocate($this->documentBranch, uuid: $uuid);
        $this->assertSame($first, $this->allocate($this->documentBranch, uuid: strtoupper($uuid)));
        $this->assertSame(1, DocumentNumber::count());
        try {
            DB::transaction(function (): void {
                $this->allocate($this->documentBranch);
                throw new \RuntimeException('Rollback owner transaction');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('Rollback owner transaction', $exception->getMessage());
        }
        $this->assertSame(1, DocumentNumber::count());
        $this->assertStringEndsWith('-000002', $this->allocate($this->documentBranch));
        $other = Location::create(['name' => 'Other owner', 'type' => 'branch', 'is_active' => true]);
        $this->expectException(ValidationException::class);
        $this->allocate($other, uuid: $uuid);
    }

    public function test_invoice_numbers_share_one_configurable_sequence_across_branches(): void
    {
        $other = Location::create(['name' => 'Second invoice branch', 'type' => 'branch', 'is_active' => true]);
        DB::transaction(fn () => app(DocumentNumberService::class)
            ->configureInitialInvoiceNumber($this->documentActor, 6975));

        $first = DB::transaction(fn () => app(DocumentNumberService::class)
            ->allocate((int) $this->documentBranch->id, 'INV', (string) Str::uuid7()));
        $second = DB::transaction(fn () => app(DocumentNumberService::class)
            ->allocateGlobal((int) $other->id, 'INV', (string) Str::uuid7()));

        $this->assertSame('6975', $first);
        $this->assertSame('6976', $second);
        $this->assertSame(6976, (int) DB::table('document_number_sequences')->where('global_scope', 'INV')->value('last_number'));
        $this->assertSame(2, DB::table('document_numbers')->where('document_type', 'INV')->whereNull('location_id')->count());
    }

    public function test_only_global_super_admin_can_configure_initial_invoice_number(): void
    {
        $actor = User::factory()->create();

        $this->expectException(HttpException::class);
        DB::transaction(fn () => app(DocumentNumberService::class)->configureInitialInvoiceNumber($actor, 6975));
    }

    public function test_calendar_year_changes_do_not_reset_counters_and_name_changes_do_not_change_prefix(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 31));
        $this->assertStringEndsWith('-2026-000001', $this->allocate($this->documentBranch));
        $code = $this->documentBranch->code;
        $this->documentBranch->update(['name' => 'Renamed branch']);
        $this->travelTo(now()->setDate(2027, 1, 1));
        $this->assertSame($code.'-SO-2027-000002', $this->allocate($this->documentBranch));
        $this->travelBack();
    }

    public function test_legacy_collisions_are_skipped_without_max_or_rewriting_history(): void
    {
        $legacy = SalesOrder::factory()->create(['location_id' => $this->documentBranch->id,
            'order_number' => $this->documentBranch->code.'-SO-'.now()->format('Y').'-000001']);
        $original = $legacy->refresh()->getAttributes();
        $this->assertStringEndsWith('-000002', $this->allocate($this->documentBranch));
        $this->assertSame($original, $legacy->fresh()->getAttributes());
        $this->expectException(ValidationException::class);
        $this->allocate($this->documentBranch, uuid: $legacy->uuid);
    }

    public function test_number_ledger_is_immutable_through_normal_quiet_and_bulk_application_writes(): void
    {
        $this->allocate($this->documentBranch);
        $row = DocumentNumber::firstOrFail();
        foreach ([fn () => $row->forceFill(['number' => 'changed'])->save(), fn () => $row->saveQuietly(), fn () => $row->deleteQuietly(),
            fn () => DocumentNumber::whereKey($row->id)->update(['number' => 'changed']), fn () => DocumentNumber::whereKey($row->id)->delete(),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Allocated number mutation was accepted.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(1, DocumentNumber::count());
    }

    public function test_database_constraints_prevent_duplicate_number_and_document_identity(): void
    {
        $this->allocate($this->documentBranch);
        $values = DocumentNumber::firstOrFail()->getAttributes();
        unset($values['id']);
        $values['document_uuid'] = (string) Str::uuid7();
        $this->expectException(QueryException::class);
        DB::table('document_numbers')->insert($values);
    }

    public function test_number_allocation_requires_a_document_transaction(): void
    {
        $this->expectException(\LogicException::class);
        app(DocumentNumberService::class)->allocate($this->documentBranch->id, 'SO', (string) Str::uuid7());
    }

    public function test_concurrent_independent_mariadb_connections_never_duplicate_or_reallocate_numbers(): void
    {
        $configuration = config('database.connections.mysql');
        $this->assertSame('mysql', DB::getDriverName());
        $same = (string) Str::uuid7();
        $identities = [$same, $same, (string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
        $workers = [];
        $start = microtime(true) + 2;
        try {
            foreach ($identities as $identity) {
                $process = new Process([PHP_BINARY, base_path('tests/Support/DocumentNumberWorker.php')], base_path(), [
                    'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => DB::connection()->getDatabaseName(),
                    'DB_HOST' => $configuration['host'], 'DB_PORT' => (string) $configuration['port'],
                    'DB_USERNAME' => $configuration['username'], 'DB_PASSWORD' => $configuration['password'], 'DB_URL' => '',
                    'APP_CONFIG_CACHE' => base_path('storage/framework/phase3-no-config-cache.php'),
                    'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
                    'DOCUMENT_LOCATION' => (string) $this->documentBranch->id, 'DOCUMENT_UUID' => $identity, 'DOCUMENT_START' => (string) $start,
                ]);
                $process->setTimeout(90)->start();
                $workers[] = $process;
            }
            $numbers = [];
            foreach ($workers as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
                $numbers[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR)['number'];
            }
            $this->assertSame($numbers[0], $numbers[1]);
            $this->assertCount(5, array_unique($numbers));
            $this->assertSame(5, DocumentNumber::count());
            $this->assertSame(5, (int) DB::table('document_number_sequences')->value('last_number'));
        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
        }
    }

    public function test_concurrent_global_invoice_allocations_across_branches_are_unique(): void
    {
        $other = Location::create(['name' => 'Concurrent invoice branch', 'type' => 'branch', 'is_active' => true]);
        $configuration = config('database.connections.mysql');
        $this->assertSame('mysql', DB::getDriverName());
        $workers = [];
        $numbers = [];
        $start = microtime(true) + 2;
        try {
            foreach (range(1, 6) as $index) {
                $process = new Process([PHP_BINARY, base_path('tests/Support/DocumentNumberWorker.php')], base_path(), [
                    'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => DB::connection()->getDatabaseName(),
                    'DB_HOST' => $configuration['host'], 'DB_PORT' => (string) $configuration['port'],
                    'DB_USERNAME' => $configuration['username'], 'DB_PASSWORD' => $configuration['password'], 'DB_URL' => '',
                    'APP_CONFIG_CACHE' => base_path('storage/framework/phase3-no-config-cache.php'),
                    'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
                    'DOCUMENT_LOCATION' => (string) ($index % 2 === 0 ? $other->id : $this->documentBranch->id),
                    'DOCUMENT_TYPE' => 'INV', 'DOCUMENT_UUID' => (string) Str::uuid7(), 'DOCUMENT_START' => (string) $start,
                ]);
                $process->setTimeout(90)->start();
                $workers[] = $process;
            }
            foreach ($workers as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
                $numbers[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR)['number'];
            }
        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
        }

        $this->assertCount(6, array_unique($numbers));
        $this->assertSame(6, DB::table('document_numbers')->where('document_type', 'INV')->whereNull('location_id')->count());
        $this->assertSame(6, (int) DB::table('document_number_sequences')->where('global_scope', 'INV')->value('last_number'));
    }
}
