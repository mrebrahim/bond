<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.9.0: وقف العميل (مؤقت / خالص) — مبيتحسبش على الفريق ومفيش تنبيهات شغل عليه */
class Migration_Version_290 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
