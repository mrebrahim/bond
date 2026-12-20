<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.4.1: كارت العميل بيجمع رصيد كل الباقات المفتوحة */
class Migration_Version_241 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
