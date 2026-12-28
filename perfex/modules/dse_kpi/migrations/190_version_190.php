<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.9.0: العملاء الواقفين (من الاستوديو) مبيتحسبوش في أي مؤشر */
class Migration_Version_190 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
