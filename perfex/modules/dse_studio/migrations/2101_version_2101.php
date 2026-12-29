<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.10.1: حد بوستات الطوارئ (1 في الأسبوع · 4 في الشهر لكل عميل) */
class Migration_Version_2101 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
