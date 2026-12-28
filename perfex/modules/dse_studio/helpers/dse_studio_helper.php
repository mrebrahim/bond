<?php

defined('BASEPATH') or exit('No direct script access allowed');

// أنواع الخدمات في الباقة
function dse_types()
{
    return [
        'reel'          => ['name' => 'ريلز', 'unit' => 'ريل', 'session' => true],
        'design'        => ['name' => 'تصميمات', 'unit' => 'تصميم', 'session' => false],
        // فيديو بالعرض لليوتيوب (مدربين ومدرسين) — بيتحسب بالساعات. المفتاح القديم trainer_hours علشان الباقات المتسجلة
        'trainer_hours' => ['name' => 'فيديو يوتيوب (بالعرض)', 'unit' => 'ساعة', 'session' => true],
        'podcast'       => ['name' => 'بودكاست', 'unit' => 'حلقة', 'session' => true], // بالعدد — الحلقة أقصاها ساعتين
    ];
}

function dse_type_name($type)
{
    $t = dse_types();
    return isset($t[$type]) ? $t[$type]['name'] : $type;
}

function dse_unit($type)
{
    $t = dse_types();
    return isset($t[$type]) ? $t[$type]['unit'] : $type;
}

function dse_session_statuses()
{
    return ['booked' => 'محجوزة', 'done' => 'اتصورت', 'no_show' => 'مجاش', 'cancelled' => 'اتلغت'];
}

function dse_package_statuses()
{
    return ['pending' => 'مستنية الدفع', 'active' => 'شغالة', 'expired' => 'خلصت', 'cancelled' => 'اتلغت'];
}

function dse_num($n)
{
    $n = (float) $n;
    return rtrim(rtrim(number_format($n, 2, '.', ','), '0'), '.');
}

function dse_money($n)
{
    return number_format((float) $n, 0, '.', ',') . ' ج.م';
}

// التواريخ بالعربي (بتوقيت Perfex — لازم يبقى Africa/Cairo من Setup → Settings → Localization)
function dse_day($v)
{
    if (!$v) {
        return '';
    }
    $ts   = is_numeric($v) ? (int) $v : strtotime($v);
    $days = ['الأحد', 'الاتنين', 'التلات', 'الأربع', 'الخميس', 'الجمعة', 'السبت'];
    return $days[(int) date('w', $ts)] . ' ' . date('d/m', $ts);
}

/** أنواع التنزيل (مواعيد التنزيل + "نزل على السوشيال") ← نوع الباقة اللي بيتحسب عليه */
function dse_post_types()
{
    return [
        'reel'    => ['label' => '🎬 ريل', 'package' => 'reel'],
        'design'  => ['label' => '🎨 تصميم', 'package' => 'design'],
        'youtube' => ['label' => '📺 فيديو يوتيوب', 'package' => 'trainer_hours'],
        'podcast' => ['label' => '🎙 بودكاست', 'package' => 'podcast'],
    ];
}

/** أيام الأسبوع بالترتيب المصري (السبت الأول) — المفتاح زي date('w') */
function dse_weekdays()
{
    return [6 => 'السبت', 0 => 'الأحد', 1 => 'الاتنين', 2 => 'التلات', 3 => 'الأربع', 4 => 'الخميس', 5 => 'الجمعة'];
}

function dse_time($v)
{
    if (!$v) {
        return '';
    }
    $ts = is_numeric($v) ? (int) $v : strtotime($v);
    return date('g:i', $ts) . (date('H', $ts) < 12 ? ' ص' : ' م');
}

function dse_client_code($clientid)
{
    return 'C' . str_pad((string) $clientid, 3, '0', STR_PAD_LEFT);
}

/** رقم الواتساب بصيغة 20xxxxxxxxxx — بيقبل 01xxxxxxxxx أو +20 أو 0020 */
function dse_normalize_phone($p)
{
    $d = preg_replace('/\D+/', '', (string) $p);
    if (strpos($d, '0020') === 0) {
        $d = substr($d, 2);
    }
    if (strlen($d) === 11 && $d[0] === '0') {
        $d = '2' . $d;
    }
    return preg_match('/^20\d{10}$/', $d) ? $d : null;
}

