<x-layouts.app title="Accountant questions">
    <x-slot:subtitle>Open tax points for the accountant. Pick an answer and it is applied at once; bookings waiting on it move on at the next run. Every answer is audited and can be changed.</x-slot:subtitle>

    @error('answer')<p class="error mb-4">{{ $message }}</p>@enderror

    <div class="space-y-4">
        @foreach ($questions as $q)
            @php($answered = $q['answer'] !== null)
            <div class="card" id="q-{{ $q['key'] }}">
                <div class="card-header">
                    <div>
                        <span class="badge bg-slate-100 text-slate-600">{{ $q['topic'] }}</span>
                        @if ($answered)
                            <span class="badge bg-emerald-50 text-emerald-700">Answered</span>
                        @else
                            <span class="badge bg-amber-50 text-amber-700">Open</span>
                        @endif
                        @if ($q['affects'])
                            <span class="ml-1 text-xs text-slate-500">{{ $q['affects'] }}</span>
                        @endif
                    </div>
                </div>
                <form method="POST" action="{{ route('accountant-questions.answer', $q['key']) }}" class="space-y-3 px-5 py-4">
                    @csrf
                    <h2 class="text-sm font-semibold text-slate-900">{{ $q['question'] }}</h2>
                    <p class="help">{{ $q['context'] }}</p>

                    <div class="space-y-1.5">
                        @foreach ($q['options'] as $value => $label)
                            @php($checked = $answered ? $q['answer'] === $value : $q['current'] === $value && $value !== 'hold')
                            <label class="flex items-start gap-2 text-sm text-slate-800">
                                <input type="radio" name="answer" value="{{ $value }}" class="mt-0.5" @checked($checked) @disabled(! auth()->user()->can('answer-accountant-questions'))>
                                <span>{{ $label }}
                                    @if ($q['recommended'] === $value)<span class="ml-1 text-xs text-slate-500">(our suggestion)</span>@endif
                                </span>
                            </label>
                        @endforeach
                    </div>

                    <textarea class="input" name="note" rows="2" placeholder="Note or reasoning (optional)" @disabled(! auth()->user()->can('answer-accountant-questions'))>{{ $q['answer_note'] }}</textarea>

                    <div class="flex items-center justify-between gap-4">
                        <p class="text-xs text-slate-500">
                            @if ($answered)
                                Answered by {{ $q['answered_by'] ?? 'someone' }} on @dubai($q['answered_at']).
                            @else
                                Not answered yet.
                            @endif
                        </p>
                        @can('answer-accountant-questions')
                            <button class="btn btn-primary">{{ $answered ? 'Change answer' : 'Save answer' }}</button>
                        @endcan
                    </div>
                </form>
            </div>
        @endforeach
    </div>
</x-layouts.app>
