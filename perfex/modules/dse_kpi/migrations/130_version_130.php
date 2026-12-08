<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.3.0: مؤشر "خطط العملاء في ميعادها" بدل "قبل أول الشهر" */
class Migration_Version_130 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