function dse_phone_list($csv)
{
    $out = [];
    foreach (preg_split('/[\s,;]+/', (string) $csv) as $p) {
        $n = dse_normalize_phone($p);
        if ($n) {
            $out[$n] = $n;
        }
    }
    return array_values($out);
}

/**
 * رسايل الواتساب للعميل — النص بيتعدّل من "رسايل الواتساب" (option dse_wa_tpl_<key>)، ولو فاضي بيرجع للأصلي.
 * المتغيرات {client_name} … بتتملا هنا، والسطر اللي كل متغيراته فاضية بيتشال.
 */
function dse_wa_defaults()
{
    return [
        // ---- مانوال العميل الجديد (بزرار من الفريق) ----
        'welcome'          => "أهلًا بيكم في Digital Solution 👋\nده الجروب الخاص بـ *{client_name}* — هنا هتلاقوا مواعيد التصوير، والمحتوى قبل النشر، وأي تحديثات.\nأي استفسار اكتبوه هنا وهنرد عليكم في أسرع وقت 🙏",
        'rules'            => '{rules}',
        'booking_request'  => "📅 يلا نحجز أول ميعاد تصوير!\nابعتلنا اليوم والساعة اللي يناسبوك، وعدد الريلز اللي هتصورها.\nأول ما نحجز هيوصلك تأكيد هنا في الجروب.",
        'outfits_reminder' => '👕 تذكير مهم: لو هتصور أكتر من ريل، هات أكتر من لبس — لبس لكل 3 ريلز تقريبًا — علشان الفيديوهات متبانش شبه بعض.',
        'contract_request' => '📄 من فضلك ابعتلنا صورة العقد بعد التوقيع هنا في الجروب.',
        'access_request'   => "🔐 علشان نقدر ننشر ونتابع الأداء: من فضلك ضيفنا *Partner* على Meta Business Suite (فيسبوك وإنستجرام) — هنبعتلك الخطوات.\nلو عندك تيك توك أو يوتيوب أو Google Business قولنا نتفق على طريقة الأكسس.\n⚠️ متبعتش باسوردات في الجروب.",
        'invoice_reminder' => "السلام عليكم {client_name} 🌿\nنتمنى تكونوا بخير.\nحابين نفكّر حضرتك بفاتورة رقم *{invoice}* بمبلغ *{amount}* — {due_text}.\n{package_text}\nلو الدفع تم، من فضلك ابعتلنا صورة التحويل هنا علشان نسجّله. ولو محتاج تفاصيل الفاتورة أو طريقة دفع تانية إحنا تحت أمرك.\nشكرًا لثقتكم في Digital Solution 🙏",
        'voice_request'    => "🎙 أهلًا {client_name}\nميعاد الريل بتاعك {slot_day} ومعندناش تصوير جديد ليك.\nسجّلنا فويس بصوتك على السكربت ده (من الموبايل عادي، دقيقة أو اتنين) وإحنا هنعمل عليه الفيديو 🎬\n\n*{title}*\n{body}\n\nابعت الفويس هنا لحد {deadline} 🙏 — ولو تحب تيجي تصوّر قولنا نحجزلك.",
        'renewal_invoice'  => "السلام عليكم {client_name} 🌿\nباقة *{package_name}* {ended} {end_date}، وجهّزنالكم التجديد علشان الشغل يكمّل من غير توقف 🎬\nالباقة الجديدة: من {start_date} لحد {new_end}.\nفاتورة رقم *{invoice}* بمبلغ *{amount}* — {due_text}.\n{invoice_link}\nلو حابين تغيّروا حاجة في الباقة أو عندكم أي استفسار ردّوا علينا هنا 🙏\nشكرًا لثقتكم في Digital Solution",
        'renewal_request'  => "أهلًا {client_name} 👋\nباقة *{package_name}* {ended} {end_date}.\nحابين نكمل معاكم الشهر الجاي؟ نجهّز التجديد ونحجز أول ميعاد تصوير 🎬\nرد علينا هنا وإحنا نظبط كل حاجة 🙏",
        // ---- أوتوماتيك (3 بس) ----
        'script_sent'      => "سكربت جديد للمراجعة 📝\n*{title}*\n\n{body}\n\nرد بـ \"موافق\" أو ابعتلنا التعديلات",
        'session_booked'   => "{headline} ✅\n📅 {date} الساعة {time}\n📍 {studio}\n🎬 {count} · {outfits}",
        'published'        => "{headline}\n🗓 {scheduled}\n{post_url}\n\nرأيك في 10 ثواني: {feedback_url}\n\nفاضلك {balance} لحد {end_date}",
    ];
}

