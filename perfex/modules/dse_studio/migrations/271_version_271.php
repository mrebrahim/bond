<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.7.1: متابعة التحصيل لعملاء الباقات والتسويق الشغالين بس · "مش هتتحصل" · الواتساب لحد 20 فاتورة */
class Migration_Version_271 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
