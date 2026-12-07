<?php

namespace Modules\ClientMobileApp\App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;
use Modules\ClientMobileApp\App\Models\MobileConfiguration;
use Modules\ClientMobileApp\App\Models\MobileLegalDocument;
use Modules\ClientMobileApp\App\Models\MobilePopup;
use Modules\ClientMobileApp\App\Models\MobileUser;
use Modules\ClientMobileApp\App\Models\MobileAppVersion;
use Modules\ClientMobileApp\App\Models\MobileDeviceToken;
use Modules\ClientMobileApp\App\Models\MobileNotification;
use Modules\ClientMobileApp\App\Services\MobileNotifier;

class MobileAdminController extends Controller
{
    public function __construct()
    {
        $this->middleware(function (Request $request, $next) {
            $user = $request->user();
            abort_unless($user instanceof User && $user->is_active && $user->hasRole('admin'), 403, 'Admin access required.');

            return $next($request);
        });
    }

    public function popups(): JsonResponse
    {
        return response()->json(['data' => MobilePopup::with('messages')->orderBy('sort_order')->orderBy('id')->get()]);
    }

    public function storePopup(Request $request, MobileNotifier $notifier): JsonResponse
    {
        $data = $this->validatePopup($request);
        $sendNotification = $data['send_notification'] ?? true;
        unset($data['send_notification']);
        $data['notified_at'] = $sendNotification ? null : now();
        $popup = DB::connection('mysql')->transaction(function () use ($data) {
            $messages = $data['messages'];
            unset($data['messages']);
            $popup = MobilePopup::create($data);
            $popup->messages()->createMany($messages);

            return $popup->load('messages');
        });
        if ($sendNotification) {
            $notifier->announcePopup($popup);
        }

        return response()->json(['data' => $popup->fresh('messages')], 201);
    }

    public function updatePopup(Request $request, MobilePopup $popup, MobileNotifier $notifier): JsonResponse
    {
        $data = $this->validatePopup($request);
        if (array_key_exists('send_notification', $data)) {
            // true re-arms the announcement (sent now if live, otherwise once it goes live); false cancels a pending one.
            $data['notified_at'] = $data['send_notification'] ? null : ($popup->notified_at ?? now());
        }
        $sendNotification = $data['send_notification'] ?? false;
        unset($data['send_notification']);
        DB::connection('mysql')->transaction(function () use ($popup, $data) {
            $messages = $data['messages'];
            unset($data['messages']);
            $popup->update($data);
            $existingIds = $popup->messages()->pluck('id')->all();
            $retainedIds = [];
            foreach ($messages as $message) {
                if (isset($message['id'])) {
                    abort_unless(in_array($message['id'], $existingIds), 422, 'Invalid popup message.');
                    $popup->messages()->whereKey($message['id'])->update($message);
                    $retainedIds[] = $message['id'];
                } else {
                    $retainedIds[] = $popup->messages()->create($message)->id;
                }
            }
            $popup->messages()->whereNotIn('id', $retainedIds)->delete();
        });
        if ($sendNotification) {
            $notifier->announcePopup($popup);
        }

        return response()->json(['data' => $popup->fresh('messages')]);
    }

    public function deletePopup(MobilePopup $popup): JsonResponse
    {
        $popup->delete();

        return response()->json(['message' => 'Popup deleted.']);
    }