/** المتغيرات المتاحة لكل رسالة ← شرحها */
function dse_wa_vars($key)
{
    $map = [
        'welcome'        => ['client_name' => 'اسم العميل'],
        'renewal_request' => ['client_name' => 'اسم العميل', 'package_name' => 'اسم آخر باقة', 'ended' => '"خلصت يوم" أو "بتخلص يوم"', 'end_date' => 'تاريخ نهاية الباقة'],
        'rules'          => ['rules' => 'نص قواعد التعامل (من الإعدادات)', 'client_name' => 'اسم العميل'],
        'script_sent'    => ['title' => 'عنوان السكربت', 'body' => 'نص السكربت', 'client_name' => 'اسم العميل'],
        'invoice_reminder' => ['client_name' => 'اسم العميل', 'invoice' => 'رقم الفاتورة', 'amount' => 'المبلغ الباقي', 'due_text' => '"ميعاد استحقاقها الخميس 12/01" / "كان ميعاد استحقاقها …"', 'package_text' => 'الباقة ومدتها (لو الفاتورة على باقة)'],
        'renewal_invoice' => ['client_name' => 'اسم العميل', 'package_name' => 'اسم الباقة اللي خلصت', 'ended' => '"خلصت يوم" أو "بتخلص يوم"', 'end_date' => 'نهاية الباقة القديمة', 'start_date' => 'بداية الباقة الجديدة', 'new_end' => 'نهاية الباقة الجديدة', 'invoice' => 'رقم الفاتورة', 'amount' => 'المبلغ', 'due_text' => '"ميعاد استحقاقها …"', 'invoice_link' => 'لينك الفاتورة (للدفع / التحميل)'],
        'voice_request'  => ['client_name' => 'اسم العميل', 'slot_day' => 'يوم الريل', 'deadline' => 'آخر يوم للفويس', 'title' => 'عنوان السكربت', 'body' => 'نص السكربت'],
        'session_booked' => ['headline' => '"تم حجز ميعاد التصوير" أو "ميعاد التصوير اتغيّر"', 'date' => 'اليوم والتاريخ', 'time' => 'الساعة',
            'studio' => 'الاستوديو', 'count' => 'العدد (3 ريل)', 'outfits' => '"هات 2 لبس" (فاضي لو مفيش)', 'client_name' => 'اسم العميل'],
        'published'      => ['scheduled' => '"هينزل الخميس 05/11 الساعة 8:00 م" (لو متجدول — فاضي لو نزل)', 'headline' => '"الريل بتاعك نزل 🎬" / "التصميم بتاعك نزل 🎨" / "الفيديو بتاعك نزل على اليوتيوب 📺" / "حلقة البودكاست بتاعتك نزلت 🎙"', 'post_url' => 'لينك البوست', 'feedback_url' => 'لينك التقييم',
            'balance' => 'الرصيد الباقي', 'end_date' => 'آخر يوم في الباقة', 'client_name' => 'اسم العميل'],
    ];
    return $map[$key] ?? ['client_name' => 'اسم العميل'];
}

/** النص المحفوظ (لو اتعدّل) أو الأصلي */
function dse_wa_template($key)
{
    $d = dse_wa_defaults();
    $t = function_exists('get_option') ? (string) get_option('dse_wa_tpl_' . $key) : '';
    return trim($t) !== '' ? $t : ($d[$key] ?? null);
}

