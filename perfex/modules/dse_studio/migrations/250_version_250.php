<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.5.0: تصحيح حر للباقة (أدمن) من غير قيود */
class Migration_Version_250 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
