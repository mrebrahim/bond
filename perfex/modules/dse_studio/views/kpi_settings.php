<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php init_head(); ?>
<?php $defs = dse_kpi_roles(); $mets = dse_kpi_metrics(); $o = function ($k, $d = '') { $v = get_option($k); return html_escape($v === '' || $v === null ? $d : $v); }; ?>
<div id="wrapper"><div class="content">
  <?= form_open(admin_url('dse_studio/kpi_settings')); ?>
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
        <div class="form-group"><label>خطة اليوم لازم تتكتب قبل الساعة</label><input type="number" min="8" max="18" name="dse_kpi_morning_hour" value="<?= $o('dse_kpi_morning_hour', '12'); ?>" class="form-control"></div>
        <div class="form-group"><label>أيام الإجازة (0 الأحد · 5 الجمعة · 6 السبت)</label><input name="dse_kpi_weekend" value="<?= $o('dse_kpi_weekend', '5'); ?>" class="form-control" dir="ltr"></div>
        <div class="form-group"><label>مين يتابع العملاء اللي ماقيّموش (أرقام الموظفين)</label><input name="dse_kpi_rating_followup_ids" value="<?= $o('dse_kpi_rating_followup_ids'); ?>" class="form-control" dir="ltr"></div>
        <div class="form-group"><label>مين يوصله التقرير الأسبوعي (الأحد)</label><input name="dse_kpi_report_ids" value="<?= $o('dse_kpi_report_ids', '1'); ?>" class="form-control" dir="ltr"></div>
        <div class="form-group"><label>الموظف يشوف الـ KPI بتاعه؟</label>
          <select name="dse_kpi_staff_view" class="form-control"><option value="1" <?= get_option('dse_kpi_staff_view') === '1' ? 'selected' : ''; ?>>أيوه — كل واحد يشوف كارته بس</option><option value="0" <?= get_option('dse_kpi_staff_view') !== '1' ? 'selected' : ''; ?>>لأ — للأدمن بس</option></select></div>
        <div class="form-group"><label>لينك التقييم في رسالة "البوست نزل"</label>
          <select name="dse_kpi_internal_rating" class="form-control"><option value="1" <?= get_option('dse_kpi_internal_rating') !== '0' ? 'selected' : ''; ?>>من السيستم (بيتحسب للمصوّر والمونتير)</option><option value="0" <?= get_option('dse_kpi_internal_rating') === '0' ? 'selected' : ''; ?>>جوجل فورم القديم (مش بيتحسب)</option></select></div>
      </div></div>
    </div>

    <div class="col-md-7">
      <div class="panel_s"><div class="panel-body">
        <h4 class="tw-font-semibold" style="margin-top:0">⚖️ الأوزان لكل دور (المجموع 100%)</h4>
        <p class="text-muted small">0 = المؤشر مش داخل للدور ده. ✍️ = يدوي (تقييم مدير / HR بتعليق).</p>
        <?php foreach ($defs as $rk => $d) { $w = $weights[$rk]; ?>
          <details class="mbot10" <?= $rk === 'production' ? 'open' : ''; ?>><summary class="bold" style="cursor:pointer"><?= html_escape($d['label']); ?> <span class="text-muted small" data-sum="<?= $rk; ?>"></span></summary>
            <table class="table table-condensed" style="margin-top:6px"><tbody>
              <?php foreach ($mets as $mk => $m) { ?>
                <tr><td><?= $m[2] ? '✍️ ' : ''; ?><?= html_escape($m[0]); ?><div class="small text-muted"><?= html_escape(str_replace('{hour}', '12', $m[1])); ?></div></td>
                  <td style="width:90px"><input type="number" min="0" max="100" step="1" name="w[<?= $rk; ?>][<?= $mk; ?>]" value="<?= isset($w[$mk]) ? (float) $w[$mk] : 0; ?>" class="form-control input-sm" data-role="<?= $rk; ?>"></td></tr>
              <?php } ?>
            </tbody></table>
          </details>
        <?php } ?>
      </div></div>
    </div>
  </div>
  <button class="btn btn-primary">احفظ</button>
  <?= form_close(); ?>
</div></div>
<?php init_tail(); ?>
<script>
function dseSum(r) { var s = 0; document.querySelectorAll('[data-role="' + r + '"]').forEach(function (i) { s += parseFloat(i.value) || 0; });
  var el = document.querySelector('[data-sum="' + r + '"]'); el.textContent = '(' + s + '%)'; el.style.color = Math.abs(s - 100) < 0.6 ? '#16a34a' : '#dc2626'; }
<?php foreach (array_keys($defs) as $rk) { ?>dseSum('<?= $rk; ?>');<?php } ?>
document.querySelectorAll('[data-role]').forEach(function (i) { i.addEventListener('input', function () { dseSum(i.dataset.role); }); });
</script>
</body></html>
