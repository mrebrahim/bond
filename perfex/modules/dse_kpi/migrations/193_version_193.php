<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.9.3: العميل الواقف أو "مش هيجدد" مبيتحسبش في التحصيل والتنبيهات القديمة */
class Migration_Version_193 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
