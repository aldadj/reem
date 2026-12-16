<?php

namespace App\Http\Controllers;

use App\Models\UserNotification;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $notifications = UserNotification::with('actor:id,name,profile_photo_path')
            ->where('user_id', $request->user()->id)
            ->when($request->boolean('archived'), fn ($query) => $query->whereNotNull('archived_at'), fn ($query) => $query->whereNull('archived_at'))
            ->orderByDesc('created_at')
            ->limit(200)
            ->get();

        return response()->json($notifications, 200);
    }

    public function archive(Request $request, int $id)
    {
        $notification = UserNotification::where('id', $id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        $notification->update(['archived_at' => now()]);

        return response()->json(['message' => 'Notification archivée'], 200);
    }

    public function restore(Request $request, int $id)
    {
        $notification = UserNotification::where('id', $id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        $notification->update(['archived_at' => null]);

        return response()->json(['message' => 'Notification restaurée'], 200);
    }

    public function markAsRead(Request $request, int $id)
    {
        $notification = UserNotification::where('id', $id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        $notification->update(['read_at' => now()]);

        return response()->json(['message' => 'Notification marquée comme lue'], 200);
    }

    public function markAllAsRead(Request $request)
    {
        UserNotification::where('user_id', $request->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['message' => 'Toutes les notifications sont lues'], 200);
    }

    public function destroy(Request $request, int $id)
    {
        UserNotification::where('id', $id)
            ->where('user_id', $request->user()->id)
            ->delete();

        return response()->json(['message' => 'Notification supprimée'], 200);
    }

    public function clear(Request $request)
    {
        UserNotification::where('user_id', $request->user()->id)->delete();

        return response()->json(['message' => 'Notifications supprimées'], 200);
    }
}
