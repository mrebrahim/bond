<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php init_head(); ?>
<?php
$phases = dse_onb_phases();
$by     = [];
foreach ($steps as $s) {
    $by[(int) $s['phase']][] = $s;
}
$today  = date('Y-m-d');
$me     = (int) get_staff_user_id();
$fst    = ['open' => ['مفتوح', 'info'], 'done' => ['✅ خلص', 'success'], 'cancelled' => ['اتلغى', 'default']];
$day    = function ($d) { return $d ? date('d/m', strtotime($d)) : ''; };
?>
<style>
  .onb-phase{border:1px solid #e5e7eb;border-radius:12px;margin-bottom:14px;overflow:hidden}
  .onb-phase-h{padding:10px 14px;font-weight:700;display:flex;justify-content:space-between;align-items:center;background:#f8fafc}
  .onb-phase.is-now{border-color:#3b82f6;box-shadow:0 0 0 2px #dbeafe}
  .onb-phase.is-now .onb-phase-h{background:#eff6ff}
  .onb-phase.is-wait{opacity:.6}
  .onb-step{padding:12px 14px;border-top:1px solid #f1f5f9;display:flex;gap:12px;align-items:flex-start}
  .onb-ico{font-size:20px;line-height:1;width:26px;text-align:center}
  .onb-body{flex:1;min-width:0}
  .onb-how{color:#64748b;font-size:12.5px;margin:3px 0 6px}
  .onb-meta{font-size:12px;color:#475569}
  .onb-late{color:#dc2626;font-weight:700}
  .onb-actions{display:flex;flex-wrap:wrap;gap:6px;margin-top:8px}
  .onb-actions form{display:inline-flex;gap:4px;margin:0}
  .onb-bar{height:10px;background:#e5e7eb;border-radius:6px;overflow:hidden}
  .onb-bar>div{height:100%;background:#22c55e}
</style>
<div id="wrapper"><div class="content">
  <div class="row"><div class="col-md-10 col-md-offset-1">
    <div class="panel_s"><div class="panel-body">
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
        <div>
          <h4 style="margin:0" class="tw-font-semibold">📂 ملف <?= html_escape($f['company']); ?>
            <span class="label label-<?= $fst[$f['status']][1]; ?>"><?= $fst[$f['status']][0]; ?></span></h4>
          <small class="text-muted">اتفتح <?= date('d/m/Y', strtotime($f['opened_at'])); ?>
            <?= $f['source'] === 'payment' ? '· لوحده مع أول دفعة' : '· بإيد ' . html_escape($m->staff_name($f['opened_by'])); ?>
            <?= $f['note'] ? '· ' . html_escape($f['note']) : ''; ?></small>
        </div>
        <div>
          <a class="btn btn-default btn-sm" href="<?= admin_url('clients/client/' . (int) $f['clientid']); ?>">👤 العميل في Perfex</a>
          <?php if (defined('DSE_STUDIO_MODULE_NAME')) { ?><a class="btn btn-default btn-sm" href="<?= admin_url('dse_studio/client/' . (int) $f['clientid']); ?>">🎬 الاستوديو والباقات</a><?php } ?>
          <a class="btn btn-default btn-sm" href="<?= admin_url('dse_onboarding'); ?>">كل الملفات</a>
        </div>
      </div>
      <div style="margin-top:12px;display:flex;align-items:center;gap:10px">
        <div class="onb-bar" style="flex:1"><div style="width:<?= (int) $progress['pct']; ?>%"></div></div>
        <b><?= (int) $progress['done']; ?>/<?= (int) $progress['total']; ?></b>
        <?php if ($progress['late']) { ?><span class="label label-danger"><?= (int) $progress['late']; ?> متأخر</span><?php } ?>
      </div>
    </div></div>

    <?php foreach ($phases as $pn => $pname) {
        if (empty($by[$pn])) { continue; }
        $list  = $by[$pn];
        $done  = count(array_filter($list, function ($s) { return in_array($s['status'], ['done', 'skipped'], true); }));
        $wait  = count(array_filter($list, function ($s) { return $s['status'] === 'waiting'; })) === count($list);
        $now   = $f['status'] === 'open' && (int) $f['phase'] === $pn;
    ?>
      <div class="onb-phase <?= $now ? 'is-now' : ($wait ? 'is-wait' : ''); ?>">
        <div class="onb-phase-h">
          <span>المرحلة <?= $pn; ?>: <?= $pname; ?></span>
          <span class="small"><?= $wait ? '⏳ بتنزل لما اللي قبلها تخلص' : $done . '/' . count($list); ?><?= $now ? ' · <span class="label label-primary">شغالين فيها دلوقتي</span>' : ''; ?></span>
        </div>
        <?php foreach ($list as $s) {
            $c     = $cfg[$s['step_key']] ?? ['how' => '', 'link' => ''];
            $late  = $s['status'] === 'open' && $s['due_date'] && $s['due_date'] < $today;
            $ico   = ['done' => '✅', 'skipped' => '➖', 'open' => $late ? '⏰' : '🔵', 'waiting' => '⚪'][$s['status']];
            $mine  = (int) $s['staff_id'] === $me;
            $tick  = $f['status'] === 'open' && $s['status'] === 'open' && ($can_edit || $mine);
            $link  = !empty($c['link']) ? admin_url(str_replace('{id}', (int) $f['clientid'], $c['link'])) : '';
        ?>
          <div class="onb-step" id="step-<?= (int) $s['id']; ?>">
            <div class="onb-ico"><?= $ico; ?></div>
            <div class="onb-body">
              <b><?= html_escape($s['title']); ?></b>
              <?php if ($s['status'] !== 'waiting') { ?>
                <div class="onb-how"><?= html_escape($c['how']); ?></div>
              <?php } ?>
              <div class="onb-meta">
                👤 <?= html_escape($m->staff_name($s['staff_id'])); ?><?= $mine ? ' (إنت)' : ''; ?>
                <?php if ($s['status'] === 'open') { ?>· ⏱ <span class="<?= $late ? 'onb-late' : ''; ?>">ميعادها <?= $day($s['due_date']); ?><?= $late ? ' — متأخرة' : ''; ?></span><?php } ?>
                <?php if (in_array($s['status'], ['done', 'skipped'], true)) { ?>· <?= $s['status'] === 'skipped' ? 'مش محتاجة' : 'خلصت'; ?> <?= $day($s['done_at']); ?> بإيد <?= html_escape($m->staff_name($s['done_by'])); ?><?php } ?>
                <?php if ($s['task_id']) { ?>· <a href="<?= admin_url('tasks/view/' . (int) $s['task_id']); ?>" target="_blank">التاسك #<?= (int) $s['task_id']; ?></a><?php } ?>
                <?php if ($s['last_action']) { ?>· <span class="text-success"><?= html_escape($s['last_action']); ?></span><?php } ?>
                <?php if ($s['note']) { ?><div class="text-muted">📝 <?= html_escape($s['note']); ?></div><?php } ?>
              </div>
              <?php if ($s['status'] === 'open' && $f['status'] === 'open') { ?>
                <div class="onb-actions">
                  <?php if ($link) { ?><a class="btn btn-default btn-xs" href="<?= $link; ?>" target="_blank">🔗 اعملها من هنا</a><?php } ?>
                  <?php if ($s['step_key'] === 'form' && ($can_edit || $mine)) { ?>
                    <?= form_open(admin_url('dse_onboarding/send_form/' . (int) $s['id']), ['onsubmit' => "return confirm('يتبعت لينك الفورم على جروب العميل؟')"]); ?>
                      <button class="btn btn-info btn-xs"<?= get_option('dse_onb_form_url') ? '' : ' disabled title="حط لينك الفورم في الإعدادات"'; ?>>📨 ابعت الفورم على الجروب</button>
                    <?= form_close(); ?>
                  <?php } ?>
                  <?php if ($tick) { ?>
                    <?= form_open(admin_url('dse_onboarding/tick/' . (int) $s['id'])); ?>
                      <input name="note" class="form-control input-sm" style="width:200px" placeholder="ملاحظة (اختياري)">
                      <button class="btn btn-success btn-xs">✔ خلصت</button>
                    <?= form_close(); ?>
                    <?= form_open(admin_url('dse_onboarding/tick/' . (int) $s['id']), ['onsubmit' => "var n=prompt('ليه الخطوة دي مش محتاجة؟');if(!n)return false;this.note.value=n;"]); ?>
                      <input type="hidden" name="skip" value="1"><input type="hidden" name="note" value="">
                      <button class="btn btn-default btn-xs">➖ مش محتاجة</button>
                    <?= form_close(); ?>
                  <?php } elseif (!$mine) { ?>
                    <span class="small text-muted">⏳ مستنية <?= html_escape($m->staff_name($s['staff_id'])); ?></span>
                  <?php } ?>
                  <?php if ($can_edit) { ?>
                    <?= form_open(admin_url('dse_onboarding/reassign/' . (int) $s['id'])); ?>
                      <select name="staff_id" class="form-control input-sm" style="width:150px">
                        <?php foreach ($staff as $st) { ?><option value="<?= (int) $st['staffid']; ?>" <?= (int) $st['staffid'] === (int) $s['staff_id'] ? 'selected' : ''; ?>><?= html_escape($st['firstname'] . ' ' . $st['lastname']); ?></option><?php } ?>
                      </select>
                      <button class="btn btn-default btn-xs">نقل</button>
                    <?= form_close(); ?>
                  <?php } ?>
                </div>
              <?php } elseif (in_array($s['status'], ['done', 'skipped'], true) && is_admin()) { ?>
                <div class="onb-actions">
                  <?= form_open(admin_url('dse_onboarding/reopen/' . (int) $s['id']), ['onsubmit' => "return confirm('ترجّع الخطوة دي مفتوحة؟')"]); ?><button class="btn btn-link btn-xs">↩ رجّعها</button><?= form_close(); ?>
                </div>
              <?php } ?>
            </div>
          </div>
        <?php } ?>
      </div>
    <?php } ?>

    <?php if ($f['status'] === 'open' && $can_edit) { ?>
      <details style="margin-bottom:20px"><summary class="text-muted small" style="cursor:pointer">إلغاء الملف</summary>
        <?= form_open(admin_url('dse_onboarding/cancel/' . (int) $f['id']), ['class' => 'form-inline', 'style' => 'margin-top:8px', 'onsubmit' => "return confirm('تلغي الملف؟ التاسكات المفتوحة هتتقفل')"]); ?>
          <input name="note" class="form-control input-sm" placeholder="السبب (مثلًا العميل رجع في كلامه)" required style="width:300px">
          <button class="btn btn-danger btn-sm">إلغاء الملف</button>
        <?= form_close(); ?>
      </details>
    <?php } ?>
  </div></div>
</div></div>
<?php init_tail(); ?>
</body></html>
