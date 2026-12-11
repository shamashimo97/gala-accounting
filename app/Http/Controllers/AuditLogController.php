<?php

namespace App\Http\Controllers;

use App\Enums\AuditSource;
use App\Models\AuditLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AuditLogController extends Controller
{
    public function __invoke(Request $request): View
    {
        $filters = $request->validate([
            'source' => ['nullable', Rule::enum(AuditSource::class)],
            'user_id' => ['nullable', 'integer'],
            'event' => ['nullable', 'string', 'max:60'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $tz = config('gala.timezone');

        $logs = AuditLog::with('user')
            ->when($filters['source'] ?? null, fn ($q, $v) => $q->where('source', $v))
            ->when($filters['user_id'] ?? null, fn ($q, $v) => $q->where('user_id', $v))
            ->when($filters['event'] ?? null, fn ($q, $v) => $q->where('event', 'like', $v.'%'))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', CarbonImmutable::parse($v, $tz)->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<', CarbonImmutable::parse($v, $tz)->addDay()->startOfDay()->utc()))
            ->latest('id')
            ->paginate(50)
            ->withQueryString();

        return view('audit-log.index', [
            'logs' => $logs,
            'filters' => $filters,
            'sources' => AuditSource::cases(),
            'users' => User::orderBy('name')->get(['id', 'name']),
        ]);
    }
}
