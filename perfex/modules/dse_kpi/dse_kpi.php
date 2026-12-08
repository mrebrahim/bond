<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
Module Name: Digital Solution — KPI الموظفين
Description: KPI أوتوماتيك لكل موظف من تاسكات Perfex (بالميعاد الأصلي والترحيل) وتقييم العملاء والـ CRM وبلاجين الاستوديو — مع سبب كل خصم وتقييم مدير بتعليق.
Version: 1.6.0
Requires at least: 3.0.*
Author: Digital Solution
*/

define('DSE_KPI_MODULE_NAME', 'dse_kpi');

$CI = &get_instance();
require_once __DIR__ . '/helpers/dse_kpi_setup.php';
require_once __DIR__ . '/helpers/dse_kpi_helper.php';

register_activation_hook(DSE_KPI_MODULE_NAME, 'dse_kpi_activation_hook');
register_language_files(DSE_KPI_MODULE_NAME, [DSE_KPI_MODULE_NAME]);
register_cron_task('dse_kpi_cron');
hooks()->add_action('admin_init', 'dse_kpi_admin_init');

function dse_kpi_activation_hook()
{
    require_once __DIR__ . '/install.php';
}

function dse_kpi_admin_init()
{
    $CI = &get_instance();
    if (dse_kpi_is_manager()) { // إبراهيم · مينا · ميلاد · مارينا (من الإعدادات)
        $CI->app_menu->add_sidebar_menu_item('dse-kpi', [
            'name' => '📊 ' . _l('dse_kpi'), 'href' => admin_url('dse_kpi'), 'position' => 7, 'icon' => 'fa fa-line-chart',
        ]);
        $CI->app_menu->add_sidebar_children_item('dse-kpi', ['slug' => 'dse-kpi-board', 'name' => 'كل الموظفين', 'href' => admin_url('dse_kpi'), 'position' => 1]);
        $CI->app_menu->add_sidebar_children_item('dse-kpi', ['slug' => 'dse-kpi-ratings', 'name' => '⭐ تقييمات العملاء', 'href' => admin_url('dse_kpi/ratings'), 'position' => 2]);
        $roles = json_decode((string) get_option('dse_kpi_roles'), true) ?: [];
        if (isset($roles[(string) get_staff_user_id()])) {
            $CI->app_menu->add_sidebar_children_item('dse-kpi', ['slug' => 'dse-kpi-mine', 'name' => _l('dse_kpi_menu_mine'), 'href' => admin_url('dse_kpi/staff/' . get_staff_user_id()), 'position' => 3]);
        }
        if (is_admin()) {
            $CI->app_menu->add_sidebar_children_item('dse-kpi', ['slug' => 'dse-kpi-settings', 'name' => '⚙️ الأدوار والأوزان', 'href' => admin_url('dse_kpi/settings'), 'position' => 4]);
        }
        return;
    }
    // باقي الموظفين: الـ KPI بتاعي بس (لو الإعداد مفتوح)
    if (get_option('dse_kpi_staff_view') === '1') {
        $roles = json_decode((string) get_option('dse_kpi_roles'), true) ?: [];
        if (isset($roles[(string) get_staff_user_id()])) {
            $CI->app_menu->add_sidebar_menu_item('dse-kpi-mine', [
                'name' => _l('dse_kpi_menu_mine'), 'href' => admin_url('dse_kpi/staff/' . get_staff_user_id()), 'position' => 7, 'icon' => 'fa fa-line-chart',
            ]);
        }
    }
}

/** موديل الـ KPI ومعاه موديل الاستوديو (لو البلاجين بتاعته شغالة) — لمواعيد التنزيل والأقساط */
function dse_kpi_model()
{
    $CI = &get_instance();
    dse_kpi_ensure_schema();
    $CI->load->model(DSE_KPI_MODULE_NAME . '/dse_kpi_model');
    if (!$CI->dse_kpi_model->studio && defined('DSE_STUDIO_MODULE_NAME') && is_file(module_dir_path('dse_studio', 'models/Dse_studio_model.php'))) {
        $CI->load->model('dse_studio/dse_studio_model');
        $CI->dse_kpi_model->studio = $CI->dse_studio_model;
    }
    return $CI->dse_kpi_model;
}

