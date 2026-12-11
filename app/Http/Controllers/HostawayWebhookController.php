<?php

namespace App\Http\Controllers;

use App\Jobs\SyncHostawayReservation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Hostaway unified webhook. Authenticated with HTTP basic auth (set in Hostaway's webhook settings).
 * The body is only used to find the reservation ID; the reservation is then fetched from the API.
 */
class HostawayWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = (string) config('hostaway.webhook_user');
        $password = (string) config('hostaway.webhook_password');

        if ($user === '' || $password === '') {
            return response()->json(['error' => 'Webhook is not configured.'], 503);
        }

        if (! hash_equals($user, (string) $request->getUser()) || ! hash_equals($password, (string) $request->getPassword())) {
            return response()->json(['error' => 'Unauthorized.'], 401, ['WWW-Authenticate' => 'Basic realm="hostaway"']);
        }

        $id = $this->reservationId($request);

        if ($id === null) {
            // Messages and future event types: acknowledged, nothing to do.
            return response()->json(['status' => 'ignored']);
        }

        SyncHostawayReservation::dispatch($id);
        Log::info('Hostaway webhook queued a reservation sync', ['reservation' => $id, 'event' => $request->input('event')]);

        return response()->json(['status' => 'queued'], 202);
    }

    private function reservationId(Request $request): ?int
    {
        $event = mb_strtolower((string) $request->input('event'));
        $object = mb_strtolower((string) $request->input('object'));

        if (! str_contains($event, 'reservation') && $object !== 'reservation') {
            return null;
        }

        foreach (['data.hostawayReservationId', 'data.reservationId', 'data.id', 'hostawayReservationId', 'reservationId'] as $key) {
            $value = $request->input($key);

            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return null;
    }
}
