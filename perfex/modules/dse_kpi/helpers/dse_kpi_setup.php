<?php

defined('BASEPATH') or exit('No direct script access allowed');

// جداول وإعدادات بلاجين الـ KPI — بيتحمّل بـ require_once من dse_kpi.php و install.php والموديل

if (!function_exists('dse_kpi_schema')) {
    /** نفس التعريف بيتطبق على MySQL (Perfex) و SQLite (الاختبارات) — {pk} = id أوتوماتيك */
    function dse_kpi_schema()
    {
        return [
            'dse_kpi_tasks' => [ // الميعاد الأصلي لكل تاسك في Perfex (Perfex مابيحفظش التغيير)
                'cols' => [
                    '`task_id` INT NOT NULL PRIMARY KEY',
                    '`original_due` DATE NULL',
                    '`current_due` DATE NULL',
                    '`changes` INT NOT NULL DEFAULT 0',   // اترحّلت كام مرة
                    '`first_seen` DATETIME NOT NULL',
                    '`last_change` DATETIME NULL',
                ],
                'indexes' => [],
            ],
            'dse_kpi_manual' => [ // تقييم المدير + checklist الـ HR (بتعليق إجباري)
                'cols' => [
                    '{pk}',
                    '`staff_id` INT NOT NULL',
                    '`month` CHAR(7) NOT NULL',
                    '`item` VARCHAR(30) NOT NULL',
                    '`score` INT NOT NULL',
                    '`comment` VARCHAR(500) NOT NULL',
                    '`created_by` INT NULL',
                    '`created_at` DATETIME NOT NULL',
                ],
                'indexes' => ['uq_dse_kpi_manual' => 'UNIQUE (`staff_id`, `month`, `item`)'],
            ],
            'dse_kpi_snapshots' => [ // نتيجة الشهر بعد ما يقفل (مبتتغيرش)
                'cols' => [
                    '{pk}',
                    '`staff_id` INT NOT NULL',
                    '`month` CHAR(7) NOT NULL',
                    '`role` VARCHAR(20) NULL',
                    '`total` DECIMAL(5,1) NULL',
                    '`tier` VARCHAR(10) NULL',
                    '`details` TEXT NULL',
                    '`created_at` DATETIME NOT NULL',
                ],
                'indexes' => ['uq_dse_kpi_snapshots' => 'UNIQUE (`staff_id`, `month`)'],
            ],
        ];
    }

    function dse_kpi_create_sql($table, $def, $prefix, $driver = 'mysql', $charset = 'utf8mb4')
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

    /** القيم الافتراضية للإعدادات */
    function dse_kpi_default_options()
    {
        return [
            'dse_kpi_roles'        => '{"7":"production","8":"production","2":"team_lead","15":"content","16":"account","3":"hr"}',
            'dse_kpi_weights'      => '',         // JSON بيغيّر أوزان الأدوار (فاضي = الافتراضي)
            'dse_kpi_tiers'        => '90,80,70', // بونص كامل · نص بونص · مفيش بونص · تحت الأخيرة = قعدة متابعة
            'dse_kpi_staff_view'   => '1',        // الموظف يشوف الـ KPI بتاعه
            'dse_kpi_weekend'      => '5,6',      // أيام الإجازة: الجمعة والسبت (0 الأحد … 5 الجمعة 6 السبت)
            'dse_kpi_morning_hour' => '11',       // الشغل من 9 ← خطة اليوم لازم تتكتب قبل 11
            'dse_kpi_month_start_day' => '26',    // شهر المرتبات: من 26 لـ 25 (1 = الشهر العادي)
            'dse_kpi_managers'     => '1,2,3,16', // يشوفوا كل الموظفين ويسجّلوا تقييمات العملاء: إبراهيم · مينا · ميلاد · مارينا
            'dse_kpi_ratings_since' => '',        // تقييمات العملاء بتبدأ من التاريخ ده (الفيديوهات القديمة مش بتظهر)
            'dse_kpi_rating_ask_ids' => '16',     // مين يوصله إيميل "زنّي على العملاء" (مارينا)
            'dse_kpi_rating_ask_hours' => '9,14', // الساعات اللي بيتبعت فيها (كل يوم شغل)
            'dse_kpi_rating_escalate_ids' => '1', // لو فيديو عدّى عليه X أيام من غير تقييم ← إبراهيم
            'dse_kpi_rating_escalate_days' => '5',
            'dse_kpi_manual_reminder_ids' => '1,2,3', // مين يوصله تذكير التقييم اليدوي: إبراهيم · مينا · ميلاد
            'dse_kpi_manual_reminder_days' => '3,0',  // قبل نهاية الشهر بكام يوم (0 = آخر يوم)
            'dse_kpi_todo_hour'    => '9',        // "مهامك النهارده" لكل موظف (كل يوم شغل)
            'dse_kpi_todo_manager_ids' => '1',    // ملخص "مين متأخر" للمدير
            'dse_kpi_report_ids'   => '1',        // مين يوصله لوحة كل الموظفين كل أحد
            'dse_kpi_last_report'  => '',
        ];
    }

    /** تنبيهات "اسأل العميل / ماقيّمش" لفيديوهات نزلت قبل بداية التقييمات ← تتقفل */
    function dse_kpi_close_old_rating_alerts()
    {
        $CI    = &get_instance();
        $since = (string) get_option('dse_kpi_ratings_since');
        if ($since === '' || !$CI->db->table_exists(db_prefix() . 'dse_alerts') || !$CI->db->table_exists(db_prefix() . 'dse_posts')) {
            return;
        }
        foreach ($CI->db->query('SELECT id FROM ' . db_prefix() . 'dse_posts WHERE published_at < ?', [$since])->result_array() as $p) {
            $CI->db->query('UPDATE ' . db_prefix() . "dse_alerts SET handled_at = ?, resolution = ? WHERE dedupe_key IN (?, ?) AND handled_at IS NULL",
                [date('Y-m-d H:i:s'), 'قبل بداية التقييمات', 'rating_ask:' . (int) $p['id'], 'rating_missing:' . (int) $p['id']]);
        }
    }

    /** بيعمل أي جدول ناقص ويضيف الإعدادات (لو Perfex ماشغّلش الـ migration) */
    function dse_kpi_ensure_schema($force = false)
    {
        $CI = &get_instance();
        if (!$force && get_option('dse_kpi_schema_version') === '9') {
            return;
        }
        $driver = ($CI->db->dbdriver ?? 'mysqli') === 'sqlite' ? 'sqlite' : 'mysql';
        foreach (dse_kpi_schema() as $t => $def) {
            if (!$CI->db->table_exists(db_prefix() . $t)) {
                foreach (dse_kpi_create_sql($t, $def, db_prefix(), $driver, $CI->db->char_set ?? 'utf8mb4') as $sql) {
                    $CI->db->query($sql);
                }
            }
        }
        foreach (dse_kpi_default_options() as $k => $v) {
            add_option($k, $v, 0);
        }
        if (get_option('dse_kpi_defaults_v2') !== '1') { // 1.0.1: الإجازة جمعة وسبت · الشغل من 9 ← الخطة قبل 11 (لو لسه على القديم)
            if (get_option('dse_kpi_weekend') === '5') {
                update_option('dse_kpi_weekend', '5,6');
            }
            if (get_option('dse_kpi_morning_hour') === '12') {
                update_option('dse_kpi_morning_hour', '11');
            }
            update_option('dse_kpi_defaults_v2', '1');
        }
        if (trim((string) get_option('dse_kpi_ratings_since')) === '') { // 1.1.2: نبدأ التقييمات من دلوقتي — اللي نزل قبل كده مبيتسألش عنه
            update_option('dse_kpi_ratings_since', date('Y-m-d H:i:s'));
            dse_kpi_close_old_rating_alerts();
        }
        update_option('dse_kpi_schema_version', '9');
    }
}