/** كل مرة: الميعاد الأصلي للتاسكات · مرة في اليوم: قفل الشهر اللي فات · الأحد: التقرير بالإيميل */
function dse_kpi_cron()
{
    try {
        $k = dse_kpi_model();
        $k->track_tasks();
        if (get_option('dse_kpi_last_daily') !== date('Y-m-d')) {
            update_option('dse_kpi_last_daily', date('Y-m-d'));
            $k->snapshot_month(date('Y-m', strtotime($k->period_of() . '-01 -1 month'))); // الشهر اللي خلص يوم 25
        }
    } catch (Throwable $e) {
        log_message('error', 'dse_kpi daily: ' . $e->getMessage());
    }
    try {
        // كل يوم شغل من 9 الصبح: إيميل + جرس لمارينا بالفيديوهات اللي نزلت امبارح (وقبل كده) ولسه رأي العميل ماتسجلش
        $off   = array_map('intval', array_filter(explode(',', (string) get_option('dse_kpi_weekend')), 'strlen'));
        $hours = array_map('intval', array_filter(explode(',', (string) (get_option('dse_kpi_rating_ask_hours') ?: '9,14')), 'strlen'));
        $due   = array_filter($hours, function ($h) { return (int) date('G') >= $h; });
        $slot  = $due ? date('Y-m-d') . ' ' . max($due) : '';
        // مهام النهارده: كل موظف إيميل واحد بكل اللي متأخر عليه (وفيه تقييمات مارينا) + ملخص للمدير
        $todo_hour = (int) (get_option('dse_kpi_todo_hour') ?: 9);
        if (!in_array((int) date('w'), $off, true) && (int) date('G') >= $todo_hour && get_option('dse_kpi_last_todo') !== date('Y-m-d')) {
            update_option('dse_kpi_last_todo', date('Y-m-d'));
            dse_kpi_send_todo(dse_kpi_model());
        }
        if ($slot && !in_array((int) date('w'), $off, true) && get_option('dse_kpi_last_digest') !== $slot) {
            update_option('dse_kpi_last_digest', $slot);
            $first = max($due) === min($hours);
            // أول تذكير في اليوم متضمن في إيميل "مهام النهارده" ← هنا التصعيد للمدير بس · التذكير التاني (2 الضهر) لمارينا عادي
            dse_kpi_send_digest(dse_kpi_model(), $first, $first);
        }
    } catch (Throwable $e) {
        log_message('error', 'dse_kpi digest: ' . $e->getMessage());
    }
    try {
        // قبل نهاية الشهر (يوم 23 و 25 لو الشهر من 26 لـ 25): تذكير بالتقييم اليدوي للي بيقيّموا
        if ((int) date('G') >= 9 && get_option('dse_kpi_last_manual_reminder') !== date('Y-m-d')) {
            $k     = dse_kpi_model();
            $month = $k->period_of();
            [, $end] = $k->range($month);
            $left  = (int) round((strtotime($end) - strtotime(date('Y-m-d'))) / 86400);
            $days  = array_map('intval', array_filter(explode(',', (string) (get_option('dse_kpi_manual_reminder_days') ?: '3,0')), 'strlen'));
            if (in_array($left, $days, true)) {
                update_option('dse_kpi_last_manual_reminder', date('Y-m-d'));
                $r = $k->manual_reminder_html($month);
                if ($r) {
                    dse_kpi_mail_ids((string) (get_option('dse_kpi_manual_reminder_ids') ?: '1,2,3'), $r['subject'], $r['html'], 'dse_kpi/staff/');
                }
            }
        }
        // الشهر اتقفل ← كل موظف يوصله نتيجته النهائية (مرة واحدة)
        $k    = dse_kpi_model();
        $prev = date('Y-m', strtotime($k->period_of() . '-01 -1 month'));
        if ((int) date('G') >= 9 && get_option('dse_kpi_final_sent') !== $prev && $k->is_frozen($prev)) {
            update_option('dse_kpi_final_sent', $prev);
            dse_kpi_send_report($k, null, $prev);
        }
    } catch (Throwable $e) {
        log_message('error', 'dse_kpi manual/final: ' . $e->getMessage());
    }
    try {
        // الأحد من 9 الصبح: كل موظف يوصله كارته · والمديرين لوحة الكل
        if ((int) date('w') === 0 && (int) date('G') >= 9 && get_option('dse_kpi_last_report') !== date('Y-m-d')) {
            update_option('dse_kpi_last_report', date('Y-m-d'));
            dse_kpi_send_report(dse_kpi_model());
        }
    } catch (Throwable $e) {
        update_option('dse_kpi_report_log', json_encode(['at' => date('Y-m-d H:i:s'), 'error' => $e->getMessage(), 'sent' => [], 'failed' => [], 'skipped' => []], JSON_UNESCAPED_UNICODE));
        log_message('error', 'dse_kpi: ' . $e->getMessage());
    }
}

