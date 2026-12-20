<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.4.0: صفحة العميل بتابات + بطاقة (جه كام مرة · الباقي · القسط الجاي) */
class Migration_Version_240 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
