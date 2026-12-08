<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.1.0: الصفحة الرئيسية بقت لوحة عملاء: سطر لكل عميل (المحتوى · الفلوس · الباقة) — مفيش تغيير في الداتا */
class Migration_Version_210 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
