<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.10.3: المحتوى الجاهز مبيخصمش الريلز اللي نزلت قبل أول تصوير في السيستم */
class Migration_Version_2103 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
