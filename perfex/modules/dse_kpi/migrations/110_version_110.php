<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.1.0: تقييمات العملاء (مارينا والمديرين) + إيميل الأحد لكل موظف */
class Migration_Version_110 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
