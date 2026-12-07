<?php

namespace Modules\ClientMobileApp\App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MobileDeviceToken extends Model
{
    protected $connection = 'mysql';

    protected $table = 'mobile_device_tokens';

    protected $fillable = [
        'mobile_user_id',
        'token_hash',
        'token',
        'platform',
        'app_version',
        'device_name',
        'last_seen_at',
    ];

    protected $hidden = ['token', 'token_hash'];

    protected $casts = [
        'last_seen_at' => 'datetime',
    ];

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(MobileUser::class, 'mobile_user_id');
    }
}
