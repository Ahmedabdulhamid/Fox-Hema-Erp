<?php

return [
    'vendor_bills' => [
        'confirmed_terms_helper' => 'يُحتسب من شروط الشراء المؤكدة عند حفظ الفاتورة.',
        'confirmed_terms_tax_helper' => 'تُحتسب من شروط الشراء المؤكدة عند حفظ الفاتورة، ولا تعيد تقييم المخزون المستلم.',
        'historical_pricing_helper' => 'تسعير شراء تاريخي: راجع مبالغ الفاتورة الحالية قبل الترحيل.',
        'validation' => [
            'totals_changed' => 'تغيرت إجماليات الفاتورة. احفظ المسودة مجددًا قبل الترحيل.',
            'pricing_evidence_changed' => 'تغيرت أدلة تسعير الفاتورة. احفظ المسودة مجددًا قبل الترحيل.',
            'receipt_must_match_order' => 'اختر إيصالًا مرحّلًا تابعًا لأمر الشراء والموقع المحددين.',
            'no_receipt_quantity' => 'لا توجد كميات مستلمة ومرحّلة متاحة لإضافتها إلى الفاتورة.',
            'controlled_fields' => 'تتحكم عمليات الفاتورة في الحالة والإجماليات وحقول التدقيق.',
            'supplier_order_mismatch' => 'يجب أن يتطابق المورد وأمر الشراء مع مستند استلام مؤكد.',
            'invoice_number_required' => 'أدخل رقم فاتورة المورد.',
            'invalid_receipt_allocation' => 'تخصيص الإيصال غير صالح.',
            'receipt_order_variant_location_mismatch' => 'يجب أن يتطابق الإيصال وأمر الشراء والصنف والموقع.',
            'duplicate_receipt_allocation' => 'يوجد تخصيص مكرر للإيصال ضمن بند الفاتورة.',
            'matched_quantity_positive' => 'يجب أن تكون الكمية المطابقة موجبة.',
            'matched_quantity_mismatch' => 'يجب أن يساوي مجموع الكميات المطابقة كمية بند الفاتورة.',
            'quantity_exceeds_receipt_remaining' => 'تتجاوز كمية الفاتورة الكمية المتبقية من الإيصالات المرحلة.',
            'draft_only' => 'يمكن تعديل الفواتير المسودة أو ترحيلها أو إلغاؤها فقط. تتطلب التصحيحات بعد الترحيل إجراء إشعار دائن لاحقًا.',
            'revision_changed' => 'تغيرت الفاتورة. أعد تحميلها قبل المتابعة.',
            'invoice_number_exists' => 'رقم فاتورة المورد هذا موجود بالفعل.',
        ],
        'ui' => [
            'select_purchase_order' => 'اختر أمر شراء',
            'invalid_receipt_allocation' => 'تخصيص الإيصال غير صالح.',
            'price_difference_requires_review' => 'يتطلب فرق السعر المراجعة',
            'received_quantity' => 'الكمية المستلمة',
            'previously_billed' => 'المفوتر سابقًا',
            'remaining_billable' => 'المتبقي للفوترة',
            'po_unit_price' => 'سعر وحدة أمر الشراء',
            'receipt_purchase_cost' => 'تكلفة الشراء في الإيصال',
            'bill_total' => 'إجمالي الفاتورة',
            'line_total' => 'إجمالي البند',
            'enter_valid_line_amounts' => 'أدخل مبالغ صحيحة للبند لحساب الإجماليات.',
        ],
    ],
    'pricing' => [
        'validation' => [
            'discount_not_eligible' => 'اختر خصم مورد مهيأ ومؤهلًا.',
            'evidence_missing' => 'أدلة تسعير الشراء غير متاحة.',
            'discount_exceeds_subtotal' => 'لا يمكن أن يتجاوز الخصم إجمالي البند الفرعي.',
            'tax_policy_unsupported' => 'سياسة ضريبة الشراء غير مدعومة.',
            'tax_treatment_missing' => 'معالجة ضريبة الشراء غير متاحة.',
            'quantity_exceeds_ordered' => 'لا يمكن تخصيص مبالغ الشراء لأكثر من الكمية المطلوبة.',
            'confirmed_discount_policy_invalid' => 'سياسة خصم الشراء المؤكدة غير صالحة.',
            'confirmed_tax_policy_invalid' => 'سياسة ضريبة الشراء المؤكدة غير صالحة أو غير مدعومة.',
            'confirmed_tax_type_invalid' => 'نوع ضريبة الشراء المؤكد غير صالح.',
            'confirmed_tax_treatment_missing' => 'معالجة ضريبة الشراء غير موجودة في لقطة التسعير المؤكدة.',
            'percentage_range' => 'يجب أن تكون النسب المهيأة بين صفر و100.',
        ],
    ],
    'settlement' => [
        'validation' => [
            'terms_required' => 'حدد شروط التسوية التجارية.',
            'amount_mismatch' => 'تتطلب شروط النقد إجمالي الفاتورة كاملًا، والائتمان صفرًا، والمختلط مبلغًا بين الصفر وإجمالي الفاتورة.',
        ],
    ],
    'supplier_financial' => [
        'unreconciled' => 'تمنع ملكية المعاملات المالية القديمة غير المسوّاة تحديد رصيد موثوق للمورد.',
    ],
    'excel' => [
        'order_not_fully_received' => 'لم يُستلم أمر الشراء بالكامل.',
        'processing_failed' => 'تعذرت معالجة أمر الشراء.',
    ],
];
