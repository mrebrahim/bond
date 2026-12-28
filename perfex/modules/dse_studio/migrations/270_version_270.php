<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.7.0: إنقاذ ميعاد الريل (سكربت ← فويس ← تصميم) + متابعة التحصيل لمارينا (إيميل + جرس + واتساب · المد) */
class Migration_Version_270 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