/** يملا المتغيرات · السطر اللي كل متغيراته فاضية بيتشال · " ·" في آخر السطر بتتشال · مسافات السطور بتتظبط */
function dse_wa_render($tpl, array $vars)
{
    $lines = [];
    foreach (preg_split('/\r?\n/', (string) $tpl) as $line) {
        preg_match_all('/\{([a-z_]+)\}/', $line, $m);
        if ($m[1] && !array_filter($m[1], function ($k) use ($vars) { return trim((string) ($vars[$k] ?? '')) !== ''; })) {
            continue;
        }
        $line    = preg_replace_callback('/\{([a-z_]+)\}/', function ($x) use ($vars) { return (string) ($vars[$x[1]] ?? ''); }, $line);
        $lines[] = preg_replace('/\s*·\s*$/u', '', $line);
    }
    return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
}

function dse_wa_text($key, array $p)
{
    $tpl = dse_wa_template($key);
    if ($tpl === null) {
        return null;
    }
    $v = dse_wa_values($key, $p);
    if (($v['scheduled'] ?? '') !== '' && strpos($tpl, '{scheduled}') === false) {
        $v['headline'] .= "\n🗓 " . $v['scheduled']; // رسالة متعدّلة من غير {scheduled} ← الميعاد مايضيعش
    }
    return dse_wa_render($tpl, $v);
}

/** قيم المتغيرات من بيانات الرسالة */
function dse_wa_values($key, array $p)
{
    $s = function ($k) use ($p) { return isset($p[$k]) ? (string) $p[$k] : ''; };
    $v = ['client_name' => $s('client_name'), 'rules' => $s('rules'), 'package_name' => $s('package_name'),
        'ended' => $s('end_date') === '' ? '' : ($s('end_date') < date('Y-m-d') ? 'خلصت يوم' : 'بتخلص يوم'), 'end_date' => $s('end_date') === '' ? '' : dse_day($s('end_date')), 'title' => $s('title'), 'body' => $s('body'), 'post_url' => $s('post_url'),
        'feedback_url' => $s('feedback_url'), 'balance' => $s('balance'), 'studio' => $s('studio'),
        'invoice' => $s('invoice'), 'amount' => $s('amount') === '' ? '' : dse_money($s('amount')), 'package_text' => $s('package_text'),
        'due_text' => $s('due') === '' ? '' : (($s('late') !== '' ? (int) $s('late') > 0 : $s('due') < date('Y-m-d')) ? 'كان ميعاد استحقاقها ' : 'ميعاد استحقاقها ') . dse_day($s('due')),
        'start_date' => $s('start_date') === '' ? '' : dse_day($s('start_date')), 'new_end' => $s('new_end') === '' ? '' : dse_day($s('new_end')), 'invoice_link' => $s('invoice_link'),
        'slot_day' => $s('slot_day') === '' ? '' : dse_day($s('slot_day')), 'deadline' => $s('deadline') === '' ? '' : dse_day($s('deadline'))];
    if ($key === 'session_booked') {
        $v['headline'] = $s('rescheduled') ? 'ميعاد التصوير اتغيّر' : 'تم حجز ميعاد التصوير';
        $v['date']     = dse_day($s('start'));
        $v['time']     = dse_time($s('start'));
        $v['count']    = dse_num($s('qty')) . ' ' . dse_unit($s('type'));
        $v['outfits']  = (int) $s('outfits') > 0 ? 'هات ' . (int) $s('outfits') . ' لبس' : '';
    }
    if ($key === 'published') {
        $v['headline'] = ['design' => 'التصميم بتاعك نزل 🎨', 'youtube' => 'الفيديو بتاعك نزل على اليوتيوب 📺', 'podcast' => 'حلقة البودكاست بتاعتك نزلت 🎙'][$s('type')] ?? 'الريل بتاعك نزل 🎬';
        $v['scheduled'] = '';
        if ($s('scheduled_at') !== '') { // اتجدول ← "هينزل" بدل "نزل" + الميعاد
            $v['headline']  = ['design' => 'التصميم بتاعك جاهز ومتجدول 🎨', 'youtube' => 'الفيديو بتاعك جاهز ومتجدول على اليوتيوب 📺', 'podcast' => 'حلقة البودكاست بتاعتك جاهزة ومتجدولة 🎙'][$s('type')] ?? 'الريل بتاعك جاهز ومتجدول 🎬';
            $v['scheduled'] = 'هينزل ' . dse_day($s('scheduled_at')) . ' الساعة ' . dse_time($s('scheduled_at'));
        }
        $v['end_date'] = $s('end_date') !== '' && $s('balance') !== '' ? dse_day($s('end_date')) : '';
    }
    return $v;
}

