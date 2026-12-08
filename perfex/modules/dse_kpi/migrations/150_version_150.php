<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.5.0: تذكير مارينا بالتقييمات مرتين في اليوم + رسالة جاهزة لكل عميل + تصعيد + سجل */
class Migration_Version_150 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
