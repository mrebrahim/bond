<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.10.4: المحتوى الجاهز = اللي اتصوّر من آخر جلسات ومنزلش (التصوير الجديد مبيتاكلش) */
class Migration_Version_2104 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
