<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Services\MasterData\MasterDataImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ImportController extends Controller
{
    public function show(): View
    {
        return view('import.index', ['result' => null, 'importId' => null, 'columns' => MasterDataImporter::COLUMNS]);
    }

    public function template(MasterDataImporter $importer): Response
    {
        return response($importer->template(), 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="gala-master-data-template.csv"',
        ]);
    }

    /** Step 1: upload and dry-run. Nothing is saved. */
    public function preview(Request $request, MasterDataImporter $importer): View
    {
        $request->validate(['file' => ['required', 'file', 'max:5120', 'extensions:csv,txt']]);

        $importId = (string) Str::uuid();
        $path = $request->file('file')->storeAs('imports', "{$importId}.csv", 'local');

        return view('import.index', [
            'result' => $importer->preview(Storage::disk('local')->path($path)),
            'importId' => $importId,
            'columns' => MasterDataImporter::COLUMNS,
        ]);
    }

    /** Step 2: commit the file that was previewed. All rows or none. */
    public function commit(Request $request, MasterDataImporter $importer): RedirectResponse|View
    {
        $data = $request->validate(['import_id' => ['required', 'uuid']]);
        $relative = "imports/{$data['import_id']}.csv";

        abort_unless(Storage::disk('local')->exists($relative), 404);

        $path = Storage::disk('local')->path($relative);
        $result = $importer->commit($path);

        if (! $result['committed']) {
            return view('import.index', ['result' => $result, 'importId' => $data['import_id'], 'columns' => MasterDataImporter::COLUMNS]);
        }

        AuditLog::record('masterdata.import', meta: ['file_sha256' => hash_file('sha256', $path), 'rows' => count($result['rows'])]);

        return redirect()->route('completeness.index')->with('status', 'Import committed: '.count($result['rows']).' row(s). Imported fee agreements still need confirmation.');
    }
}
