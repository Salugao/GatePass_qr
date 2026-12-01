<?php

return [
    'destination_office_codes' => ['EXEC', 'REG', 'GUIDE', 'OSAS', 'LIB', 'DEAN', 'ALUMNI', 'LABS'],
    'default_hours' => (int) env('VISITOR_PASS_DEFAULT_HOURS', 8),
    'maximum_extension_days' => (int) env('VISITOR_PASS_MAXIMUM_EXTENSION_DAYS', 30),
    'office_open_time' => env('VISITOR_OFFICE_OPEN_TIME', '08:00'),
    'office_close_time' => env('VISITOR_OFFICE_CLOSE_TIME', '17:00'),
    'qr_grace_days' => (int) env('VISITOR_PASS_QR_GRACE_DAYS', 30),
];
