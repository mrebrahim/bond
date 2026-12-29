<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.10.2: التحصيل = الباقي على الباقات + "محتاج يجدد" · التجديد التلقائي بيتقفل (يتفتح تاني من الإعدادات) */
class Migration_Version_2102 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
        update_option('dse_autorenew_enabled', '0');
    }
}
