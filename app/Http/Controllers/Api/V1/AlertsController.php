<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AdminAlert;
use App\Models\PushSubscription;
use App\Services\Alerts\AdminAlerts;
use App\Services\Alerts\WebPush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in admin's alerts: the dashboard bell (in-app inbox) and this user's devices for
 * web push. Alerts are created by AdminAlerts; this only reads them and manages devices.
 */
class AlertsController extends Controller
{
    // ── Bell ────────────────────────────────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $alerts = AdminAlert::where('user_id', $user->id)->where('channel', 'in_app')->latest('id')->limit(30)
            ->get(['id', 'kind', 'title', 'body', 'url', 'read_at', 'created_at']);

        return response()->json([
            'data'   => $alerts,
            'unread' => AdminAlert::where('user_id', $user->id)->where('channel', 'in_app')->whereNull('read_at')->count(),
        ]);
    }

    public function markRead(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => 'sometimes|array', 'ids.*' => 'integer']);
        AdminAlert::where('user_id', $request->user()->id)->where('channel', 'in_app')->whereNull('read_at')
            ->when(isset($data['ids']), fn ($q) => $q->whereIn('id', $data['ids']))
            ->update(['read_at' => now()]);
        return response()->json(null, 204);
    }

    // ── Web push devices ────────────────────────────────────────────────────────────────

    /** The VAPID public key the browser subscribes with (served here so the frontend needs no setting). */
    public function pushKey(): JsonResponse
    {
        return response()->json(['data' => ['public_key' => config('webpush.public_key'), 'configured' => WebPush::configured()]]);
    }

    public function subscribe(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->merchant_id, 422, 'This needs a merchant account.');
        $data = $request->validate([
            'endpoint'    => ['required', 'string', 'max:2000', 'regex:/^https:\/\//'],
            'keys.p256dh' => 'required|string|max:200',
            'keys.auth'   => 'required|string|max:100',
        ]);
        if (strlen(WebPush::b64urlDecode($data['keys']['p256dh'])) !== 65 || strlen(WebPush::b64urlDecode($data['keys']['auth'])) !== 16) {
            return response()->json(['message' => 'Invalid push subscription keys.'], 422);
        }

        // One row per device; a device that changes hands (another admin signs in) moves with it
        $device = PushSubscription::withoutGlobalScopes()->updateOrCreate(
            ['endpoint_hash' => PushSubscription::hashEndpoint($data['endpoint'])],
            ['merchant_id' => $user->merchant_id, 'user_id' => $user->id, 'endpoint' => $data['endpoint'],
             'p256dh' => $data['keys']['p256dh'], 'auth' => $data['keys']['auth'],
             'user_agent' => mb_substr((string) $request->userAgent(), 0, 255), 'last_error' => null],
        );
        return response()->json(['data' => ['id' => $device->id, 'device' => AdminAlerts::deviceName($device)]], 201);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => 'required|string|max:2000']);
        PushSubscription::where('user_id', $request->user()->id)
            ->where('endpoint_hash', PushSubscription::hashEndpoint($data['endpoint']))->delete();
        return response()->json(null, 204);
    }

    /** Sends a test notification to this user's devices right away and reports each result. */
    public function testPush(Request $request, WebPush $push): JsonResponse
    {
        $user = $request->user();
        $devices = PushSubscription::where('user_id', $user->id)->get();
        if ($devices->isEmpty()) {
            return response()->json(['message' => 'Turn on notifications on this device first.'], 422);
        }

        $results = $devices->map(function (PushSubscription $device) use ($push, $user) {
            $alert = AdminAlert::create([
                'merchant_id' => $device->merchant_id, 'user_id' => $user->id, 'kind' => 'test', 'channel' => 'push',
                'recipient' => AdminAlerts::deviceName($device), 'push_subscription_id' => $device->id,
                'title' => 'Tes notifikasi Hontal', 'body' => 'Notifikasi admin berfungsi di perangkat ini.', 'url' => null, 'status' => 'queued',
            ]);
            $result = $push->send($device, ['title' => $alert->title, 'body' => $alert->body, 'tag' => "alert-{$alert->id}"]);
            $alert->update($result['ok'] ? ['status' => 'sent', 'sent_at' => now()] : ['status' => 'failed', 'error' => $result['error']]);
            if ($result['gone']) {
                $device->delete();
            } else {
                $device->update($result['ok'] ? ['last_success_at' => now(), 'last_error' => null] : ['last_error' => $result['error']]);
            }
            return ['device' => $alert->recipient, 'ok' => $result['ok'], 'error' => $result['error']];
        });

        return response()->json(['data' => $results->values()]);
    }
}
