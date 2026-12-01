<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.1.1: صفحة الأوزان بتعرض مؤشرات كل دور بس */
class Migration_Version_111 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