/** "زنّي على العملاء" لمارينا (9 و 2 الضهر) + تصعيد لإبراهيم لو فيه فيديو عدّى عليه 5 أيام · بيتسجل عشان يظهر في صفحة التقييمات */
function dse_kpi_send_digest($k, $escalate = true, $only_escalate = false)
{
    $CI = &get_instance();
    $CI->load->model('emails_model');
    $log = ['at' => date('Y-m-d H:i:s'), 'count' => 0, 'sent' => [], 'failed' => [], 'escalated' => []];
    $d   = $k->morning_digest();
    if (!$d) {
        $log['note'] = 'مفيش فيديوهات مستنية';
        update_option('dse_kpi_digest_log', json_encode($log, JSON_UNESCAPED_UNICODE));
        return $log;
    }
    $log['count'] = $d['count'];
    $mail = function ($ids_csv, $subject, $html) use ($CI, &$log) {
        $ids  = array_filter(array_map('intval', preg_split('/[\s,;]+/', (string) $ids_csv)));
        $sent = [];
        if (!$ids) {
            return $sent;
        }
        foreach ($CI->db->query('SELECT staffid, firstname, email FROM ' . db_prefix() . 'staff WHERE active = 1 AND staffid IN (' . implode(',', $ids) . ')')->result_array() as $s) {
            try {
                $ok = method_exists($CI->emails_model, 'send_simple_email') && filter_var((string) $s['email'], FILTER_VALIDATE_EMAIL) ? $CI->emails_model->send_simple_email($s['email'], $subject, $html) : false;
                if ($ok === false) {
                    $log['failed'][$s['firstname']] = filter_var((string) $s['email'], FILTER_VALIDATE_EMAIL) ? 'الـ SMTP رفض الإيميل' : 'مالهاش إيميل في Perfex';
                } else {
                    $sent[] = $s['firstname'] . ' (' . $s['email'] . ')';
                }
            } catch (Throwable $e) {
                $log['failed'][$s['firstname']] = mb_substr($e->getMessage(), 0, 150);
            }
            if (function_exists('add_notification') && add_notification(['description' => 'dse_kpi_notification', 'touserid' => $s['staffid'], 'link' => 'dse_kpi/ratings',
                'additional_data' => serialize([$subject])]) && function_exists('pusher_trigger_notification')) {
                pusher_trigger_notification([$s['staffid']]);
            }
        }
        return $sent;
    };
    if (!$only_escalate) {
        $log['sent'] = $mail(get_option('dse_kpi_rating_ask_ids') ?: (get_option('dse_kpi_rating_followup_ids') ?: '16'), $d['subject'], $d['html']);
    } else {
        $log['note'] = 'التذكير جوه إيميل "مهام النهارده"';
    }
    if ($escalate) {
        $days = (int) (get_option('dse_kpi_rating_escalate_days') ?: 5);
        $e    = $k->morning_digest($days);
        if ($e) {
            $log['escalated'] = $mail(get_option('dse_kpi_rating_escalate_ids') ?: '1', $e['subject'], $e['html']);
        }
    }
    update_option('dse_kpi_digest_log', json_encode($log, JSON_UNESCAPED_UNICODE));
    return $log;
}

/**
 * كارت كل موظف لإيميله + لوحة الكل للمديرين. $only_to = إيميل واحد (تجربة)
 * بيرجع ['sent' => [..], 'failed' => [اسم => السبب], 'skipped' => [اسم => السبب]] وبيتحفظ عشان يظهر في الإعدادات
 */
