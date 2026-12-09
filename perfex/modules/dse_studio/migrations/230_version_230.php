<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.3.0: دمج عميل متكرر في عميل واحد */
class Migration_Version_230 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
