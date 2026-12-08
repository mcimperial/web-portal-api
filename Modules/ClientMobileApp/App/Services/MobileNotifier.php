<?php

namespace Modules\ClientMobileApp\App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\ClientMobileApp\App\Models\MobileDeviceToken;
use Modules\ClientMobileApp\App\Models\MobileNotification;
use Modules\ClientMobileApp\App\Models\MobilePopup;
use Modules\ClientMobileApp\App\Models\MobileUser;
use Throwable;

/**
 * Single entry point for mobile notifications: every notification is stored in the
 * in-app inbox, then pushed to the recipients' registered devices.
 */
class MobileNotifier
{
    public const ROUTES = [
        '/main/home',
        '/main/notifications',
        '/main/active-claims',
        '/main/hmo-request',
        '/main/find-hospital',
        '/main/callback-request',
        '/main/profile',
        '/main/settings',
    ];

    public function __construct(private readonly MobilePushService $push)
    {
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function notifyUser(MobileUser|int $user, string $type, string $title, string $body, array $data = []): ?MobileNotification
    {
        // Notifications must never break the action that triggered them.
        return rescue(fn () => $this->createAndDeliver($user, $type, $title, $body, $data));
    }

    private function createAndDeliver(MobileUser|int $user, string $type, string $title, string $body, array $data): MobileNotification
    {
        $userId = $user instanceof MobileUser ? $user->id : $user;
        $notification = MobileNotification::create([
            'mobile_user_id' => $userId,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'data' => $data ?: null,
        ]);

        $recipient = $user instanceof MobileUser ? $user : MobileUser::find($userId);
        $badge = $recipient
            ? MobileNotification::query()->visibleTo($recipient)->unreadBy($recipient)->count()
            : null;
        $devices = MobileDeviceToken::where('mobile_user_id', $userId)
            ->get(['id', 'token', 'platform'])
            ->map(fn (MobileDeviceToken $device) => [...$device->only(['id', 'token', 'platform']), 'badge' => $badge])
            ->all();

        $this->deliver($notification, $devices);

        return $notification;
    }

    /**
     * @param  iterable<int>  $userIds
     * @param  array<string, mixed>  $data
     */
    public function notifyUsers(iterable $userIds, string $type, string $title, string $body, array $data = []): void
    {
        foreach (collect($userIds)->unique() as $userId) {
            $this->notifyUser((int) $userId, $type, $title, $body, $data);
        }
    }

    /**
     * Publishes one inbox entry for every user and pushes it to all (optionally filtered) devices.
     *
     * @param  array<string, mixed>  $data
     * @param  (callable(MobileDeviceToken): bool)|null  $deviceFilter
     */
    public function broadcast(string $type, string $title, string $body, array $data = [], ?string $platform = null, ?callable $deviceFilter = null): MobileNotification
    {
        $notification = MobileNotification::create([
            'mobile_user_id' => null,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'data' => $data ?: null,
            'platform' => $platform,
        ]);

        $this->defer(function () use ($notification, $platform, $deviceFilter) {
            $totals = ['sent' => 0, 'failed' => 0];
            MobileDeviceToken::query()
                ->whereHas('user', fn ($query) => $query->where('is_active', true))
                ->when($platform, fn ($query) => $query->where('platform', $platform))
                ->select(['id', 'token', 'platform', 'app_version'])
                ->chunkById(500, function ($devices) use ($notification, $deviceFilter, &$totals) {
                    if (! MobileNotification::whereKey($notification->id)->exists()) {
                        return false;
                    }
                    $outcome = $this->push->send(
                        $devices->filter(fn (MobileDeviceToken $device) => ! $deviceFilter || $deviceFilter($device))->map(fn (MobileDeviceToken $device) => $device->only(['id', 'token', 'platform']))->all(),
                        $notification->title,
                        $notification->body,
                        $this->pushData($notification)
                    );
                    $totals['sent'] += $outcome['sent'];
                    $totals['failed'] += $outcome['failed'];
                });
            $notification->update(['push_sent' => $totals['sent'], 'push_failed' => $totals['failed']]);
        });

        return $notification;
    }

    /**
     * Announces an active popup once; concurrent callers cannot double-send.
     */
    public function announcePopup(MobilePopup $popup): bool
    {
        return (bool) rescue(fn () => $this->claimAndAnnounce($popup), false);
    }

    private function claimAndAnnounce(MobilePopup $popup): bool
    {
        $claimed = MobilePopup::currentlyActive()
            ->whereKey($popup->id)
            ->whereHas('messages')
            ->where('send_notification', true)
            ->whereNull('notified_at')
            ->update(['notified_at' => now()]);
        if ($claimed !== 1) {
            return false;
        }

        $message = $popup->messages()->first();
        $preview = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $message?->html_content))));
        $this->broadcast(
            'announcement',
            Str::limit($popup->title ?: ($message?->title ?: 'New announcement'), 150),
            Str::limit($preview !== '' ? $preview : 'Tap to view the latest announcement.', 180),
            ['route' => '/main/home', 'popup_id' => $popup->id]
        );

        return true;
    }

    /**
     * Removes all push registrations for a user (e.g. when every session is revoked).
     */
    public static function forgetDevices(MobileUser|int $user): void
    {
        rescue(fn () => MobileDeviceToken::where('mobile_user_id', $user instanceof MobileUser ? $user->id : $user)->delete());
    }

    private function deliver(MobileNotification $notification, array $devices): void
    {
        if ($devices === []) {
            return;
        }

        $this->defer(function () use ($notification, $devices) {
            if (! MobileNotification::whereKey($notification->id)->exists()) {
                return;
            }
            $outcome = $this->push->send($devices, $notification->title, $notification->body, $this->pushData($notification));
            $notification->update(['push_sent' => $outcome['sent'], 'push_failed' => $outcome['failed']]);
        });
    }

    private function pushData(MobileNotification $notification): array
    {
        return [
            ...($notification->data ?? []),
            'notification_id' => $notification->id,
            'type' => $notification->type,
        ];
    }

    /**
     * Sends pushes after the HTTP response is flushed so provider latency never slows the API.
     */
    private function defer(callable $callback): void
    {
        $safe = function () use ($callback) {
            try {
                $callback();
            } catch (Throwable $exception) {
                Log::error('Mobile push delivery failed.', ['error' => $exception->getMessage()]);
                report($exception);
            }
        };

        if (app()->runningInConsole()) {
            $safe();
        } else {
            app()->terminating($safe);
        }
    }
}
