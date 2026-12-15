<?php

namespace App\Http\Controllers;

use App\Mcp\Call;
use App\Mcp\Server;
use App\Mcp\Uploads;
use App\Models\McpUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The MCP endpoint (Streamable HTTP, JSON responses only, no server-sent events) and its file transfer routes. */
class McpController extends Controller
{
    public function handle(Request $request, Server $server): JsonResponse|Response
    {
        $body = json_decode($request->getContent(), true);

        if (! is_array($body)) {
            return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error.']], 400);
        }

        $call = new Call($request->attributes->get('mcp_token'), $request->user(), $request);
        $batch = array_is_list($body) && $body !== [];
        $answers = [];

        foreach ($batch ? $body : [$body] as $message) {
            $answer = is_array($message) ? $server->handle($message, $call) : ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid request.']];
            if ($answer !== null) {
                $answers[] = $answer;
            }
        }

        if ($answers === []) {
            return response('', 202);
        }

        return response()->json($batch ? $answers : $answers[0], 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** This server keeps no stream open for server-initiated messages. */
    public function stream(): Response
    {
        return response('', 405, ['Allow' => 'POST']);
    }

    /** The target of get_upload_url: a signed, short-lived PUT of the raw file. */
    public function upload(Request $request, string $uuid): JsonResponse
    {
        $upload = McpUpload::where('uuid', $uuid)->firstOrFail();
        abort_if($upload->status !== 'pending', 409, 'This upload URL was already used.');

        $bytes = $request->getContent();
        abort_if($bytes === '', 422, 'The request body is empty.');

        $upload = app(Uploads::class)->receive($upload, $bytes);

        return response()->json(['upload_id' => $upload->uuid, 'sha256' => $upload->sha256, 'size' => $upload->size, 'duplicate_of' => $upload->extraction['duplicate_of'] ?? null]);
    }

    /** The target of a download link a tool handed out (audit packs, reports): signed and short-lived. */
    public function download(string $file): BinaryFileResponse
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}\.[a-z0-9]{2,5}$/', $file) === 1, 404);
        $path = 'mcp-downloads/'.$file;
        abort_unless(Storage::disk('local')->exists($path), 404);

        $name = Storage::disk('local')->exists($path.'.name') ? trim(Storage::disk('local')->get($path.'.name')) : $file;

        return response()->download(Storage::disk('local')->path($path), $name);
    }
}
