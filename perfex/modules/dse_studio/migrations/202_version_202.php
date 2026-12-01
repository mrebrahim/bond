<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.0.2: مادونا مش بتختار المصوّر والمونتير · تنبيه لمارينا تسأل العميل · المصوّر إجباري في الحجز */
class Migration_Version_202 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
