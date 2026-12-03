<?php

namespace Modules\ClientMobileApp\App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TermsOfUseController extends Controller
{
    public const VERSION = '1.0';

    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'version' => self::VERSION,
            'accepted_at' => $request->user()->terms_of_use_accepted_at?->toISOString(),
        ]);
    }

    public function accept(Request $request): JsonResponse
    {
        $request->validate([
            'accepted' => ['required', 'accepted'],
            'version' => ['required', 'string', Rule::in([self::VERSION])],
        ]);

        $user = $request->user();
        $user->newQuery()->whereKey($user->id)->whereNull('terms_of_use_accepted_at')->update([
            'terms_of_use_version' => self::VERSION,
            'terms_of_use_accepted_at' => now(),
        ]);
        $user->refresh();

        return response()->json([
            'version' => self::VERSION,
            'accepted_at' => $user->terms_of_use_accepted_at->toISOString(),
        ]);
    }
}
