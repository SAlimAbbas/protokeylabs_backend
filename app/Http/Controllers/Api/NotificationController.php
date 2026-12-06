<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdminNotification;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function adminIndex(Request $request): JsonResponse
    {
        $perPage = min(48, max(1, (int) $request->input('per_page', 20)));
        $query = AdminNotification::query()->latest();

        if ($request->boolean('unread_only')) {
            $query->whereNull('read_at');
        }
        if ($request->filled('type')) {
            $query->where('type', (string) $request->input('type'));
        }

        $items = $query->paginate($perPage);
        $unreadCount = AdminNotification::whereNull('read_at')->count();

        return response()->json([
            'success' => true,
            'notifications' => $items->items(),
            'unread_count' => $unreadCount,
            'pagination' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
            ],
        ]);
    }

    public function adminMarkRead(int $id): JsonResponse
    {
        $notification = AdminNotification::findOrFail($id);
        if (!$notification->read_at) {
            $notification->read_at = now();
            $notification->save();
        }

        return response()->json([
            'success' => true,
            'notification' => $notification,
            'unread_count' => AdminNotification::whereNull('read_at')->count(),
        ]);
    }

    public function adminMarkAllRead(): JsonResponse
    {
        AdminNotification::whereNull('read_at')->update(['read_at' => now()]);

        return response()->json([
            'success' => true,
            'unread_count' => 0,
            'message' => 'All admin notifications marked as read.',
        ]);
    }

    public function customerIndex(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $perPage = min(48, max(1, (int) $request->input('per_page', 20)));

        $items = UserNotification::where('user_id', $user->id)
            ->latest()
            ->paginate($perPage);

        $unreadCount = UserNotification::where('user_id', $user->id)
            ->whereNull('read_at')
            ->count();

        return response()->json([
            'success' => true,
            'notifications' => $items->items(),
            'unread_count' => $unreadCount,
            'pagination' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
            ],
        ]);
    }

    public function customerMarkRead(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $notification = UserNotification::where('id', $id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        if (!$notification->read_at) {
            $notification->read_at = now();
            $notification->save();
        }

        return response()->json([
            'success' => true,
            'notification' => $notification,
            'unread_count' => UserNotification::where('user_id', $user->id)->whereNull('read_at')->count(),
        ]);
    }

    public function customerMarkAllRead(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        UserNotification::where('user_id', $user->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json([
            'success' => true,
            'unread_count' => 0,
            'message' => 'All notifications marked as read.',
        ]);
    }
}
