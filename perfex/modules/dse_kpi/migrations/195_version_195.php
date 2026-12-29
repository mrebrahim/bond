<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.9.5: العميل وعد يدفع بعد الاستحقاق ("مد") ← بيتحاسب على يوم الوعد */
class Migration_Version_195 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