    private function validatePopup(Request $request): array
    {
        return $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'is_active' => ['required', 'boolean'],
            'display_frequency' => ['sometimes', 'required', Rule::in(['once', 'every_open'])],
            'show_decline_button' => ['required', 'boolean'],
            'accept_label' => ['nullable', 'string', 'max:50'],
            'decline_label' => ['nullable', 'string', 'max:50'],
            'sort_order' => ['required', 'integer', 'min:0'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'send_notification' => ['sometimes', 'boolean'],
            'messages' => ['required', 'array', 'min:1'],
            'messages.*.id' => ['sometimes', 'integer', 'distinct'],
            'messages.*.title' => ['nullable', 'string', 'max:255'],
            'messages.*.html_content' => ['nullable', 'string', 'required_without:messages.*.image_url'],
            'messages.*.image_url' => ['nullable', 'url', 'max:2048', 'required_without:messages.*.html_content'],
            'messages.*.sort_order' => ['required', 'integer', 'min:0'],
        ]);
    }

    public function legalDocuments(): JsonResponse
    {
        return response()->json([
            'data' => MobileLegalDocument::query()
                ->orderBy('id')
                ->get(),
        ]);
    }

    public function updateLegalDocument(Request $request, string $documentKey, MobileNotifier $notifier): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'html_content' => ['required', 'string', 'max:100000'],
            'is_active' => ['required', 'boolean'],
        ]);

        $document = DB::connection('mysql')->transaction(function () use ($documentKey, $data) {
            $document = MobileLegalDocument::where('document_key', $documentKey)->firstOrFail();
            $document->update($data);
            $document->increment('version');

            return $document->fresh();
        });
        if ($document->is_active) {
            rescue(fn () => $notifier->broadcast(
                'legal',
                "{$document->title} updated",
                "We've updated our {$document->title}. Please review the changes in the app.",
                ['route' => '/main/home', 'document_key' => $documentKey]
            ));
        }

        return response()->json(['data' => $document]);
    }

    public function configuration(): JsonResponse
    {
        $config = MobileConfiguration::where('config_key', 'loa_request_backend')->firstOrFail();

        return response()->json(['data' => $config, 'has_api_key' => filled($config->api_key)]);
    }

    public function updateConfiguration(Request $request): JsonResponse
    {
        $data = $request->validate([
            'config_value' => ['required', Rule::in(['system', 'third_party'])],
            'api_header' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/D'],
            'api_url' => ['nullable', 'url:http,https', 'max:255'],
            'api_key' => ['sometimes', 'nullable', 'string', 'max:10000'],
        ]);
        $config = MobileConfiguration::where('config_key', 'loa_request_backend')->firstOrFail();
        $key = array_key_exists('api_key', $data) ? $data['api_key'] : $config->api_key;
        if ($data['config_value'] === 'third_party' && (blank($data['api_header'] ?? null) || blank($data['api_url'] ?? null) || blank($key))) {
            return response()->json(['message' => 'Third-party mode requires an API URL, header, and key.'], 422);
        }
        $config->update($data);

        return response()->json(['data' => $config->fresh(), 'has_api_key' => filled($config->api_key)]);
    }

    public function users(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'activation' => ['nullable', Rule::in(['all', 'activated', 'not_activated'])],
        ]);
        $query = MobileUser::query()->select(['id', 'uuid', 'name', 'email', 'contact_number', 'member_id', 'is_active', 'email_verified_at', 'created_at']);
        if (! empty($data['search'])) {
            $term = '%'.$data['search'].'%';
            $query->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('email', 'like', $term)->orWhere('member_id', 'like', $term));
        }
        if (($data['activation'] ?? 'all') === 'activated') {
            $query->whereNotNull('member_id')->where('member_id', '!=', '');
        } elseif (($data['activation'] ?? 'all') === 'not_activated') {
            $query->where(fn ($q) => $q->whereNull('member_id')->orWhere('member_id', ''));
        }

        return response()->json($query->orderByDesc('id')->paginate(25));
    }

    public function updateUser(Request $request, MobileUser $mobileUser): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('mysql.mobile_users', 'email')->ignore($mobileUser->id)],
            'contact_number' => ['nullable', 'string', 'regex:/^09[0-9]{9}$/'],
            'is_active' => ['required', 'boolean'],
        ]);
        if ($data['email'] !== $mobileUser->email) {
            $data['email_verified_at'] = null;
        }
        DB::connection('mysql')->transaction(function () use ($data, $mobileUser) {
            if (! $data['is_active']) {
                $mobileUser->tokens()->delete();
                MobileNotifier::forgetDevices($mobileUser);
            }
            $mobileUser->update($data);
        });

        return response()->json(['data' => $mobileUser]);
    }

    public function revokeUser(MobileUser $mobileUser): JsonResponse
    {
        $mobileUser->tokens()->delete();
        MobileNotifier::forgetDevices($mobileUser);

        return response()->json(['message' => 'Sessions revoked.']);
    }

    public function revokeUserActivations(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_ids' => ['required', 'array', 'min:1', 'max:100'],
            'user_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        $revoked = DB::connection('mysql')->transaction(function () use ($data): int {
            $users = MobileUser::query()
                ->whereKey($data['user_ids'])
                ->whereNotNull('member_id')
                ->where('member_id', '!=', '')
                ->lockForUpdate()
                ->get();

            foreach ($users as $user) {
                $user->tokens()->delete();
                MobileNotifier::forgetDevices($user);
                $user->forceFill(['member_id' => null])->save();
            }

            return $users->count();
        });

        return response()->json([
            'message' => "{$revoked} member activation(s) revoked.",
            'revoked' => $revoked,
        ]);
    }

    public function deleteUser(MobileUser $mobileUser): JsonResponse
    {
        DB::connection('mysql')->transaction(function () use ($mobileUser) {
            $mobileUser->tokens()->delete();
            $mobileUser->delete();
        });

        return response()->json(['message' => 'Mobile user deleted.']);
    }

    public function notifications(): JsonResponse
    {
        return response()->json(
            MobileNotification::query()
                ->adminHistory()
                ->with('user:id,name,email')
                ->orderByDesc('id')->paginate(25)
        );
    }

    public function deleteNotification(int $id): JsonResponse
    {
        MobileNotification::query()->adminHistory()->whereKey($id)->firstOrFail()->delete();

        return response()->json(['message' => 'Notification deleted.']);
    }

    public function sendNotification(Request $request, MobileNotifier $notifier): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:500'],
            'route' => ['nullable', Rule::in(MobileNotifier::ROUTES)],
            'platform' => ['nullable', Rule::in(MobileAppVersion::PLATFORMS), Rule::prohibitedIf($request->has('user_id'))],
            'user_id' => ['sometimes', 'required', 'integer', Rule::exists('mysql.mobile_users', 'id')->where('is_active', true)],
        ]);

        $route = array_filter(['route' => $data['route'] ?? null]);
        if (isset($data['user_id'])) {
            $notification = $notifier->notifyUser((int) $data['user_id'], 'admin_message', $data['title'], $data['body'], $route);
            abort_if($notification === null, 500, 'Unable to create the notification.');
        } else {
            $notification = $notifier->broadcast('general', $data['title'], $data['body'], $route, $data['platform'] ?? null);
        }

        return response()->json(['data' => $notification->fresh()], 201);
    }

    public function appVersions(): JsonResponse
    {
        $versions = MobileAppVersion::whereIn('platform', MobileAppVersion::PLATFORMS)->get()->keyBy('platform');

        return response()->json([
            'data' => array_map(
                fn (string $platform) => MobileAppVersion::payload($platform, $versions->get($platform)),
                MobileAppVersion::PLATFORMS
            ),
        ]);
    }

    public function updateAppVersion(Request $request, string $platform, MobileNotifier $notifier): JsonResponse
    {
        $semver = 'regex:/^\d+(\.\d+){0,2}$/';
        $data = $request->validate([
            'latest_version' => ['required', 'string', 'max:20', $semver],
            'min_supported_version' => ['nullable', 'string', 'max:20', $semver],
            'store_url' => ['nullable', 'url:http,https', 'max:2048'],
            'release_notes' => ['nullable', 'string', 'max:2000'],
            'notify_users' => ['sometimes', 'boolean'],
        ]);
        if (filled($data['min_supported_version'] ?? null)
            && version_compare($data['min_supported_version'], $data['latest_version'], '>')) {
            return response()->json([
                'message' => 'The minimum supported version cannot be newer than the latest version.',
                'errors' => ['min_supported_version' => ['The minimum supported version cannot be newer than the latest version.']],
            ], 422);
        }

        $notify = $data['notify_users'] ?? false;
        unset($data['notify_users']);
        $version = MobileAppVersion::updateOrCreate(['platform' => $platform], $data);

        if ($notify) {
            $latest = $version->latest_version;
            $notifier->broadcast(
                'app_update',
                'New app version available',
                "LLIBI app version {$latest} is now available. Update to get the latest features and fixes.",
                array_filter(['version' => $latest, 'store_url' => $version->store_url]),
                $platform,
                fn (MobileDeviceToken $device) => blank($device->app_version) || version_compare($device->app_version, $latest, '<')
            );
        }

        return response()->json(['data' => MobileAppVersion::payload($platform, $version->fresh())]);
    }

    public function apis(): JsonResponse
    {
        $routes = collect(Route::getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/mobile/'))
            ->map(fn ($route) => [
                'methods' => array_values(array_diff($route->methods(), ['HEAD'])),
                'path' => '/'.$route->uri(),
                'authentication' => in_array('auth:mobile', $route->gatherMiddleware(), true) ? 'Mobile user' : 'Public',
            ])->values();

        return response()->json(['data' => $routes]);
    }
}
