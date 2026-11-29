<?php

return [
    'disk' => env('PURCHASE_ORDER_EXCEL_DISK', 'local'),
    'max_file_kb' => 10240,
    'max_orders' => 1000,
    'max_items' => 10000,
    'max_items_per_order' => 200,
    'import_chunk' => 100,
    'export_chunk' => 500,
    'tries' => 5,
    'backoff' => [30, 60, 120, 300],
    'timeout' => 300,
];
