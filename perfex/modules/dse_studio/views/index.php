<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php init_head(); ?>
<?php
$cnt = $board['counts'];
$lv  = ['red' => ['#fef2f2', '#b91c1c', '🔴'], 'yellow' => ['#fffbeb', '#b45309', '🟡'], 'ok' => ['#f0fdf4', '#15803d', '✅'], 'none' => ['transparent', '#94a3b8', ''], 'paused' => ['#f1f5f9', '#64748b', '']];
$cell = function ($c) use ($lv) {
    $l = $lv[$c['level']];
    return '<span class="dse-pill" style="background:' . $l[0] . ';color:' . $l[1] . '">' . ($l[2] ? $l[2] . ' ' : '') . html_escape($c['text']) . '</span>';
};
?>
<style>
.dse-home .cards{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:14px}
.dse-home .card{background:#fff;border:2px solid #e5e7eb;border-radius:14px;padding:14px;cursor:pointer;text-align:center;transition:.15s;user-select:none}
.dse-home .card:hover{border-color:#94a3b8}
.dse-home .card.on{border-color:#4f46e5;box-shadow:0 0 0 3px #e0e7ff}
.dse-home .card .n{font-size:30px;font-weight:700;line-height:1.1}
.dse-home .card .t{font-size:14px;color:#334155;margin-top:2px}
.dse-home .card .s{font-size:12px;color:#64748b}
.dse-home .board{width:100%;border-collapse:separate;border-spacing:0}
.dse-home .board th{font-size:12px;color:#64748b;font-weight:600;padding:8px;border-bottom:1px solid #e5e7eb;text-align:right}
.dse-home .board td{padding:10px 8px;border-bottom:1px solid #f1f5f9;vertical-align:middle}
.dse-home .dse-pill{display:inline-block;border-radius:8px;padding:4px 8px;font-size:13px;line-height:1.5}
.dse-home .acts a,.dse-home .acts button{margin:2px 0 2px 4px}
.dse-home .today{display:flex;gap:8px;flex-wrap:wrap;align-items:center;background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:10px 12px;margin-bottom:14px}
.dse-home .today .s{background:#eef2ff;border-radius:8px;padding:4px 10px;font-size:13px}
.dse-home .top{display:flex;gap:10px;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:12px}
@media (max-width:767px){
  .dse-home .cards{grid-template-columns:repeat(2,1fr)}
  .dse-home .board thead{display:none}
  .dse-home .board tr{display:block;background:#fff;border:1px solid #e5e7eb;border-radius:12px;margin-bottom:10px;padding:8px}
  .dse-home .board td{display:block;border:0;padding:4px 6px}
  .dse-home .board td[data-l]:before{content:attr(data-l);display:block;font-size:11px;color:#94a3b8}
}
</style>
<div id="wrapper">
  <div class="content dse dse-home">
    <div class="top">
      <h4 class="tw-font-semibold" style="margin:0"><i class="fa fa-video-camera"></i> <?= _l('dse_studio'); ?></h4>
      <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
        <select class="form-control selectpicker" data-live-search="true" data-width="220px" onchange="if(this.value){location.href='<?= admin_url('dse_studio/client/'); ?>'+this.value}">
          <option value="">🔍 افتح عميل…</option>
          <?php foreach ($clients as $c) { ?><option value="<?= (int) $c['userid']; ?>"><?= html_escape($c['company']); ?> — <?= dse_client_code($c['userid']); ?></option><?php } ?>
        </select>
        <a class="btn btn-default btn-sm" href="<?= admin_url('dse_studio/calendar'); ?>">📅 الكالندر</a>
        <a class="btn btn-<?= $alerts ? 'danger' : 'default'; ?> btn-sm" href="<?= admin_url('dse_studio/alerts'); ?>">🔔 التنبيهات (<?= (int) $alerts; ?>)</a>
        <a class="btn btn-default btn-sm" href="<?= admin_url('dse_studio/outbox'); ?>">💬 الواتساب</a>
      </div>
    </div>

    <div class="today">
      <b>🎥 النهارده:</b>
      <?php if (!$today) { ?><span class="text-muted">مفيش جلسات</span><?php } ?>
      <?php foreach ($today as $s) { ?>
        <a class="s" href="<?= admin_url('dse_studio/client/' . $s['clientid']); ?>"><?= dse_time($s['start_at']); ?> · <?= html_escape($s['company']); ?> · <?= dse_num($s['qty']) . ' ' . dse_unit($s['type']); ?><?= $s['status'] !== 'booked' ? ' · ' . (dse_session_statuses()[$s['status']] ?? '') : ''; ?></a>
      <?php } ?>
    </div>

    <div class="cards">
      <div class="card" data-f="content"><div class="n" style="color:#b91c1c"><?= (int) $cnt['content']; ?></div><div class="t">🎬 محتاج تصوير</div><div class="s">المحتوى خلص أو قرب</div></div>
      <div class="card" data-f="money"><div class="n" style="color:#b45309"><?= (int) $cnt['money']; ?></div><div class="t">💰 عليه فلوس</div><div class="s"><?= $cnt['owed'] > 0 ? dse_money($cnt['owed']) : '—'; ?></div></div>
      <div class="card" data-f="renewal"><div class="n" style="color:#7c3aed"><?= (int) $cnt['renewal']; ?></div><div class="t">🔄 محتاج يجدد</div><div class="s">خلصت أو بتخلص</div></div>
      <div class="card" data-f="ok"><div class="n" style="color:#15803d"><?= (int) $cnt['ok']; ?></div><div class="t">✅ تمام</div><div class="s">مفيش حاجة مطلوبة</div></div>
    </div>

    <div class="panel_s"><div class="panel-body" style="padding:8px 12px">
      <div style="display:flex;justify-content:space-between;align-items:center;margin:4px 0 6px">
        <b id="dse-title">كل العملاء (<?= count($board['rows']); ?>)</b>
        <a href="#" id="dse-all" class="small" style="display:none">اعرض الكل</a>
      </div>
      <?php if (!$board['rows']) { ?><p class="text-muted">مفيش عملاء بباقات</p><?php } ?>
      <table class="board">
        <thead><tr><th>العميل</th><th>🎬 المحتوى</th><th>💰 الفلوس</th><th>🔄 الباقة</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($board['rows'] as $r) { $u = admin_url('dse_studio/client/' . $r['clientid']); ?>
          <tr data-content="<?= in_array($r['content']['level'], ['red', 'yellow'], true) ? 1 : 0; ?>" data-money="<?= in_array($r['money']['level'], ['red', 'yellow'], true) ? 1 : 0; ?>"
              data-renewal="<?= in_array($r['renewal']['level'], ['red', 'yellow'], true) ? 1 : 0; ?>" data-ok="<?= $r['all_ok'] ? 1 : 0; ?>">
            <td<?= !empty($r['paused']) ? ' style="opacity:.6"' : ''; ?>><a href="<?= $u; ?>" style="font-weight:600"><?= html_escape($r['company']); ?></a><?= $r['group'] ? '' : ' <span class="small text-muted" title="مالوش جروب واتساب">⚠️</span>'; ?></td>
            <td data-l="🎬 المحتوى"><?= $cell($r['content']); ?></td>
            <td data-l="💰 الفلوس"><?= $cell($r['money']); ?></td>
            <td data-l="🔄 الباقة"><?= $cell($r['renewal']); ?></td>
            <td class="acts text-nowrap">
              <?php if (in_array($r['content']['level'], ['red', 'yellow'], true)) { ?><a class="btn btn-primary btn-xs" href="<?= $u; ?>#book">📅 احجز تصوير</a><?php } ?>
              <?php if (in_array($r['money']['level'], ['red', 'yellow'], true)) { ?><a class="btn btn-warning btn-xs" href="<?= $u; ?>#packages">💵 سجّل دفعة</a><?php } ?>
              <?php if (in_array($r['renewal']['level'], ['red', 'yellow'], true) && $r['group']) { ?>
                <?= form_open(admin_url('dse_studio/renewal_message/' . $r['clientid'] . '?back=home'), ['style' => 'display:inline', 'onsubmit' => "return confirm('تبعت طلب التجديد لجروب " . html_escape(addslashes($r['company'])) . "؟')"]); ?><button class="btn btn-default btn-xs">🔄 ابعت طلب تجديد</button><?= form_close(); ?>
              <?php } ?>
              <a class="btn btn-default btn-xs" href="<?= $u; ?>">افتح</a>
              <?php if (is_admin()) { if (!empty($r['paused'])) { ?>
                <?= form_open(admin_url('dse_studio/resume_client/' . $r['clientid'] . '?back=home'), ['style' => 'display:inline', 'onsubmit' => "return confirm('" . html_escape(addslashes($r['company'])) . " يرجع يتحسب من النهارده؟')"]); ?><button class="btn btn-success btn-xs">▶️ رجع</button><?= form_close(); ?>
              <?php } else { ?>
                <details class="dse-pause" style="display:inline-block;vertical-align:top"><summary class="btn btn-default btn-xs" title="وقف العميل — مبيتحسبش على الفريق">⏸ وقّف</summary>
                  <?= form_open(admin_url('dse_studio/pause_client/' . $r['clientid'] . '?back=home'), ['style' => 'background:#fff;border:1px solid #e5e7eb;border-radius:8px;padding:8px;margin-top:4px;min-width:260px;white-space:normal;text-align:right']); ?>
                    <div class="small">من <input type="date" name="from" value="<?= date('Y-m-d'); ?>" class="form-control input-sm" required></div>
                    <div class="small mtop5">لحد (فاضي = خالص، مش هيكمل) <input type="date" name="until" class="form-control input-sm"></div>
                    <select name="reason" class="form-control input-sm mtop5" required><option value="">— السبب —</option><?php foreach (dse_churn_reasons() as $k => $cr) { ?><option value="<?= $k; ?>"><?= html_escape($cr[0]); ?></option><?php } ?></select>
                    <input name="note" class="form-control input-sm mtop5" required placeholder="حصل إيه">
                    <button class="btn btn-warning btn-xs mtop5">⏸ وقّف</button>
                  <?= form_close(); ?>
                </details>
              <?php } } ?>
            </td>
          </tr>
        <?php } ?>
        </tbody>
      </table>
    </div></div>

    <details class="mtop15"><summary class="bold" style="cursor:pointer;padding:8px 0">📋 التفاصيل الكاملة (جدول المحتوى بالأرقام · الباقات وحذف / إلغاء باقة)</summary>
      <div class="mtop10">
        <div class="panel_s"><div class="panel-body">
          <h5 class="bold">🎬 مين محتاج ييجي يصوّر <span class="small text-muted">(المحتوى الجاهز = اتصوّر ومنزلش)</span></h5>
          <?php if (empty($runway)) { ?><p class="text-muted">مفيش عملاء بباقة ريلز شغالة</p><?php } else { ?>
          <div style="overflow-x:auto"><table class="table table-condensed">
            <thead><tr><th>العميل</th><th>النوع</th><th>جاهز</th><th>بينزل / أسبوع</th><th>يكفي</th><th>آخر تصوير</th><th>فاضله</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($runway as $r) { $need = !$r['next_session'] && $r['reels_left'] > 0 && ($r['ready'] <= 0 || $r['days_left'] <= 7 || $r['days_since_film'] >= (int) (get_option('dse_film_gap_days') ?: 7)); ?>
              <tr class="<?= $need ? ($r['ready'] <= 0 ? 'danger' : 'warning') : ''; ?>">
                <td><a href="<?= admin_url('dse_studio/client/' . $r['clientid']); ?>"><?= html_escape($r['company']); ?></a></td>
                <td class="small"><?= $r['type_name']; ?></td>
                <td><b><?= dse_num($r['ready']); ?></b> <?= $r['unit']; ?></td>
                <td><?= dse_num($r['rate']); ?><?= $r['from_schedule'] ? ' <span class="text-muted small">📅</span>' : ($r['rate_known'] ? '' : ' <span class="text-muted small">(تقديري — حط مواعيد التنزيل)</span>'); ?></td>
                <td><?= $r['runout'] ? 'لحد ' . dse_day($r['runout']) : ($r['ready'] > 0 ? '~' . (int) $r['days_left'] . ' يوم' : '—'); ?></td>
                <td><?= $r['last_film'] ? dse_day($r['last_film']) . ' <span class="text-muted small">(' . (int) $r['days_since_film'] . ' يوم)</span>' : '<span class="text-muted">مصوّرش</span>'; ?></td>
                <td class="small"><?= html_escape($r['balance_text']); ?></td>
                <td class="small"><?= $r['next_session'] ? '📅 ' . dse_day($r['next_session']) : ($need ? '<b>كلّمه يحجز</b>' : ''); ?></td>
              </tr>
            <?php } ?>
            </tbody>
          </table></div>
          <p class="small text-muted">💡 لو العميل مشغول: ابعتله سكربت يسجّل عليه فويس بصوته، وإحنا نعمل عليه فيديوهات B-roll.</p>
          <?php } ?>
        </div></div>

        <div class="panel_s"><div class="panel-body">
          <h5 class="bold">الباقات الشغالة والمستنية الدفع</h5>
          <table class="table table-condensed">
            <thead><tr><th>العميل</th><th>الباقة</th><th>الحالة</th><th>لحد</th><th>الرصيد الباقي</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($packages as $p) { ?>
              <tr>
                <td><a href="<?= admin_url('dse_studio/client/' . $p['clientid']); ?>"><?= html_escape($p['company']); ?></a></td>
                <td><?= html_escape($p['name']); ?></td>
                <td><span class="label label-<?= $p['status'] === 'active' ? 'success' : 'warning'; ?>"><?= dse_package_statuses()[$p['status']]; ?></span></td>
                <td><?= dse_day($p['end_date']); ?></td>
                <td><?= html_escape($p['balance_text']); ?></td>
                <td class="text-nowrap">
                  <?php if (staff_can('delete', DSE_STUDIO_MODULE_NAME)) { ?>
                    <?php if (!$p['busy']) { ?>
                      <?= form_open(admin_url('dse_studio/delete_package/' . $p['id'] . '?back=home'), ['style' => 'display:inline', 'onsubmit' => "return confirm('تمسح باقة " . html_escape(addslashes($p['company'])) . " نهائي؟ (الفواتير بتفضل في Perfex)')"]); ?>
                        <button class="btn btn-danger btn-xs" title="الباقة اتعملت بالغلط ومفيش عليها شغل">🗑 امسح</button>
                      <?= form_close(); ?>
                    <?php } else { ?>
                      <span class="small text-muted" title="مينفعش تتمسح علشان عليها شغل — الغيها بدل كده">🔒 عليها: <?= html_escape($p['activity']); ?></span>
                    <?php } ?>
                    <details style="display:inline-block"><summary class="btn btn-default btn-xs">الغي</summary>
                    <?= form_open(admin_url('dse_studio/cancel_package/' . $p['id'] . '?back=home'), ['class' => 'form-inline', 'onsubmit' => "return confirm('تلغي باقة " . html_escape(addslashes($p['company'])) . "؟')"]); ?>
                      <?= dse_churn_select('reason'); ?> <input name="reason_note" class="form-control input-sm" placeholder="ملاحظة" style="width:120px"> <button class="btn btn-danger btn-xs">الغي</button>
                    <?= form_close(); ?></details>
                  <?php } ?>
                </td>
              </tr>
            <?php } ?>
            </tbody>
          </table>
        </div></div>
      </div>
    </details>
  </div>
</div>
<?php init_tail(); ?>
<script>
(function () {
  var names = {content: '🎬 محتاج تصوير', money: '💰 عليه فلوس', renewal: '🔄 محتاج يجدد', ok: '✅ تمام'}, cur = null;
  var cards = document.querySelectorAll('.dse-home .card'), rows = document.querySelectorAll('.dse-home .board tbody tr');
  var title = document.getElementById('dse-title'), all = document.getElementById('dse-all'), total = rows.length;
  function apply(f) {
    cur = cur === f ? null : f;
    var n = 0;
    rows.forEach(function (r) { var show = !cur || r.dataset[cur] === '1'; r.style.display = show ? '' : 'none'; if (show) { n++; } });
    cards.forEach(function (c) { c.classList.toggle('on', c.dataset.f === cur); });
    title.textContent = (cur ? names[cur] : 'كل العملاء') + ' (' + n + ')';
    all.style.display = cur ? '' : 'none';
  }
  cards.forEach(function (c) { c.addEventListener('click', function () { apply(c.dataset.f); }); });
  all.addEventListener('click', function (e) { e.preventDefault(); apply(cur); });
})();
</script>
</body></html>
