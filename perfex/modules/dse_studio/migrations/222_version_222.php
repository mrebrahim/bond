<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.2.2: إيميل الخطط بقى جوه "مهامك النهارده" في بلاجين الـ KPI */
class Migration_Version_222 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
