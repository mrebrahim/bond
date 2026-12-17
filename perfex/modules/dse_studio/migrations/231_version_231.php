<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.3.1: كالندر المحتوى يقبل تواريخ لحد شهرين قدام */
class Migration_Version_231 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
