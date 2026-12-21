<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php
// تاب "فتح ملف" جوه بروفايل العميل في Perfex
$m   = dse_onb_model();
$cid = isset($client) ? (int) $client->userid : 0;
$f   = $cid ? $m->client_file($cid) : null;
$p   = $f ? $m->progress($f['id']) : null;
$can = is_admin() || staff_can('create', DSE_ONB_MODULE_NAME);
?>
<h4 class="customer-profile-group-heading">📂 فتح ملف</h4>
<?php if ($f) { ?>
  <div style="border:1px solid #e5e7eb;border-radius:10px;padding:12px;max-width:640px">
    <b><?= $f['status'] === 'done' ? '✅ الملف خلص' : 'الملف شغال — ' . (dse_onb_phases()[(int) $f['phase']] ?? ''); ?></b>
    <div style="height:8px;background:#e5e7eb;border-radius:5px;overflow:hidden;margin:8px 0"><div style="height:100%;width:<?= (int) $p['pct']; ?>%;background:#22c55e"></div></div>
    <small><?= (int) $p['done']; ?>/<?= (int) $p['total']; ?> خطوة<?= $p['late'] ? ' · <span class="text-danger">' . (int) $p['late'] . ' متأخر</span>' : ''; ?></small>
    <?php foreach ($p['open_steps'] as $s) { ?>
      <div class="small <?= $s['late'] ? 'text-danger' : 'text-muted'; ?>">⏳ <?= html_escape($s['title']); ?> ← <?= html_escape($m->staff_name($s['staff_id'])); ?> (<?= date('d/m', strtotime($s['due_date'])); ?>)</div>
    <?php } ?>
    <a class="btn btn-primary btn-sm" style="margin-top:10px" href="<?= admin_url('dse_onboarding/file/' . (int) $f['id']); ?>">افتح الملف</a>
  </div>
<?php } elseif ($can && $cid) { ?>
  <p class="text-muted">العميل ده مالوش ملف. افتحله ملف علشان خطوات البداية (الفاتورة ← الباقة ← الجروب ← الفورم ← البلان ← السكربتات ← أول تصوير) تنزل تاسكات على التيم.</p>
  <?= form_open(admin_url('dse_onboarding/open')); ?>
    <input type="hidden" name="clientid" value="<?= $cid; ?>">
    <input name="note" class="form-control" style="max-width:420px;display:inline-block" placeholder="ملاحظة (اختياري)">
    <button class="btn btn-primary">📂 افتح ملف</button>
  <?= form_close(); ?>
<?php } else { ?>
  <p class="text-muted">العميل ده مالوش ملف.</p>
<?php } ?>
