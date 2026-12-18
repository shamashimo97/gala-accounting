<?php

namespace App\Http\Controllers;

use App\Models\Property;
use App\Services\Statements\ExpenseSheetImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Upload an expense sheet / building SOA, review the property each line goes to, then apply. */
class ExpenseSheetController extends Controller
{
    public function __construct(private ExpenseSheetImporter $importer) {}

    public function upload(Request $request): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:10240', 'mimes:csv,txt,xlsx'], 'property_id' => ['nullable', 'integer', 'exists:properties,id']]);

        $sheet = $this->importer->read($request->file('file'), $request->integer('property_id') ? Property::find($request->integer('property_id')) : null);
        $token = Str::random(24);
        Cache::put("expense-sheet:{$request->user()->id}:{$token}", $sheet, now()->addHours(3));

        return redirect()->route('expense-sheets.review', $token);
    }

    public function review(Request $request, string $token): View|RedirectResponse
    {
        $sheet = Cache::get("expense-sheet:{$request->user()->id}:{$token}");
        if (! $sheet) {
            return redirect()->route('owner-expenses.index')->with('error', 'That upload has expired. Upload the sheet again.');
        }

        $properties = Property::orderBy('code')->get(['id', 'code', 'official_name'])->keyBy('id');

        return view('expense-sheets.review', ['sheet' => $sheet, 'token' => $token, 'properties' => $properties]);
    }

    public function apply(Request $request, string $token): RedirectResponse
    {
        $key = "expense-sheet:{$request->user()->id}:{$token}";
        $sheet = Cache::get($key);
        if (! $sheet) {
            return redirect()->route('owner-expenses.index')->with('error', 'That upload has expired. Upload the sheet again.');
        }

        $ticked = array_map('intval', (array) $request->input('apply', []));
        $choices = collect((array) $request->input('property', []))
            ->filter(fn ($id, $line) => in_array((int) $line, $ticked, true))->all();

        $c = $this->importer->apply($sheet, $choices, $request->user());
        Cache::forget($key);

        return redirect()->route('owner-expenses.index', ['month' => substr(collect($sheet['rows'])->min('date') ?? now()->toDateString(), 0, 7)])
            ->with('status', "{$c['created']} expenses allocated to properties, {$c['duplicates']} already there, {$c['skipped']} not applied.");
    }
}
