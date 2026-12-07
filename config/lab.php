<?php

return [
    'warehouse' => env('WAREHOUSE_URL', 'http://warehouse:8080'),
    'queue' => 'default',
    'retry_delay' => (int) env('LAB_RETRY_DELAY', 1),
];
