<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php
// تاب "الاستوديو" جوه بروفايل العميل في Perfex — بطاقة سريعة + لينك للصفحة الكاملة
$CI = &get_instance();
$CI->load->model('dse_studio/dse_studio_model');
$cid = isset($client) ? (int) $client->userid : 0;
$sum = null;
if ($cid) {
    try {
        $sum = $CI->dse_studio_model->client_summary($cid);
    } catch (Exception $e) {
        $sum = null;
    }
}
$ist = ['paid' => ['✅ اتدفع', 'success'], 'partial' => ['جزء اتدفع', 'info'], 'due' => ['💵 النهارده', 'warning'], 'overdue' => ['متأخر', 'danger'], 'upcoming' => ['لسه', 'default']];
?>
<h4 class="customer-profile-group-heading"><?= _l('dse_studio'); ?></h4>
<?php if ($sum) { $v = $sum['report']['visits']; $mo = $sum['report']['money']; ?>
  <?php $collect = []; try { $collect = $CI->dse_studio_model->client_collections($cid); } catch (Exception $e) { $collect = []; } ?>
  <?php if ($collect) { ?>
    <div class="alert alert-warning">
      <b>💵 محتاج يتحصل <?= dse_money(array_sum(array_column($collect, 'left'))); ?></b>
      <?php foreach ($collect as $x) { ?>
        <div class="small"><?= html_escape($x['code']); ?> · الباقي <?= dse_money($x['left']); ?> · <?= $x['late'] > 0 ? '<span class="text-danger">متأخرة ' . (int) $x['late'] . ' يوم</span>' : 'استحقاقها ' . dse_day($x['due']); ?><?= $x['package'] ? ' · باقة ' . html_escape($x['package']['name']) : ''; ?></div>
      <?php } ?>
      <a class="small" href="<?= admin_url('dse_studio/collections'); ?>">متابعة التحصيل ←</a>
    </div>
  <?php } ?>
  <div class="row" style="margin-bottom:10px">
    <div class="col-sm-3 col-xs-6"><div style="border:1px solid #e5e7eb;border-radius:10px;padding:10px;text-align:center">
      <div style="font-size:26px;font-weight:700"><?= (int) $v['done']; ?></div>
      <div>🎬 مرة جه يصوّر</div>
      <small class="text-muted"><?= $v['last_done'] ? 'آخر مرة ' . dse_day($v['last_done']) : 'مصوّرش لسه'; ?><?= $v['no_show'] ? ' · مجاش ' . (int) $v['no_show'] : ''; ?><?= $v['booked'] ? ' · محجوز ' . (int) $v['booked'] : ''; ?></small>
    </div></div>
    <div class="col-sm-3 col-xs-6"><div style="border:1px solid #e5e7eb;border-radius:10px;padding:10px;text-align:center">
      <?php
      // كل الباقات المفتوحة مع بعض — الأنواع اللي ليها رصيد بس
      $open = array_values(array_filter($sum['packages'], function ($p) { return in_array($p['status'], ['pending', 'active'], true); }));
      $agg = []; $last = null;
      foreach ($open as $op) { foreach ($CI->dse_studio_model->balance($op['id']) as $t => $b) { if ($b['total'] > 0) { $agg[$t] = ($agg[$t] ?? 0) + $b['remaining']; } } if (!$last || $op['end_date'] > $last) { $last = $op['end_date']; } }
      ?>
      <?php if ($open) { ?>
        <div style="font-size:18px;font-weight:700"><?php $parts = []; foreach ($agg as $t => $r) { $parts[] = dse_num($r) . ' ' . dse_unit($t); } echo $parts ? implode(' · ', $parts) : '0 — خلصت'; ?></div>
        <div>فاضل من <?= count($open) > 1 ? count($open) . ' باقات' : 'الباقة'; ?></div>
        <small class="text-muted"><?= count($open) > 1 ? 'آخرها لحد ' . dse_day($last) : html_escape($open[0]['name']) . ' · لحد ' . dse_day($open[0]['end_date']); ?></small>
      <?php } else { ?>
        <div style="font-size:18px;font-weight:700" class="text-warning">مفيش باقة شغالة</div>
        <small class="text-muted">بتتفعل لما تتسجل عليها دفعة</small>
      <?php } ?>
    </div></div>
    <div class="col-sm-3 col-xs-6"><div style="border:1px solid <?= $mo['left'] > 0.5 ? '#fcd34d' : '#e5e7eb'; ?>;border-radius:10px;padding:10px;text-align:center">
      <?php if ($mo['packages']) { ?>
        <div style="font-size:18px;font-weight:700"><?= $mo['left'] > 0.5 ? '<span class="text-danger">باقي ' . dse_money($mo['left']) . '</span>' : '✅ خالص'; ?></div>
        <small class="text-muted">مدفوع <?= dse_money($mo['paid']); ?> من <?= dse_money($mo['price']); ?></small>
      <?php } else { ?>
        <div style="font-size:18px;font-weight:700" class="text-muted">—</div>
        <small class="text-muted">مفيش باقة مفتوحة</small>
      <?php } ?>
    </div></div>
    <div class="col-sm-3 col-xs-6"><div style="border:1px solid <?= $mo['overdue'] ? '#fca5a5' : '#e5e7eb'; ?>;border-radius:10px;padding:10px;text-align:center">
      <?php if ($mo['next']) { $nx = $mo['next']; ?>
        <div style="font-size:18px;font-weight:700"><?= dse_money($nx['amount']); ?></div>
        <div>📅 القسط الجاي <?= dse_day($nx['due_date']); ?> <span class="label label-<?= $ist[$nx['state']][1]; ?>"><?= $ist[$nx['state']][0]; ?></span></div>
        <small class="text-muted">فاضل <?= (int) $mo['unpaid_count']; ?> قسط<?= $mo['overdue'] ? ' · ' . (int) $mo['overdue'] . ' متأخر' : ''; ?></small>
      <?php } elseif ($sum['next']) { ?>
        <div style="font-size:18px;font-weight:700"><?= dse_day($sum['next']['start_at']); ?></div>
        <div>📅 الجلسة الجاية <?= dse_time($sum['next']['start_at']); ?></div>
      <?php } else { ?>
        <div style="font-size:18px;font-weight:700" class="text-muted">—</div>
        <small class="text-muted"><?= $mo['left'] > 0.5 ? 'مفيش مواعيد أقساط متحددة' : 'مفيش أقساط مستنية'; ?></small>
      <?php } ?>
    </div></div>
  </div>
  <p><?= $sum['client']['wa_group_jid'] ? '✅ جروب الواتساب متربط' : '⚠️ لسه مفيش جروب واتساب'; ?></p>
<?php } ?>
<a class="btn btn-primary" href="<?= admin_url('dse_studio/client/' . $cid); ?>">افتح صفحة الاستوديو (الحجز، الباقات، الواتساب)</a>
