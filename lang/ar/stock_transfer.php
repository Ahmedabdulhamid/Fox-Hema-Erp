<?php

return [
    'validation' => [
        'existing_draft_lines_cannot_be_removed' => 'لا يمكن حذف بنود المسودة الموجودة.',
        'transfer_requires_variant' => 'يتطلب التحويل صنفًا واحدًا على الأقل.',
        'already_submitted' => 'تم إرسال هذا التحويل للاعتماد بالفعل.',
        'submitted_draft_only' => 'يمكن اعتماد المسودة المرسلة فقط.',
        'approved_transfer_only' => 'يمكن شحن التحويلات المعتمدة فقط.',
        'dispatched_exceeds_requested' => 'تتجاوز الكمية المشحونة الكمية المطلوبة.',
        'no_remaining_quantity_to_dispatch' => 'لا توجد كمية متبقية للشحن.',
        'in_transit_only' => 'يمكن استلام التحويلات قيد النقل فقط.',
        'no_outstanding_shipment' => 'لا توجد شحنة معلقة لاستلامها.',
        'received_exceeds_shipped' => 'تتجاوز الكمية المستلمة الكمية المشحونة.',
        'no_outstanding_quantity' => 'لا توجد كمية متبقية للاستلام.',
        'cannot_cancel_after_dispatch' => 'لا يمكن إلغاء التحويل بعد مغادرة المخزون للموقع المصدر.',
        'source_balance_inconsistent' => 'رصيد المخزون المصدر غير متسق. سوِّ المخزون قبل التحويل.',
        'requested_exceeds_available' => 'الكمية المطلوبة تتجاوز المخزون المتاح (:available).',
        'locations_must_differ' => 'يجب أن يختلف الموقع المصدر عن الموقع المستلم.',
        'unsubmitted_draft_only' => 'يمكن تعديل المسودات غير المرسلة فقط.',
    ],
];
