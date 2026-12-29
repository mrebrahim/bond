<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 1.9.6: "محدش محتواه خلص" بيشوف المحتوى دلوقتي فعلًا مش التنبيه بس */
class Migration_Version_196 extends App_module_migration
{
    public function up()
    {
        require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
        dse_kpi_ensure_schema(true);
    }
}
