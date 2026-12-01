<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.2.0: إيميل الصبح لمارينا بالفيديوهات اللي نزلت امبارح */
class Migration_Version_120 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
