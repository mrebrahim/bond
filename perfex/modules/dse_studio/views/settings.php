<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php init_head(); ?>
<?php $o = function ($k) { return html_escape((string) get_option($k)); }; ?>
<div id="wrapper">
  <div class="content">
    <div class="row">
      <div class="col-md-7">
        <div class="panel_s"><div class="panel-body">
          <h4 class="tw-font-semibold">⚙️ إعدادات الاستوديو والواتساب</h4>
          <?= form_open(admin_url('dse_studio/settings')); ?>
            <h5 class="bold mtop20">الواتساب (Evolution API)</h5>
            <div class="form-group">
              <label>إرسال الرسايل للعملاء</label>
              <select name="dse_wa_enabled" class="form-control">
                <option value="1" <?= get_option('dse_wa_enabled') === '1' ? 'selected' : ''; ?>>✅ شغال</option>
                <option value="0" <?= get_option('dse_wa_enabled') !== '1' ? 'selected' : ''; ?>>⛔ مقفول (الرسايل بتتجمع ومبتتبعتش)</option>
              </select>
            </div>
            <?php if ($state !== null) { ?><p>حالة الرقم: <b><?= html_escape($state); ?></b> <?= $state === 'open' ? '✅' : '⚠️'; ?></p><?php } ?>
            <div class="form-group"><label>Evolution URL</label><input name="dse_evo_url" value="<?= $o('dse_evo_url'); ?>" class="form-control" dir="ltr"></div>
            <div class="form-group"><label>API key <?= get_option('dse_evo_key') ? '(متسجل — سيبه فاضي علشان يفضل زي ما هو)' : ''; ?></label><input type="password" name="dse_evo_key" class="form-control" dir="ltr" autocomplete="new-password"></div>
            <div class="form-group"><label>اسم الـ instance</label><input name="dse_evo_instance" value="<?= $o('dse_evo_instance'); ?>" class="form-control" dir="ltr"></div>
            <div class="form-group"><label>أقصى رسايل أوتوماتيك لنفس العميل في اليوم</label><input type="number" name="dse_wa_daily_cap" value="<?= $o('dse_wa_daily_cap'); ?>" class="form-control"></div>
            <div class="form-group"><label>لو الواتساب وقف ورجع: أقل وقت بين كل رسالة والتانية (دقايق)</label><input type="number" min="5" name="dse_wa_gap_minutes" value="<?= $o('dse_wa_gap_minutes') !== '' ? $o('dse_wa_gap_minutes') : 30; ?>" class="form-control"></div>
            <div class="form-group"><label>مين يوصله تنبيه "الواتساب وقف" (أرقام الموظفين — فاضي = كل الأدمنز)</label><input name="dse_wa_alert_staff_ids" value="<?= $o('dse_wa_alert_staff_ids'); ?>" class="form-control" dir="ltr"></div>
            <div class="form-group"><label>أرقام الفريق اللي بتتضاف لأي جروب عميل (مفصولة بفاصلة)</label><input name="dse_wa_team_numbers" value="<?= $o('dse_wa_team_numbers'); ?>" class="form-control" dir="ltr"></div>
            <div class="form-group"><label>لينك التقييم في رسالة "البوست نزل"</label>
              <select name="dse_kpi_internal_rating" class="form-control"><option value="1" <?= get_option('dse_kpi_internal_rating') !== '0' ? 'selected' : ''; ?>>من السيستم — نجوم للتصوير والمونتاج والفكرة (بلاجين الـ KPI بتحسبه)</option><option value="0" <?= get_option('dse_kpi_internal_rating') === '0' ? 'selected' : ''; ?>>جوجل فورم (اللي تحت)</option></select></div>
            <div class="form-group"><label>جوجل فورم ({client_code} و {post_id} بيتبدلوا)</label><input name="dse_feedback_url" value="<?= $o('dse_feedback_url'); ?>" class="form-control" dir="ltr"></div>
            <div class="form-group"><label>مين يتابع العملاء اللي ماقيّموش بعد 3 أيام (أرقام الموظفين)</label><input name="dse_kpi_rating_followup_ids" value="<?= $o('dse_kpi_rating_followup_ids'); ?>" class="form-control" dir="ltr"></div>
            <div class="form-group"><label>نص قواعد التعامل</label><textarea name="dse_rules_text" rows="8" class="form-control"><?= $o('dse_rules_text'); ?></textarea></div>

            <h5 class="bold mtop20">الحجز والخصم</h5>
            <div class="row">
              <div class="col-xs-6 form-group"><label>دقايق لكل ريل</label><input type="number" name="dse_minutes_per_reel" value="<?= $o('dse_minutes_per_reel'); ?>" class="form-control"></div>
              <div class="col-xs-6 form-group"><label>دقايق لكل حلقة بودكاست (أقصى 120)</label><input type="number" min="15" max="120" name="dse_minutes_per_podcast" value="<?= $o('dse_minutes_per_podcast') !== '' ? $o('dse_minutes_per_podcast') : 120; ?>" class="form-control"></div>
              <div class="col-xs-6 form-group"><label>ريلز لكل لبس</label><input type="number" name="dse_reels_per_outfit" value="<?= $o('dse_reels_per_outfit'); ?>" class="form-control"></div>
              <div class="col-xs-6 form-group"><label>الإلغاء المتأخر (ساعات قبل الميعاد)</label><input type="number" name="dse_late_cancel_hours" value="<?= $o('dse_late_cancel_hours'); ?>" class="form-control"></div>
              <div class="col-xs-6 form-group"><label>خصم الغياب / الإلغاء المتأخر (وحدات)</label><input type="number" step="0.5" name="dse_penalty_units" value="<?= $o('dse_penalty_units'); ?>" class="form-control"></div>
            </div>

            <h5 class="bold mtop20">الدفع</h5>
            <div class="row">
              <div class="col-xs-6 form-group"><label>فترة السماح بعد نهاية الباقة لو فيها رصيد (أيام)</label><input type="number" min="0" max="90" name="dse_grace_days" value="<?= $o('dse_grace_days') !== '' ? $o('dse_grace_days') : 15; ?>" class="form-control"></div>
              <div class="col-xs-6 form-group"><label>الباقة بتتفعل لما يدفع (%)</label><input type="number" min="1" max="100" name="dse_activation_paid_pct" value="<?= $o('dse_activation_paid_pct') ?: 50; ?>" class="form-control"></div>
              <div class="col-xs-6 form-group"><label>مين يوصله تنبيه "لازم يدفع الباقي"</label><input name="dse_payment_notify_staff_ids" value="<?= $o('dse_payment_notify_staff_ids'); ?>" class="form-control" dir="ltr"></div>
            </div>
            <p class="small text-muted">لو العميل دافع جزء (50% مثلًا) والشغل اللي نزل أو اتصوّر وصل لنفس النسبة من الباقة ← تنبيه في الجرس + إيميل.</p>

            <h5 class="bold mtop20">💵 متابعة التحصيل (إيميل + جرس + واتساب)</h5>
            <div class="row">
              <div class="col-xs-6 col-sm-3 form-group"><label>شغالة؟</label><select name="dse_collect_enabled" class="form-control"><option value="1" <?= $o('dse_collect_enabled') !== '0' ? 'selected' : ''; ?>>أيوه</option><option value="0" <?= $o('dse_collect_enabled') === '0' ? 'selected' : ''; ?>>لأ</option></select></div>
              <div class="col-xs-6 col-sm-3 form-group"><label>مين يوصله (أرقام الموظفين)</label><input name="dse_collect_staff_ids" value="<?= $o('dse_collect_staff_ids'); ?>" class="form-control" dir="ltr" placeholder="فاضي = متابعة العملاء في الـ KPI"></div>
              <div class="col-xs-12 col-sm-6 form-group"><label>واتساب (أرقام، بفاصلة)</label><input name="dse_collect_wa_numbers" value="<?= $o('dse_collect_wa_numbers'); ?>" class="form-control" dir="ltr" placeholder="201280738413"></div>
              <div class="col-xs-6 col-sm-3 form-group"><label>يسيب كام يوم شغل ويفكّر تاني</label><input type="number" min="0" max="10" name="dse_collect_gap_days" value="<?= $o('dse_collect_gap_days') !== '' ? $o('dse_collect_gap_days') : 2; ?>" class="form-control"></div>
              <div class="col-xs-6 col-sm-3 form-group"><label>يبدأ قبل الاستحقاق بكام يوم</label><input type="number" min="0" max="14" name="dse_collect_before_days" value="<?= $o('dse_collect_before_days') !== '' ? $o('dse_collect_before_days') : 2; ?>" class="form-control"></div>
              <div class="col-xs-6 col-sm-3 form-group"><label>ساعات الإرسال (القاهرة)</label><input name="dse_collect_hours" value="<?= $o('dse_collect_hours') ?: '9-17'; ?>" class="form-control" dir="ltr"></div>
              <div class="col-xs-6 col-sm-3 form-group"><label>أقصى مد للعميل (أيام)</label><input type="number" min="1" max="30" name="dse_collect_max_snooze" value="<?= $o('dse_collect_max_snooze') ?: 7; ?>" class="form-control"></div>
            </div>
            <p class="small text-muted">الجمعة والسبت أجازة (من إعداد الأجازة في الـ KPI). الواتساب بيتبعت من رقم السيستم لرقم الموظف نفسه.</p>

            <h5 class="bold mtop20">🔄 التجديد التلقائي</h5>
            <div class="row">
              <div class="col-xs-6 col-sm-3 form-group"><label>شغال؟</label><select name="dse_autorenew_enabled" class="form-control"><option value="1" <?= $o('dse_autorenew_enabled') !== '0' ? 'selected' : ''; ?>>أيوه</option><option value="0" <?= $o('dse_autorenew_enabled') === '0' ? 'selected' : ''; ?>>لأ</option></select></div>
              <div class="col-xs-6 col-sm-3 form-group"><label>يتجدد قبل النهاية بكام يوم</label><input type="number" min="0" max="14" name="dse_autorenew_before_days" value="<?= $o('dse_autorenew_before_days') !== '' ? $o('dse_autorenew_before_days') : 0; ?>" class="form-control"></div>
              <div class="col-xs-6 col-sm-3 form-group"><label>الفاتورة بالإيميل للعميل</label><select name="dse_autorenew_email" class="form-control"><option value="1" <?= $o('dse_autorenew_email') !== '0' ? 'selected' : ''; ?>>أيوه</option><option value="0" <?= $o('dse_autorenew_email') === '0' ? 'selected' : ''; ?>>لأ</option></select></div>
              <div class="col-xs-6 col-sm-3 form-group"><label>رسالة لجروب الواتساب</label><select name="dse_autorenew_wa" class="form-control"><option value="1" <?= $o('dse_autorenew_wa') !== '0' ? 'selected' : ''; ?>>أيوه</option><option value="0" <?= $o('dse_autorenew_wa') === '0' ? 'selected' : ''; ?>>لأ</option></select></div>
            </div>
            <p class="small text-muted">آخر يوم في الباقة: باقة جديدة بنفس الرصيد والسعر (بتبدأ اليوم اللي بعدها) + فاتورة استحقاقها أول يوم فيها، بتتبعت للعميل وتنزل في متابعة التحصيل. الباقة الجديدة بتتفعل لما الدفعة تتسجل. مبيجددش للي عليه "مش هيجدد" في صفحة التجديد. لو العميل مش هيكمل: الغي الباقة الجديدة والفاتورة بتتلغي معاها.</p>

            <h5 class="bold mtop20">🆘 إنقاذ ميعاد الريل</h5>
            <div class="row">
              <div class="col-xs-6 col-sm-3 form-group"><label>🚨 طوارئ في الشهر (لكل عميل)</label><input type="number" min="0" max="31" name="dse_emergency_month_max" value="<?= $o('dse_emergency_month_max') !== '' ? $o('dse_emergency_month_max') : 4; ?>" class="form-control"></div>
              <div class="col-xs-6 col-sm-3 form-group"><label>🚨 طوارئ في الأسبوع</label><input type="number" min="0" max="7" name="dse_emergency_week_max" value="<?= $o('dse_emergency_week_max') !== '' ? $o('dse_emergency_week_max') : 1; ?>" class="form-control"></div>
              <div class="col-xs-6 col-sm-3 form-group"><label>يبدأ قبل الميعاد بكام يوم</label><input type="number" min="1" max="7" name="dse_rescue_days" value="<?= $o('dse_rescue_days') ?: 3; ?>" class="form-control"></div>
              <div class="col-xs-6 col-sm-3 form-group"><label>مين بيزن على العميل</label><input name="dse_rescue_chase_ids" value="<?= $o('dse_rescue_chase_ids'); ?>" class="form-control" dir="ltr" placeholder="فاضي = متابعة العملاء في الـ KPI"></div>
            </div>

            <h5 class="bold mtop20">تنبيهات التصوير والمحتوى والباقات (جرس + إيميل)</h5>
            <div class="row">
              <div class="col-xs-12 form-group"><label>مين يوصله: "محتاج ييجي يصوّر" · "مابيصوّرش" · "باقة هتخلص / خلصت"</label><input name="dse_content_notify_staff_ids" value="<?= $o('dse_content_notify_staff_ids') !== '' ? $o('dse_content_notify_staff_ids') : '1,5,6'; ?>" class="form-control" dir="ltr"></div>
              <div class="col-xs-4 form-group"><label>بقاله كام يوم مصوّرش ← تنبيه</label><input type="number" min="1" name="dse_film_gap_days" value="<?= $o('dse_film_gap_days') !== '' ? $o('dse_film_gap_days') : 7; ?>" class="form-control"></div>
              <div class="col-xs-4 form-group"><label>معدل النشر الافتراضي (ريل / أسبوع)</label><input type="number" min="0.5" step="0.5" name="dse_default_posts_per_week" value="<?= $o('dse_default_posts_per_week') !== '' ? $o('dse_default_posts_per_week') : 2; ?>" class="form-control"></div>
              <div class="col-xs-4 form-group"><label>تنبيه الباقة قبل نهايتها بـ (أيام)</label><input type="number" min="1" name="dse_renewal_days_before" value="<?= $o('dse_renewal_days_before') !== '' ? $o('dse_renewal_days_before') : 7; ?>" class="form-control"></div>
              <div class="col-xs-6 form-group"><label>"مابيصوّرش خالص" بعد كام يوم</label><input type="number" name="dse_inactive_days" value="<?= $o('dse_inactive_days'); ?>" class="form-control"></div>
              <div class="col-xs-12"><h5 class="bold mtop10">📝 الخطط الشهرية</h5></div>
              <div class="col-xs-6 form-group"><label>مين بيعمل الخطط (لو دور "محتوى" متحدد في الـ KPI بيتاخد منه)</label><input name="dse_plan_staff_ids" value="<?= $o('dse_plan_staff_ids') !== '' ? $o('dse_plan_staff_ids') : '15'; ?>" class="form-control" dir="ltr"></div>
              <div class="col-xs-6 form-group"><label>مين يراجع ويوافق على الخطة</label><input name="dse_plan_reviewer_ids" value="<?= $o('dse_plan_reviewer_ids') !== '' ? $o('dse_plan_reviewer_ids') : '1,2,7'; ?>" class="form-control" dir="ltr"></div>
              <div class="col-xs-6 form-group"><label>عميل جديد / جدد ← الخطة بعد كام يوم شغل</label><input type="number" min="1" max="15" name="dse_plan_days" value="<?= $o('dse_plan_days') !== '' ? $o('dse_plan_days') : 3; ?>" class="form-control"></div>
              <div class="col-xs-6 form-group"><label>يوم كام في الشهر يتطلب خطة الشهر الجاي (ميعادها آخر يوم شغل)</label><input type="number" min="1" max="28" name="dse_plan_monthly_day" value="<?= $o('dse_plan_monthly_day') !== '' ? $o('dse_plan_monthly_day') : 20; ?>" class="form-control"></div>
              <div class="col-xs-6 form-group"><label>باقي التنبيهات (مفيش جروب…) — أرقام الموظفين</label><input name="dse_notify_staff_ids" value="<?= $o('dse_notify_staff_ids'); ?>" class="form-control" dir="ltr"></div>
            </div>
            <p class="small text-muted">"محتاج ييجي يصوّر" = الريلز اللي اتصوّرت ومنزلتش خلصت أو متكفيش أسبوع نشر، أو بقاله الأيام دي مصوّرش — وعنده رصيد ومفيش ميعاد محجوز. مرة في الأسبوع لكل عميل.</p>
            <p class="small text-muted">أرقام الموظفين: <?php foreach ($staff as $s) { echo (int) $s['staffid'] . '=' . html_escape($s['firstname']) . ' · '; } ?></p>
            <button class="btn btn-primary">احفظ</button>
          <?= form_close(); ?>
        </div></div>
      </div>

      <div class="col-md-5">
        <div class="panel_s"><div class="panel-body">
          <h5 class="bold">الاستوديوهات</h5>
          <?php foreach ($studios as $s) { ?>
            <?= form_open(admin_url('dse_studio/studio/toggle/' . $s['id']), ['class' => 'mbot5']); ?>
              <?= html_escape($s['name']); ?> <?= $s['active'] ? '' : '<span class="text-muted">(مقفول)</span>'; ?>
              <button class="btn btn-link btn-xs"><?= $s['active'] ? 'اقفله' : 'افتحه'; ?></button>
            <?= form_close(); ?>
          <?php } ?>
          <?= form_open(admin_url('dse_studio/studio/add'), ['class' => 'form-inline mtop10']); ?>
            <input name="name" class="form-control input-sm" placeholder="اسم الاستوديو" required>
            <button class="btn btn-default btn-sm">ضيف</button>
          <?= form_close(); ?>
        </div></div>
        <div class="panel_s"><div class="panel-body">
          <h5 class="bold">جرّب الواتساب</h5>
          <?= form_open(admin_url('dse_studio/test_wa'), ['class' => 'form-inline']); ?>
            <input name="to" class="form-control input-sm" dir="ltr" placeholder="01xxxxxxxxx" required>
            <button class="btn btn-default btn-sm">ابعت رسالة تجربة</button>
          <?= form_close(); ?>
          <p class="small text-muted mtop5">بتتبعت على طول (حتى لو الإرسال مقفول) — علشان تتأكد إن الربط مع Evolution شغال.</p>
        </div></div>
        <div class="panel_s"><div class="panel-body small">
          <b>مهم:</b> الرسايل والتنبيهات بتشتغل مع الـ cron بتاع Perfex — اتأكد إنه متظبط على السيرفر (Setup → Settings → Cron Job)، وإن التوقيت Africa/Cairo.
        </div></div>
      </div>
    </div>
  </div>
</div>
<?php init_tail(); ?>
</body></html>
