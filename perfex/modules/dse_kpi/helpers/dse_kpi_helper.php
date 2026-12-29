<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
 * KPI الموظفين — تعريف المؤشرات والأدوار.
 * كل مؤشر بيتحسب من داتا في السيستم (تاسكات Perfex · تقييم العميل · الـ CRM · الاستوديو).
 * المؤشرات اليدوية (manual) بس: تقييم المدير و checklist الـ HR — وبتعليق إجباري.
 */

/** المؤشرات: key => [الاسم, الشرح, يدوي؟] */
function dse_kpi_metrics()
{
    return [
        'plan_morning'     => ['خطة اليوم اتكتبت الصبح', 'أيام الشغل اللي اتعمله فيها تاسكات قبل الساعة {hour} الضهر', false],
        'deadline'         => ['الالتزام بالديدلاين', 'كل تاسك اتقفلت في ميعادها الأصلي = 100 · كل يوم تأخير (أو ترحيل) −25', false],
        'completion'       => ['التاسكات اتسلمت', 'التاسكات اللي ميعادها جه واتقفلت ÷ كل التاسكات اللي ميعادها جه', false],
        'returns'          => ['التعديلات اللي رجعت', 'تاسكات "تعديل" ÷ الشغل اللي اتسلّم — لحد 10% = 100 · 50% أو أكتر = 0', false],
        'client_rating'    => ['تقييم العميل (تصوير / مونتاج)', 'متوسط تقييم العملاء للشغل بتاعه (من 5)', false],
        'team_avg'         => ['متوسط سكور التيم', 'متوسط الـ KPI بتاع فريق الميديا', false],
        'team_deadline'    => ['ديدلاين التيم', 'متوسط الالتزام بالديدلاين لفريق الميديا', false],
        'posts_on_time'    => ['البوستات نزلت في مواعيدها', 'اللي نزل ÷ اللي المفروض ينزل حسب مواعيد التنزيل لكل عميل', false],
        'scripts_ready'    => ['السكربتات جاهزة', 'مواضيع الكالندر اللي ميعادها جه (أو خلال يومين) وليها سكربت', false],
        'plans_on_time'    => ['خطط العملاء في ميعادها', 'كل خطة اتطلبت (عميل جديد / جدد · الشهر الجاي · عميل مالوش خطة) واتبعتت للمراجعة في ميعادها = 100 · كل يوم تأخير −20 · مفيش خطط مطلوبة = مش داخل', false],
        'plan_ready'       => ['خطة الشهر جاهزة قبل أوله', 'العملاء الشغالين اللي ليهم كالندر محتوى للشهر قبل ما يبدأ', false],
        'content_rating'   => ['تقييم العميل للمحتوى', 'متوسط تقييم العملاء للفكرة والسكربت (من 5)', false],
        'client_followup'  => ['متابعة كل عميل أسبوعيًا', 'كل عميل شغال اتسجّل عليه متابعة منك كل أسبوع (ملاحظة · مكالمة تقييم · رسالة · حجز · تنبيه اتقفل)', false],
        'rescue'           => ['الريل نزل ريل', 'مواعيد الريل اللي العميل مكانش عنده فيها تصوير: صوّر أو بعت الفويس = 100 · كلّمتيه ومبعتش = 50 · محدش كلّمه = 0', false],
        'runway'           => ['محدش محتواه خلص', 'العملاء اللي ماجالهمش تنبيه "محتاج ييجي يصوّر" الشهر ده، ومحتواهم مش خلصان دلوقتي من غير تصوير محجوز', false],
        'alerts_24h'       => ['التنبيهات اتقفلت خلال 24 ساعة', 'تنبيهات العملاء (دفع · تصوير · باقات …) اتقفلت في نفس اليوم', false],
        'renewal'          => ['تجديد العملاء', 'الباقات اللي خلصت الشهر ده واتجددت', false],
        'rating_all'       => ['رضا العملاء', 'متوسط كل تقييمات العملاء الشهر ده (من 5)', false],
        'collection'       => ['التحصيل في الميعاد', 'الأقساط اللي ميعادها جه (من أسبوع أو أكتر) واتدفعت', false],
        'ratings_logged'   => ['تقييمات العملاء اتسجلت', 'الفيديوهات اللي نزلت واتسجل رأي العميل فيها خلال يومين', false],
        'finance_entry'    => ['تسجيل المصروفات أول بأول', 'المصروفات اللي سجلتها خلال 3 أيام من تاريخها', false],
        'company_deadline' => ['متابعة تاسكات الشركة', 'متوسط الالتزام بالديدلاين لكل الموظفين', false],
        'payroll'          => ['المرتبات', 'المرتبات اتصرفت في ميعادها والبصمة اتراجعت', true],
        'attendance'       => ['الحضور والإجازات', 'الغياب والإجازات والتأخير متسجلين أول بأول', true],
        'kpi_review'       => ['مراجعة الـ KPI', 'تقييمات المدير اتملت لكل الموظفين في ميعادها', true],
        'manager'          => ['تقييم المدير', 'التعاون مع التيم والعملاء والجودة — بتعليق إجباري', true],
    ];
}