function dse_kpi_send_report($k, $only_to = null, $final_month = null)
{
    $CI = &get_instance();
    $CI->load->model('emails_model');
    $log = ['at' => date('Y-m-d H:i:s'), 'test' => (bool) $only_to, 'sent' => [], 'failed' => [], 'skipped' => []];
    if (!method_exists($CI->emails_model, 'send_simple_email')) {
        $log['error'] = 'Perfex مفيهوش send_simple_email';
        update_option('dse_kpi_report_log', json_encode($log, JSON_UNESCAPED_UNICODE));
        return $log;
    }
    $month = $final_month ?: $k->period_of();
    $send  = function ($to, $name, $subject, $html) use ($CI, &$log) {
        try {
            $ok = $CI->emails_model->send_simple_email($to, $subject, $html);
            if ($ok === false) {
                $log['failed'][$name] = 'الـ SMTP رفض الإيميل (' . $to . ') — راجع إعدادات الإيميل في Perfex';
            } else {
                $log['sent'][] = $name . ' (' . $to . ')';
            }
        } catch (Throwable $e) {
            $log['failed'][$name] = mb_substr($e->getMessage(), 0, 200);
        }
    };
    // كل موظف ليه دور: الكارت بتاعه بس
    foreach ($k->staff_roles() as $sid => $role) {
        $s    = $CI->db->query('SELECT firstname, lastname, email FROM ' . db_prefix() . 'staff WHERE staffid = ? AND active = 1', [$sid])->row_array();
        $name = $s ? trim($s['firstname'] . ' ' . $s['lastname']) : '#' . $sid;
        if (!$s || !filter_var((string) $s['email'], FILTER_VALIDATE_EMAIL)) {
            $log['skipped'][$name] = 'مالوش إيميل في Perfex';
            continue;
        }
        if ($only_to && strcasecmp($only_to, $s['email']) !== 0) {
            continue;
        }
        try {
            $html = $k->staff_card_html($sid, $month, (bool) $final_month);
        } catch (Throwable $e) {
            $log['failed'][$name] = 'حساب الكارت: ' . mb_substr($e->getMessage(), 0, 200);
            continue;
        }
        $send($s['email'], $name, $final_month ? '🏁 نتيجة الـ KPI النهائية — شهر ' . $final_month : '📊 الـ KPI بتاعك — الأسبوع ده', $html);
    }
    // المديرين: لوحة كل الموظفين
    $ids   = array_filter(array_map('intval', preg_split('/[\s,;]+/', (string) get_option('dse_kpi_report_ids'))));
    $where = $ids ? 'staffid IN (' . implode(',', $ids) . ')' : 'admin = 1';
    try {
        $html = $k->weekly_report_html($month);
        foreach ($CI->db->query('SELECT firstname, lastname, email FROM ' . db_prefix() . 'staff WHERE active = 1 AND ' . $where)->result_array() as $s) {
            if ($only_to && strcasecmp($only_to, $s['email']) !== 0) {
                continue;
            }
            $send($s['email'], trim($s['firstname'] . ' ' . $s['lastname']) . ' — لوحة الكل', $final_month ? '🏁 KPI كل الموظفين — نتيجة شهر ' . $final_month : '📊 KPI كل الموظفين — الأسبوع ده', $html);
        }
    } catch (Throwable $e) {
        $log['failed']['لوحة الكل'] = mb_substr($e->getMessage(), 0, 200);
    }
    update_option('dse_kpi_report_log', json_encode($log, JSON_UNESCAPED_UNICODE));
    return $log;
}

/** إيميل + جرس لأرقام موظفين */
function dse_kpi_mail_ids($ids_csv, $subject, $html, $link = 'dse_kpi')
{
    $CI  = &get_instance();
    $CI->load->model('emails_model');
    $ids = array_filter(array_map('intval', preg_split('/[\s,;]+/', $ids_csv)));
    if (!$ids) {
        return;
    }
    $notified = [];
    foreach ($CI->db->query('SELECT staffid, email FROM ' . db_prefix() . 'staff WHERE active = 1 AND staffid IN (' . implode(',', $ids) . ')')->result_array() as $s) {
        if (method_exists($CI->emails_model, 'send_simple_email') && filter_var((string) $s['email'], FILTER_VALIDATE_EMAIL)) {
            $CI->emails_model->send_simple_email($s['email'], $subject, $html);
        }
        if (function_exists('add_notification') && add_notification(['description' => 'dse_kpi_notification', 'touserid' => $s['staffid'], 'link' => rtrim($link, '/') === 'dse_kpi/staff' ? 'dse_kpi' : $link,
            'additional_data' => serialize([$subject])])) {
            $notified[] = $s['staffid'];
        }
    }
    if ($notified && function_exists('pusher_trigger_notification')) {
        pusher_trigger_notification($notified);
    }
}

