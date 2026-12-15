<?php

namespace App\Http\Controllers;

use App\Models\ApiToken;
use App\Models\McpActivity;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** System → MCP activity: every MCP call, with arguments (secrets redacted) and the outcome. */
class McpActivityController extends Controller
{
    public const OUTCOMES = ['ok', 'preview', 'error', 'denied'];

    public function __invoke(Request $request): View
    {
        $filters = $request->validate([
            'token' => ['nullable', 'integer'],
            'tool' => ['nullable', 'string', 'max:80'],
            'outcome' => ['nullable', Rule::in(self::OUTCOMES)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $tz = config('gala.timezone');

        $rows = McpActivity::with(['token', 'user'])
            ->when($filters['token'] ?? null, fn ($q, $v) => $q->where('api_token_id', $v))
            ->when($filters['tool'] ?? null, fn ($q, $v) => $q->where('tool', 'like', $v.'%'))
            ->when($filters['outcome'] ?? null, fn ($q, $v) => $q->where('outcome', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', CarbonImmutable::parse($v, $tz)->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<', CarbonImmutable::parse($v, $tz)->addDay()->startOfDay()->utc()))
            ->latest('id')
            ->paginate(50)
            ->withQueryString();

        return view('mcp-activity.index', [
            'rows' => $rows,
            'filters' => $filters,
            'tokens' => ApiToken::orderBy('name')->get(['id', 'name']),
            'outcomes' => self::OUTCOMES,
        ]);
    }
}
