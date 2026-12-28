<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.8.0: مؤشر "الريل نزل ريل" لمتابعة العملاء · متابعة التحصيل بتتحسب متابعة للعميل */
class Migration_Version_180 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
