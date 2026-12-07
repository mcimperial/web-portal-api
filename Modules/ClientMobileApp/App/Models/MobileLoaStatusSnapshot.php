<?php

namespace Modules\ClientMobileApp\App\Models;

use Illuminate\Database\Eloquent\Model;

class MobileLoaStatusSnapshot extends Model
{
    protected $connection = 'mysql';

    protected $table = 'mobile_loa_status_snapshots';

    protected $primaryKey = 'portal_request_id';

    public $incrementing = false;

    protected $fillable = ['portal_request_id', 'member_id', 'loa_status'];
}
