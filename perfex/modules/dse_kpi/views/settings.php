<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php init_head(); ?>
<?php $defs = dse_kpi_roles(); $mets = dse_kpi_metrics(); $o = function ($k, $d = '') { $v = get_option($k); return html_escape($v === '' || $v === null ? $d : $v); }; ?>
<div id="wrapper"><div class="content">
  <?= form_open(admin_url('dse_kpi/settings')); ?>
  <div class="row">
    <div class="col-md-5">
      <div class="panel_s"><div class="panel-body">
        <h4 class="tw-font-semibold" style="margin-top:0">👥 دور كل موظف</h4>
        <p class="text-muted small">الموظف اللي مالوش دور مش بيدخل في الـ KPI.</p>
        <?php foreach ($staff as $s) { $cur = $roles[(int) $s['staffid']] ?? ($roles[(string) $s['staffid']] ?? ''); ?>
          <div class="form-group" style="display:flex;gap:8px;align-items:center">
            <label style="flex:1;margin:0"><?= html_escape($s['firstname'] . ' ' . $s['lastname']); ?> <span class="text-muted small">#<?= (int) $s['staffid']; ?></span></label>
            <select name="role[<?= (int) $s['staffid']; ?>]" class="form-control input-sm" style="width:200px">
              <option value="">— مش داخل —</option>
              <?php foreach ($defs as $k => $d) { ?><option value="<?= $k; ?>" <?= $cur === $k ? 'selected' : ''; ?>><?= html_escape($d['label']); ?></option><?php } ?>
            </select>
          </div>
        <?php } ?>
      </div></div>

      <div class="panel_s"><div class="panel-body">
        <h4 class="tw-font-semibold" style="margin-top:0">⚙️ عام</h4>
        <div class="form-group"><label>الشرايح (بونص كامل، نص بونص، مفيش بونص) — تحت آخر رقم = قعدة متابعة</label><input name="dse_kpi_tiers" value="<?= $o('dse_kpi_tiers', '90,80,70'); ?>" class="form-control" dir="ltr"></div>
        <div class="form-group"><label>الشهر بيبدأ يوم (شهر المرتبات — 26 يعني من 26 لـ 25 · 1 = الشهر العادي)</label><input type="number" min="1" max="28" name="dse_kpi_month_start_day" value="<?= $o('dse_kpi_month_start_day', '26'); ?>" class="form-control"></div>
        <div class="form-group"><label>خطة اليوم لازم تتكتب قبل الساعة</label><input type="number" min="8" max="18" name="dse_kpi_morning_hour" value="<?= $o('dse_kpi_morning_hour', '11'); ?>" class="form-control"></div>
        <div class="form-group"><label>أيام الإجازة (0 الأحد · 5 الجمعة · 6 السبت)</label><input name="dse_kpi_weekend" value="<?= $o('dse_kpi_weekend', '5,6'); ?>" class="form-control" dir="ltr"></div>
        <div class="form-group"><label>المديرين: يشوفوا كل الموظفين ويسجّلوا تقييمات العملاء (أرقام الموظفين)</label><input name="dse_kpi_managers" value="<?= $o('dse_kpi_managers', '1,2,3,16'); ?>" class="form-control" dir="ltr"></div>
        <div class="form-group"><label>مين يوصله إيميل الصبح "اسأل العملاء عن الفيديوهات اللي نزلت امبارح" (أرقام الموظفين)</label><input name="dse_kpi_rating_ask_ids" value="<?= $o('dse_kpi_rating_ask_ids', '16'); ?>" class="form-control" dir="ltr"></div>
        <div class="form-group"><label>"مهامك النهارده" الساعة · وملخص "مين متأخر" لمين</label>
          <div style="display:flex;gap:6px"><input name="dse_kpi_todo_hour" value="<?= $o('dse_kpi_todo_hour', '9'); ?>" class="form-control" style="max-width:90px"><input name="dse_kpi_todo_manager_ids" value="<?= $o('dse_kpi_todo_manager_ids', '1'); ?>" class="form-control" dir="ltr"></div></div>
        <div class="form-group"><label>ساعات تذكير "زنّي على العملاء" (مفصولة بفاصلة)</label><input name="dse_kpi_rating_ask_hours" value="<?= $o('dse_kpi_rating_ask_hours', '9,14'); ?>" class="form-control" dir="ltr"></div>
        <div class="form-group"><label>لو فيديو عدّى عليه كام يوم من غير تقييم ← يتبعت لمين (الأيام · الأرقام)</label>
          <div style="display:flex;gap:6px"><input name="dse_kpi_rating_escalate_days" value="<?= $o('dse_kpi_rating_escalate_days', '5'); ?>" class="form-control" style="max-width:90px"><input name="dse_kpi_rating_escalate_ids" value="<?= $o('dse_kpi_rating_escalate_ids', '1'); ?>" class="form-control" dir="ltr"></div></div>
        <div class="form-group"><label>مين يوصله تذكير "التقييم اليدوي" قبل ما الشهر يتقفل</label><input name="dse_kpi_manual_reminder_ids" value="<?= $o('dse_kpi_manual_reminder_ids', '1,2,3'); ?>" class="form-control" dir="ltr"></div>
        <div class="form-group"><label>التذكير قبل نهاية الشهر بكام يوم (0 = آخر يوم)</label><input name="dse_kpi_manual_reminder_days" value="<?= $o('dse_kpi_manual_reminder_days', '3,0'); ?>" class="form-control" dir="ltr"></div>
        <div class="form-group"><label>مين يوصله لوحة كل الموظفين كل أحد (وكل موظف بيوصله الكارت بتاعه)</label><input name="dse_kpi_report_ids" value="<?= $o('dse_kpi_report_ids', '1'); ?>" class="form-control" dir="ltr"></div>
        <div class="form-group"><label>الموظف يشوف الـ KPI بتاعه؟</label>
          <select name="dse_kpi_staff_view" class="form-control"><option value="1" <?= get_option('dse_kpi_staff_view') === '1' ? 'selected' : ''; ?>>أيوه — كل واحد يشوف كارته بس</option><option value="0" <?= get_option('dse_kpi_staff_view') !== '1' ? 'selected' : ''; ?>>لأ — للأدمن بس</option></select></div>
      </div></div>
    </div>

    <div class="col-md-7">
      <div class="panel_s"><div class="panel-body">
        <h4 class="tw-font-semibold" style="margin-top:0">⚖️ الأوزان لكل دور (المجموع 100%)</h4>
        <p class="text-muted small">كل دور قدامه مؤشراته ووزن كل واحد (المجموع لازم 100%). ✍️ = يدوي (تقييم مدير / HR بتعليق). عايز تضيف مؤشر لدور؟ افتح "مؤشرات تانية" وحطله وزن.</p>
        <?php foreach ($defs as $rk => $d) { $w = $weights[$rk]; ?>
          <details class="mbot10" <?= $rk === 'production' ? 'open' : ''; ?>><summary class="bold" style="cursor:pointer"><?= html_escape($d['label']); ?> <span class="text-muted small" data-sum="<?= $rk; ?>"></span></summary>
            <?php $row = function ($mk, $m, $val) use ($rk) { ?>
                <tr><td><?= $m[2] ? '✍️ ' : ''; ?><?= html_escape($m[0]); ?><div class="small text-muted"><?= html_escape(str_replace('{hour}', (string) (get_option('dse_kpi_morning_hour') ?: 11), $m[1])); ?></div></td>
                  <td style="width:90px"><input type="number" min="0" max="100" step="1" name="w[<?= $rk; ?>][<?= $mk; ?>]" value="<?= $val; ?>" class="form-control input-sm" data-role="<?= $rk; ?>"></td></tr>
            <?php }; ?>
            <table class="table table-condensed" style="margin-top:6px"><tbody>
              <?php foreach ($mets as $mk => $m) { if (!empty($w[$mk])) { $row($mk, $m, (float) $w[$mk]); } } ?>
            </tbody></table>
            <details class="mbot10"><summary class="small text-muted" style="cursor:pointer">➕ مؤشرات تانية ممكن تضيفها للدور ده (وزنها دلوقتي 0 = مش داخلة)</summary>
              <table class="table table-condensed"><tbody>
                <?php foreach ($mets as $mk => $m) { if (empty($w[$mk])) { $row($mk, $m, 0); } } ?>
              </tbody></table>
            </details>
          </details>
        <?php } ?>
      </div></div>
    </div>
  </div>
  <button class="btn btn-primary">احفظ</button>
  <?= form_close(); ?>

  <?php $lg = json_decode((string) get_option('dse_kpi_report_log'), true); ?>
  <div class="panel_s mtop20" id="emails"><div class="panel-body">
    <h4 class="tw-font-semibold" style="margin-top:0">📧 الإيميلات</h4>
    <ul class="small" style="padding-inline-start:18px">
      <li><b>📋 مهامك النهارده:</b> كل يوم شغل الساعة <?= (int) (get_option('dse_kpi_todo_hour') ?: 9); ?> ← كل موظف عليه حاجة متأخرة بتنقّص الـ KPI (تاسكات · خطة اليوم · خطط العملاء · سكربتات · بوستات النهارده · تقييمات العملاء · تنبيهات · متابعة العملاء · متأخرات التيم) — وملخص "مين متأخر" لـ <?= html_escape(get_option('dse_kpi_todo_manager_ids') ?: '1'); ?>.</li>
      <li><b>كارت كل موظف:</b> كل <b>أحد</b> من الساعة 9 الصبح ← لإيميل الموظف في Perfex (الموظفين اللي ليهم دور فوق).</li>
      <li><b>لوحة كل الموظفين:</b> نفس الميعاد ← للأرقام اللي في "مين يوصله لوحة كل الموظفين".</li>
      <li><b>تذكير التقييم اليدوي:</b> قبل نهاية الشهر بـ 3 أيام وآخر يوم الساعة 9 ← لمين في "تذكير التقييم اليدوي" (لو فيه حد لسه متقيّمش).</li>
      <li><b>النتيجة النهائية:</b> أول ما الشهر يتقفل (يوم 26 الصبح) ← كل موظف نتيجته النهائية، والمديرين لوحة الكل.</li>
      <li><b>"اسأل العملاء":</b> كل يوم شغل الساعة 9 ← لـ "مين يوصله إيميل الصبح" (لو فيه فيديوهات مستنية).</li>
      <li>الإيميلات بتتبعت من الـ cron بتاع Perfex وبإعدادات الإيميل (SMTP) اللي في Setup ← Settings ← Email.</li>
    </ul>
    <?php if ($lg) { ?>
      <div class="small" style="background:#f8fafc;border-radius:8px;padding:10px">
        <b>آخر إرسال<?= !empty($lg['test']) ? ' (تجربة)' : ''; ?>:</b> <?= date('d/m/Y H:i', strtotime($lg['at'])); ?>
        <?php if (!empty($lg['error'])) { ?><div class="text-danger">⛔ <?= html_escape($lg['error']); ?></div><?php } ?>
        <?php if ($lg['sent']) { ?><div class="text-success">✅ اتبعت لـ: <?= html_escape(implode(' · ', $lg['sent'])); ?></div><?php } ?>
        <?php foreach ($lg['failed'] as $n => $why) { ?><div class="text-danger">❌ <?= html_escape($n); ?>: <?= html_escape($why); ?></div><?php } ?>
        <?php foreach ($lg['skipped'] as $n => $why) { ?><div class="text-warning">⚠️ <?= html_escape($n); ?>: <?= html_escape($why); ?></div><?php } ?>
      </div>
    <?php } else { ?><p class="small text-muted">لسه مفيش إيميلات اتبعتت.</p><?php } ?>
    <?php $tl = json_decode((string) get_option('dse_kpi_todo_log'), true); ?>
    <?php if ($tl) { ?>
      <div class="small mtop10" style="background:#f8fafc;border-radius:8px;padding:10px"><b>آخر "مهام النهارده":</b> <?= date('d/m/Y H:i', strtotime($tl['at'])); ?>
        <?php if ($tl['sent']) { ?><div class="text-success">✅ اتبعت لـ: <?= html_escape(implode(' · ', $tl['sent'])); ?></div><?php } ?>
        <?php if ($tl['clear']) { ?><div class="text-muted">👍 مفيش حاجة متأخرة على: <?= html_escape(implode(' · ', $tl['clear'])); ?></div><?php } ?>
        <?php foreach ($tl['failed'] as $n => $why) { ?><div class="text-danger">❌ <?= html_escape($n); ?>: <?= html_escape($why); ?></div><?php } ?>
      </div>
    <?php } ?>
    <div class="mtop10">
      <?= form_open(admin_url('dse_kpi/todo_now'), ['class' => 'inline-block']); ?><input type="hidden" name="test" value="1"><button class="btn btn-default btn-sm">📋 ابعتلي مهامي أنا تجربة</button><?= form_close(); ?>
      <?= form_open(admin_url('dse_kpi/todo_now'), ['class' => 'inline-block', 'onsubmit' => "return confirm('تبعت \"مهام النهارده\" لكل الموظفين دلوقتي؟')"]); ?><button class="btn btn-warning btn-sm">📋 ابعت مهام النهارده للكل دلوقتي</button><?= form_close(); ?>
      <?= form_open(admin_url('dse_kpi/send_now'), ['class' => 'inline-block']); ?><input type="hidden" name="test" value="1"><button class="btn btn-default btn-sm">✉️ ابعتلي أنا تجربة</button><?= form_close(); ?>
      <?= form_open(admin_url('dse_kpi/send_now'), ['class' => 'inline-block', 'onsubmit' => "return confirm('تبعت كارت الـ KPI لكل الموظفين دلوقتي؟')"]); ?><button class="btn btn-primary btn-sm">📧 ابعت الكروت لكل الموظفين دلوقتي</button><?= form_close(); ?>
    </div>
  </div></div>
</div></div>
<?php init_tail(); ?>
<script>
function dseSum(r) { var s = 0; document.querySelectorAll('[data-role="' + r + '"]').forEach(function (i) { s += parseFloat(i.value) || 0; });
  var el = document.querySelector('[data-sum="' + r + '"]'); el.textContent = '(' + s + '%)'; el.style.color = Math.abs(s - 100) < 0.6 ? '#16a34a' : '#dc2626'; }
<?php foreach (array_keys($defs) as $rk) { ?>dseSum('<?= $rk; ?>');<?php } ?>
document.querySelectorAll('[data-role]').forEach(function (i) { i.addEventListener('input', function () { dseSum(i.dataset.role); }); });
</script>
</body></html>
