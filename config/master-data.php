<?php

return [
    'import_chunk_size' => (int) env('MASTER_DATA_IMPORT_CHUNK_SIZE', 500),
    'export_chunk_size' => (int) env('MASTER_DATA_EXPORT_CHUNK_SIZE', 1000),
    'max_rows' => (int) env('MASTER_DATA_MAX_ROWS', 30000),
    'workbook_bytes' => (int) env('MASTER_DATA_WORKBOOK_BYTES', 10 * 1024 * 1024),
    'expanded_bytes' => (int) env('MASTER_DATA_EXPANDED_BYTES', 128 * 1024 * 1024),
    'max_cell_chars' => 32767,
    'retention_days' => (int) env('MASTER_DATA_RETENTION_DAYS', 30),
    'tries' => 3,
    'backoff' => [10, 30, 60],
    'timeout' => 840,
];