function dse_wa_sample_vars($key)
{
    return dse_wa_values($key, dse_wa_sample($key));
}

/** يشيك على النص قبل الحفظ — بيرمي رسالة عربي لو فيه متغير مش معروف */
function dse_wa_validate($key, $body)
{
    if (!isset(dse_wa_defaults()[$key])) {
        throw new Exception('رسالة مش معروفة');
    }
    if (trim((string) $body) === '') {
        throw new Exception('الرسالة فاضية — لو عايز الأصلي دوس "رجّع الأصلي"');
    }
    preg_match_all('/\{([^}]*)\}/u', $body, $m);
    $bad = array_diff(array_unique($m[1]), array_keys(dse_wa_vars($key)));
    if ($bad) {
        throw new Exception('متغير مش معروف: {' . implode('} {', $bad) . '} — المتاح: {' . implode('} {', array_keys(dse_wa_vars($key))) . '}');
    }
    return true;
}

/** بيانات تجربة للمعاينة في صفحة الرسايل */
function dse_wa_sample($key)
{
    $base = ['client_name' => 'عيادة د. أحمد', 'rules' => '1) المواعيد بتتأكد قبلها بيوم…', 'package_name' => 'Growth', 'end_date' => date('Y-m-d', strtotime('-3 days'))];
    $more = [
        'script_sent'    => ['title' => 'ريل: 3 أخطاء في تنضيف الأسنان', 'body' => 'أول خطأ: …'],
        'invoice_reminder' => ['invoice' => 'INV-000123', 'amount' => 6000, 'due' => date('Y-m-d', strtotime('+1 day')), 'package_text' => 'الفاتورة دي لباقة Growth (01/01 ← 30/01).'],
        'renewal_invoice' => ['start_date' => date('Y-m-d', strtotime('+1 day')), 'new_end' => date('Y-m-d', strtotime('+30 days')), 'end_date' => date('Y-m-d'), 'invoice' => 'INV-000124', 'amount' => 6000, 'due' => date('Y-m-d', strtotime('+1 day')), 'invoice_link' => 'https://ds.link/invoice/124'],
        'voice_request'  => ['title' => 'ريل: 3 أخطاء في تنضيف الأسنان', 'body' => 'أول خطأ: …', 'slot_day' => date('Y-m-d', strtotime('+3 days')), 'deadline' => date('Y-m-d', strtotime('+2 days'))],
        'session_booked' => ['start' => date('Y-m-d 17:00:00', strtotime('+2 days')), 'qty' => 3, 'type' => 'reel', 'studio' => 'استوديو 1', 'outfits' => 1],
        'published'      => ['type' => 'reel', 'post_url' => 'https://instagram.com/p/xxxx', 'feedback_url' => 'https://ds.link/f/123', 'balance' => '5 ريل · 2 تصميم', 'end_date' => date('Y-m-d', strtotime('+20 days'))],
    ];
    return array_merge($base, $more[$key] ?? []);
}

function dse_wa_labels()
{
    return dse_manual_keys() + ['invoice_reminder' => 'تذكير فاتورة (تحصيل)', 'renewal_invoice' => 'فاتورة التجديد التلقائي', 'voice_request' => 'طلب فويس (إنقاذ ميعاد)', 'script_sent' => 'السكربت', 'session_booked' => 'تم الحجز', 'published' => 'البوست نزل'];
}

function dse_manual_keys()
{
    return [
        'welcome'          => 'رسالة الترحيب',
        'rules'            => 'قواعد التعامل',
        'booking_request'  => 'طلب حجز أول ميعاد',
        'outfits_reminder' => 'تنبيه اللبسات',
        'contract_request' => 'طلب صورة العقد',
        'access_request'   => 'طلب الأكسس على السوشيال',
        'renewal_request'  => 'طلب تجديد الاشتراك',
    ];
}

// ---------------------------------------------------------------------------
// كالندر المحتوى (الميديا): الهدف الشهري · الأعمدة · الحالات · مانوال السكربت
// ---------------------------------------------------------------------------

