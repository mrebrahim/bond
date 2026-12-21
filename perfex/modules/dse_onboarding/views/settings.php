<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php init_head(); ?>
<?php
$phases = dse_onb_phases();
$rl     = ['account' => 'متابعة العملاء', 'content' => 'المحتوى', 'team_lead' => 'تيم ليدر الميديا', 'production' => 'التصوير'];
?>
<div id="wrapper"><div class="content">
  <?= form_open(admin_url('dse_onboarding/settings')); ?>
  <div class="row">
    <div class="col-md-8">
      <div class="panel_s"><div class="panel-body">
        <h4 class="tw-font-semibold" style="margin-top:0">🧭 الخطوات والمسؤول عن كل واحدة</h4>
        <p class="text-muted small">"تلقائي" = الموظف اللي عليه الدور ده في بلاجين الـ KPI (لو مفيش ← اللي فتح الملف). الأيام = أيام شغل من ساعة ما المرحلة تنزل. التعديل بيمشي على الملفات الجديدة بس.</p>
        <?php $last = 0; foreach ($cfg as $k => $s) { if ($s['phase'] !== $last) { $last = $s['phase']; ?>
          <h5 style="margin:16px 0 6px;font-weight:700">المرحلة <?= $last; ?>: <?= $phases[$last] ?? ''; ?></h5>
        <?php } $auto = $roles[$s['role']] ?? null; ?>
          <div style="display:flex;gap:6px;align-items:center;margin-bottom:6px;flex-wrap:wrap">
            <input name="steps[<?= $k; ?>][title]" value="<?= html_escape($s['title']); ?>" class="form-control input-sm" style="flex:2;min-width:220px">
            <select name="steps[<?= $k; ?>][staff_id]" class="form-control input-sm" style="flex:1;min-width:170px">
              <option value="">تلقائي (<?= html_escape($rl[$s['role']] ?? $s['role']); ?>: <?= html_escape($auto ? $m->staff_name($auto) : 'اللي فتح الملف'); ?>)</option>
              <?php foreach ($staff as $st) { ?><option value="<?= (int) $st['staffid']; ?>" <?= (int) $s['staff_id'] === (int) $st['staffid'] ? 'selected' : ''; ?>><?= html_escape($st['firstname'] . ' ' . $st['lastname']); ?></option><?php } ?>
            </select>
            <input type="number" min="0" max="30" name="steps[<?= $k; ?>][days]" value="<?= (int) $s['days']; ?>" class="form-control input-sm" style="width:70px" title="أيام">
            <label class="small" style="margin:0"><input type="checkbox" name="steps[<?= $k; ?>][off]" value="1" <?= $s['off'] ? 'checked' : ''; ?>> مش محتاجينها</label>
          </div>
        <?php } ?>
      </div></div>
    </div>
    <div class="col-md-4">
      <div class="panel_s"><div class="panel-body">
        <h4 class="tw-font-semibold" style="margin-top:0">📋 فورم الدكاترة</h4>
        <div class="form-group"><label>لينك جوجل فورم</label><input name="dse_onb_form_url" value="<?= html_escape(get_option('dse_onb_form_url')); ?>" class="form-control" dir="ltr" placeholder="https://forms.gle/..."></div>
        <div class="form-group"><label>الرسالة اللي بتروح الجروب ({name} اسم الدكتور · {link} اللينك)</label>
          <textarea name="dse_onb_form_msg" rows="6" class="form-control"><?= html_escape(get_option('dse_onb_form_msg')); ?></textarea></div>
      </div></div>
      <div class="panel_s"><div class="panel-body">
        <h4 class="tw-font-semibold" style="margin-top:0">⚙️ عام</h4>
        <div class="form-group"><label>يتفتح ملف لوحده أول ما عميل جديد يدفع؟</label>
          <select name="dse_onb_auto_open" class="form-control">
            <option value="1" <?= get_option('dse_onb_auto_open') === '1' ? 'selected' : ''; ?>>أيوه (العملاء اللي اتسجلوا من <?= html_escape(substr((string) get_option('dse_onb_auto_since'), 0, 10)); ?>)</option>
            <option value="0" <?= get_option('dse_onb_auto_open') !== '1' ? 'selected' : ''; ?>>لأ — بالزرار بس</option>
          </select></div>
        <div class="form-group"><label>مين يوصله "ملف خلص" (أرقام الموظفين)</label><input name="dse_onb_done_notify_ids" value="<?= html_escape(get_option('dse_onb_done_notify_ids')); ?>" class="form-control" dir="ltr"></div>
        <button class="btn btn-primary btn-block">حفظ</button>
      </div></div>
    </div>
  </div>
  <?= form_close(); ?>
</div></div>
<?php init_tail(); ?>
</body></html>
