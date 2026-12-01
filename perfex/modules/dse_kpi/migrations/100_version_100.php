<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.0.0: بلاجين الـ KPI لوحده (كان جوه الاستوديو في 2.0.0 — نفس الجداول، الداتا مبتضيعش) */
class Migration_Version_100 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
