<?php

return [
    'invalid_transition' => 'لا يمكن نقل المشروع من حالة «:from» إلى «:to».',
    'note_required' => 'يجب ذكر السبب لهذا الإجراء.',
    'transition_forbidden' => 'لا تملك صلاحية تنفيذ هذا الإجراء.',
    'not_yours' => 'هذا المشروع يتبع مدير مشروع آخر.',
    'system_transition_only' => 'هذا الإجراء يتم تلقائياً بواسطة النظام.',
    'actor_required' => 'هذا الإجراء يتطلب مستخدماً مسجلاً.',
    'publish_requires_source' => 'لا يمكن نشر المشروع بدون ملف عمل واحد على الأقل.',
    'edit_draft_only' => 'يمكن تعديل بيانات المشروع الأساسية في حالة المسودة فقط.',
    'source_upload_draft_only' => 'يمكن إضافة ملفات العمل في حالة المسودة فقط.',
    'file_delete_draft_only' => 'يمكن حذف الملفات في حالة المسودة فقط.',
    'delete_after_claim' => 'لا يمكن حذف مشروع استلمه مترجم، لأن وقت عمله وتسليمه مسجّلان عليه. يمكن إلغاؤه بدلاً من ذلك.',
    'manual_count_not_applicable' => 'العد اليدوي متاح فقط للملفات التي تعذر عدّها تلقائياً.',
    'merge_retry_not_applicable' => 'إعادة الدمج متاحة فقط للمشاريع المعتمدة التي لم يكتمل إصدار ملفها النهائي.',
    'final_file_missing' => 'لم يصدر الملف النهائي لهذا المشروع بعد.',

    // طلب مستند من العميل (هوية أو مستند داعم)
    'document_request_settled' => 'لا يمكن طلب مستندات من العميل بعد إغلاق المشروع.',
    'document_request_duplicate' => 'يوجد طلب مفتوح بالفعل لهذا المستند على نفس الملف.',
    'document_request_closed' => 'هذا الطلب لم يعد مفتوحاً.',
    'document_request_cancelled' => 'تم إلغاء طلب المستند.',
    'document_supplied' => 'تم رفع المستند وإرساله إلى المكتب.',
    'document_request_not_fulfilled' => 'لا يمكن طلب نسخة جديدة إلا بعد وصول المستند.',
    'document_request_already_client' => 'هذا الطلب موجّه للعميل بالفعل.',
    'document_request_no_client' => 'لا يوجد عميل مرتبط بهذا المشروع لتحويل الطلب إليه.',
    'document_delete_settled' => 'لا يمكن حذف المستندات بعد إغلاق المشروع.',
    'document_deleted' => 'تم حذف المستند، ويمكنك رفع نسخة أخرى.',
    // The client sending files without being asked (2026-09-13)
    'client_files_uploaded' => 'وصلت ملفاتك إلى المكتب.',
    'client_upload_settled' => 'اكتمل هذا المشروع أو أُلغي، فلا يمكن إضافة ملفات إليه.',
    'client_project_submitted' => 'وصل مشروعك :code إلى المكتب، وسيراجعه فريقنا قبل بدء العمل.',
    'client_source_draft_only' => 'يمكن تغيير الملفات المطلوب ترجمتها قبل أن يعتمد المكتب المشروع فقط. أرسل أي مستند إضافي من «مستندات أرسلتها».',
    // مشروع يضيفه العميل من حسابه (2026-09-19)
    'client_attributes' => [
        'title' => 'اسم المشروع',
        'deadline_at' => 'الموعد المطلوب',
        'instructions' => 'ملاحظات للمكتب',
    ],
    'document_kind' => [
        'identity' => 'إثبات هوية',
        'supporting' => 'مستند داعم',
    ],
    'status' => [
        'draft' => 'مسودة',
        'available' => 'متاح',
        'claimed' => 'قيد التنفيذ',
        'delivered' => 'تم التسليم',
        'in_review' => 'قيد المراجعة',
        'revision_requested' => 'مطلوب تعديل',
        'approved' => 'معتمد',
        'completed' => 'مكتمل',
        'archived' => 'مؤرشف',
        'cancelled' => 'ملغي',
    ],

    'revision_attachment' => 'المرفق',

    // Per-file certification (2026-11-14) — see App\Support\FileCertification.
    'invalid_pages' => 'الصفحات غير صحيحة — اكتب «كل الصفحات» أو أرقاماً مثل 1-3، 5.',
    'certification_incomplete' => 'حدد ما يحمله كل ملف من ملفات التسليم (ترويسة، ختم، أو كلاهما) قبل الاعتماد.',
    'typography_unsupported' => 'تغيير الخط والحجم متاح لملفات Word ‏(docx) فقط — «:file» ليس منها.',
    'typography_font_missing' => 'الخط «:font» المختار للملف «:file» لم يعد موجوداً. ارفعه من جديد أو اختر خطاً آخر من المعاينة.',
    'typography_failed' => 'تعذر تغيير الخط أو الحجم في «:file». أعد حفظ الملف من Word ثم حاول مرة أخرى، أو اترك خط الملف كما هو.',

    // Notes to the translator holding the file (2026-11-25).
    'note' => 'الملاحظة',
    'note_no_translator' => 'لا يوجد مترجم يعمل على هذا الملف الآن — الملاحظات تُرسل بعد الاستلام وحتى التسليم.',
];
