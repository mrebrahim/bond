<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
Module Name: Digital Solution — KPI الموظفين
Description: KPI أوتوماتيك لكل موظف من تاسكات Perfex (بالميعاد الأصلي والترحيل) وتقييم العملاء والـ CRM وبلاجين الاستوديو — مع سبب كل خصم وتقييم مدير بتعليق.
Version: 1.2.0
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
    } catch (Exception $e) {
        log_message('error', 'dse_kpi daily: ' . $e->getMessage());
    }
    try {
        // كل يوم شغل من 9 الصبح: إيميل + جرس لمارينا بالفيديوهات اللي نزلت امبارح (وقبل كده) ولسه رأي العميل ماتسجلش
        $off = array_map('intval', array_filter(explode(',', (string) get_option('dse_kpi_weekend')), 'strlen'));
        if (!in_array((int) date('w'), $off, true) && (int) date('G') >= 9 && get_option('dse_kpi_last_digest') !== date('Y-m-d')) {
            update_option('dse_kpi_last_digest', date('Y-m-d'));
            dse_kpi_send_digest(dse_kpi_model());
        }
    } catch (Exception $e) {
        log_message('error', 'dse_kpi digest: ' . $e->getMessage());
    }
    try {
        // الأحد من 9 الصبح: كل موظف يوصله كارته · والمديرين لوحة الكل
        if ((int) date('w') === 0 && (int) date('G') >= 9 && get_option('dse_kpi_last_report') !== date('Y-m-d')) {
            update_option('dse_kpi_last_report', date('Y-m-d'));
            dse_kpi_send_report(dse_kpi_model());
        }
    } catch (Exception $e) {
        log_message('error', 'dse_kpi: ' . $e->getMessage());
    }
}

/** إيميل الصبح لمارينا (ومين متحدد في "مين يتابع التقييمات") */
function dse_kpi_send_digest($k)
{
    $d = $k->morning_digest();
    if (!$d) {
        return;
    }
    $CI = &get_instance();
    $CI->load->model('emails_model');
    $ids = array_filter(array_map('intval', preg_split('/[\s,;]+/', (string) (get_option('dse_kpi_rating_ask_ids') ?: get_option('dse_kpi_rating_followup_ids')))));
    if (!$ids) {
        $ids = [16];
    }
    $notified = [];
    foreach ($CI->db->query('SELECT staffid, email FROM ' . db_prefix() . 'staff WHERE active = 1 AND staffid IN (' . implode(',', $ids) . ')')->result_array() as $s) {
        if (method_exists($CI->emails_model, 'send_simple_email')) {
            $CI->emails_model->send_simple_email($s['email'], $d['subject'], $d['html']);
        }
        if (function_exists('add_notification') && add_notification(['description' => 'dse_kpi_notification', 'touserid' => $s['staffid'], 'link' => 'dse_kpi/ratings',
            'additional_data' => serialize([$d['count'] . ' فيديو مستني رأي العميل — اسألهم وسجّل'])])) {
            $notified[] = $s['staffid'];
        }
    }
    if ($notified && function_exists('pusher_trigger_notification')) {
        pusher_trigger_notification($notified);
    }
}

function dse_kpi_send_report($k)
{
    $CI = &get_instance();
    $CI->load->model('emails_model');
    if (!method_exists($CI->emails_model, 'send_simple_email')) {
        return;
    }
    $month = $k->period_of();
    // كل موظف ليه دور: الكارت بتاعه بس
    foreach ($k->staff_roles() as $sid => $role) {
        $s = $CI->db->query('SELECT email FROM ' . db_prefix() . 'staff WHERE staffid = ? AND active = 1', [$sid])->row_array();
        if ($s && $s['email']) {
            $CI->emails_model->send_simple_email($s['email'], '📊 الـ KPI بتاعك — الأسبوع ده', $k->staff_card_html($sid, $month));
        }
    }
    // المديرين: لوحة كل الموظفين
    $ids   = array_filter(array_map('intval', preg_split('/[\s,;]+/', (string) get_option('dse_kpi_report_ids'))));
    $where = $ids ? 'staffid IN (' . implode(',', $ids) . ')' : 'admin = 1';
    $html  = $k->weekly_report_html($month);
    foreach ($CI->db->query('SELECT email FROM ' . db_prefix() . 'staff WHERE active = 1 AND ' . $where)->result_array() as $s) {
        $CI->emails_model->send_simple_email($s['email'], '📊 KPI كل الموظفين — الأسبوع ده', $html);
    }
}
