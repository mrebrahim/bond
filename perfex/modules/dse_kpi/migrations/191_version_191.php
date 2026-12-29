<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.9.1: الريل القديم اللي اتنزل تاني (طوارئ) مالوش تقييم */
class Migration_Version_191 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
