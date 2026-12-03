<?php

namespace Modules\ClientMobileApp\App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\ClientMobileApp\App\Models\MobilePopup;
use Modules\ClientMobileApp\App\Models\MobilePopupMessage;

class PopupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $seenIds = $request->routeIs('api.mobile.popups.available')
            ? DB::connection('mysql')->table('mobile_popup_receipts')
                ->where('mobile_user_id', $request->user()->id)
                ->pluck('mobile_popup_id')->all()
            : [];

        $popups = MobilePopup::query()
            ->currentlyActive()
            ->whereHas('messages')
            ->with('messages')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (MobilePopup $popup) => [
                'id' => $popup->id,
                'title' => $popup->title,
                'display_frequency' => $popup->display_frequency,
                'has_seen' => in_array($popup->id, $seenIds),
                'show_decline_button' => $popup->show_decline_button,
                'accept_label' => $popup->accept_label,
                'decline_label' => $popup->decline_label,
                'messages' => $popup->messages->map(fn (MobilePopupMessage $message) => [
                    'id' => $message->id,
                    'title' => filled($message->title) ? $message->title : $popup->title,
                    'html_content' => $message->html_content,
                    'image_url' => $message->image_url,
                ])->values(),
            ])
            ->values();

        return response()->json(['popups' => $popups]);
    }

    public function seen(Request $request, MobilePopup $popup): JsonResponse
    {
        abort_unless(MobilePopup::currentlyActive()->whereKey($popup->id)->whereHas('messages')->exists(), 404);

        DB::connection('mysql')->table('mobile_popup_receipts')->upsert([[
            'mobile_popup_id' => $popup->id,
            'mobile_user_id' => $request->user()->id,
            'seen_at' => now(),
        ]], ['mobile_popup_id', 'mobile_user_id'], ['seen_at']);

        return response()->json(['message' => 'Popup acknowledged.']);
    }
}