/** الأهداف: كل هدف ليه مقياس واحد + CTA افتراضي + أمثلة + توزيع المحتوى المقترح + نقط في مانوال السكربت */
function dse_content_goals()
{
    return [
        'sales' => [
            'label' => '💰 مبيعات / حجوزات', 'kpi' => 'حجز أو رسالة استفسار',
            'cta' => 'اكتب "احجز" في الكومنت وهنبعتلك التفاصيل ولينك الحجز',
            'examples' => ['اكتب "احجز" في الكومنت وهنبعتلك لينك الحجز', 'احجز من اللينك اللي في البايو', 'ابعتلنا واتساب على الرقم اللي في البايو', 'أول 10 حجوزات الأسبوع ده عليهم …'],
            'mix' => ['educational' => 30, 'trust' => 30, 'offer' => 30, 'personal' => 10],
            'manual' => ['كل سكربت يقفل بخطوة واحدة واضحة للحجز (كومنت / واتساب / لينك) — مش أكتر من CTA واحد',
                'قول المشكلة اللي العميل حاسس بيها، وبعدها الحل عندك ← وبعدها الحجز', 'اذكر دليل: نتيجة، رأي عميل، عدد حالات، سنين خبرة',
                'لو فيه عرض: محدد بوقت أو عدد (أول 10 / لحد الخميس)'],
        ],
        'followers' => [
            'label' => '👥 زيادة المتابعين', 'kpi' => 'متابع جديد',
            'cta' => 'تابعني علشان الجزء التاني / علشان تعرف أكتر',
            'examples' => ['تابعني علشان الجزء التاني', 'تابع الصفحة علشان كل يوم معلومة زي دي', 'شيّر الفيديو لحد محتاجه'],
            'mix' => ['educational' => 50, 'trust' => 20, 'offer' => 10, 'personal' => 20],
            'manual' => ['ابدأ بمعلومة مش متوقعة أو غلطة شائعة — حاجة تخلي الناس تقول "مكنتش أعرف"',
                'سلسلة (جزء 1 / جزء 2) بتجيب متابعة', 'CTA المتابعة يبقى بسبب: "علشان الجزء التاني" مش "تابعني" وخلاص'],
        ],
        'engagement' => [
            'label' => '💬 تفاعل (تعليقات ومشاركات)', 'kpi' => 'تعليق',
            'cta' => 'اكتبلي في كومنت: …؟',
            'examples' => ['اكتبلي في كومنت: إنت جربت ده قبل كده؟', 'إنت مع ولا ضد؟ اكتب رأيك', 'منشن حد محتاج يسمع ده'],
            'mix' => ['educational' => 30, 'trust' => 20, 'offer' => 10, 'personal' => 40],
            'manual' => ['اختم بسؤال سهل يتجاوب في كلمة أو اتنين (نعم/لا، اختيار بين حاجتين)',
                'موضوعات فيها رأي أو تجربة شخصية بتجيب كومنتات أكتر', 'رد على الكومنتات في أول ساعة من النشر'],
        ],
        'awareness' => [
            'label' => '📣 وصول ومشاهدات', 'kpi' => 'مشاهدة',
            'cta' => 'شيّر الفيديو لحد محتاجه',
            'examples' => ['شيّر الفيديو لحد محتاجه', 'احفظ الفيديو علشان ترجعله', 'ابعته لصاحبك اللي …'],
            'mix' => ['educational' => 40, 'trust' => 10, 'offer' => 10, 'personal' => 40],
            'manual' => ['أول 3 ثواني هي كل حاجة: سؤال أو جملة صادمة أو حركة', 'فيديو قصير (15–30 ثانية) وواضح من غير صوت (Captions)',
                'استخدم ترند أو صوت منتشر لو مناسب للمجال'],
        ],
    ];
}

/** أعمدة المحتوى */
function dse_content_pillars()
{
    return [
        'educational' => '📚 تعليمي / معلومة',
        'trust'       => '⭐ ثقة / نتايج / آراء عملاء',
        'offer'       => '🎯 عرض / بيع مباشر',
        'personal'    => '🙋 شخصي / كواليس / قصة',
    ];
}

