<?php

defined('BASEPATH') or exit('No direct script access allowed');

/** 2.8.0: التجديد التلقائي (باقة جديدة + فاتورة للعميل + التحصيل) · "محتاج يتحصل" في صفحة العميل · تحذير الفواتير المكررة */
class Migration_Version_280 extends App_module_migration
{
    public function up()
    {
        $CI = &get_instance();
        require_once __DIR__ . '/../helpers/dse_studio_setup.php';
        dse_studio_ensure_schema();
    }
}
