<?php

defined('BASEPATH') or exit('No direct script access allowed');

// جداول وإعدادات بلاجين "فتح ملف عميل" — بيتحمّل بـ require_once من dse_onboarding.php و install.php والموديل

if (!function_exists('dse_onb_schema')) {
    /** نفس التعريف بيتطبق على MySQL (Perfex) و SQLite (الاختبارات) — {pk} = id أوتوماتيك */
    function dse_onb_schema()
    {
        return [
            'dse_onb_files' => [ // ملف لكل عميل جديد
                'cols' => [
                    '{pk}',
                    '`clientid` INT NOT NULL',
                    "`status` VARCHAR(20) NOT NULL DEFAULT 'open'", // open / done / cancelled
                    '`phase` INT NOT NULL DEFAULT 1',              // المرحلة اللي شغالة دلوقتي
                    "`source` VARCHAR(20) NOT NULL DEFAULT 'manual'", // manual (زرار) / payment (أول دفعة)
                    '`note` VARCHAR(500) NULL',
                    '`opened_by` INT NULL',
                    '`opened_at` DATETIME NOT NULL',
                    '`closed_at` DATETIME NULL',
                ],
                'indexes' => ['idx_dse_onb_files_client' => '(`clientid`, `status`)'],
            ],
            'dse_onb_steps' => [ // خطوات الملف — كل خطوة ليها مسؤول وميعاد وتاسك في Perfex
                'cols' => [
                    '{pk}',
                    '`file_id` INT NOT NULL',
                    '`step_key` VARCHAR(30) NOT NULL',
                    '`phase` INT NOT NULL',
                    '`sort` INT NOT NULL DEFAULT 0',
                    '`title` VARCHAR(255) NOT NULL',
                    "`status` VARCHAR(20) NOT NULL DEFAULT 'waiting'", // waiting (المرحلة لسه مانزلتش) / open / done / skipped
                    '`staff_id` INT NULL',
                    '`due_date` DATE NULL',
                    '`task_id` INT NULL',
                    '`released_at` DATETIME NULL',
                    '`done_by` INT NULL',
                    '`done_at` DATETIME NULL',
                    '`note` VARCHAR(500) NULL',
                    '`last_action` VARCHAR(255) NULL', // مثلًا: الفورم اتبعت على الجروب
                ],
                'indexes' => [
                    'idx_dse_onb_steps_file' => '(`file_id`, `phase`)',
                    'idx_dse_onb_steps_task' => '(`task_id`)',
                ],
            ],
        ];
    }

    function dse_onb_create_sql($table, $def, $prefix, $driver = 'mysql', $charset = 'utf8mb4')
    {
        $pk   = $driver === 'sqlite' ? '`id` INTEGER PRIMARY KEY AUTOINCREMENT' : '`id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $cols = array_map(function ($c) use ($pk) { return $c === '{pk}' ? $pk : $c; }, $def['cols']);
        $sql  = ['CREATE TABLE `' . $prefix . $table . '` (' . implode(', ', $cols) . ')' . ($driver === 'sqlite' ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=' . $charset)];
        foreach ($def['indexes'] as $name => $spec) {
            $unique = strpos($spec, 'UNIQUE') === 0;
            $sql[]  = 'CREATE ' . ($unique ? 'UNIQUE ' : '') . 'INDEX `' . $prefix . $name . '` ON `' . $prefix . $table . '` ' . trim(str_replace('UNIQUE', '', $spec));
        }
        return $sql;
    }

    /** المراحل: كل مرحلة تاسكاتها بتنزل لما اللي قبلها تخلص */
    function dse_onb_phases()
    {
        return [
            1 => '💰 الفلوس والباقة',
            2 => '💬 الجروب وفورم الدكتور',
            3 => '📝 البلان والسكربتات',
            4 => '🎬 أول تصوير',
        ];
    }

    /**
     * الخطوات الافتراضية. role = الدور في بلاجين الـ KPI (لو مفيش حد عليه الدور ← اللي فتح الملف).
     * days = أيام شغل من ساعة ما المرحلة تنزل. link = فين تعمل الخطوة ({id} = رقم العميل).
     */
    function dse_onb_default_steps()
    {
        return [
            'customer' => ['phase' => 1, 'role' => 'account', 'days' => 0, 'title' => 'بيانات العميل كاملة في Perfex',
                'how' => "اتأكد إن العميل متسجل في Perfex (Customers) بالاسم والموبايل والتخصص وعنوان العيادة، وإن ليه Contact أساسي.",
                'link' => 'clients/client/{id}'],
            'invoice' => ['phase' => 1, 'role' => 'account', 'days' => 1, 'title' => 'الفاتورة والفلوس اللي عليه',
                'how' => "اعمل فاتورة بالباقة وسجّل الدفعة اللي اتدفعت. لو عليه باقي: حط مواعيد الأقساط علشان التحصيل يتابع.",
                'link' => 'clients/client/{id}?group=invoices'],
            'package' => ['phase' => 1, 'role' => 'account', 'days' => 1, 'title' => 'الباقة في الاستوديو والباقات',
                'how' => "اعمل الباقة في الاستوديو والباقات (البنود والمدة والسعر) واربطها بالفاتورة.",
                'link' => 'dse_studio/client/{id}#tab-pkg'],
            'group' => ['phase' => 2, 'role' => 'account', 'days' => 1, 'title' => 'جروب واتساب العميل',
                'how' => "اعمل جروب الواتساب للعميل (أو اربط لينك الجروب) من صفحة العميل في الاستوديو، وابعت رسالة الترحيب والقواعد.",
                'link' => 'dse_studio/client/{id}#tab-wa'],
            'form' => ['phase' => 2, 'role' => 'account', 'days' => 3, 'title' => 'الدكتور ملا فورم الدكاترة',
                'how' => "ابعت فورم الدكاترة على جروب العميل (فيه زرار في ملف العميل)، وتابع معاه لحد ما يملاه. علّم صح لما الردود توصل.",
                'link' => ''],
            'plan' => ['phase' => 3, 'role' => 'content', 'days' => 3, 'title' => 'البلان والمواضيع',
                'how' => "اقرا ردود فورم الدكتور واكتب خطة الشهر والمواضيع في كالندر المحتوى وابعتها للمراجعة.",
                'link' => 'dse_studio/media'],
            'scripts' => ['phase' => 3, 'role' => 'content', 'days' => 4, 'title' => 'سكربتات أول تصوير',
                'how' => "اكتب سكربتات أول تصوير وابعتها للدكتور يراجعها قبل الميعاد.",
                'link' => 'dse_studio/client/{id}#tab-content'],
            'shoot' => ['phase' => 4, 'role' => 'team_lead', 'days' => 2, 'title' => 'حجز أول ميعاد تصوير',
                'how' => "احجز أول ميعاد تصوير من الاستوديو والباقات وابعته للدكتور على الجروب مع تذكير اللبس.",
                'link' => 'dse_studio/client/{id}#book'],
        ];
    }

    /** القيم الافتراضية للإعدادات */
    function dse_onb_default_options()
    {
        return [
            'dse_onb_form_url'   => '',  // لينك جوجل فورم الدكاترة
            'dse_onb_form_msg'   => "أهلًا د. {name} 👋\nعلشان نبدأ نجهزلك المحتوى صح، محتاجين حضرتك تملا الفورم ده (5 دقايق):\n{link}\nأول ما توصلنا الردود هنبعتلك البلان 🙏",
            'dse_onb_auto_open'  => '1', // يتفتح ملف لوحده أول ما عميل جديد يدفع
            'dse_onb_auto_since' => '',  // العملاء اللي اتسجلوا من التاريخ ده بس (القدام مبيتفتحلهمش ملف لوحده)
            'dse_onb_steps_cfg'  => '',  // JSON: تعديل العنوان / المسؤول / الأيام / إيقاف خطوة
            'dse_onb_done_notify_ids' => '1', // مين يوصله "ملف خلص" (إبراهيم)
        ];
    }

    /** بيعمل أي جدول ناقص ويضيف الإعدادات */
    function dse_onb_ensure_schema($force = false)
    {
        $CI = &get_instance();
        if (!$force && get_option('dse_onb_schema_version') === '1') {
            return;
        }
        $driver = ($CI->db->dbdriver ?? 'mysqli') === 'sqlite' ? 'sqlite' : 'mysql';
        foreach (dse_onb_schema() as $t => $def) {
            if (!$CI->db->table_exists(db_prefix() . $t)) {
                foreach (dse_onb_create_sql($t, $def, db_prefix(), $driver, $CI->db->char_set ?? 'utf8mb4') as $sql) {
                    $CI->db->query($sql);
                }
            }
        }
        foreach (dse_onb_default_options() as $k => $v) {
            add_option($k, $v, 0);
        }
        if (trim((string) get_option('dse_onb_auto_since')) === '') {
            update_option('dse_onb_auto_since', date('Y-m-d H:i:s')); // من ساعة التسطيب: العملاء القدام مبيتفتحلهمش ملفات لوحدهم
        }
        update_option('dse_onb_schema_version', '1');
    }
}