function dse_content_statuses()
{
    return [
        'idea'      => ['💡 فكرة', 'default'],
        'script'    => ['✍️ السكربت جاهز', 'info'],
        'review'    => ['👀 مع العميل', 'warning'],
        'approved'  => ['✅ اتوافق', 'primary'],
        'filmed'    => ['🎬 اتصوّر', 'info'],
        'published' => ['🚀 نزل', 'success'],
    ];
}

/** مانوال السكربت: قواعد عامة + قواعد الهدف الشهري */
function dse_script_manual($goal)
{
    $g = dse_content_goals()[$goal] ?? null;
    return array_merge([
        'الهوك في أول 3 ثواني: سؤال، أو رقم، أو جملة عكس المتوقع — ممنوع "أهلًا بيكم النهارده هنتكلم عن"',
        'فكرة واحدة بس في الفيديو — لو فيه فكرتين اعملهم فيديوهين',
        'الريل من 30 لـ 60 ثانية (حوالي 80–150 كلمة) — اقرا السكربت بصوت عالي وقيس',
        'كلام العميل بلهجته وبطريقته — مش لغة إعلانات',
        'الـ CTA في الآخر لازم يخدم هدف الشهر' . ($g ? ' (' . $g['label'] . '): "' . $g['cta'] . '"' : ''),
        'لو العميل دكتور: ممنوع وعود بنتيجة مضمونة أو مقارنة بدكاترة تانيين أو أسعار مخفّضة — ضوابط النقابة',
    ], $g ? $g['manual'] : []);
}

// ---------------------------------------------------------------------------
// خدمات الباقة اللي مش بالعدد: إعلانات ممولة + برمجة (ويب سايت · أبلكيشن · أوتوميشن n8n)
// ---------------------------------------------------------------------------
function dse_services()
{
    return [
        'ads'        => ['label' => '📣 إعلانات ممولة', 'monthly' => true],   // ميزانية الإعلانات (للمنصة) + أتعاب الشركة — الاتنين بالجنيه
        'website'    => ['label' => '🌐 ويب سايت', 'monthly' => false],
        'app'        => ['label' => '📱 أبلكيشن', 'monthly' => false],
        'automation' => ['label' => '⚙️ أوتوميشن (n8n)', 'monthly' => false],
    ];
}

function dse_service_statuses()
{
    return [
        'pending'     => ['لسه مابدأش', 'default'],
        'in_progress' => ['شغالين', 'info'],
        'running'     => ['شغالة (الإعلانات)', 'primary'],
        'delivered'   => ['اتسلّم', 'success'],
        'stopped'     => ['اتوقف', 'danger'],
    ];
}

/** المنصات المتاحة للإعلانات */
function dse_ad_platforms()
{
    return ['facebook' => 'فيسبوك', 'instagram' => 'إنستجرام', 'tiktok' => 'تيك توك', 'google' => 'جوجل', 'youtube' => 'يوتيوب', 'snapchat' => 'سناب شات'];
}

/** اختيارات جاهزة للمنصات (select بدل checkboxes علشان CSS بتاع Perfex) */
function dse_ad_platform_sets()
{
    return [
        'facebook,instagram'                => 'فيسبوك + إنستجرام (Meta)',
        'facebook,instagram,tiktok'         => 'Meta + تيك توك',
        'tiktok'                            => 'تيك توك',
        'google,youtube'                    => 'جوجل + يوتيوب',
        'facebook,instagram,tiktok,google'  => 'كله (Meta + تيك توك + جوجل)',
        'snapchat'                          => 'سناب شات',
    ];
}

function dse_platforms_label($csv)
{
    $all = dse_ad_platforms();
    return implode(' + ', array_map(function ($k) use ($all) { return $all[$k] ?? $k; }, array_filter(explode(',', (string) $csv))));
}

