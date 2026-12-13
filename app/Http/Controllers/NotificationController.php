<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use App\Notifications\Alert;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The bell: the signed-in user's own alerts, and the phones they get them on. */
class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        $kind = array_key_exists((string) $request->query('kind'), Alert::KINDS) ? $request->query('kind') : null;
        $notifications = $request->user()->notifications()
            ->when($kind, fn ($q) => $q->where('data->kind', $kind))
            ->when($request->query('show') === 'unread', fn ($q) => $q->whereNull('read_at'))
            ->when($request->query('show') === 'read', fn ($q) => $q->whereNotNull('read_at'))
            ->paginate(30)->withQueryString();

        return view('notifications.index', ['notifications' => $notifications, 'kind' => $kind]);
    }

    /** Open the record an alert is about, marking it read. */
    public function open(Request $request, string $id): RedirectResponse
    {
        $n = $request->user()->notifications()->findOrFail($id);
        $n->markAsRead();
        $url = $n->data['url'] ?? null;

        // Only paths on this site (stored as /path).
        return $url && str_starts_with($url, '/') && ! str_starts_with($url, '//') ? redirect($url) : redirect()->route('notifications.index');
    }

    public function readAll(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return back()->with('success', __('All notifications marked as read.'));
    }

    /** "Allow notifications on this device": save the browser's push subscription. */
    public function subscribe(Request $request): JsonResponse
    {
        abort_unless(\App\Services\WebPush::configured(), 404);
        $data = $request->validate([
            'endpoint' => ['required', 'url', 'starts_with:https://', 'max:2000'],
            'keys.p256dh' => ['required', 'string', 'max:120'],
            'keys.auth' => ['required', 'string', 'max:60'],
        ]);

        PushSubscription::updateOrCreate(['endpoint_hash' => hash('sha256', $data['endpoint'])], [
            'user_id' => $request->user()->id,
            'endpoint' => $data['endpoint'],
            'public_key' => $data['keys']['p256dh'],
            'auth_token' => $data['keys']['auth'],
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 250),
        ]);

        return response()->json(['ok' => true]);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        $request->validate(['endpoint' => ['required', 'string', 'max:2000']]);
        PushSubscription::where('user_id', $request->user()->id)->where('endpoint_hash', hash('sha256', $request->input('endpoint')))->delete();

        return response()->json(['ok' => true]);
    }
}
