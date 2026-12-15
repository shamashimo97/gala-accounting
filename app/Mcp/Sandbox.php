<?php

namespace App\Mcp;

use App\Services\Settings;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs a write for real inside a database transaction, then rolls it back: the preview of a financial
 * tool is exactly what the commit would do, and nothing is kept. Mail goes to the array mailer and
 * issued-document files go to a temporary folder for the duration. Numbers seen in a preview (invoice
 * serials, journal refs) are provisional: they are given back on rollback.
 */
final class Sandbox
{
    public function run(Closure $work): mixed
    {
        $mailer = config('mail.default');
        $documentsRoot = config('filesystems.disks.documents.root');
        $temp = storage_path('app/mcp-sandbox/'.Str::uuid());

        config(['mail.default' => 'array', 'filesystems.disks.documents.root' => $temp]);
        Storage::forgetDisk('documents');
        app('mail.manager')->forgetMailers();

        DB::beginTransaction();

        try {
            return $work();
        } finally {
            DB::rollBack();
            config(['mail.default' => $mailer, 'filesystems.disks.documents.root' => $documentsRoot]);
            Storage::forgetDisk('documents');
            app('mail.manager')->forgetMailers();
            app(Settings::class)->flush();
            try {
                File::deleteDirectory($temp);
            } catch (Throwable) {
                // A leftover temp folder is harmless.
            }
        }
    }
}
