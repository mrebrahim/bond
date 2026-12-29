<?php

defined('BASEPATH') or exit('No direct script access allowed');

// جداول الـ module + إنشاء الناقص منها.
// بيتحمّل بـ require_once من dse_studio.php و install.php (مش من load->helper)

if (!function_exists('dse_studio_schema')) {
/**
 * جداول الـ module — نفس التعريف بيتطبق على MySQL (Perfex) و SQLite (الاختبارات)
 * {pk} = primary key أوتوماتيك
 */
function dse_studio_schema()
{
    return [
        'dse_clients' => [
            'cols' => [
                '`clientid` INT NOT NULL PRIMARY KEY',
                '`wa_phone` VARCHAR(20) NULL',
                '`wa_group_jid` VARCHAR(80) NULL',
                '`wa_group_link` VARCHAR(255) NULL',
                '`wa_link_error` VARCHAR(255) NULL', // اللينك اتحفظ بس لسه مااتربطش (رقم السيستم مش في الجروب) — بيتجرّب تاني لوحده
                // متابعة التجديد: '' لسه · contacted اتكلمنا · later بعدين · lost مش هيجدد
                '`renewal_status` VARCHAR(20) NULL',
                '`renewal_note` VARCHAR(255) NULL',
                '`renewal_updated_at` DATETIME NULL',
                '`specialty` VARCHAR(30) NULL',        // dentist / gyn / … / other (dse_specialties)
                '`specialty_other` VARCHAR(80) NULL',  // لو "أخرى": التخصص مكتوب
                '`updated_at` DATETIME NULL',
            ],
            'indexes' => [],
        ],
        'dse_studios' => [
            'cols' => [
                '{pk}',
                '`name` VARCHAR(100) NOT NULL',
                '`active` TINYINT NOT NULL DEFAULT 1',
            ],
            'indexes' => [],
        ],
        'dse_packages' => [
            'cols' => [
                '{pk}',
                '`clientid` INT NOT NULL',
                '`name` VARCHAR(150) NOT NULL',
                '`price` DECIMAL(12,2) NOT NULL DEFAULT 0',
                '`start_date` DATE NOT NULL',
                '`end_date` DATE NOT NULL',
                "`status` VARCHAR(20) NOT NULL DEFAULT 'pending'", // pending / active / expired / cancelled
                '`invoice_id` INT NULL',
                '`notes` TEXT NULL',
                '`created_by` INT NULL',
                '`created_at` DATETIME NOT NULL',
                '`activated_at` DATETIME NULL',
                '`historic` TINYINT NOT NULL DEFAULT 0', // باقة قديمة قبل السيستم (اتدفعت واتصرفت برا)
                '`grace_days` INT NULL',                 // فترة سماح خاصة بالباقة دي (NULL = الإعداد العام 15)
                '`promise_date` DATE NULL',              // اتفعلت على وعد دفع: هيدفع يوم كام (2.6.0)
                '`promise_target` DECIMAL(12,2) NULL',   // المدفوع لازم يوصل لكام علشان الوعد يتنفذ
                '`promise_note` VARCHAR(255) NULL',
                '`promise_inst_id` INT NULL',            // القسط اللي اتعمل للوعد (للتذكير والتحصيل)
            ],
            'indexes' => ['idx_dse_packages_client' => '(`clientid`, `status`)'],
        ],
        'dse_package_items' => [
            'cols' => [
                '{pk}',
                '`package_id` INT NOT NULL',
                '`type` VARCHAR(30) NOT NULL', // reel / design / trainer_hours
                '`qty` DECIMAL(8,2) NOT NULL',
            ],
            'indexes' => ['uq_dse_package_items' => 'UNIQUE (`package_id`, `type`)'],
        ],
        'dse_sessions' => [
            'cols' => [
                '{pk}',
                '`clientid` INT NOT NULL',
                '`package_id` INT NOT NULL',
                '`studio_id` INT NOT NULL',
                '`photographer_id` INT NULL',
                "`type` VARCHAR(30) NOT NULL DEFAULT 'reel'",
                '`qty` DECIMAL(8,2) NOT NULL',
                '`start_at` DATETIME NOT NULL',
                '`end_at` DATETIME NOT NULL',
                '`outfits` INT NULL',
                "`status` VARCHAR(20) NOT NULL DEFAULT 'booked'", // booked / done / no_show / cancelled
                '`actual_qty` DECIMAL(8,2) NULL',
                '`late_cancel` TINYINT NOT NULL DEFAULT 0',
                '`notes` TEXT NULL',
                '`created_by` INT NULL',
                '`created_at` DATETIME NOT NULL',
                '`updated_at` DATETIME NULL',
            ],
            'indexes' => [
                'idx_dse_sessions_studio' => '(`studio_id`, `start_at`)',
                'idx_dse_sessions_client' => '(`clientid`, `status`)',
            ],
        ],
        'dse_usage' => [
            'cols' => [
                '{pk}',
                '`package_id` INT NOT NULL',
                '`type` VARCHAR(30) NOT NULL',
                '`qty` DECIMAL(8,2) NOT NULL',
                '`reason` VARCHAR(30) NOT NULL', // session / no_show / late_cancel / post / manual
                '`session_id` INT NULL',
                '`post_id` INT NULL',
                '`note` VARCHAR(255) NULL',
                '`staff_id` INT NULL',
                '`created_at` DATETIME NOT NULL',
            ],
            'indexes' => ['idx_dse_usage_package' => '(`package_id`, `type`)'],
        ],
        'dse_scripts' => [
            'cols' => [
                '{pk}',
                '`clientid` INT NOT NULL',
                '`title` VARCHAR(200) NOT NULL',
                '`body` TEXT NOT NULL',
                "`status` VARCHAR(20) NOT NULL DEFAULT 'draft'", // draft / sent / approved / changes
                '`revision` INT NOT NULL DEFAULT 0',
                '`created_by` INT NULL',
                '`created_at` DATETIME NOT NULL',
                '`sent_at` DATETIME NULL',
            ],
            'indexes' => ['idx_dse_scripts_client' => '(`clientid`)'],
        ],
        'dse_posts' => [
            'cols' => [
                '{pk}',
                '`clientid` INT NOT NULL',
                '`package_id` INT NULL',
                "`type` VARCHAR(30) NOT NULL DEFAULT 'reel'",
                '`title` VARCHAR(200) NULL',
                '`post_url` VARCHAR(500) NOT NULL',
                '`published_by` INT NULL',
                '`published_at` DATETIME NOT NULL',     // وقت النزول الفعلي (أو الميعاد اللي اتجدول عليه)
                '`scheduled` TINYINT NOT NULL DEFAULT 0', // 1 = متجدول (Schedule) ولسه هينزل
                '`shooter_id` INT NULL',               // KPI: مين صوّر
                '`editor_id` INT NULL',                // KPI: مين عمل المونتاج / التصميم
                '`rate_token` VARCHAR(40) NULL',       // لينك تقييم العميل
                '`source` VARCHAR(20) NULL',           // 2.7.0: voice = ريل على فويس العميل · sub = تصميم بدل ريل (إنقاذ ميعاد)
            ],
            'indexes' => ['idx_dse_posts_client' => '(`clientid`)'],
        ],
        'dse_wa_outbox' => [
            'cols' => [
                '{pk}',
                '`clientid` INT NOT NULL',
                '`msg_key` VARCHAR(40) NOT NULL',
                '`dedupe_key` VARCHAR(150) NOT NULL',
                '`destination` VARCHAR(80) NOT NULL',
                '`body` TEXT NOT NULL',
                '`manual` TINYINT NOT NULL DEFAULT 0',
                "`status` VARCHAR(20) NOT NULL DEFAULT 'queued'", // queued / sending / sent / failed
                '`error` VARCHAR(500) NULL',
                '`created_by` INT NULL',
                '`created_at` DATETIME NOT NULL',
                '`sent_at` DATETIME NULL',
            ],
            'indexes' => [
                'uq_dse_wa_outbox_dedupe' => 'UNIQUE (`dedupe_key`)',
                'idx_dse_wa_outbox_status' => '(`status`, `id`)',
            ],
        ],
        // الباقة ممكن تتدفع على أكتر من فاتورة (أقساط / فرق الترقية)
        'dse_package_invoices' => [
            'cols' => [
                '{pk}',
                '`package_id` INT NOT NULL',
                '`invoice_id` INT NOT NULL',
                '`note` VARCHAR(150) NULL',
                '`created_by` INT NULL',
                '`created_at` DATETIME NOT NULL',
            ],
            'indexes' => ['uq_dse_package_invoices' => 'UNIQUE (`invoice_id`)', 'idx_dse_package_invoices_pkg' => '(`package_id`)'],
        ],
        // تاريخ الباقة: ترقية / تعديل / تمديد
        'dse_package_events' => [
            'cols' => [
                '{pk}',
                '`package_id` INT NOT NULL',
                '`event` VARCHAR(30) NOT NULL', // upgrade / downgrade / edit
                '`old_price` DECIMAL(12,2) NULL',
                '`new_price` DECIMAL(12,2) NULL',
                '`old_items` TEXT NULL',
                '`new_items` TEXT NULL',
                '`old_end_date` DATE NULL',
                '`new_end_date` DATE NULL',
                '`note` VARCHAR(255) NULL',
                '`staff_id` INT NULL',
                '`created_at` DATETIME NOT NULL',
            ],
            'indexes' => ['idx_dse_package_events_pkg' => '(`package_id`)'],
        ],
        'dse_publish_slots' => [ // مواعيد التنزيل الأسبوعية لكل عميل (الأحد ريل · التلات تصميم …)
            'cols' => [
                '{pk}',
                '`clientid` INT NOT NULL',
                '`weekday` TINYINT NOT NULL', // 0 الأحد … 6 السبت (زي date('w'))
                "`type` VARCHAR(20) NOT NULL DEFAULT 'reel'", // reel / design
            ],
            'indexes' => ['idx_dse_publish_slots_client' => '(`clientid`, `weekday`)'],
        ],
        'dse_content_plans' => [ // كالندر المحتوى: هدف شهري لكل عميل
            'cols' => [
                '{pk}',
                '`clientid` INT NOT NULL',
                '`month` CHAR(7) NOT NULL',            // 2026-11
                "`goal` VARCHAR(20) NOT NULL DEFAULT 'sales'", // sales / followers / engagement / awareness
                '`target` INT NULL',                    // الرقم المستهدف (30 حجز …)
                '`cta` VARCHAR(255) NULL',              // الـ CTA الأساسي للشهر
                '`cta_link` VARCHAR(255) NULL',         // لينك الحجز / الواتساب
                '`notes` TEXT NULL',
                '`result` INT NULL',                    // اللي اتحقق فعلًا آخر الشهر
                '`result_note` VARCHAR(255) NULL',
                // طلب الخطة ومراجعتها (مادونا تعمل ← إبراهيم / مينا / أندرو يوافقوا)
                '`review_status` VARCHAR(20) NULL',    // requested / submitted / approved / returned
                '`due_date` DATE NULL',                 // ميعاد تسليم الخطة (بيتحسب في الـ KPI)
                '`requested_at` DATETIME NULL',
                '`request_reason` VARCHAR(20) NULL',    // new / monthly / backlog
                '`submitted_at` DATETIME NULL',
                '`reviewed_at` DATETIME NULL',
                '`reviewed_by` INT NULL',
                '`review_note` VARCHAR(500) NULL',
                '`task_id` INT NULL',
                '`created_by` INT NULL',
                '`created_at` DATETIME NOT NULL',
                '`updated_at` DATETIME NULL',
            ],
            'indexes' => ['uq_dse_content_plans' => 'UNIQUE (`clientid`, `month`)'],
        ],
        'dse_content_items' => [ // مواضيع الشهر (ريل / تصميم / يوتيوب / بودكاست) بتواريخها
            'cols' => [
                '{pk}',
                '`plan_id` INT NOT NULL',
                '`clientid` INT NOT NULL',
                '`publish_date` DATE NOT NULL',
                "`type` VARCHAR(20) NOT NULL DEFAULT 'reel'",
                "`pillar` VARCHAR(20) NOT NULL DEFAULT 'educational'",
                "`topic` VARCHAR(255) NOT NULL DEFAULT ''",
                '`hook` VARCHAR(255) NULL',
                '`cta` VARCHAR(255) NULL',
                '`script` TEXT NULL',
                "`status` VARCHAR(20) NOT NULL DEFAULT 'idea'",
                '`post_url` VARCHAR(500) NULL',
                '`notes` VARCHAR(255) NULL',
                '`viral` TINYINT NOT NULL DEFAULT 0',  // 🔥 الموضوع/السكربت ده عمل viral ← بيدخل المكتبة
                '`views` INT NULL',                     // كام مشاهدة (اختياري)
                '`created_by` INT NULL',
                '`created_at` DATETIME NOT NULL',
                '`updated_at` DATETIME NULL',
            ],
            'indexes' => ['idx_dse_content_items_plan' => '(`plan_id`, `publish_date`)'],
        ],
        'dse_package_services' => [ // إعلانات ممولة + برمجة جوه الباقة (مش بالعدد)
            'cols' => [
                '{pk}',
                '`package_id` INT NOT NULL',
                '`clientid` INT NOT NULL',
                '`service` VARCHAR(20) NOT NULL',               // ads / website / app / automation
                '`title` VARCHAR(150) NULL',                     // "موقع العيادة" / "بوت حجز واتساب"
                '`amount` DECIMAL(12,2) NOT NULL DEFAULT 0',     // سعر الخدمة / أتعاب الشركة على الإعلانات (جنيه)
                '`ad_budget` DECIMAL(12,2) NULL',                // ميزانية الإعلانات اللي بتروح للمنصة (جنيه)
                '`platforms` VARCHAR(100) NULL',                 // facebook,instagram
                "`status` VARCHAR(20) NOT NULL DEFAULT 'pending'",
                '`note` VARCHAR(255) NULL',
                '`created_by` INT NULL',
                '`created_at` DATETIME NOT NULL',
                '`updated_at` DATETIME NULL',
            ],
            'indexes' => ['idx_dse_package_services_pkg' => '(`package_id`)'],
        ],
        'dse_package_installments' => [ // مواعيد الأقساط المتفق عليها
            'cols' => [
                '{pk}',
                '`package_id` INT NOT NULL',
                '`clientid` INT NOT NULL',
                '`due_date` DATE NOT NULL',
                '`amount` DECIMAL(12,2) NOT NULL',
                '`note` VARCHAR(255) NULL',
                '`created_by` INT NULL',
                '`created_at` DATETIME NOT NULL',
            ],
            'indexes' => ['idx_dse_installments_pkg' => '(`package_id`, `due_date`)'],
        ],
        'dse_churn' => [ // العملاء اللي مشيوا / لغوا: السبب علشان نتعلم ومنخسرش غيرهم
            'cols' => [
                '{pk}',
                '`clientid` INT NOT NULL',
                '`package_id` INT NULL',
                "`kind` VARCHAR(20) NOT NULL DEFAULT 'cancel'", // cancel (الغى الباقة) · not_renewed (مش هيجدد)
                '`reason` VARCHAR(20) NOT NULL',
                '`note` VARCHAR(255) NULL',
                '`lost_value` DECIMAL(12,2) NOT NULL DEFAULT 0', // سعر الباقة اللي خسرناها
                '`staff_id` INT NULL',
                '`created_at` DATETIME NOT NULL',
            ],
            'indexes' => ['idx_dse_churn_client' => '(`clientid`)', 'idx_dse_churn_date' => '(`created_at`)'],
        ],
        // تقييم العميل للبوست — بلاجين الـ KPI بتقرا منه
        'dse_kpi_ratings' => [ // تقييم العميل (من اللينك أو مكالمة)
            'cols' => [
                '{pk}',
                '`post_id` INT NULL',
                '`clientid` INT NOT NULL',
                '`staff_id` INT NULL',
                "`aspect` VARCHAR(20) NOT NULL",       // shoot / edit / content
                '`score` TINYINT NOT NULL',            // 1..5
                "`source` VARCHAR(10) NOT NULL DEFAULT 'client'", // client / call
                '`note` VARCHAR(500) NULL',
                '`created_by` INT NULL',
                '`created_at` DATETIME NOT NULL',
            ],
            'indexes' => ['idx_dse_kpi_ratings_staff' => '(`staff_id`, `created_at`)', 'idx_dse_kpi_ratings_post' => '(`post_id`)'],
        ],
        'dse_alerts' => [
            'cols' => [
                '{pk}',
                '`clientid` INT NULL',
                '`alert_key` VARCHAR(40) NOT NULL',
                '`dedupe_key` VARCHAR(150) NOT NULL',
                '`message` TEXT NOT NULL',
                "`priority` VARCHAR(10) NOT NULL DEFAULT 'normal'",
                '`created_at` DATETIME NOT NULL',
                '`handled_at` DATETIME NULL',
                '`handled_by` INT NULL',
                '`resolution` VARCHAR(500) NULL',
            ],
            'indexes' => ['uq_dse_alerts_dedupe' => 'UNIQUE (`dedupe_key`)'],
        ],
        'dse_slot_rescue' => [ // 2.7.0 إنقاذ ميعاد ريل: العميل معندوش تصوير ← فويس على سكربت ← وإلا تصميم بداله
            'cols' => [
                '{pk}',
                '`clientid` INT NOT NULL',
                '`slot_day` DATE NOT NULL',             // يوم الريل
                '`deadline` DATE NOT NULL',             // آخر يوم للفويس (اليوم اللي قبله)
                "`status` VARCHAR(20) NOT NULL DEFAULT 'open'", // open · voice · filmed · design · done · cancelled
                '`outcome` VARCHAR(20) NULL',           // reel_film · reel_voice · design
                '`script_sent_at` DATETIME NULL',
                '`script_sent_by` INT NULL',
                '`chased_at` DATETIME NULL',            // مارينا كلّمته
                '`chased_by` INT NULL',
                '`voice_at` DATETIME NULL',
                '`post_id` INT NULL',
                '`note` VARCHAR(255) NULL',
                '`created_at` DATETIME NOT NULL',
                '`resolved_at` DATETIME NULL',
            ],
            'indexes' => ['uq_dse_slot_rescue' => 'UNIQUE (`clientid`, `slot_day`)'],
        ],
        'dse_collect' => [ // 2.7.0 متابعة تحصيل الفواتير (مارينا): آخر تذكير · المد · آخر مكالمة
            'cols' => [
                '{pk}',
                '`invoice_id` INT NOT NULL',
                '`clientid` INT NOT NULL',
                '`last_notified_at` DATETIME NULL',
                '`notify_count` INT NOT NULL DEFAULT 0',
                '`snooze_until` DATE NULL',            // مد / تأجيل: هيدفع يوم كام
                '`snooze_note` VARCHAR(255) NULL',
                '`snoozed_by` INT NULL',
                '`snoozed_at` DATETIME NULL',
                '`last_contact_at` DATETIME NULL',
                '`last_contact_by` INT NULL',
                '`last_contact_note` VARCHAR(255) NULL',
                '`last_sent_at` DATETIME NULL',        // آخر رسالة اتبعتت لجروب العميل
                '`ignored` TINYINT NOT NULL DEFAULT 0', // 2.7.1 اتشالت من المتابعة (مش هتتحصل)
            ],
            'indexes' => ['uq_dse_collect_invoice' => 'UNIQUE (`invoice_id`)'],
        ],
        'dse_client_pauses' => [ // 2.9.0 عميل واقف (مؤقت لحد تاريخ / خالص) ← مبيتحسبش على حد في الـ KPI ومفيش تنبيهات شغل
            'cols' => [
                '{pk}',
                '`clientid` INT NOT NULL',
                '`start_date` DATE NOT NULL',
                '`end_date` DATE NULL',               // فاضي = واقف خالص (مش هيكمل)
                '`reason` VARCHAR(30) NULL',
                '`note` VARCHAR(255) NULL',
                '`created_by` INT NULL',
                '`created_at` DATETIME NOT NULL',
                '`ended_by` INT NULL',                // رجع بدري
            ],
            'indexes' => ['ix_dse_client_pauses' => '(`clientid`, `start_date`)'],
        ],
    ];
}
}

