<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.9.4: وعد الدفع بيتحسب متأخر من تاني يوم (من غير سماح) */
class Migration_Version_194 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
