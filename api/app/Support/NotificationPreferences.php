<?php

namespace App\Support;

/**
 * Registry of notification families the user can opt out of.
 *
 * Only the MAIL channel is switchable: `database` + `broadcast` are always on because
 * the bell is the system of record for what happened — mail is the opt-out copy.
 */
final class NotificationPreferences
{
    public const PROJECT_AVAILABLE = 'project_available';

    public const PROJECT_DELIVERED = 'project_delivered';

    public const REVISION_REQUESTED = 'revision_requested';

    public const PROJECT_WITHDRAWN = 'project_withdrawn';

    public const DEADLINE_ALERTS = 'deadline_alerts';

    public const REPORT_READY = 'report_ready';

    public const MERGE_STATUS = 'merge_status';

    public const QUOTE_RECEIVED = 'quote_received';

    public const DOCUMENT_SUPPLIED = 'document_supplied';

    public const CLIENT_PROJECT = 'client_project';

    public const DOCUMENT_REQUESTED = 'document_requested';

    public const PROJECT_NOTE = 'project_note';

    public const FEEDBACK = 'feedback';

    /**
     * Family key => [label, description, mail default]. Labels are Arabic because the
     * settings screen renders this list verbatim.
     *
     * @var array<string, array{label: string, description: string, mail: bool}>
     */
    private const FAMILIES = [
        self::PROJECT_AVAILABLE => [
            'label' => 'ملف جديد متاح',
            'description' => 'عند نشر مشروع يطابق أزواجك اللغوية.',
            'mail' => true,
        ],
        self::PROJECT_DELIVERED => [
            'label' => 'تسليم ترجمة',
            'description' => 'عندما يسلّم المترجم عملاً بانتظار مراجعتك.',
            'mail' => true,
        ],
        self::REVISION_REQUESTED => [
            'label' => 'طلب تعديل',
            'description' => 'عندما يطلب مدير المشروع تعديلاً على ترجمتك.',
            'mail' => true,
        ],
        self::PROJECT_WITHDRAWN => [
            'label' => 'سحب ملف',
            'description' => 'عندما تسحب الإدارة مشروعاً من قائمتك.',
            'mail' => true,
        ],
        self::DEADLINE_ALERTS => [
            'label' => 'تنبيهات المواعيد',
            'description' => 'اقتراب موعد التسليم أو تجاوزه.',
            'mail' => true,
        ],
        self::REPORT_READY => [
            'label' => 'جاهزية التقارير',
            'description' => 'عند اكتمال تصدير Excel أو PDF طلبته.',
            'mail' => true,
        ],
        self::MERGE_STATUS => [
            'label' => 'الملف النهائي',
            'description' => 'عند اكتمال دمج الترويسة والختم أو فشله.',
            'mail' => true,
        ],
        self::QUOTE_RECEIVED => [
            'label' => 'طلبات التسعير',
            'description' => 'عند وصول طلب تسعير جديد من الموقع الإلكتروني.',
            'mail' => true,
        ],
        self::DOCUMENT_SUPPLIED => [
            'label' => 'مستندات العملاء',
            'description' => 'عندما يرفع العميل مستنداً — طلبته منه أو أرسله من تلقاء نفسه — أو يسحبه.',
            'mail' => true,
        ],
        self::PROJECT_NOTE => [
            'label' => 'ملاحظات مدير المشروع',
            'description' => 'عندما يضيف مدير المشروع ملاحظة على الملف الذي تعمل عليه.',
            'mail' => true,
        ],
        self::DOCUMENT_REQUESTED => [
            'label' => 'طلبات المترجمين',
            'description' => 'عندما يطلب المترجم هوية أو مستنداً لملف رفعته — أو يصل المستند الذي طلبته أنت.',
            'mail' => true,
        ],
        self::CLIENT_PROJECT => [
            'label' => 'مشاريع العملاء',
            'description' => 'عندما يضيف عميل مشروعاً جديداً من حسابه على الموقع.',
            'mail' => true,
        ],
        self::FEEDBACK => [
            'label' => 'بلاغات الفريق',
            'description' => 'عندما يبلّغ أحد أعضاء الفريق عن مشكلة أو يقترح ميزة من زر الملاحظات.',
            'mail' => true,
        ],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::FAMILIES);
    }

    public static function has(string $family): bool
    {
        return isset(self::FAMILIES[$family]);
    }

    /**
     * Every family with its default mail flag — the baseline a user's stored rows override.
     *
     * @return array<string, bool>
     */
    public static function defaults(): array
    {
        return array_map(fn (array $family): bool => $family['mail'], self::FAMILIES);
    }

    public static function default(string $family): bool
    {
        return self::FAMILIES[$family]['mail'] ?? true;
    }

    /**
     * Presentation metadata for the settings screen, in declaration order.
     *
     * @return list<array{key: string, label: string, description: string}>
     */
    public static function catalog(): array
    {
        return array_map(fn (string $key): array => [
            'key' => $key,
            'label' => self::FAMILIES[$key]['label'],
            'description' => self::FAMILIES[$key]['description'],
        ], self::keys());
    }
}
