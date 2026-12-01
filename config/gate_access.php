<?php

return [
    'capacity_threshold' => (int) env('GATE_CAPACITY_THRESHOLD', 3500),
    'closing_time' => env('GATE_CLOSING_TIME', '22:00'),
    'opening_time' => env('GATE_OPENING_TIME', '05:00'),
    'terminal_stale_after_minutes' => 3,
];
