<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php init_head(); ?>
<?php $sid = (int) $r['staff_id']; $self = admin_url('dse_kpi/staff/' . $sid); $custom = !empty($nav['custom']); ?>
<style>
.dse-kpi .bar{height:10px;background:#eef2f7;border-radius:6px;overflow:hidden}.dse-kpi .bar>div{height:100%}
.dse-kpi .big{font-size:40px;font-weight:700;line-height:1}
.dse-kpi ul{padding-inline-start:18px;margin:6px 0 0}
</style>
<div id="wrapper"><div class="content dse-kpi">
  <div class="panel_s"><div class="panel-body">
    <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between">
      <div>
        <h4 class="tw-font-semibold" style="margin:0"><?= html_escape($r['name']); ?> <small><?= html_escape($r['role_label']); ?></small></h4>
        <div class="text-muted"><?= $custom ? '' : html_escape($month) . ' '; ?>(<?= html_escape($period ?? ''); ?>)<?= !empty($r['frozen']) ? ' · 🔒 الشهر اتقفل' : ($month === ($current ?? date('Y-m')) ? ' · لحد النهارده' : ''); ?></div>
      </div>
      <div style="text-align:center"><div class="big" style="color:<?= dse_kpi_color($r['total']); ?>"><?= $r['total'] === null ? '—' : $r['total'] . '%'; ?></div><span class="label label-<?= $r['tier'][2]; ?>"><?= $r['tier'][1]; ?></span><?php if (isset($r['coverage']) && $r['total'] !== null && $r['coverage'] < 100) { ?><div class="small text-muted" title="المؤشرات اللي عليها — لسه مفيش داتا ليها فمش داخلة في النسبة">محسوبة على <?= (int) $r['coverage']; ?>% من الوزن</div><?php } ?></div>
      <div>
        <?php if (dse_kpi_is_manager()) { ?><a class="btn btn-default btn-sm" href="<?= admin_url('dse_kpi?month=' . rawurlencode($month)); ?>">كل الموظفين</a><?php } ?>
      </div>
    </div>
    <div style="margin-top:10px"><?php $base = $self; include __DIR__ . '/_period.php'; ?></div>
    <?php if ($custom) { ?><p class="small text-info" style="margin:8px 0 0">📅 فترة مخصوصة (للمتابعة) — البونص بيتحسب على الشهر كله. تقييم المدير من شهر <?= html_escape($nav['mkey']); ?>.</p><?php } ?>
    <?php if ($history) { ?>
      <div class="small text-muted mtop10"><?= $custom ? 'الفترات اللي قبلها:' : 'الشهور اللي فاتت:'; ?> <?php foreach ($history as $m => $t) { ?><span style="margin-inline-end:10px"><?= html_escape($m); ?>: <b style="color:<?= dse_kpi_color($t); ?>"><?= $t === null ? '—' : $t . '%'; ?></b></span><?php } ?></div>
    <?php } ?>
  </div></div>

  <?php foreach ($r['metrics'] as $key => $m) { ?>
    <div class="panel_s"><div class="panel-body">
      <div style="display:flex;justify-content:space-between;gap:10px;align-items:baseline;flex-wrap:wrap">
        <h5 class="bold" style="margin:0"><?= $m['manual'] ? '✍️ ' : ''; ?><?= html_escape($m['label']); ?> <span class="text-muted small">— وزنه <?= (float) $m['weight']; ?>%</span></h5>
        <b style="font-size:20px;color:<?= dse_kpi_color($m['score']); ?>"><?= $m['score'] === null ? '—' : $m['score'] . '%'; ?></b>
      </div>
      <div class="bar mtop5"><div style="width:<?= (int) ($m['score'] ?? 0); ?>%;background:<?= dse_kpi_color($m['score']); ?>"></div></div>
      <div class="small mtop5"><b><?= html_escape($m['value']); ?></b> <span class="text-muted">· <?= html_escape($m['desc']); ?></span></div>
      <?php if ($m['score'] === null && !$m['manual']) { ?><div class="small text-muted">مالوش داتا في الفترة دي ← مش داخل في الحساب</div><?php } ?>
      <?php if ($m['items']) { ?>
        <details <?= count($m['items']) <= 5 ? 'open' : ''; ?>><summary class="small" style="cursor:pointer"><?= $m['manual'] ? 'التعليق' : 'ليه اتخصم (' . count($m['items']) . ')'; ?></summary>
          <ul class="small"><?php foreach ($m['items'] as $it) { ?><li><?= html_escape($it); ?></li><?php } ?></ul>
        </details>
      <?php } ?>
      <?php if ($m['manual'] && is_admin() && empty($r['frozen'])) { ?>
        <?= form_open(admin_url('dse_kpi/manual/' . $sid), ['class' => 'form-inline mtop10']); ?>
          <input type="hidden" name="month" value="<?= html_escape($month); ?>"><input type="hidden" name="item" value="<?= html_escape($key); ?>">
          <input type="number" name="score" min="0" max="100" class="form-control input-sm" style="width:90px" placeholder="0-100" value="<?= $m['score'] === null ? '' : (int) $m['score']; ?>" required>
          <input name="comment" class="form-control input-sm" style="min-width:280px" placeholder="السبب (إجباري) — مثلًا: ساعد التيم في تصوير د/فادي" required minlength="5">
          <button class="btn btn-primary btn-sm">احفظ</button>
        <?= form_close(); ?>
      <?php } ?>
    </div></div>
  <?php } ?>
  <p class="small text-muted">الحساب: كل مؤشر × وزنه ÷ مجموع أوزان المؤشرات اللي ليها داتا. الشرايح: <?= html_escape(get_option('dse_kpi_tiers') ?: '90,80,70'); ?> (بونص كامل · نص بونص · مفيش بونص · تحت كده قعدة متابعة).</p>
</div></div>
<?php init_tail(); ?>
</body></html>
