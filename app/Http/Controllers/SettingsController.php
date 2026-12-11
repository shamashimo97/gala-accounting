<?php

namespace App\Http\Controllers;

use App\Services\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function index(Settings $settings): View
    {
        return view('settings.index', [
            'definitions' => $settings->definitions(),
            'values' => $settings->all(),
        ]);
    }

    public function update(Request $request, Settings $settings): RedirectResponse
    {
        $rules = [];
        $labels = [];

        foreach ($settings->definitions() as $key => $definition) {
            $rules["settings.{$key}"] = $definition['type'] === 'percent'
                ? ['required', 'numeric', 'min:0', 'max:99.99']
                : $settings->rules($definition);
            $labels["settings.{$key}"] = $definition['label'];
        }

        $validated = $request->validate($rules, [], $labels)['settings'];

        DB::transaction(function () use ($validated, $settings) {
            foreach ($validated as $key => $value) {
                $settings->set($key, $value);
            }
        });

        return back()->with('status', 'Settings saved.');
    }
}
