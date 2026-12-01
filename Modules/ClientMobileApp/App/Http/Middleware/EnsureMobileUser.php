<?php

namespace Modules\ClientMobileApp\App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\ClientMobileApp\App\Models\Masterlist;
use Modules\ClientMobileApp\App\Models\MobileUser;
use Modules\ClientMobileApp\App\Services\MemberAccess;
use Symfony\Component\HttpFoundation\Response;

class EnsureMobileUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless(
            $user instanceof MobileUser && $user->is_active,
            401,
            'Mobile authentication required.'
        );

        if (filled($user->member_id)) {
            $member = Masterlist::query()
                ->select(['member_id', 'birth_date'])
                ->where('member_id', $user->member_id)
                ->first();

            abort_if(
                $member && MemberAccess::isMinorMember($member),
                403,
                'Members under 18 cannot use the mobile app.'
            );
        }

        return $next($request);
    }
}
