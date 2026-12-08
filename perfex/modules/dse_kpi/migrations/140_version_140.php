<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.4.0: تذكير التقييم اليدوي قبل قفل الشهر + النتيجة النهائية لكل موظف */
class Migration_Version_140 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
