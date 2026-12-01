<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.0.3: تنبيه "ماقيّمش" بس للفيديوهات من بداية التقييمات */
class Migration_Version_203 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
