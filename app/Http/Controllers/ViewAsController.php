<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\ViewAs;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ViewAsController extends Controller
{
    public function start(Request $request, User $user): RedirectResponse
    {
        abort_unless(ViewAs::canView($request->user(), $user), 422, 'You can view as an active, approved user who is not a super admin.');

        $request->session()->put(ViewAs::SESSION_KEY, $user->id);
        AuditLog::record('view_as.started', $user, meta: ['viewer_id' => $request->user()->id, 'role' => $user->role->value]);

        return redirect()->route('dashboard')->with('status', "You are now seeing the app as {$user->name} ({$user->role->label()}). Nothing can be changed until you exit.");
    }

    public function exit(Request $request): RedirectResponse
    {
        $targetId = $request->session()->pull(ViewAs::SESSION_KEY);
        $target = $targetId ? User::find($targetId) : null;

        if ($target) {
            AuditLog::record('view_as.ended', $target, meta: ['viewer_id' => $request->user()->id]);
        }

        return redirect()->route('users.index')->with('status', $target ? "Stopped viewing as {$target->name}." : 'You are back in your own view.');
    }
}
