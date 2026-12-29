<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.9.2: اللي فاضل من قبل الفترة بيتحسب + "لسه بدري" لو النتيجة على مؤشرات قليلة */
class Migration_Version_192 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
