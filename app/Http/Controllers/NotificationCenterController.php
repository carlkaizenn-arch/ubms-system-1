<?php

namespace App\Http\Controllers;

use App\Models\UserNotification;
use App\Services\NotificationCenterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class NotificationCenterController extends Controller
{
    public function index(Request $request, NotificationCenterService $notifications): JsonResponse|View
    {
        $validated = $request->validate(['filter' => ['nullable', 'in:all,unread,alerts']]);
        $user = $request->user();
        if (Cache::add('notification-center-refreshed:'.$user->id, true, now()->addSeconds(45))) {
            $notifications->refreshFor($user);
        }

        $payload = $notifications->listForUser($user, $validated['filter'] ?? 'all');
        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        return view('notifications.index', [
            'notifications' => $payload['notifications'],
            'unreadCount' => $payload['unread_count'],
        ]);
    }

    public function markRead(Request $request, UserNotification $userNotification, NotificationCenterService $notifications): Response
    {
        abort_unless($userNotification->user_id === $request->user()->id
            && in_array($userNotification->module, $notifications->accessibleModules($request->user()), true), 404);
        $userNotification->forceFill(['read_at' => $userNotification->read_at ?? now()])->save();

        return response()->noContent();
    }

    public function markAllRead(Request $request, NotificationCenterService $notifications): JsonResponse
    {
        $updated = $request->user()->businessNotifications()
            ->whereIn('module', $notifications->accessibleModules($request->user()))
            ->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['updated' => $updated]);
    }
}
