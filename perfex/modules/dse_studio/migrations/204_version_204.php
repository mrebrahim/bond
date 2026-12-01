<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.0.4: إيميلات تقييم العميل اتنقلت لبلاجين الـ KPI (إيميل الصبح) — مفيش حاجة اتمسحت */
class Migration_Version_204 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
