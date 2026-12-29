<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.9.7: الفيديو اللي نزل قبل الفترة ولسه رأي العميل ماتسجلش بيتحسب */
class Migration_Version_197 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
