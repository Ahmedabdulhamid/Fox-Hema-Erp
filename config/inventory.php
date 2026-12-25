<?php

return [
    'size_allocation_max_combinations' => (int) env('INVENTORY_SIZE_ALLOCATION_MAX_COMBINATIONS', 200),

    // Explicitly reviewed server-side worker names. No system posting is enabled by default.
    'system_actors' => [],
];