// ---------------------------------------------------------------------------
// أسباب خسارة العملاء + هنعمل إيه علشان منخسرش غيرهم
// ---------------------------------------------------------------------------
function dse_churn_reasons()
{
    return [
        'price'      => ['💸 السعر غالي عليه', 'باقة أصغر أو تقسيط بدل ما يمشي · اعرض قيمة الشغل بالأرقام قبل التجديد'],
        'no_results' => ['📉 مش شايف نتيجة / مبيعات', 'هدف شهري برقم + تقرير نتيجة آخر كل شهر · CTA بيقفل بيع · راجع الإعلانات'],
        'quality'    => ['🎬 مش عاجبه المحتوى / الجودة', 'موافقة العميل على السكربت قبل التصوير · مراجعة جودة قبل النشر · اسأله عن مرجع بيحبه'],
        'delays'     => ['⏱ تأخير أو مشاكل تواصل', 'مواعيد تنزيل ثابتة · رد في نفس اليوم · مسؤول واحد للعميل'],
        'schedule'   => ['📅 مش فاضي ييجي يصوّر', 'سكربت + فويس بصوته ونعمل B-roll · تصوير شهر كامل في جلسة واحدة'],
        'competitor' => ['🏃 راح لوكالة تانية / فريلانسر', 'اعرف عرضهم بكام وفيه إيه · فرّق نفسك بالنتيجة مش بالسعر'],
        'inhouse'    => ['🙋 هيعمله بنفسه / عنده موظف', 'اعرض باقة إشراف أو تدريب بدل ما نخسره خالص'],
        'business'   => ['🏚 ظروف مالية / قفل أو وقف النشاط', 'خليك على تواصل — ابعتله بعد شهرين'],
        'pause'      => ['⏸ وقف مؤقت وهيرجع', 'حط ميعاد ترجعله فيه وتابع'],
        'other'      => ['❓ سبب تاني', 'اكتب السبب بالتفصيل علشان نتعلم منه'],
        'mistake'    => ['🧹 اتعملت بالغلط (مش خسارة)', ''],
    ];
}

/** select أسباب المشي (للفورمز) */
function dse_churn_select($name = 'reason', $with_mistake = true)
{
    $h = '<select name="' . $name . '" class="form-control input-sm" required><option value="">ليه؟ اختار السبب…</option>';
    foreach (dse_churn_reasons() as $k => $r) {
        if (!$with_mistake && $k === 'mistake') {
            continue;
        }
        $h .= '<option value="' . $k . '">' . html_escape($r[0]) . '</option>';
    }
    return $h . '</select>';
}



/** تخصص العميل — المعظم دكاترة + تخصصات تانية + أخرى (بيتكتب) */
function dse_specialties()
{
    return [
        'clinic'     => 'عيادات / مركز طبي (أكتر من تخصص)',
        'hospital'   => 'مستشفى',
        'dentist'    => 'دكتور أسنان',
        'gyn'        => 'دكتور نسا وتوليد',
        'derma'      => 'دكتور جلدية وتجميل',
        'plastic'    => 'دكتور جراحة تجميل',
        'pediatric'  => 'دكتور أطفال',
        'ortho'      => 'دكتور عظام',
        'physio'     => 'علاج طبيعي',
        'nutrition'  => 'دكتور تغذية / سمنة',
        'internal'   => 'دكتور باطنة',
        'cardio'     => 'دكتور قلب',
        'ent'        => 'دكتور أنف وأذن',
        'ophtha'     => 'دكتور رمد',
        'urology'    => 'دكتور مسالك',
        'neuro'      => 'دكتور مخ وأعصاب',
        'psych'      => 'دكتور نفسي',
        'ivf'        => 'دكتور حقن مجهري',
        'clothes'    => 'تاجر ملابس',
        'hair'       => 'Hair stylist',
        'makeup'     => 'Makeup artist',
        'other'      => 'أخرى',
    ];
}

function dse_specialty_label($key, $other = null)
{
    if (!$key) {
        return '';
    }
    if ($key === 'other') {
        return trim((string) $other) !== '' ? trim((string) $other) : 'أخرى';
    }
    return dse_specialties()[$key] ?? $key;
}


/** جوانب تقييم العميل للبوست */
function dse_rating_aspects($post_type = 'reel')
{
    if ($post_type === 'design') {
        return ['edit' => 'التصميم', 'content' => 'الفكرة والكلام'];
    }
    return ['shoot' => 'التصوير', 'edit' => 'المونتاج', 'content' => 'الفكرة والسكربت'];
}
