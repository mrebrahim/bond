<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.0.1: الـ KPI اتنقل لبلاجين لوحده (dse_kpi) — الاستوديو فاضل فيه تقييم العميل بس */
class Migration_Version_201 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
