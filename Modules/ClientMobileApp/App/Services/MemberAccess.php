<?php

namespace Modules\ClientMobileApp\App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Modules\ClientMobileApp\App\Models\Masterlist;
use Modules\ClientMobileApp\App\Models\MobileUser;

class MemberAccess
{
    public const ACTIVATION_COMPANY_CODE = ['LLIBI'];

    public static function resolve(Request $request, ?string $requestedMemberId = null): ?Masterlist
    {
        $user = $request->user();

        if (! $user instanceof MobileUser) {
            return null;
        }

        $linkedMemberId = $user->member_id;

        if (blank($linkedMemberId)) {
            return null;
        }

        if ($requestedMemberId !== null && trim($requestedMemberId) !== $linkedMemberId) {
            return null;
        }

        return Masterlist::query()
            ->select(Masterlist::PUBLIC_COLUMNS)
            ->where('member_id', $linkedMemberId)
            ->first();
    }

    public static function link(Request $request, string $memberId, string $birthDate): ?Masterlist
    {
        $user = $request->user();

        if (! $user instanceof MobileUser) {
            return null;
        }

        $member = Masterlist::query()
            ->select(['member_id', 'company_code'])
            ->where('member_id', trim($memberId))
            ->whereDate('birth_date', $birthDate)
            ->first();

        if (! $member || ! self::canActivateCompany($member->company_code)) {
            return null;
        }

        $user->forceFill(['member_id' => $member->member_id])->save();

        return $member;
    }

    public static function canActivateCompany(?string $companyCode): bool
    {
        $allowedCompanyCodes = self::activationCompanyCodes();

        return $allowedCompanyCodes === []
            || in_array(strtoupper(trim((string) $companyCode)), $allowedCompanyCodes, true);
    }

    /** @return array<int, string> */
    public static function activationCompanyCodes(): array
    {
        $allowedCompanyCodes = is_array(self::ACTIVATION_COMPANY_CODE)
            ? self::ACTIVATION_COMPANY_CODE
            : [self::ACTIVATION_COMPANY_CODE];
        return array_values(array_unique(array_filter(array_map(
            static fn ($code): string => strtoupper(trim((string) $code)),
            $allowedCompanyCodes
        ), static fn (string $code): bool => $code !== '')));
    }

    public static function isMinorMember(Masterlist $member): bool
    {
        return filled($member->birth_date)
            && Carbon::parse($member->birth_date)->age < 18;
    }

    public static function canAccessFamilyDependents(Masterlist $member): bool
    {
        return in_array(strtoupper(trim((string) $member->relation)), ['EMPLOYEE', 'SPOUSE'], true)
            && filled($member->company_code)
            && filled($member->empcode);
    }

    public static function isPrincipalMember(Masterlist $member): bool
    {
        return strtoupper(trim((string) $member->relation)) === 'EMPLOYEE';
    }

    /** @return Collection<int, Masterlist> */
    public static function dependents(Masterlist $member): Collection
    {
        if (! self::canAccessFamilyDependents($member)) {
            return new Collection();
        }

        return self::familyDependentsQuery($member)
            ->orderBy('birth_date')
            ->get();
    }

    public static function resolveDependent(Masterlist $member, string $dependentMemberId): ?Masterlist
    {
        if (! self::canAccessFamilyDependents($member)) {
            return null;
        }

        return self::familyDependentsQuery($member)
            ->where('member_id', $dependentMemberId)
            ->first();
    }

    /** @return array<int, string> */
    public static function familyRequesterIds(Masterlist $member): array
    {
        if (blank($member->company_code) || blank($member->empcode)) {
            return [];
        }

        return Masterlist::query()
            ->where('company_code', $member->company_code)
            ->where('empcode', $member->empcode)
            ->whereIn('relation', ['EMPLOYEE', 'SPOUSE'])
            ->pluck('member_id')
            ->all();
    }

    private static function familyDependentsQuery(Masterlist $member): Builder
    {
        return Masterlist::query()
            ->select(Masterlist::PUBLIC_COLUMNS)
            ->where('company_code', $member->company_code)
            ->where('empcode', $member->empcode)
            ->when(
                self::isPrincipalMember($member),
                fn (Builder $query) => $query->where('relation', '!=', 'EMPLOYEE')
            )
            ->where('member_id', '!=', $member->member_id);
    }
}
