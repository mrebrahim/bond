<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php
// شريط الفترة: شهر / أسبوع / من لـ — $nav من الكنترولر، $base لينك الصفحة
$nav = $nav ?? null;
if ($nav) {
    $is = function ($k) use ($month) { return $month === $k ? 'btn-primary' : 'btn-default'; };
?>
<div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center">
  <a class="btn btn-default btn-sm" href="<?= $base; ?>?month=<?= rawurlencode($nav['prev']); ?>">→ <?= html_escape($nav['prev_text']); ?></a>
  <a class="btn btn-sm <?= $is($nav['this_week']); ?>" href="<?= $base; ?>?month=<?= rawurlencode($nav['this_week']); ?>">الأسبوع ده</a>
  <a class="btn btn-sm <?= $is($nav['last_week']); ?>" href="<?= $base; ?>?month=<?= rawurlencode($nav['last_week']); ?>">الأسبوع اللي فات</a>
  <a class="btn btn-sm <?= $is($current); ?>" href="<?= $base; ?>?month=<?= html_escape($current); ?>">الشهر ده</a>
  <a class="btn btn-default btn-sm" href="<?= $base; ?>?month=<?= rawurlencode($nav['next']); ?>"><?= html_escape($nav['next_text']); ?> ←</a>
  <form method="get" action="<?= $base; ?>" style="display:inline-flex;gap:4px;align-items:center;margin:0">
    <span class="small">من</span><input type="date" name="from" value="<?= html_escape($nav['from']); ?>" class="form-control input-sm" style="width:140px" required>
    <span class="small">لـ</span><input type="date" name="to" value="<?= html_escape($nav['to']); ?>" class="form-control input-sm" style="width:140px" required>
    <button class="btn btn-default btn-sm">اعرض</button>
  </form>
</div>
<?php } ?>
