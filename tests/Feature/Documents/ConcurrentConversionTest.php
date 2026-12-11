<?php

namespace Tests\Feature\Documents;

use App\Models\Document;
use App\Services\Documents\DocumentVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * [RULE] No gaps, no reuse: 50 conversions started at the same moment, each in its own operating
 * system process, against one shared database file.
 */
class ConcurrentConversionTest extends TestCase
{
    use BuildsInvoicing;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = storage_path('framework/testing/concurrency-'.getmypid());
        File::deleteDirectory($this->dir);
        File::ensureDirectoryExists($this->dir.'/documents');
        touch($this->dir.'/db.sqlite');

        config([
            'database.connections.sqlite.database' => $this->dir.'/db.sqlite',
            'database.connections.sqlite.busy_timeout' => 120000,
            'filesystems.disks.documents.root' => $this->dir.'/documents',
        ]);
        DB::purge('sqlite');
        Storage::forgetDisk('documents');
        Artisan::call('migrate', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    public function test_fifty_parallel_conversions_leave_no_gaps_and_no_duplicates(): void
    {
        $this->setUpInvoicing();
        // setUpInvoicing fakes the disk; this test needs the real one, shared with the child processes.
        config(['filesystems.disks.documents.root' => $this->dir.'/documents']);
        Storage::forgetDisk('documents');
        Storage::set('documents', Storage::build(['driver' => 'local', 'root' => $this->dir.'/documents', 'throw' => true]));

        $checkIn = CarbonImmutable::now('Asia/Dubai')->subDays(40);
        $ids = [];

        for ($l = 0; $l < 5; $l++) {
            $property = $this->unit();

            for ($i = 0; $i < 10; $i++) {
                $ids[] = $this->book($property, 7000 + $l * 100 + $i, [
                    'arrivalDate' => $checkIn->toDateString(), 'departureDate' => $checkIn->addDays(4)->toDateString(),
                ])->id;
            }
        }

        $this->assertSame(100, Document::currentProForma()->count());
        DB::disconnect('sqlite');

        $env = [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->dir.'/db.sqlite', 'DB_BUSY_TIMEOUT' => '120000',
            'DOCUMENTS_ROOT' => $this->dir.'/documents', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array',
        ];

        $results = Process::pool(function (Pool $pool) use ($ids, $env) {
            foreach ($ids as $id) {
                $pool->path(base_path())->env($env)->timeout(300)->command([PHP_BINARY, 'artisan', 'documents:convert', '--reservation='.$id]);
            }
        })->start()->wait();

        foreach ($results as $result) {
            $this->assertTrue($result->successful(), $result->output().$result->errorOutput());
        }
        $year = now('Asia/Dubai')->year;

        // 50 guest invoices and 50 fee invoices: every booking converted exactly once.
        $this->assertSame(50, Document::where('type', 'tax_invoice_guest')->distinct()->count('reservation_id'));
        $this->assertSame(100, Document::tax()->count());

        // Each landlord's series runs 1..10, and Gala's master register runs 1..50.
        foreach (Document::tax()->get()->groupBy('series') as $series => $documents) {
            $this->assertSame(range(1, 10), $documents->pluck('number')->sort()->values()->all(), $series);
        }
        $masters = Document::where('type', 'tax_invoice_fee')->pluck('master_serial')->sort()->values()->all();
        $this->assertSame(array_map(fn ($n) => sprintf('GG-%d-%06d', $year, $n), range(1, 50)), $masters);
        $this->assertSame(100, Document::tax()->distinct()->count('serial'));

        // Counters agree, hash chains hold, every PDF is on disk and unchanged.
        $this->assertSame(['series' => 10, 'documents' => 100, 'problems' => []], app(DocumentVerifier::class)->verify());
    }
}
