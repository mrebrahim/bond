<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php init_head(); ?>
<?php $current = $current ?? date('Y-m'); $custom = !empty($nav['custom']); $past = $custom ? $nav['to'] < date('Y-m-d') : $month < $current; ?>
<style>
.dse-kpi .bar{height:8px;background:#eef2f7;border-radius:6px;overflow:hidden}.dse-kpi .bar>div{height:100%}
.dse-kpi .big{font-size:26px;font-weight:700;line-height:1}
.dse-kpi .grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:14px}
.dse-kpi .card{background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:14px}
.dse-kpi .m{display:flex;justify-content:space-between;gap:8px;font-size:12px;margin-top:6px}
</style>
<div id="wrapper"><div class="content dse-kpi">
  <div class="panel_s"><div class="panel-body">
    <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between">
      <h4 class="tw-font-semibold" style="margin:0">📊 KPI الموظفين — <?= $custom ? html_escape($period ?? '') : html_escape($month) . ' <small class="text-muted">(' . html_escape($period ?? '') . ')</small>'; ?><small class="text-muted"><?= $past ? '' : ' — لحد النهارده، بيتحدث لوحده'; ?></small></h4>
      <div>
        <a class="btn btn-default btn-sm" href="<?= admin_url('dse_kpi/ratings'); ?>">⭐ تقييمات العملاء</a> <?php if (is_admin()) { ?><a class="btn btn-default btn-sm" href="<?= admin_url('dse_kpi/settings'); ?>">⚙️ الأدوار والأوزان</a><?php } ?>
      </div>
    </div>
    <div style="margin-top:10px"><?php $base = admin_url('dse_kpi'); include __DIR__ . '/_period.php'; ?></div>
    <?php if ($custom) { ?><p class="small text-info" style="margin:8px 0 0">📅 فترة مخصوصة: الأرقام بتتحسب على الأيام دي بس (للمتابعة) — البونص بيتحسب على الشهر كله. تقييم المدير بيتاخد من شهر <?= html_escape($nav['mkey']); ?>.</p><?php } ?>
    <p class="text-muted" style="margin:8px 0 0">كل الأرقام بتتحسب من السيستم: تاسكات Perfex بميعادها الأصلي · تقييم العملاء · الـ CRM · الاستوديو. المؤشر اللي مالوش داتا مبيدخلش في الحساب. تقييم المدير بس هو اليدوي (بتعليق).</p>
  </div></div>

  <?php if (!$rows) { ?>
    <div class="alert alert-warning">مفيش موظفين ليهم أدوار — حدد دور كل موظف من <a href="<?= admin_url('dse_kpi/settings'); ?>">إعدادات الـ KPI</a>.</div>
  <?php } ?>
  <div class="grid">
    <?php foreach ($rows as $r) { $c = dse_kpi_color($r['total']); $missing_manual = 0; foreach ($r['metrics'] as $m) { if ($m['manual'] && $m['score'] === null) { $missing_manual++; } } ?>
      <a class="card" href="<?= admin_url('dse_kpi/staff/' . (int) $r['staff_id'] . '?month=' . rawurlencode($month)); ?>" style="color:inherit;text-decoration:none">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px">
          <div><b><?= html_escape($r['name']); ?></b><div class="small text-muted"><?= html_escape($r['role_label']); ?><?= !empty($r['frozen']) ? ' · 🔒 مقفول' : ''; ?></div></div>
          <div style="text-align:left"><div class="big" style="color:<?= $c; ?>"><?= $r['total'] === null ? '—' : $r['total'] . '%'; ?></div><span class="label label-<?= $r['tier'][2]; ?>"><?= $r['tier'][1]; ?></span><?php if (isset($r['coverage']) && $r['total'] !== null && $r['coverage'] < 100) { ?><div class="small text-muted" title="المؤشرات اللي عليها — لسه مفيش داتا ليها فمش داخلة في النسبة">محسوبة على <?= (int) $r['coverage']; ?>% من الوزن</div><?php } ?></div>
        </div>
        <?php foreach ($r['metrics'] as $m) { ?>
          <div class="m"><span><?= html_escape($m['label']); ?> <span class="text-muted">(<?= (float) $m['weight']; ?>%)</span></span><b style="color:<?= dse_kpi_color($m['score']); ?>"><?= $m['score'] === null ? '—' : $m['score'] . '%'; ?></b></div>
          <div class="bar"><div style="width:<?= (int) ($m['score'] ?? 0); ?>%;background:<?= dse_kpi_color($m['score']); ?>"></div></div>
        <?php } ?>
        <?php if ($missing_manual) { ?><div class="small text-warning" style="margin-top:8px">✍️ ناقص <?= $missing_manual; ?> تقييم يدوي</div><?php } ?>
      </a>
    <?php } ?>
  </div>

  <?php if (!$custom && $past && $rows && empty($rows[0]['frozen'])) { ?>
    <div class="panel_s mtop15"><div class="panel-body">
      <?= form_open(admin_url('dse_kpi/snapshot'), ['onsubmit' => "return confirm('بعد القفل الأرقام مبتتغيرش (حتى لو اتسجل تقييم متأخر). تقفل؟')"]); ?>
        <input type="hidden" name="month" value="<?= html_escape($month); ?>">
        <button class="btn btn-default btn-sm">🔒 اقفل شهر <?= html_escape($month); ?> دلوقتي</button>
        <span class="small text-muted">— السيستم بيقفله لوحده أول الشهر اللي بعده</span>
      <?= form_close(); ?>
    </div></div>
  <?php } ?>
</div></div>
<?php init_tail(); ?>
</body></html>
