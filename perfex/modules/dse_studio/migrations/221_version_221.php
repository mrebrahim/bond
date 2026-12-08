<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.2.1: طلب خطة أوتوماتيك لكل عميل شغال مالوش خطة + إيميل تحذير لمادونا */
class Migration_Version_221 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
