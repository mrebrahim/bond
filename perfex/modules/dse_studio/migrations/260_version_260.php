<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.6.0: تفعيل الباقة على وعد دفع — نحجز ونصوّر قبل ما يدفع، ويتقفل الحجز الجديد لو الميعاد عدّى */
class Migration_Version_260 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
