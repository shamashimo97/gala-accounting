<x-layouts.app title="Settings">
    <x-slot:subtitle>Compliance switches. Confirm each with the tax agent before go-live; every change is audited.</x-slot:subtitle>

    <form method="POST" action="{{ route('settings.update') }}" class="card">
        @csrf @method('PUT')
        <div class="card-header">
            <h2 class="card-title">Compliance configuration</h2>
            @cannot('manage-settings')<span class="badge bg-slate-100 text-slate-600">View only</span>@endcannot
        </div>
        <div class="divide-y divide-slate-100">
            @foreach ($definitions as $key => $definition)
                @php($value = old("settings.$key", $values[$key]))
                <div class="grid gap-2 px-5 py-4 md:grid-cols-3 md:gap-6">
                    <div class="md:col-span-2">
                        <label class="text-sm font-medium text-slate-900" for="setting-{{ $key }}">{{ $definition['label'] }}</label>
                        <p class="help">{{ $definition['help'] }}</p>
                        <p class="mt-1 font-mono text-[11px] text-slate-400">{{ $key }}</p>
                    </div>
                    <div>
                        @if ($definition['type'] === 'enum')
                            <select class="input" id="setting-{{ $key }}" name="settings[{{ $key }}]" @disabled(! auth()->user()->can('manage-settings'))>
                                @foreach ($definition['options'] as $option => $label)
                                    <option value="{{ $option }}" @selected($value === $option)>{{ $label }}</option>
                                @endforeach
                            </select>
                        @elseif ($definition['type'] === 'bool')
                            <select class="input" id="setting-{{ $key }}" name="settings[{{ $key }}]" @disabled(! auth()->user()->can('manage-settings'))>
                                <option value="0" @selected(! $value)>Off</option>
                                <option value="1" @selected((bool) $value)>On</option>
                            </select>
                        @else
                            <input class="input" id="setting-{{ $key }}" name="settings[{{ $key }}]" value="{{ $value }}"
                                   inputmode="{{ $definition['type'] === 'int' ? 'numeric' : 'decimal' }}" @disabled(! auth()->user()->can('manage-settings'))>
                        @endif
                        @error("settings.$key")<p class="error">{{ $message }}</p>@enderror
                    </div>
                </div>
            @endforeach
        </div>
        @can('manage-settings')
            <div class="flex justify-end border-t border-slate-200 px-5 py-4"><button class="btn btn-primary">Save settings</button></div>
        @endcan
    </form>
</x-layouts.app>
