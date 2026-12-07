<?php

namespace Modules\ClientMobileApp\App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MobileNotification extends Model
{
    protected $connection = 'mysql';

    protected $table = 'mobile_notifications';

    protected $fillable = [
        'mobile_user_id',
        'type',
        'title',
        'body',
        'data',
        'platform',
        'push_sent',
        'push_failed',
    ];

    protected $casts = [
        'data' => 'array',
        'push_sent' => 'integer',
        'push_failed' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(MobileUser::class, 'mobile_user_id');
    }

    public function scopeAdminHistory(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('mobile_user_id')->orWhere('type', 'admin_message'));
    }

    /**
     * Personal notifications plus broadcasts published since the account was created.
     */
    public function scopeVisibleTo(Builder $query, MobileUser $user, ?string $platform = null): Builder
    {
        $column = fn (string $name) => $query->qualifyColumn($name);

        return $query->where(function (Builder $q) use ($user, $platform, $column) {
            $q->where($column('mobile_user_id'), $user->id)
                ->orWhere(function (Builder $broadcast) use ($user, $platform, $column) {
                    $broadcast->whereNull($column('mobile_user_id'))
                        ->when($user->created_at, fn (Builder $b) => $b->where($column('created_at'), '>=', $user->created_at))
                        ->where(fn (Builder $p) => $p->whereNull($column('platform'))
                            ->when($platform, fn (Builder $b) => $b->orWhere($column('platform'), $platform)));
                });
        });
    }

    public function scopeUnreadBy(Builder $query, MobileUser $user): Builder
    {
        return $query->whereNotExists(function ($sub) use ($user) {
            $sub->selectRaw('1')
                ->from('mobile_notification_reads')
                ->whereColumn('mobile_notification_reads.mobile_notification_id', 'mobile_notifications.id')
                ->where('mobile_notification_reads.mobile_user_id', $user->id);
        });
    }
}
