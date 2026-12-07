<?php

namespace Modules\ClientMobileApp\App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\ClientMobileApp\App\Models\MobileAppVersion;
use Modules\ClientMobileApp\App\Models\MobileDeviceToken;
use Modules\ClientMobileApp\App\Models\MobileNotification;

class NotificationController extends Controller
{
    public function registerDevice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'min:20', 'max:4096'],
            'platform' => ['required', Rule::in(['android', 'ios'])],
            'app_version' => ['nullable', 'string', 'max:20'],
            'device_name' => ['nullable', 'string', 'max:255'],
        ]);

        // A device token belongs to exactly one account: the last one signed in on that device.
        MobileDeviceToken::updateOrCreate(
            ['token_hash' => MobileDeviceToken::hashToken($data['token'])],
            [
                'mobile_user_id' => $request->user()->id,
                'token' => $data['token'],
                'platform' => $data['platform'],
                'app_version' => $data['app_version'] ?? null,
                'device_name' => $data['device_name'] ?? null,
                'last_seen_at' => now(),
            ]
        );

        return response()->json(['message' => 'Device registered for notifications.']);
    }

    public function unregisterDevice(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:4096']]);

        MobileDeviceToken::where('token_hash', MobileDeviceToken::hashToken($data['token']))
            ->where('mobile_user_id', $request->user()->id)
            ->delete();

        return response()->json(['message' => 'Device unregistered from notifications.']);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'platform' => ['nullable', Rule::in(['android', 'ios', 'web'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $user = $request->user();
        $platform = $data['platform'] ?? null;

        $page = MobileNotification::query()
            ->visibleTo($user, $platform)
            ->leftJoin('mobile_notification_reads', function ($join) use ($user) {
                $join->on('mobile_notification_reads.mobile_notification_id', '=', 'mobile_notifications.id')
                    ->where('mobile_notification_reads.mobile_user_id', $user->id);
            })
            ->select([
                'mobile_notifications.id', 'mobile_notifications.type', 'mobile_notifications.title',
                'mobile_notifications.body', 'mobile_notifications.data', 'mobile_notifications.created_at',
                'mobile_notification_reads.read_at',
            ])
            ->orderByDesc('mobile_notifications.id')
            ->paginate($data['per_page'] ?? 20);

        return response()->json([
            ...$page->toArray(),
            'unread_count' => $this->unreadCount($request, $platform),
        ]);
    }

    public function unread(Request $request): JsonResponse
    {
        return response()->json(['unread_count' => $this->unreadCount($request, $request->query('platform'))]);
    }

    private function unreadCount(Request $request, ?string $platform): int
    {
        return MobileNotification::query()
            ->visibleTo($request->user(), $platform)
            ->unreadBy($request->user())
            ->count();
    }

    public function markRead(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_unless(MobileNotification::query()
            ->whereKey($id)
            ->where(fn ($query) => $query->where('mobile_user_id', $user->id)->orWhereNull('mobile_user_id'))
            ->exists(), 404);

        DB::connection('mysql')->table('mobile_notification_reads')->insertOrIgnore([
            'mobile_notification_id' => $id,
            'mobile_user_id' => $user->id,
            'read_at' => now(),
        ]);

        return response()->json(['unread_count' => $this->unreadCount($request, $request->input('platform'))]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $user = $request->user();
        $now = now();
        MobileNotification::query()
            ->visibleTo($user, $request->input('platform'))
            ->unreadBy($user)
            ->select('id')
            ->chunkById(500, function ($notifications) use ($user, $now) {
                DB::connection('mysql')->table('mobile_notification_reads')->insertOrIgnore(
                    $notifications->map(fn (MobileNotification $notification) => [
                        'mobile_notification_id' => $notification->id,
                        'mobile_user_id' => $user->id,
                        'read_at' => $now,
                    ])->all()
                );
            });

        return response()->json(['unread_count' => 0]);
    }

    public function appVersion(Request $request): JsonResponse
    {
        $data = $request->validate(['platform' => ['required', Rule::in(MobileAppVersion::PLATFORMS)]]);
        $version = MobileAppVersion::where('platform', $data['platform'])->first();

        return response()->json(['data' => $version ? MobileAppVersion::payload($data['platform'], $version) : null]);
    }
}
