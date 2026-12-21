<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
Module Name: Digital Solution — فتح ملف عميل
Description: أول ما عميل جديد يدفع: ملف بخطوات ثابتة على مراحل (الفلوس والباقة ← الجروب وفورم الدكتور ← البلان والسكربتات ← أول تصوير). كل مرحلة تاسكاتها بتنزل على Perfex للمسؤول بميعاد، والمرحلة اللي بعدها بتنزل لما اللي قبلها تتعلّم صح.
Version: 1.0.0
Requires at least: 3.0.*
Author: Digital Solution
*/

define('DSE_ONB_MODULE_NAME', 'dse_onboarding');

require_once __DIR__ . '/helpers/dse_onboarding_setup.php';

register_activation_hook(DSE_ONB_MODULE_NAME, 'dse_onb_activation_hook');
register_language_files(DSE_ONB_MODULE_NAME, [DSE_ONB_MODULE_NAME]);
register_cron_task('dse_onb_cron');
hooks()->add_action('admin_init', 'dse_onb_admin_init');
hooks()->add_action('after_payment_added', 'dse_onb_after_payment');

function dse_onb_activation_hook()
{
    require_once __DIR__ . '/install.php';
}

function dse_onb_model()
{
    $CI = &get_instance();
    dse_onb_ensure_schema();
    $CI->load->model(DSE_ONB_MODULE_NAME . '/dse_onboarding_model');
    return $CI->dse_onboarding_model;
}

function dse_onb_admin_init()
{
    $CI = &get_instance();
    register_staff_capabilities(DSE_ONB_MODULE_NAME, [
        'capabilities' => [
            'view'   => 'يشوف كل الملفات',
            'create' => 'يفتح ملف',
            'edit'   => 'يعلّم أي خطوة ويغيّر المسؤول',
        ],
    ], 'فتح ملف عميل');

    // كل الموظفين يشوفوا "خطواتي"، واللي معاه صلاحية يشوف كل الملفات
    $CI->app_menu->add_sidebar_menu_item('dse-onboarding', [
        'name' => '📂 فتح ملف عميل', 'href' => admin_url('dse_onboarding'), 'position' => 6, 'icon' => 'fa fa-folder-open',
    ]);
    if (is_admin()) {
        $CI->app_menu->add_sidebar_children_item('dse-onboarding', ['slug' => 'dse-onb-files', 'name' => 'الملفات', 'href' => admin_url('dse_onboarding'), 'position' => 1]);
        $CI->app_menu->add_sidebar_children_item('dse-onboarding', ['slug' => 'dse-onb-settings', 'name' => '⚙️ الخطوات والإعدادات', 'href' => admin_url('dse_onboarding/settings'), 'position' => 2]);
    }
    if (isset($CI->app_tabs) && method_exists($CI->app_tabs, 'add_customer_profile_tab')) {
        $CI->app_tabs->add_customer_profile_tab('dse_onboarding', [
            'name' => '📂 فتح ملف', 'icon' => 'fa fa-folder-open', 'view' => 'dse_onboarding/customer_tab', 'position' => 5,
        ]);
    }
}

/** دفعة اتسجلت ← لو عميل جديد مالوش ملف، يتفتحله لوحده */
function dse_onb_after_payment($payment_id)
{
    try {
        $m   = dse_onb_model();
        $cid = $m->client_of_payment(is_array($payment_id) ? ($payment_id['id'] ?? 0) : $payment_id);
        if ($cid) {
            $m->auto_open($cid);
        }
    } catch (Exception $e) {
        log_message('error', 'dse_onboarding payment: ' . $e->getMessage());
    }
}

/** الكرون: التاسكات اللي اتقفلت من Perfex ← الخطوة تتعلّم · وأي دفعة فاتت من الـ hook */
function dse_onb_cron()
{
    try {
        $m = dse_onb_model();
        $m->sync_tasks();
        $m->auto_open();
    } catch (Exception $e) {
        log_message('error', 'dse_onboarding cron: ' . $e->getMessage());
    }
}
