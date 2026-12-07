<?php

$connection = [
    'driver' => 'mysql',
    'host' => env('DB_HOST', 'db'),
    'port' => env('DB_PORT', '3306'),
    'username' => env('DB_USERNAME', 'lab'),
    'password' => env('DB_PASSWORD', 'lab-password'),
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_bin',
    'strict' => true,
];

return [
    'default' => 'mysql',
    'connections' => [
        'mysql' => $connection + ['database' => env('DB_DATABASE', 'incident_lab')],
        'warehouse' => $connection + ['database' => 'warehouse'],
    ],
];
