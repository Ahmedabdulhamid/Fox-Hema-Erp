<?php

return [
    'validation' => [
        'existing_draft_lines_cannot_be_removed' => 'Existing draft lines cannot be removed.',
        'transfer_requires_variant' => 'A transfer requires at least one product variant.',
        'already_submitted' => 'This transfer has already been submitted for approval.',
        'submitted_draft_only' => 'Only a submitted draft can be approved.',
        'approved_transfer_only' => 'Only approved transfers can be dispatched.',
        'dispatched_exceeds_requested' => 'Dispatched quantity exceeds the requested quantity.',
        'no_remaining_quantity_to_dispatch' => 'There is no remaining quantity to dispatch.',
        'in_transit_only' => 'Only in-transit transfers can be received.',
        'no_outstanding_shipment' => 'There is no outstanding shipment to receive.',
        'received_exceeds_shipped' => 'Received quantity exceeds the shipped quantity.',
        'no_outstanding_quantity' => 'There is no outstanding quantity to receive.',
        'cannot_cancel_after_dispatch' => 'A transfer cannot be cancelled after inventory has left the source location.',
        'source_balance_inconsistent' => 'Source stock balance is inconsistent. Reconcile inventory before transferring stock.',
        'requested_exceeds_available' => 'Requested quantity exceeds available stock (:available).',
        'locations_must_differ' => 'Source and destination locations must be different.',
        'unsubmitted_draft_only' => 'Only an unsubmitted draft can be edited.',
    ],
];
