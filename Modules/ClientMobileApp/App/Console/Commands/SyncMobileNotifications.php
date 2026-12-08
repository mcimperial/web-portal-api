<?php

namespace Modules\ClientMobileApp\App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Modules\ClientMobileApp\App\Models\MobileLoaRequestDetail;
use Modules\ClientMobileApp\App\Models\MobileLoaStatusSnapshot;
use Modules\ClientMobileApp\App\Models\MobilePopup;
use Modules\ClientMobileApp\App\Models\MobileUser;
use Modules\ClientMobileApp\App\Models\PortalRequest;
use Modules\ClientMobileApp\App\Services\MobileNotifier;

/**
 * Turns changes made outside the mobile API into notifications:
 *  - scheduled popups that just went live become announcements
 *  - LOA status changes in llibiapp_portal (read-only) are detected against local snapshots
 */
class SyncMobileNotifications extends Command
{
    protected $signature = 'mobile:sync-notifications';

    protected $description = 'Announce newly-live popups and notify members about LOA status changes.';

    private const OPEN_STATUSES = ['Pending Approval', 'Approved'];

    public function handle(MobileNotifier $notifier): int
    {
        $announced = 0;
        MobilePopup::currentlyActive()->where('send_notification', true)->whereNull('notified_at')->whereHas('messages')->get()
            ->each(function (MobilePopup $popup) use ($notifier, &$announced) {
                $announced += (int) $notifier->announcePopup($popup);
            });

        $changes = $this->syncLoaStatuses($notifier);
        $this->info("Announced {$announced} popup(s); sent {$changes} LOA status notification(s).");

        return self::SUCCESS;
    }

    private function syncLoaStatuses(MobileNotifier $notifier): int
    {
        $usersByMember = MobileUser::query()
            ->where('is_active', true)
            ->whereNotNull('member_id')
            ->where('member_id', '!=', '')
            ->get(['id', 'member_id'])
            ->groupBy('member_id')
            ->map(fn (Collection $users) => $users->pluck('id')->all());
        if ($usersByMember->isEmpty()) {
            return 0;
        }

        // First ever run: record the current state silently so historical LOAs are not announced.
        $baseline = ! MobileLoaStatusSnapshot::query()->exists();
        $since = now()->subDays((int) config('clientmobileapp.notifications.loa_lookback_days', 3));
        $openIds = MobileLoaStatusSnapshot::query()
            ->whereIn('loa_status', self::OPEN_STATUSES)
            ->where('updated_at', '>=', now()->subDays(90))
            ->pluck('portal_request_id');

        $requests = collect();
        foreach ($usersByMember->keys()->chunk(500) as $memberIds) {
            $requests = $requests->concat(PortalRequest::query()
                ->select(['id', 'member_id', 'provider', 'loa_status', 'loa_number'])
                ->whereIn('member_id', $memberIds->all())
                ->where(fn ($query) => $query->where('updated_at', '>=', $since)->orWhere('created_at', '>=', $since))
                ->get());
        }
        foreach ($openIds->chunk(500) as $ids) {
            $requests = $requests->concat(PortalRequest::query()
                ->select(['id', 'member_id', 'provider', 'loa_status', 'loa_number'])
                ->whereIn('id', $ids->all())
                ->get());
        }
        $requests = $requests->unique('id');
        if ($requests->isEmpty()) {
            return 0;
        }

        $snapshots = MobileLoaStatusSnapshot::query()
            ->whereIn('portal_request_id', $requests->pluck('id'))
            ->get()
            ->keyBy('portal_request_id');
        $patients = MobileLoaRequestDetail::query()
            ->whereIn('portal_request_id', $requests->pluck('id'))
            ->get(['portal_request_id', 'details'])
            ->mapWithKeys(fn (MobileLoaRequestDetail $detail) => [
                $detail->portal_request_id => data_get($detail->details, 'patient.member_id') ?? data_get($detail->details, 'patient_member_id'),
            ]);

        $sent = 0;
        foreach ($requests as $loa) {
            $snapshot = $snapshots->get($loa->id);
            $previous = $snapshot?->loa_status;
            if ($snapshot && $previous === $loa->loa_status) {
                continue;
            }

            MobileLoaStatusSnapshot::updateOrCreate(
                ['portal_request_id' => $loa->id],
                ['member_id' => $loa->member_id, 'loa_status' => $loa->loa_status]
            );

            // A brand-new pending request needs no alert; the requester already got a "submitted" notice.
            if ($baseline || (! $snapshot && $loa->loa_status === 'Pending Approval')) {
                continue;
            }

            $recipients = collect([$loa->member_id, $patients->get($loa->id)])
                ->filter()
                ->flatMap(fn (string $memberId) => $usersByMember->get($memberId, []))
                ->unique();
            if ($recipients->isEmpty()) {
                continue;
            }

            [$title, $body] = $this->describe($loa);
            $notifier->notifyUsers($recipients, 'loa_status', $title, $body, [
                'route' => '/main/active-claims',
                'loa_request_id' => $loa->id,
                'loa_status' => $loa->loa_status,
            ]);
            $sent += $recipients->count();
        }

        return $sent;
    }

    /**
     * @return array{0:string, 1:string}
     */
    private function describe(PortalRequest $loa): array
    {
        $for = filled($loa->provider) ? " for {$loa->provider}" : '';
        $number = filled($loa->loa_number) ? " (LOA no. {$loa->loa_number})" : '';

        return match ($loa->loa_status) {
            'Approved' => ['LOA approved', "Your LOA request{$for} has been approved{$number}. Present it at the provider."],
            'Denied' => ['LOA request denied', "Your LOA request{$for} was denied. Open the app for details or request a callback."],
            'Used' => ['LOA used', "Your LOA{$for}{$number} has been marked as used."],
            'Pending Approval' => ['LOA request pending', "Your LOA request{$for} is pending approval."],
            default => ['LOA status updated', "Your LOA request{$for} is now {$loa->loa_status}."],
        };
    }
}
