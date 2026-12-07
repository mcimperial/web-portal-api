<?php

namespace Modules\ClientMobileApp\App\Models;

use Illuminate\Database\Eloquent\Model;

class MobileAppVersion extends Model
{
    public const PLATFORMS = ['android', 'ios'];

    protected $connection = 'mysql';

    protected $table = 'mobile_app_versions';

    protected $fillable = [
        'platform',
        'latest_version',
        'min_supported_version',
        'store_url',
        'release_notes',
    ];

    public static function payload(string $platform, ?self $version): array
    {
        return [
            'platform' => $platform,
            'latest_version' => $version?->latest_version,
            'min_supported_version' => $version?->min_supported_version,
            'store_url' => $version?->store_url,
            'release_notes' => $version?->release_notes,
            'updated_at' => $version?->updated_at,
        ];
    }
}
