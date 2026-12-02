<?php

return [
    'adjustments' => [
        'validation' => [
            'reason_required' => 'An adjustment requires an explicit reason.',
            'identity_conflict' => 'This adjustment identity was already used with different details.',
            'stock_changed' => 'Stock changed while you were counting. Refresh and review the quantities again.',
            'below_reserved' => 'Physical quantity cannot be less than reserved stock.',
        ],
    ],
];
