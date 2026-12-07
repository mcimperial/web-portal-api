<?php

return [
    'name' => 'ClientMobileApp',

    'notifications' => [
        // How far back to scan llibiapp_portal LOA rows for new/changed statuses each sync run.
        'loa_lookback_days' => (int) env('MOBILE_NOTIFICATIONS_LOA_LOOKBACK_DAYS', 3),
    ],
];
