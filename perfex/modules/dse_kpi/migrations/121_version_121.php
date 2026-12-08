<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.2.1: سجل الإيميلات + زرار ابعت دلوقتي */
class Migration_Version_121 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
