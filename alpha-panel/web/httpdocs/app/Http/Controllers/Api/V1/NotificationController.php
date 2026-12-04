<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\UserController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/**
 * The caller's in-panel notification inbox. Mark-read and delete actions are served by
 * the web UserController, which already returns JSON.
 */
class NotificationController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = $user->notifications()->latest();

        if ($request->boolean('unread')) {
            $query->whereNull('read_at');
        }

        $page = $this->paginate($query, 20);
        $page['data'] = array_map(
            fn (DatabaseNotification $notification): array => UserController::transformNotification($notification),
            $page['data'],
        );
        $page['meta']['unread_count'] = $user->unreadNotifications()->count();

        return response()->json($page);
    }
}
