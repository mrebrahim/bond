<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.5.1: الحجز والنشر بيتخصموا من أي باقة شغالة فيها رصيد (مش اللي بتخلص الأول بس) */
class Migration_Version_251 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
