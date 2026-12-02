<?php

return [
    'vendor_bills' => [
        'confirmed_terms_helper' => 'Calculated from the confirmed purchase terms when the bill is saved.',
        'confirmed_terms_tax_helper' => 'Calculated from confirmed purchase terms when the bill is saved. It does not revalue received inventory.',
        'historical_pricing_helper' => 'Historical purchase pricing: review existing invoice amounts before posting.',
        'validation' => [
            'totals_changed' => 'Bill totals changed. Save the draft again before posting.',
            'pricing_evidence_changed' => 'Bill pricing evidence changed. Save the draft again before posting.',
            'receipt_must_match_order' => 'Select a posted receipt belonging to this purchase order and location.',
            'no_receipt_quantity' => 'There are no posted receipt quantities available to bill.',
            'controlled_fields' => 'Bill status, totals and audit fields are controlled by bill operations.',
            'supplier_order_mismatch' => 'Bill supplier and purchase order must match a confirmed receiving document.',
            'invoice_number_required' => 'Enter the supplier invoice number.',
            'invalid_receipt_allocation' => 'Invalid receipt allocation.',
            'receipt_order_variant_location_mismatch' => 'Receipt, purchase order, variant and location must match.',
            'duplicate_receipt_allocation' => 'Duplicate receipt allocation within a bill line.',
            'matched_quantity_positive' => 'Matched quantity must be positive.',
            'matched_quantity_mismatch' => 'Matched quantities must equal the bill line quantity.',
            'quantity_exceeds_receipt_remaining' => 'Bill quantity exceeds the remaining posted receipt quantity.',
            'draft_only' => 'Only draft bills can be edited, posted or cancelled. Posted corrections require a future credit note workflow.',
            'revision_changed' => 'This bill changed. Reload before continuing.',
            'invoice_number_exists' => 'This supplier invoice number already exists.',
        ],
        'ui' => [
            'select_purchase_order' => 'Select a Purchase Order',
            'invalid_receipt_allocation' => 'Invalid receipt allocation.',
            'price_difference_requires_review' => 'Price difference requires review',
            'received_quantity' => 'Received quantity',
            'previously_billed' => 'Previously billed',
            'remaining_billable' => 'Remaining billable',
            'po_unit_price' => 'PO unit price',
            'receipt_purchase_cost' => 'Receipt purchase cost',
            'bill_total' => 'Bill total',
            'line_total' => 'Line total',
            'enter_valid_line_amounts' => 'Enter valid line amounts to calculate totals.',
        ],
    ],
    'pricing' => [
        'validation' => [
            'discount_not_eligible' => 'Choose an eligible configured supplier discount.',
            'evidence_missing' => 'Purchase pricing evidence is missing.',
            'discount_exceeds_subtotal' => 'Discount cannot exceed the line subtotal.',
            'tax_policy_unsupported' => 'Purchase tax policy is unsupported.',
            'tax_treatment_missing' => 'Purchase tax treatment is missing.',
            'quantity_exceeds_ordered' => 'Commercial amounts cannot be allocated beyond the ordered quantity.',
            'confirmed_discount_policy_invalid' => 'The confirmed purchase discount policy is invalid.',
            'confirmed_tax_policy_invalid' => 'The confirmed purchase tax policy is invalid or unsupported.',
            'confirmed_tax_type_invalid' => 'The confirmed purchase tax type is invalid.',
            'confirmed_tax_treatment_missing' => 'Purchase tax treatment is missing from the confirmed pricing snapshot.',
            'percentage_range' => 'Configured percentages must be between zero and 100.',
        ],
    ],
    'settlement' => [
        'validation' => [
            'terms_required' => 'Select commercial settlement terms.',
            'amount_mismatch' => 'Cash requires the full total, credit requires zero, and mixed requires an amount between zero and the bill total.',
        ],
    ],
    'supplier_financial' => [
        'unreconciled' => 'Unreconciled legacy financial ownership prevents a reliable supplier balance.',
    ],
    'excel' => [
        'order_not_fully_received' => 'Purchase order was not fully received.',
        'processing_failed' => 'Purchase order processing failed.',
    ],
];