/** الأدوار ← الأوزان الافتراضية (المجموع 100) */
function dse_kpi_roles()
{
    return [
        'production' => ['label' => 'تصوير ومونتاج', 'weights' => ['plan_morning' => 10, 'deadline' => 25, 'completion' => 15, 'returns' => 15, 'client_rating' => 25, 'manager' => 10]],
        'team_lead'  => ['label' => 'تيم ليدر الميديا', 'weights' => ['plan_morning' => 5, 'deadline' => 15, 'completion' => 10, 'client_rating' => 15, 'team_avg' => 25, 'team_deadline' => 20, 'manager' => 10]],
        'content'    => ['label' => 'محتوى وموديريشن', 'weights' => ['plan_morning' => 10, 'deadline' => 5, 'posts_on_time' => 30, 'scripts_ready' => 20, 'plans_on_time' => 10, 'content_rating' => 15, 'manager' => 10]],
        'account'    => ['label' => 'متابعة العملاء والمالية', 'weights' => ['plan_morning' => 5, 'client_followup' => 10, 'runway' => 5, 'rescue' => 15, 'alerts_24h' => 15, 'renewal' => 15, 'ratings_logged' => 5, 'rating_all' => 5, 'collection' => 10, 'finance_entry' => 10, 'manager' => 5]],
        'hr'         => ['label' => 'الموارد البشرية', 'weights' => ['plan_morning' => 10, 'deadline' => 10, 'company_deadline' => 30, 'payroll' => 20, 'attendance' => 10, 'kpi_review' => 10, 'manager' => 10]],
    ];
}

/** الشريحة: [key, اسم, لون] */
function dse_kpi_tier($total)
{
    if ($total === null) {
        return ['none', 'لسه مفيش داتا', 'default'];
    }
    $t = array_map('floatval', explode(',', (string) get_option('dse_kpi_tiers') ?: '90,80,70')) + [90, 80, 70];
    if ($total >= $t[0]) {
        return ['full', 'بونص كامل', 'success'];
    }
    if ($total >= $t[1]) {
        return ['half', 'نص بونص', 'info'];
    }
    if ($total >= ($t[2] ?? 70)) {
        return ['zero', 'مفيش بونص', 'warning'];
    }
    return ['meeting', 'قعدة متابعة', 'danger'];
}

function dse_kpi_color($score)
{
    if ($score === null) {
        return '#94a3b8';
    }
    return $score >= 90 ? '#16a34a' : ($score >= 80 ? '#2563eb' : ($score >= 70 ? '#d97706' : '#dc2626'));
}

/** جوانب تقييم العميل */
function dse_kpi_aspects($post_type = 'reel')
{
    if ($post_type === 'design') {
        return ['edit' => 'التصميم', 'content' => 'الفكرة والكلام'];
    }
    return ['shoot' => 'التصوير', 'edit' => 'المونتاج', 'content' => 'الفكرة والسكربت'];
}


/** مين يشوف كل الموظفين ويسجّل تقييمات العملاء (الأدمن + قايمة المديرين) */
function dse_kpi_is_manager($sid = null)
{
    if ($sid === null && function_exists('is_admin') && is_admin()) {
        return true;
    }
    $sid = $sid === null ? (int) get_staff_user_id() : (int) $sid;
    $ids = array_filter(array_map('intval', preg_split('/[\s,;]+/', (string) get_option('dse_kpi_managers'))));
    return in_array($sid, $ids, true);
}
