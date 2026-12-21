<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.7.0: فلتر أسبوعي / من تاريخ لتاريخ في لوحة الـ KPI وكارت الموظف */
class Migration_Version_170 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
