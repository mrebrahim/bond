<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.10.5: الخطة اتبعتت PDF؟ أيوه ← اتعلّمت من غير مواضيع ولا مراجعة جوه السيستم */
class Migration_Version_2105 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
