<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.3.2: خطة المحتوى ماشية بفترة الباقة (17/12 → 16/1) مش بالشهر */
class Migration_Version_232 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