if (!function_exists('dse_studio_create_sql')) {
/** بيرجّع أوامر الـ SQL لجدول واحد حسب الداتابيز */
function dse_studio_create_sql($table, $def, $prefix, $driver = 'mysql', $charset = 'utf8mb4')
{
    $pk   = $driver === 'sqlite' ? '`id` INTEGER PRIMARY KEY AUTOINCREMENT' : '`id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY';
    $cols = array_map(function ($c) use ($pk) { return $c === '{pk}' ? $pk : $c; }, $def['cols']);
    $sql  = ['CREATE TABLE `' . $prefix . $table . '` (' . implode(', ', $cols) . ')'
        . ($driver === 'sqlite' ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=' . $charset)];
    foreach ($def['indexes'] as $name => $spec) {
        $unique = strpos($spec, 'UNIQUE') === 0;
        $cols   = trim(str_replace('UNIQUE', '', $spec));
        $sql[]  = 'CREATE ' . ($unique ? 'UNIQUE ' : '') . 'INDEX `' . $prefix . $name . '` ON `' . $prefix . $table . '` ' . $cols;
    }
    return $sql;
}
}

if (!function_exists('dse_studio_default_options')) {
/** القيم الافتراضية للإعدادات */
function dse_studio_default_options()
{
    return [
        'dse_wa_enabled'           => '0',
        'dse_evo_url'              => 'https://evolutoin-api-evolution-api.4tqpgc.easypanel.host',
        'dse_evo_key'              => '',
        'dse_evo_instance'         => '010',
        'dse_wa_daily_cap'         => '6',
        'dse_wa_gap_minutes'       => '30',  // بعد ما الواتساب يرجع: أقل وقت بين كل رسالة والتانية
        'dse_wa_alert_staff_ids'   => '1',   // مين يوصله "الواتساب وقف" (1 = إبراهيم) — فاضي = كل الأدمنز
        'dse_wa_team_numbers'      => '201050858834,201284816199,201224186293,201276530062',
        'dse_minutes_per_reel'     => '20',
        'dse_minutes_per_podcast'  => '120',   // حلقة البودكاست أقصاها ساعتين في الاستوديو
        'dse_reels_per_outfit'     => '3',
        'dse_late_cancel_hours'    => '24',
        'dse_penalty_units'        => '1',
        'dse_inactive_days'        => '21',
        'dse_notify_staff_ids'     => '5,6',   // إنجي عماد ومريم ناجي (أرقام الموظفين في Perfex)
        'dse_payment_notify_staff_ids' => '5,6',
        'dse_activation_paid_pct'  => '50',
        'dse_grace_days'           => '15',
        'dse_promise_max_days'     => '14',
        'dse_collect_enabled'      => '1',   // متابعة التحصيل: إيميل + جرس + واتساب لمارينا
        'dse_collect_staff_ids'    => '',    // فاضي = دور "متابعة العملاء" في الـ KPI
        'dse_collect_wa_numbers'   => '201280738413', // واتساب مارينا
        'dse_collect_gap_days'     => '2',   // بعد التذكير بيسيب كام يوم شغل وبعدين يفكّر تاني
        'dse_collect_before_days'  => '2',   // يبدأ يفكّر قبل ميعاد الاستحقاق بكام يوم
        'dse_collect_hours'        => '9-17', // ساعات الإرسال (بتوقيت القاهرة) — والجمعة والسبت أجازة
        'dse_collect_max_snooze'   => '7',
        'dse_emergency_month_max'  => '4',  // 2.10.1 بوستات الطوارئ (ريل قديم / تصميم بدل الريل) في الشهر لكل عميل
        'dse_emergency_week_max'   => '1',  // وفي الأسبوع (من الأحد)
        'dse_autorenew_enabled'    => '0',  // 2.8.0 (مقفول من 2.10.2) آخر يوم في الباقة ← تتجدد لوحدها + فاتورة للعميل + تحصيل
        'dse_autorenew_before_days' => '0', // قبل نهاية الباقة بكام يوم
        'dse_autorenew_email'      => '1',  // الفاتورة تتبعت للعميل بإيميل Perfex
        'dse_autorenew_wa'         => '1',  // ورسالة لجروب الواتساب
        'dse_collect_max_age'      => '60',  // الفواتير اللي مش على باقة: آخر كام يوم بس (القديم مبيتحصلش)   // أقصى مد للعميل (أيام) — الأدمن لحد 30
        'dse_rescue_days'          => '3',   // إنقاذ ميعاد الريل: يبدأ قبله بكام يوم (سكربت ← فويس ← تصميم)
        'dse_rescue_chase_ids'     => '',    // مين بيزن على العميل (فاضي = دور "متابعة العملاء" في الـ KPI، وإلا تنبيهات المحتوى)  // الحجز على وعد دفع: أقصى أيام لحد ميعاد الدفع
        'dse_renewal_days_before'  => '7',
        'dse_content_notify_staff_ids' => '1,5,6', // تنبيهات التصوير والمحتوى والباقات: إبراهيم وإنجي عماد ومريم ناجي
        'dse_film_gap_days'        => '7',     // بقاله الأيام دي مصوّرش ← تنبيه
        'dse_default_posts_per_week' => '2',   // معدل النشر لو العميل لسه مانزلش حاجة     // العميل بيظهر في "مستنيين تجديد" قبل نهاية باقته بالأيام دي    // الباقة اللي فيها رصيد بتفضل شغالة 15 يوم بعد تاريخ نهايتها علشان نخلص الريلز
        'dse_feedback_url'         => 'https://docs.google.com/forms/d/e/1FAIpQLSdqw--gHY0XPOeyGOqTq4QvXeJBBO8arwWN669wtC3KnZmZtA/viewform?usp=pp_url&entry.878760930={client_code}&entry.220082110={post_id}',
        'dse_rules_text'           => "📌 *قواعد التعامل* — من فضلك اقراها كويس\n\n1) مواعيد التصوير بتتحجز مسبقًا.\n2) الإلغاء أو التأجيل قبل الميعاد بأقل من 24 ساعة بيتخصم من رصيد الباقة.\n3) عدم الحضور من غير إبلاغ بيتخصم من الرصيد.\n4) لو هتصور أكتر من ريل هات أكتر من لبس (لبس لكل 3 ريلز تقريبًا).\n5) السكربتات بتتبعت هنا للموافقة قبل التصوير.\n6) كل ريل ليه تعديلين بعد التسليم.\n7) الرصيد اللي ماتستخدمش في مدة الباقة مش بيترحّل للباقة الجاية.\n8) الباقة بتتفعل بعد الدفع.\n9) متبعتش باسوردات في الجروب — الأكسس بيكون بإضافتنا Partner.",
        'dse_kpi_internal_rating'  => '1',     // لينك التقييم من السيستم (بلاجين الـ KPI بتحسبه) بدل جوجل فورم
        'dse_kpi_rating_followup_ids' => '16',
        'dse_plan_staff_ids'       => '15',    // مين بيعمل الخطط الشهرية (مادونا) — لو دور "محتوى" متحدد في الـ KPI بيتاخد منه
        'dse_plan_reviewer_ids'    => '1,2,7', // مين يراجع ويوافق على الخطة: إبراهيم · مينا · أندرو إسحاق
        'dse_plan_days'            => '3',     // عميل جديد / جدد ← الخطة بعد كام يوم شغل
        'dse_plan_monthly_day'     => '20',    // يوم كام في الشهر بيتطلب خطة الشهر الجاي للعملاء المكمّلين // مين يتابع العملاء اللي ماقيّموش (مارينا سامح)
        'dse_last_daily_run'       => '',
    ];
}
}

if (!defined('DSE_STUDIO_SCHEMA_VERSION')) {
/** نسخة الجداول — زوّدها مع أي جدول جديد */
    define('DSE_STUDIO_SCHEMA_VERSION', '26');
}

if (!function_exists('dse_studio_ensure_schema')) {

/**
 * بيعمل أي جدول ناقص (لو Perfex ماشغّلش الـ migration بعد رفع نسخة جديدة).
 * بيتنادى مع كل صفحة في الـ module ومع الـ cron — بيقرا option واحد بس لو كله تمام.
 */
function dse_studio_ensure_schema()
{
    if (get_option('dse_schema_version') === DSE_STUDIO_SCHEMA_VERSION) {
        return;
    }
    $CI     = &get_instance();
    $driver = ($CI->db->dbdriver ?? 'mysqli') === 'sqlite' ? 'sqlite' : 'mysql';
    foreach (dse_studio_schema() as $table => $def) {
        if (!$CI->db->table_exists(db_prefix() . $table)) {
            foreach (dse_studio_create_sql($table, $def, db_prefix(), $driver, 'utf8mb4') as $sql) {
                $CI->db->query($sql);
            }
        }
    }
    dse_studio_add_missing_columns();
    // 1.0.1: الفاتورة اللي كانت على الباقة نفسها ← جدول فواتير الباقة
    $CI->db->query('INSERT INTO ' . db_prefix() . "dse_package_invoices (package_id, invoice_id, note, created_at)
        SELECT p.id, p.invoice_id, 'الفاتورة الأولى', p.created_at FROM " . db_prefix() . 'dse_packages p
         WHERE p.invoice_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM ' . db_prefix() . 'dse_package_invoices x WHERE x.invoice_id = p.invoice_id)');
    foreach (dse_studio_default_options() as $name => $value) {
        add_option($name, $value, 0); // مبيغيّرش اللي متسجل
    }
    if (get_option('dse_wa_alert_default_set') !== '1') { // 1.9.4: تنبيه الواتساب لإبراهيم بس (حتى لو 1.9.3 اتسطبت بالخانة فاضية)
        if (trim((string) get_option('dse_wa_alert_staff_ids')) === '') {
            update_option('dse_wa_alert_staff_ids', '1');
        }
        update_option('dse_wa_alert_default_set', '1');
    }
    update_option('dse_schema_version', DSE_STUDIO_SCHEMA_VERSION);
}
}

/**
 * أعمدة اتضافت بعد ما الجدول اتعمل ← ALTER. بيتنادى من ensure_schema، ومن الموديل نفسه قبل أي كود بيستخدم عمود جديد
 * (لو السيرفر شال نسخة قديمة من الملف ده في الكاش أو Perfex ماشغّلش التحديث، العمود يتضاف برضه بدل ما الصفحة تقع).
 * $only: [table => [cols]] علشان يشيك على أعمدة معينة بس.
 */
if (!function_exists('dse_studio_add_missing_columns')) {
    function dse_studio_add_missing_columns(array $only = [])
    {
        $CI    = &get_instance();
        $added = [];
        if (!is_object($CI) || !isset($CI->db) || !is_object($CI->db)) {
            return $added;
        }
        foreach (dse_studio_schema() as $table => $def) {
            if ($only && !isset($only[$table])) {
                continue;
            }
            if (!$CI->db->table_exists(db_prefix() . $table)) {
                continue;
            }
            foreach ($def['cols'] as $col) {
                if ($col === '{pk}' || stripos($col, 'PRIMARY KEY') !== false || !preg_match('/^`([a-z_]+)`\s+/i', $col, $m)) {
                    continue;
                }
                if ($only && !in_array($m[1], $only[$table], true)) {
                    continue;
                }
                if (!$CI->db->field_exists($m[1], db_prefix() . $table)) {
                    $CI->db->query('ALTER TABLE `' . db_prefix() . $table . '` ADD COLUMN ' . $col);
                    $added[] = $table . '.' . $m[1];
                }
            }
        }
        return $added;
    }
}