/**
 * "📋 مهام النهارده": كل موظف ليه دور ← إيميل + جرس بكل اللي متأخر عليه وهينقّص الـ KPI (لو فيه).
 * المدير (dse_kpi_todo_manager_ids) ← ملخص: مين عنده إيه. بيتسجل في dse_kpi_todo_log.
 */
function dse_kpi_send_todo($k, $only_to = null)
{
    $CI = &get_instance();
    $CI->load->model('emails_model');
    $log     = ['at' => date('Y-m-d H:i:s'), 'sent' => [], 'failed' => [], 'clear' => []];
    $summary = [];
    foreach ($k->staff_roles() as $sid => $role) {
        $s    = $CI->db->query('SELECT staffid, firstname, lastname, email FROM ' . db_prefix() . 'staff WHERE staffid = ? AND active = 1', [$sid])->row_array();
        $name = $s ? trim($s['firstname'] . ' ' . $s['lastname']) : '#' . $sid;
        try {
            $secs = $k->todo($sid);
        } catch (Throwable $e) {
            $log['failed'][$name] = mb_substr($e->getMessage(), 0, 150);
            continue;
        }
        $reds = array_filter($secs, function ($x) { return $x['level'] === 'red'; });
        if (!$reds && count($secs) <= 1) { // خطة اليوم بس = مفيش حاجة متأخرة
            $log['clear'][] = $name;
            continue;
        }
        $summary[] = '<li><b>' . html_escape($name) . '</b>: ' . implode(' · ', array_map(function ($x) { return strip_tags($x['title']); }, $secs)) . '</li>';
        if ($only_to && (!$s || strcasecmp($only_to, (string) $s['email']) !== 0)) {
            continue;
        }
        if (!$s || !filter_var((string) $s['email'], FILTER_VALIDATE_EMAIL)) {
            $log['failed'][$name] = 'مالوش إيميل في Perfex';
            continue;
        }
        try {
            $ok = method_exists($CI->emails_model, 'send_simple_email') ? $CI->emails_model->send_simple_email($s['email'], '📋 مهامك النهارده — ' . count($reds) . ' حاجة متأخرة بتنقّص الـ KPI بتاعك', $k->todo_html($sid, $secs)) : false;
            if ($ok === false) {
                $log['failed'][$name] = 'الـ SMTP رفض الإيميل';
            } else {
                $log['sent'][] = $name;
            }
        } catch (Throwable $e) {
            $log['failed'][$name] = mb_substr($e->getMessage(), 0, 150);
        }
        if (function_exists('add_notification') && add_notification(['description' => 'dse_kpi_notification', 'touserid' => $sid, 'link' => 'dse_kpi/staff/' . $sid,
            'additional_data' => serialize(['📋 عندك ' . count($secs) . ' حاجة متأخرة بتنقّص الـ KPI — شوف الإيميل'])]) && function_exists('pusher_trigger_notification')) {
            pusher_trigger_notification([$sid]);
        }
    }
    if ($summary && !$only_to) {
        $html = '<div dir="rtl" style="font-family:Tahoma,Arial;line-height:1.8"><h3 style="margin:0 0 6px">👀 مين عنده حاجات متأخرة النهارده</h3><ul>' . implode('', $summary) . '</ul>'
            . '<p style="color:#64748b">كل واحد وصله إيميل بالتفاصيل. <a href="' . admin_url('dse_kpi') . '">📊 لوحة الـ KPI</a></p></div>';
        $ids = array_filter(array_map('intval', preg_split('/[\s,;]+/', (string) (get_option('dse_kpi_todo_manager_ids') ?: '1'))));
        if ($ids) {
            foreach ($CI->db->query('SELECT email FROM ' . db_prefix() . 'staff WHERE active = 1 AND staffid IN (' . implode(',', $ids) . ')')->result_array() as $m) {
                if (method_exists($CI->emails_model, 'send_simple_email') && filter_var((string) $m['email'], FILTER_VALIDATE_EMAIL)) {
                    $CI->emails_model->send_simple_email($m['email'], '👀 ' . count($summary) . ' موظف عندهم حاجات متأخرة النهارده', $html);
                }
            }
        }
    }
    update_option('dse_kpi_todo_log', json_encode($log, JSON_UNESCAPED_UNICODE));
    return $log;
}
