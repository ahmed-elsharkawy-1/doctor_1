<?php

// Booking reliability: patient classes and the secretary's call list.
return [
    'class' => [
        'very_committed' => 'ملتزم جدًا',
        'committed' => 'ملتزم',
        'not_committed' => 'غير ملتزم',
        'new' => 'جديد',
    ],

    'summary' => [
        'nothing' => 'لا يوجد سجل سابق',
        'attended' => 'حضور :count من :of',
        'no_shows' => 'عدم حضور :count',
        'late_cancels' => 'إلغاء متأخر :count',
        'early_cancels' => 'إلغاء مبكر :count',
        'late_by' => 'يتأخر في المتوسط :minutes دقيقة',
    ],

    'calls' => [
        'nav' => 'مكالمات التأكيد',
        'title' => 'مكالمات التأكيد',
        'lead' => 'حجوزات :date مرتبة من الأكثر احتمالًا ألا يحضر. كل صف يقول المطلوب.',
        'today' => 'اليوم',
        'tomorrow' => 'بكرة',
        'after' => 'بعد بكرة',
        'empty' => 'لا توجد حجوزات في هذا اليوم.',
        'none_in_section' => 'لا أحد.',
        'call' => 'اتصال',
        'section' => [
            'high' => 'غير ملتزمين — مكالمة الصبح',
            'watch' => 'ملتزمين فاتهم ميعاد قبل كده — متابعة',
            'new' => 'جداد — مكالمة تأكيد',
            'committed' => 'ملتزمين',
        ],
        'tally' => [
            'total' => 'إجمالي الحجوزات',
            'high' => 'غير ملتزمين',
            'watch' => 'متابعة',
            'new' => 'جداد',
            'committed' => 'ملتزمين',
        ],
    ],

    'action' => [
        'call' => 'مكالمة تأكيد',
        'call_warn_no_show' => 'مكالمة + تنبيه إن الغياب من غير ما تبلّغ ممكن يمنع الحجز أونلاين',
        'call_warn_late_cancel' => 'مكالمة + تنبيه إن الإلغاء قبل الميعاد بوقت قصير ممكن يمنع الحجز أونلاين',
        'confirm_call' => 'مكالمة تأكيد',
        'remind_on_time' => 'تذكير بالحضور في الميعاد',
    ],

    'note' => [
        'check_visit_type' => 'محجوز إعادة بدون زيارة سابقة — التأكد هل هي إعادة أم كشف',
        'message_failed' => 'رسالة التذكير فشلت',
        'blocked' => 'ممنوع من الحجز أونلاين',
    ],
];
