<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php init_head(); ?>
<?php
$cid      = (int) $client['userid'];
$can_book = staff_can('create', DSE_STUDIO_MODULE_NAME);
$can_pkg  = staff_can('edit', DSE_STUDIO_MODULE_NAME);
$inv_status = [1 => 'مش مدفوعة', 2 => 'مدفوعة', 3 => 'مدفوعة جزئيًا', 4 => 'متأخرة', 5 => 'ملغية', 6 => 'درافت'];
$inv_name = function ($i) { return function_exists('format_invoice_number') ? format_invoice_number($i['id']) : ($i['prefix'] . $i['number']); };
$ist = ['paid' => ['✅ اتدفع', 'success'], 'partial' => ['جزء اتدفع', 'info'], 'due' => ['💵 النهارده', 'warning'], 'overdue' => ['متأخر', 'danger'], 'upcoming' => ['لسه', 'default']];
$rep   = isset($report) && is_array($report) ? $report : ['visits' => ['done' => 0, 'no_show' => 0, 'booked' => 0, 'cancelled' => 0, 'late_cancel' => 0, 'last_done' => null, 'first_done' => null, 'shot' => 0], 'money' => ['packages' => 0, 'price' => 0, 'paid' => 0, 'left' => 0, 'next' => null, 'overdue' => 0, 'overdue_amount' => 0, 'unpaid_count' => 0]];
$vis   = $rep['visits'];
$money = $rep['money'];
$sess_status = ['booked' => 'info', 'done' => 'success', 'no_show' => 'danger', 'cancelled' => 'default'];
foreach (['pkg_invoices', 'pkg_paid', 'balances', 'pkg_services', 'pkg_payments', 'pkg_installments', 'pkg_events', 'pkg_busy', 'free_invoices', 'pay_modes', 'sessions', 'scripts', 'posts', 'outbox'] as $__k) { if (!isset($$__k)) { $$__k = []; } }
$open_pkgs = array_values(array_filter($packages, function ($p) { return in_array($p['status'], ['pending', 'active'], true); }));
$closed_pkgs = array_values(array_filter($packages, function ($p) { return !in_array($p['status'], ['pending', 'active'], true); }));
?>
<div id="wrapper">
  <div class="content dse">
    <div class="row">
      <div class="col-md-12">
        <h4 class="tw-font-semibold dse-title">
          <?= html_escape($client['company']); ?> <small><?= $client['code']; ?></small>
          <span class="pull-left">
            <?php if ($can_book) { ?><a class="btn btn-primary btn-sm" href="#book" data-dse-tab="tab-sessions">📅 احجز جلسة</a><?php } ?>
            <?php if ($can_pkg && $money['left'] > 0.5) { ?><a class="btn btn-warning btn-sm" href="#packages" data-dse-tab="tab-pkg">💵 سجّل دفعة</a><?php } ?>
            <a class="btn btn-default btn-sm" href="<?= admin_url('clients/client/' . $cid); ?>">ملف العميل في Perfex</a>
          </span>
        </h4>
        <?php $spx = $client['specialty'] ?? ''; ?>
        <?= form_open(admin_url('dse_studio/specialty/' . $cid), ['class' => 'form-inline mbot10']); ?>
          <label class="small">التخصص:</label>
          <select name="specialty" class="form-control input-sm" onchange="var o=this.form.querySelector('[name=specialty_other]');o.style.display=this.value==='other'?'':'none';o.required=this.value==='other'" <?= $can_book ? '' : 'disabled'; ?>>
            <option value="">— اختار —</option>
            <?php foreach (dse_specialties() as $k => $l) { ?><option value="<?= $k; ?>" <?= $spx === $k ? 'selected' : ''; ?>><?= html_escape($l); ?></option><?php } ?>
          </select>
          <input name="specialty_other" value="<?= html_escape((string) ($client['specialty_other'] ?? '')); ?>" placeholder="اكتب التخصص" class="form-control input-sm" style="<?= $spx === 'other' ? '' : 'display:none'; ?>" <?= $spx === 'other' ? 'required' : ''; ?>>
          <?php if ($can_book) { ?><button class="btn btn-default btn-sm">احفظ</button><?php } ?>
          <?php if ($spx) { ?><a class="small" href="<?= admin_url('dse_studio/library?specialty=' . $spx); ?>">🔥 مواضيع viral لـ <?= html_escape($client['specialty_label']); ?></a><?php } else { ?><span class="small text-warning">حط التخصص عشان مكتبة الـ viral تشتغل</span><?php } ?>
        <?= form_close(); ?>
      </div>

      <?php if (!empty($collect)) { $cl = array_sum(array_column($collect, 'left')); ?>
      <!-- ===== فواتير محتاجة تتحصل ===== -->
      <div class="col-md-12">
        <div class="alert alert-warning" style="margin-bottom:10px">
          <b>💵 محتاج يتحصل <?= dse_money($cl); ?></b> — <?= count($collect); ?> فاتورة
          <a class="pull-left small" href="<?= admin_url('dse_studio/collections'); ?>">متابعة التحصيل ←</a>
          <?php foreach ($collect as $x) { ?>
            <div class="small mtop5">
              <a href="<?= admin_url('invoices/list_invoices/' . (int) $x['id']); ?>"><?= html_escape($x['code']); ?></a> · الباقي <b><?= dse_money($x['left']); ?></b> ·
              <?= $x['late'] > 0 ? '<span class="text-danger">متأخرة ' . (int) $x['late'] . ' يوم</span>' : ($x['late'] === 0 ? 'استحقاقها النهارده' : 'استحقاقها ' . dse_day($x['due'])); ?>
              <?= $x['package'] ? ' · باقة ' . html_escape($x['package']['name']) . ' (' . dse_day($x['package']['start_date']) . ' ← ' . dse_day($x['package']['end_date']) . ')' : ''; ?>
              <?= !empty($x['state']['snooze_until']) && $x['snoozed'] ? ' · ⏰ مد لحد ' . dse_day($x['state']['snooze_until']) : ''; ?>
              <?= !empty($x['dup']) ? ' · <span class="text-danger">⚠️ شكلها مكررة مع ' . html_escape($x['dup']) . '</span>' : ''; ?>
            </div>
          <?php } ?>
        </div>
      </div>
      <?php } ?>

      <!-- ===== وقف العميل (مؤقت / خالص) ===== -->
      <div class="col-md-12">
        <?php if (!empty($paused)) { ?>
          <div class="alert alert-info" style="margin-bottom:10px">
            <b><?= $paused['end_date'] ? '⏸ العميل واقف لحد ' . dse_day($paused['end_date']) : '⛔ العميل واقف خالص (مش هيكمل)'; ?></b> — من <?= dse_day($paused['start_date']); ?>
            · <?= html_escape(dse_churn_reasons()[$paused['reason']][0] ?? $paused['reason']); ?><?= $paused['note'] ? ' — "' . html_escape($paused['note']) . '"' : ''; ?>
            <div class="small">مبيتحسبش على حد في الـ KPI · مفيش تنبيهات شغل ولا "لازم ينزل النهارده" ولا إنقاذ ميعاد ولا تجديد تلقائي. التحصيل بس اللي شغال لو عليه فلوس.</div>
            <?php if (is_admin()) { ?>
              <?= form_open(admin_url('dse_studio/resume_client/' . $cid), ['class' => 'mtop5', 'onsubmit' => "return confirm('العميل يرجع يتحسب من النهارده؟')"]); ?><button class="btn btn-success btn-xs">▶️ رجع — يتحسب من النهارده</button><?= form_close(); ?>
            <?php } ?>
          </div>
        <?php } elseif (is_admin()) { ?>
          <details class="mbot10"><summary class="small text-muted">⏸ العميل وقف أو مش هيكمل؟ وقّفه علشان الفريق ميتحاسبش عليه</summary>
            <?= form_open(admin_url('dse_studio/pause_client/' . $cid), ['class' => 'mtop5']); ?>
              <div class="row">
                <div class="col-sm-2 col-xs-6 form-group"><label class="small">من</label><input type="date" name="from" value="<?= date('Y-m-d'); ?>" class="form-control input-sm" required></div>
                <div class="col-sm-2 col-xs-6 form-group"><label class="small">لحد (فاضي = خالص)</label><input type="date" name="until" class="form-control input-sm"></div>
                <div class="col-sm-3 col-xs-12 form-group"><label class="small">السبب</label><select name="reason" class="form-control input-sm" required><option value="">— اختار —</option><?php foreach (dse_churn_reasons() as $k => $r) { ?><option value="<?= $k; ?>"><?= html_escape($r[0]); ?></option><?php } ?></select></div>
                <div class="col-sm-5 col-xs-12 form-group"><label class="small">حصل إيه</label><input name="note" class="form-control input-sm" required placeholder="مسافر لحد آخر الشهر / قال مش هيكمل بعد الباقة دي …"></div>
              </div>
              <button class="btn btn-warning btn-sm">⏸ وقّف العميل</button>
              <span class="small text-muted">الأدمن بس. الوقف الخالص بيعلّمه "مش هيجدد". مفيش حاجة بتتمسح.</span>
            <?= form_close(); ?>
          </details>
        <?php } ?>
        <?php if (!empty($pauses) && (count($pauses) > 1 || empty($paused))) { ?>
          <div class="small text-muted mbot10">وقفات قبل كده: <?php foreach ($pauses as $q) { if (!empty($paused) && $q['id'] === $paused['id']) { continue; } echo dse_day($q['start_date']) . ' ← ' . ($q['end_date'] ? dse_day($q['end_date']) : 'خالص') . ' · '; } ?></div>
        <?php } ?>
      </div>

      <!-- ===== بطاقة العميل: الأرقام اللي بتدور عليها في ثانية ===== -->
      <div class="col-md-12">
        <div class="panel_s"><div class="panel-body dse-card">
          <div class="row">
            <div class="col-sm-3 col-xs-6">
              <div class="dse-stat">
                <div class="dse-stat-num"><?= (int) $vis['done']; ?></div>
                <div>🎬 مرة جه يصوّر</div>
                <small class="text-muted">
                  <?= $vis['last_done'] ? 'آخر مرة ' . dse_day($vis['last_done']) : 'مصوّرش لسه'; ?>
                  <?= $vis['shot'] > 0 ? ' · اتصوّر ' . dse_num($vis['shot']) : ''; ?>
                  <?= $vis['no_show'] ? ' · <span class="text-danger">مجاش ' . (int) $vis['no_show'] . '</span>' : ''; ?>
                  <?= $vis['booked'] ? ' · محجوز ' . (int) $vis['booked'] : ''; ?>
                </small>
              </div>
            </div>
            <div class="col-sm-3 col-xs-6">
              <div class="dse-stat">
                <?php
                // الرصيد الباقي من كل الباقات المفتوحة مع بعض (مش الباقة اللي بتخلص الأول بس) — الأنواع اللي ليها رصيد فعلًا
                $agg = []; $per = []; $last_end = null;
                foreach ($open_pkgs as $op) {
                    $pp = [];
                    foreach ($balances[$op['id']] ?? [] as $type => $b) {
                        if ($b['total'] <= 0) { continue; }
                        $agg[$type] = ($agg[$type] ?? 0) + $b['remaining'];
                        $pp[] = dse_num($b['remaining']) . ' ' . dse_unit($type);
                    }
                    $per[] = html_escape($op['name']) . ' (' . dse_day($op['start_date']) . '→' . dse_day($op['end_date']) . '): ' . ($pp ? implode(' · ', $pp) : 'خلصت');
                    if (!$last_end || $op['end_date'] > $last_end) { $last_end = $op['end_date']; }
                }
                ?>
                <?php if ($open_pkgs) { ?>
                  <div class="dse-stat-num dse-stat-sm">
                    <?php $parts = []; foreach ($agg as $type => $r) { $parts[] = '<b>' . dse_num($r) . '</b> ' . dse_unit($type); } echo $parts ? implode(' · ', $parts) : '<span class="text-muted">0 — خلصت</span>'; ?>
                  </div>
                  <div>فاضل من <?= count($open_pkgs) > 1 ? count($open_pkgs) . ' باقات' : 'الباقة'; ?></div>
                  <small class="text-muted"><?= count($open_pkgs) > 1 ? implode('<br>', $per) : html_escape($open_pkgs[0]['name']) . ' · لحد ' . dse_day($open_pkgs[0]['end_date']); ?></small>
                <?php } else { ?>
                  <div class="dse-stat-num text-warning">—</div>
                  <div>مفيش باقة شغالة</div>
                  <small class="text-muted">الباقة بتتفعل لما تتسجل عليها دفعة</small>
                <?php } ?>
              </div>
            </div>
            <div class="col-sm-3 col-xs-6">
              <div class="dse-stat <?= $money['left'] > 0.5 ? 'is-warn' : ''; ?>">
                <?php if ($money['packages']) { ?>
                  <div class="dse-stat-num dse-stat-sm"><?= $money['left'] > 0.5 ? '<span class="text-danger">' . dse_money($money['left']) . '</span>' : '✅ خالص'; ?></div>
                  <div><?= $money['left'] > 0.5 ? 'باقي عليه' : 'الفلوس'; ?></div>
                  <small class="text-muted">مدفوع <?= dse_money($money['paid']); ?> من <?= dse_money($money['price']); ?><?= $money['packages'] > 1 ? ' (' . (int) $money['packages'] . ' باقات مفتوحة)' : ''; ?></small>
                <?php } else { ?>
                  <div class="dse-stat-num text-muted">—</div>
                  <div>الفلوس</div>
                  <small class="text-muted">مفيش باقة مفتوحة</small>
                <?php } ?>
              </div>
            </div>
            <div class="col-sm-3 col-xs-6">
              <div class="dse-stat <?= $money['overdue'] ? 'is-danger' : ''; ?>">
                <?php if ($money['next']) { $nx = $money['next']; ?>
                  <div class="dse-stat-num dse-stat-sm"><?= dse_money($nx['amount']); ?></div>
                  <div>📅 القسط الجاي <?= dse_day($nx['due_date']); ?>
                    <span class="label label-<?= $ist[$nx['state']][1]; ?>"><?= $ist[$nx['state']][0]; ?><?= $nx['state'] === 'overdue' ? ' ' . (-(int) $nx['days']) . ' يوم' : ''; ?></span></div>
                  <small class="text-muted">فاضل <?= (int) $money['unpaid_count']; ?> قسط<?= $money['overdue'] ? ' · <span class="text-danger">' . (int) $money['overdue'] . ' متأخر (' . dse_money($money['overdue_amount']) . ')</span>' : ''; ?></small>
                <?php } elseif ($next) { ?>
                  <div class="dse-stat-num dse-stat-sm"><?= dse_day($next['start_at']); ?></div>
                  <div>📅 الجلسة الجاية <?= dse_time($next['start_at']); ?></div>
                  <small class="text-muted"><?= html_escape($next['studio']); ?></small>
                <?php } else { ?>
                  <div class="dse-stat-num text-muted">—</div>
                  <div>📅 الأقساط</div>
                  <small class="text-muted"><?= $money['left'] > 0.5 ? 'عليه باقي بس مفيش مواعيد أقساط متحددة' : 'مفيش أقساط مستنية'; ?></small>
                <?php } ?>
              </div>
            </div>
          </div>
          <?php if ($package && $paid < 0.999) { ?>
            <div class="alert alert-warning dse-alert">
              💰 دافع <b><?= (int) round($paid * 100); ?>%</b> من الباقة (<?= dse_money($package['price'] * $paid); ?> من <?= dse_money($package['price']); ?>) —
              الشغل اللي اتسلّم: <?php foreach ($delivered as $t => $d) { if ($d['total'] > 0) { echo dse_num($d['done']) . '/' . dse_num($d['total']) . ' ' . dse_unit($t) . ' (' . (int) round($d['ratio'] * 100) . '%) &nbsp; '; } } ?>
            </div>
          <?php } ?>
          <?php if ($money['next'] && $next) { ?><div class="small text-muted mtop5">📅 الجلسة الجاية: <?= dse_day($next['start_at']) . ' ' . dse_time($next['start_at']) . ' — ' . html_escape($next['studio']); ?></div><?php } ?>
        </div></div>
      </div>

      <!-- ===== التابات ===== -->
      <div class="col-md-12">
        <div class="panel_s"><div class="panel-body">
          <ul class="nav nav-tabs dse-tabs" role="tablist">
            <li class="active"><a href="#tab-pkg" data-toggle="tab">📦 الباقات والفلوس <?= $money['overdue'] ? '<span class="badge dse-badge-danger">' . (int) $money['overdue'] . '</span>' : ''; ?></a></li>
            <li><a href="#tab-sessions" data-toggle="tab">🎬 الجلسات <span class="badge"><?= (int) $vis['done']; ?></span></a></li>
            <li><a href="#tab-content" data-toggle="tab">📝 المحتوى والنشر</a></li>
            <li><a href="#tab-wa" data-toggle="tab">💬 الواتساب <?= $client['wa_group_jid'] ? '' : '<span class="label label-warning">مش متربط</span>'; ?></a></li>
            <?php if (is_admin() && isset($data_counts)) { ?><li><a href="#tab-admin" data-toggle="tab">⚙️ إدارة</a></li><?php } ?>
          </ul>

          <div class="tab-content dse-tab-content">

          <!-- ===================== الباقات والفلوس ===================== -->
          <div class="tab-pane active" id="tab-pkg">
          <span id="packages"></span>
          <?php
          $render_pkg = function ($p) use ($pkg_invoices, $pkg_paid, $balances, $pkg_services, $pkg_payments, $pkg_installments, $pkg_events, $pkg_busy, $can_pkg, $can_book, $inv_status, $inv_name, $ist, $pay_modes, $free_invoices) {
              $open   = in_array($p['status'], ['pending', 'active'], true);
              $pinv   = $pkg_invoices[$p['id']] ?? [];
              $paidv  = $pkg_paid[$p['id']] ?? 0;
              $left   = round((float) $p['price'] - $paidv, 2);
              $insts  = $pkg_installments[$p['id']] ?? [];
              $pays   = $pkg_payments[$p['id']] ?? [];
              $svcs   = $pkg_services[$p['id']] ?? [];
              $events = $pkg_events[$p['id']] ?? [];
              $bal    = $balances[$p['id']] ?? [];
              $gdays  = isset($p['grace_days']) && $p['grace_days'] !== null && $p['grace_days'] !== '' ? (int) $p['grace_days'] : (int) (get_option('dse_grace_days') !== '' ? get_option('dse_grace_days') : 15);
              $gend   = date('Y-m-d', strtotime($p['end_date'] . ' +' . $gdays . ' days'));
              $next_i = null; $overdue_n = 0; $unpaid_n = 0;
              foreach ($insts as $x) { if ($x['state'] === 'paid') { continue; } $unpaid_n++; if ($x['state'] === 'overdue') { $overdue_n++; } if (!$next_i) { $next_i = $x; } }
              $gleft = array_sum(array_map(function ($b) { return $b['total'] - $b['used']; }, $bal));
              ?>
            <div class="dse-pkg <?= $open ? '' : 'is-closed'; ?>">
              <div class="dse-pkg-head">
                <b><?= html_escape($p['name']); ?></b> · <?= dse_money($p['price']); ?> · <?= dse_day($p['start_date']); ?> ← <?= dse_day($p['end_date']); ?>
                <span class="label label-<?= ['pending' => 'warning', 'active' => 'success', 'expired' => 'default', 'cancelled' => 'default'][$p['status']]; ?>"><?= dse_package_statuses()[$p['status']]; ?></span>
                <?php if (!empty($p['historic'])) { ?><span class="label label-default">قديمة — قبل السيستم</span><?php } ?>
                <?php if (!empty($p['promise_date'])) { $plate = $p['promise_date'] < date('Y-m-d'); $pleft = max(0, (float) $p['promise_target'] - $paidv); ?>
                  <?php if ($pleft > 0.5) { ?><span class="label label-<?= $plate ? 'danger' : 'info'; ?>"><?= $plate ? '⛔ كان واعد يدفع ' . dse_money($pleft) . ' يوم ' . dse_day($p['promise_date']) . ' ومدفعش — مفيش حجز جديد' : '🤝 على وعد دفع ' . dse_money($pleft) . ' يوم ' . dse_day($p['promise_date']); ?></span><?php } ?>
                <?php } ?>
                <?php if ($p['status'] === 'active' && $p['end_date'] < date('Y-m-d')) { ?><span class="label label-warning">⏳ فترة سماح لحد <?= dse_day($gend); ?> علشان الرصيد اللي فاضل<?= isset($p['grace_days']) && $p['grace_days'] !== null && $p['grace_days'] !== '' ? ' (اتمدّت)' : ''; ?></span><?php } ?>
              </div>

              <!-- 3 أرقام: الرصيد · الفلوس · الأقساط -->
              <div class="row dse-kpis">
                <div class="col-sm-4">
                  <div class="dse-kpi-label">الرصيد (اتستخدم / الكل)</div>
                  <?php if (!empty($p['historic']) && $gleft <= 0.001) { ?>
                    <span class="dse-chip">الرصيد الباقي: 0 — اتصرفت كلها<?= $bal ? ' (' . implode(' · ', array_map(function ($t, $b) { return dse_num($b['total']) . ' ' . dse_unit($t); }, array_keys($bal), $bal)) . ')' : ''; ?></span>
                  <?php } else { foreach ($bal as $t => $b) { ?>
                    <span class="dse-chip"><?= dse_type_name($t); ?>: <?= dse_num($b['used']); ?>/<?= dse_num($b['total']); ?><?= $b['reserved'] > 0 ? ' <span class="text-muted">(محجوز ' . dse_num($b['reserved']) . ')</span>' : ''; ?></span>
                  <?php } } ?>
                </div>
                <div class="col-sm-4">
                  <div class="dse-kpi-label">الفلوس</div>
                  <div class="dse-bar"><div style="width:<?= $p['price'] > 0 ? min(100, round($paidv / $p['price'] * 100)) : 100; ?>%"></div></div>
                  <?php if (!empty($p['historic']) && !$pinv) { ?><div class="small text-muted">اتدفعت برا السيستم — لو عايز تعرف دفع كام سجّل دفعاته أو اربط فواتيره</div><?php } else { ?>
                  <div class="small">مدفوع <b><?= dse_money($paidv); ?></b> من <?= dse_money($p['price']); ?>
                    <?= $left > 0.5 ? ' · <span class="text-danger bold">الباقي ' . dse_money($left) . '</span>' : ' · ✅ خالص'; ?>
                    <?= $pays ? ' · ' . count($pays) . ' دفعة' : ''; ?></div><?php } ?>
                </div>
                <div class="col-sm-4">
                  <div class="dse-kpi-label">الأقساط</div>
                  <?php if ($next_i) { ?>
                    <div class="small">الجاي: <b><?= dse_day($next_i['due_date']); ?></b> — <b><?= dse_money($next_i['unpaid']); ?></b>
                      <span class="label label-<?= $ist[$next_i['state']][1]; ?>"><?= $ist[$next_i['state']][0]; ?><?= $next_i['state'] === 'overdue' ? ' ' . (-(int) $next_i['days']) . ' يوم' : ''; ?></span></div>
                    <div class="small text-muted">فاضل <?= $unpaid_n; ?> من <?= count($insts); ?><?= $overdue_n ? ' · <span class="text-danger">' . $overdue_n . ' متأخر</span>' : ''; ?></div>
                  <?php } elseif ($insts) { ?>
                    <div class="small">✅ كل الأقساط (<?= count($insts); ?>) اتدفعت</div>
                  <?php } else { ?>
                    <div class="small text-muted"><?= $left > 0.5 ? 'مفيش مواعيد أقساط متحددة' : '—'; ?></div>
                  <?php } ?>
                </div>
              </div>

              <?php if ($svcs) { ?>
                <div class="dse-kpi-label mtop5">الخدمات جوه الباقة</div>
                <?php foreach ($svcs as $sv) { $sst = dse_service_statuses()[$sv['status']] ?? ['', 'default']; ?>
                  <div class="dse-row" style="padding:4px 0">
                    <b><?= dse_services()[$sv['service']]['label'] ?? $sv['service']; ?></b><?= $sv['title'] ? ' — ' . html_escape($sv['title']) : ''; ?>
                    <?php if ($sv['service'] === 'ads') { ?>
                      · ميزانية <?= dse_money($sv['ad_budget']); ?> + أتعاب <?= dse_money($sv['amount']); ?><?= $sv['platforms'] ? ' · ' . html_escape(dse_platforms_label($sv['platforms'])) : ''; ?>
                    <?php } else { ?> · <?= dse_money($sv['amount']); ?><?php } ?>
                    <span class="label label-<?= $sst[1]; ?>"><?= $sst[0]; ?></span>
                    <?= $sv['note'] ? '<span class="small text-muted"> — ' . html_escape($sv['note']) . '</span>' : ''; ?>
                    <?php if ($can_pkg && $p['status'] !== 'cancelled') { ?>
                      <?= form_open(admin_url('dse_studio/service/' . $sv['id'] . '/status'), ['class' => 'form-inline inline-block']); ?>
                        <select name="status" class="form-control input-sm" onchange="this.form.submit()"><?php foreach (dse_service_statuses() as $k => $l) { if ($k === 'running' && $sv['service'] !== 'ads') { continue; } ?><option value="<?= $k; ?>" <?= $sv['status'] === $k ? 'selected' : ''; ?>><?= $l[0]; ?></option><?php } ?></select>
                      <?= form_close(); ?>
                      <?= form_open(admin_url('dse_studio/service/' . $sv['id'] . '/remove'), ['class' => 'inline-block', 'onsubmit' => "return confirm('تشيل الخدمة دي؟ سعر الباقة هيقل بيها')"]); ?><button class="btn btn-link btn-xs text-danger">شيلها</button><?= form_close(); ?>
                    <?php } ?>
                  </div>
                <?php } ?>
              <?php } ?>

              <!-- مواعيد الأقساط -->
              <?php if ($insts || ($can_pkg && $p['status'] !== 'cancelled' && $left > 0.5)) { ?>
                <details class="dse-box" <?= $overdue_n || ($next_i && in_array($next_i['state'], ['due', 'partial'], true)) ? 'open' : ''; ?>>
                  <summary>📅 مواعيد الأقساط<?= $insts ? ' (' . count($insts) . ')' : ''; ?><?= $overdue_n ? ' — <span class="text-danger">' . $overdue_n . ' متأخر</span>' : ''; ?></summary>
                  <?php foreach ($insts as $x) { $sx = $ist[$x['state']]; ?>
                    <div class="dse-inst"><?= dse_day($x['due_date']); ?> — <b><?= dse_money($x['amount']); ?></b>
                      <span class="label label-<?= $sx[1]; ?>"><?= $sx[0]; ?><?= $x['state'] === 'overdue' ? ' ' . (-(int) $x['days']) . ' يوم' : ''; ?></span>
                      <?= $x['state'] === 'partial' || ($x['state'] !== 'paid' && $x['unpaid'] < (float) $x['amount'] - 0.5) ? '<span class="text-muted">فاضل ' . dse_money($x['unpaid']) . '</span>' : ''; ?>
                      <?= $x['note'] ? '<span class="text-muted">· ' . html_escape($x['note']) . '</span>' : ''; ?>
                      <?php if ($can_pkg) { ?><?= form_open(admin_url('dse_studio/installments/' . $p['id'] . '/delete'), ['class' => 'inline-block', 'onsubmit' => "return confirm('تشيل ميعاد القسط ده؟')"]); ?><input type="hidden" name="id" value="<?= (int) $x['id']; ?>"><button class="btn btn-link btn-xs text-danger">✕</button><?= form_close(); ?><?php } ?>
                    </div>
                  <?php } ?>
                  <?php if ($can_pkg && $p['status'] !== 'cancelled') { ?>
                    <details class="dse-box dse-box-sm"><summary>➕ حط ميعاد قسط (هيجيلكم تنبيه يومها)</summary>
                      <?= form_open(admin_url('dse_studio/installments/' . $p['id'] . '/add'), ['class' => 'form-inline']); ?>
                        <input type="date" name="due_date" class="form-control input-sm" required>
                        <input type="number" name="amount" min="1" step="0.01" class="form-control input-sm" placeholder="المبلغ" style="width:110px" value="<?= max(0, round($p['price'] - $paidv)); ?>" required>
                        <input name="note" class="form-control input-sm" placeholder="ملاحظة" style="width:130px">
                        <button class="btn btn-primary btn-xs">احفظ</button>
                      <?= form_close(); ?>
                      <?= form_open(admin_url('dse_studio/installments/' . $p['id'] . '/split'), ['class' => 'form-inline mtop5']); ?>
                        <span>أو قسّم الباقي (<?= dse_money(max(0, $left)); ?>) على</span>
                        <select name="count" class="form-control input-sm"><?php for ($n = 2; $n <= 12; $n++) { ?><option value="<?= $n; ?>"><?= $n; ?> أقساط شهرية</option><?php } ?></select>
                        <span>أولها</span> <input type="date" name="first_date" value="<?= date('Y-m-d', strtotime('+1 month')); ?>" class="form-control input-sm" required>
                        <button class="btn btn-default btn-xs" onclick="return confirm('الأقساط اللي لسه متدفعتش هتتشال وتتعمل من جديد')">قسّم</button>
                      <?= form_close(); ?>
                    </details>
                  <?php } ?>
                </details>
              <?php } ?>

              <?php if ($can_pkg && ($p['status'] === 'pending' || ($p['status'] === 'active' && !empty($p['promise_date']) && is_admin()))) { $ext = $p['status'] === 'active'; $maxd = max(1, (int) (get_option('dse_promise_max_days') ?: 14)); ?>
                <details class="dse-box" <?= $p['status'] === 'pending' ? 'open' : ''; ?>><summary><b><?= $ext ? '🤝 مدّ وعد الدفع (أدمن)' : '🤝 هيدفع كمان كام يوم؟ فعّلها على وعد دفع'; ?></b></summary>
                  <p class="small text-muted"><?= $ext ? 'غيّر ميعاد الدفع — القسط بيتعدل معاه.' : 'الباقة بتشتغل دلوقتي وتقدر تحجز وتصوّر، ويتعمل قسط بالمبلغ في ميعاد الوعد (التذكير بيوصل لوحده). لو الميعاد عدّى ومدفعش: الحجوزات اللي اتعملت بتفضل، بس مفيش حجز جديد لحد ما يدفع.'; ?></p>
                  <?= form_open(admin_url('dse_studio/promise_package/' . $p['id']), ['class' => 'form-inline']); ?>
                    <label class="small">هيدفع يوم</label>
                    <input type="date" name="pay_date" class="form-control input-sm" required min="<?= date('Y-m-d'); ?>" max="<?= date('Y-m-d', strtotime('+' . $maxd . ' days')); ?>" value="<?= $ext ? html_escape($p['promise_date']) : date('Y-m-d', strtotime('+3 days')); ?>">
                    <label class="small">مبلغ</label>
                    <input type="number" name="amount" min="1" step="any" class="form-control input-sm" style="width:120px" value="<?= $ext ? round(max(0, (float) $p['promise_target'] - $paidv)) : round(max(0, $left)); ?>" <?= $ext ? '' : 'required'; ?>>
                    <input name="note" class="form-control input-sm" placeholder="ملاحظة (مثلًا: هيحوّل فودافون كاش)" style="min-width:200px">
                    <button class="btn btn-info btn-sm"><?= $ext ? 'مدّ الوعد' : '🤝 فعّل على وعد دفع'; ?></button>
                  <?= form_close(); ?>
                </details>
              <?php } ?>

              <!-- سجّل دفعة -->
              <?php if ($left > 0.5 && $can_pkg && $p['status'] !== 'cancelled') { ?>
                <details class="dse-box dse-box-pay" <?= $open ? 'open' : ''; ?>>
                  <summary>💵 <?= $open ? 'سجّل دفعة (قسط)' : 'سجّل دفعة على الباقة دي (حتى لو خلصت)'; ?> — الباقي <?= dse_money($left); ?></summary>
                  <?= form_open(admin_url('dse_studio/record_payment/' . $p['id'])); ?>
                    <div class="row">
                      <div class="col-xs-6 col-sm-3 form-group"><label>المبلغ</label><input type="number" name="amount" min="1" max="<?= $left; ?>" step="0.01" value="<?= $next_i ? min($left, (float) $next_i['unpaid']) : $left; ?>" class="form-control" required></div>
                      <div class="col-xs-6 col-sm-3 form-group"><label>التاريخ</label><input type="date" name="date" value="<?= $open ? date('Y-m-d') : min(date('Y-m-d'), $p['end_date']); ?>" max="<?= date('Y-m-d'); ?>" class="form-control"></div>
                      <div class="col-xs-6 col-sm-3 form-group"><label>طريقة الدفع</label><select name="paymentmode" class="form-control"><?php foreach ($pay_modes as $pm) { ?><option value="<?= (int) $pm['id']; ?>"><?= html_escape($pm['name']); ?></option><?php } ?></select></div>
                      <div class="col-xs-6 col-sm-3 form-group"><label>ملاحظة</label><input name="note" class="form-control" placeholder="القسط التاني…"></div>
                    </div>
                    <button class="btn btn-success btn-sm">سجّل الدفعة</button>
                    <span class="small text-muted">بتتسجل على فاتورة الباقة في Perfex (ولو مفيش فاتورة بتتعمل لوحدها بالباقي). سجّل كل قسط لوحده وقت ما يتدفع — مفيش حد للعدد.</span>
                  <?= form_close(); ?>
                </details>
              <?php } ?>

              <!-- سجل الفلوس: الدفعات والفواتير والتعديلات -->
              <details class="dse-box">
                <summary>📜 سجل الباقة — <?= count($pays); ?> دفعة · <?= count($pinv); ?> فاتورة<?= $events ? ' · ' . count($events) . ' تعديل' : ''; ?></summary>
                <?php if ($pays) { ?>
                  <div class="small mtop5"><b>الدفعات (<?= count($pays); ?>):</b>
                    <?php foreach ($pays as $n => $py) { ?>
                      <div>💵 <?= $n + 1; ?>) <b><?= dse_money($py['amount']); ?></b> · <?= dse_day($py['date']); ?><?= !empty($py['mode_name']) ? ' · ' . html_escape($py['mode_name']) : ''; ?><?= $py['note'] ? ' — ' . html_escape($py['note']) : ''; ?></div>
                    <?php } ?>
                  </div>
                <?php } ?>
                <div class="small mtop5"><b>الفواتير:</b>
                <?php foreach ($pinv as $i) { ?>
                  <div class="text-muted">
                    🧾 <a href="<?= admin_url('invoices/list_invoices/' . $i['invoice_id']); ?>" target="_blank"><?= html_escape($inv_name(['id' => $i['invoice_id'], 'prefix' => $i['prefix'], 'number' => $i['number']])); ?></a>
                    <?= $i['note'] ? '(' . html_escape($i['note']) . ')' : ''; ?> — <?= dse_money($i['paid']); ?> من <?= dse_money($i['total']); ?>
                    · <?= $inv_status[(int) $i['status']] ?? ''; ?>
                    <?php if ($can_pkg && $p['status'] !== 'cancelled') { ?>
                      <?= form_open(admin_url('dse_studio/unlink_invoice/' . $p['id'] . '/' . $i['invoice_id']), ['class' => 'inline-block', 'onsubmit' => "return confirm('تشيل الفاتورة دي من الباقة؟')"]); ?><button class="btn btn-link btn-xs">شيلها</button><?= form_close(); ?>
                    <?php } ?>
                  </div>
                <?php } ?>
                <?php if (!$pinv) { ?><div class="text-muted">مفيش فواتير متربطة لسه</div><?php } ?>
                </div>
                <?php if ($can_pkg && $p['status'] !== 'cancelled') { ?>
                  <details class="dse-box dse-box-sm">
                    <summary>🧾 اربط فاتورة عملتها في Perfex (اختياري — لأي باقة حتى القديمة)</summary>
                    <p class="small text-muted">لو عامل فاتورة بنفسك في Perfex (قسط أو فرق ترقية) اربطها هنا — السيستم بيجمع المدفوع من كل الفواتير.</p>
                    <?= form_open(admin_url('dse_studio/link_invoice/' . $p['id']), ['class' => 'form-inline']); ?>
                      <select name="invoice_id" class="form-control input-sm" required>
                        <option value="">اربط فاتورة (قسط / دفعة)…</option>
                        <?php foreach ($free_invoices as $i) { ?><option value="<?= (int) $i['id']; ?>"><?= html_escape($inv_name($i)) . ' — ' . dse_money($i['total']) . ' — ' . ($inv_status[(int) $i['status']] ?? ''); ?></option><?php } ?>
                      </select>
                      <input name="note" class="form-control input-sm" placeholder="ملاحظة (القسط التاني…)" style="width:150px">
                      <button class="btn btn-default btn-xs">اربط</button>
                    <?= form_close(); ?>
                  </details>
                <?php } ?>
                <?php if ($events) { ?>
                  <div class="small mtop5"><b>التعديلات:</b>
                    <?php foreach ($events as $e) {
                        $oi = json_decode((string) $e['old_items'], true) ?: [];
                        $ni = json_decode((string) $e['new_items'], true) ?: [];
                        $ch = [];
                        foreach ($ni as $t => $q) { if (($oi[$t] ?? 0) != $q) { $ch[] = dse_type_name($t) . ' ' . dse_num($oi[$t] ?? 0) . '←' . dse_num($q); } }
                        if ($e['old_price'] != $e['new_price']) { $ch[] = 'السعر ' . dse_money($e['old_price']) . ' ← ' . dse_money($e['new_price']); }
                        if ($e['old_end_date'] != $e['new_end_date']) { $ch[] = ($e['event'] === 'grace' ? 'من ' . dse_day($e['old_end_date']) . ' ' : '') . 'لحد ' . dse_day($e['new_end_date']); } ?>
                      <div><?= in_array($e['event'], ['renew', 'grace', 'service', 'fix', 'promise', 'promise_extend', 'promise_kept'], true) ? '' : '⬆️ '; ?><?= ['upgrade' => 'ترقية', 'downgrade' => 'تخفيض', 'edit' => 'تعديل', 'renew' => '🔄 تجديد', 'grace' => '⏳ مدّ السماح', 'service' => '➕ خدمة', 'fix' => '🛠 تصحيح', 'promise' => '🤝 وعد دفع', 'promise_extend' => '🤝 مدّ الوعد', 'promise_kept' => '✅ الوعد اتنفذ'][$e['event']] ?? $e['event']; ?> <?= dse_day($e['created_at']); ?>:
                        <?= implode(' · ', $ch); ?><?= $e['note'] ? ' — ' . html_escape($e['note']) : ''; ?></div>
                    <?php } ?>
                  </div>
                <?php } ?>
              </details>

              <!-- إدارة الباقة: كل الفورمات التانية في مكان واحد -->
              <?php if ($can_pkg || staff_can('delete', DSE_STUDIO_MODULE_NAME)) { ?>
              <details class="dse-box dse-box-manage">
                <summary>⚙️ إدارة الباقة — <?= $open ? 'خدمة · ترقية · سماح · تجديد · تعديل · إلغاء' : 'سماح · تجديد · تعديل · مسح'; ?></summary>
                <?php if ($open && $can_pkg) { ?>
                  <details class="dse-box">
                    <summary>➕ ضيف خدمة (إعلانات ممولة / ويب سايت / أبلكيشن / أوتوميشن)</summary>
                    <?= form_open(admin_url('dse_studio/add_service/' . $p['id'])); ?>
                      <div class="row">
                        <div class="col-xs-12 col-sm-4 form-group"><label>الخدمة</label>
                          <select name="service" class="form-control" onchange="this.form.querySelectorAll('.dse-ads-only').forEach(function(e){e.style.display=this.value==='ads'?'':'none'},this)">
                            <?php foreach (dse_services() as $k => $x) { ?><option value="<?= $k; ?>"><?= $x['label']; ?></option><?php } ?>
                          </select></div>
                        <div class="col-xs-12 col-sm-8 form-group"><label>الوصف (اختياري)</label><input name="title" class="form-control" placeholder="حملة حجوزات نوفمبر / موقع العيادة / بوت حجز واتساب…"></div>
                        <div class="col-xs-6 col-sm-4 form-group dse-ads-only"><label>ميزانية الإعلانات للمنصة (ج.م)</label><input type="number" min="0" name="ad_budget" class="form-control" placeholder="10000"></div>
                        <div class="col-xs-6 col-sm-4 form-group"><label>أتعاب الشركة / سعر الخدمة (ج.م)</label><input type="number" min="0" name="amount" class="form-control" placeholder="2500"></div>
                        <div class="col-xs-12 col-sm-4 form-group dse-ads-only"><label>المنصات</label><select name="platforms" class="form-control"><?php foreach (dse_ad_platform_sets() as $k => $l) { ?><option value="<?= $k; ?>"><?= $l; ?></option><?php } ?></select></div>
                        <div class="col-xs-12 col-sm-6 form-group"><label>سعر الباقة</label><select name="raise" class="form-control"><option value="1">يزيد بسعر الخدمة (ترقية — العميل هيدفع الفرق)</option><option value="0">زي ما هو (السعر متفق عليه جوه الباقة)</option></select></div>
                        <div class="col-xs-12 col-sm-6 form-group"><label>ملاحظة</label><input name="note" class="form-control"></div>
                      </div>
                      <button class="btn btn-primary btn-sm">ضيف الخدمة</button>
                    <?= form_close(); ?>
                  </details>
                  <details class="dse-box">
                    <summary>⬆️ ترقية / تعديل الباقة</summary>
                    <?= form_open(admin_url('dse_studio/upgrade_package/' . $p['id'])); ?>
                      <p class="small text-muted">اكتب <b>الإجمالي الجديد</b> لكل خدمة و<b>السعر الجديد للباقة كلها</b> — اللي اتصوّر واتنشر بيفضل محسوب.</p>
                      <div class="row">
                        <?php foreach (dse_types() as $t => $info) { $cur = $bal[$t] ?? null; ?>
                          <div class="col-xs-4 form-group"><label><?= $info['name']; ?></label>
                            <input type="number" name="items[<?= $t; ?>]" min="<?= $cur ? $cur['used'] + $cur['reserved'] : 0; ?>" step="0.5" value="<?= $cur ? dse_num($cur['total']) : 0; ?>" class="form-control"></div>
                        <?php } ?>
                        <div class="col-xs-6 form-group"><label>السعر الجديد للباقة (ج.م)</label><input type="number" name="price" min="0" value="<?= (float) $p['price']; ?>" class="form-control" required></div>
                        <div class="col-xs-6 form-group"><label>مدّ المدة (أيام)</label><input type="number" name="extend_days" min="0" value="0" class="form-control"></div>
                        <div class="col-xs-12 form-group"><label>فاتورة الفرق (اعملها في Perfex الأول)</label>
                          <select name="invoice_id" class="form-control">
                            <option value="">— بعدين —</option>
                            <?php foreach ($free_invoices as $i) { ?><option value="<?= (int) $i['id']; ?>"><?= html_escape($inv_name($i)) . ' — ' . dse_money($i['total']) . ' — ' . ($inv_status[(int) $i['status']] ?? ''); ?></option><?php } ?>
                          </select></div>
                        <div class="col-xs-12 form-group"><input name="note" class="form-control" placeholder="ملاحظة (اختياري)"></div>
                      </div>
                      <button class="btn btn-primary btn-sm">احفظ الترقية</button>
                    <?= form_close(); ?>
                  </details>
                <?php } ?>

                <?php if ($can_pkg && in_array($p['status'], ['active', 'expired'], true) && (!empty($p['historic']) || $gleft > 0.001)) { ?>
                  <details class="dse-box">
                    <summary>⏳ مدّ فترة السماح — <?= $gend >= date('Y-m-d') && $gleft > 0.001 ? 'دلوقتي لحد ' . dse_day($gend) : 'خلصت'; ?></summary>
                    <?= form_open(admin_url('dse_studio/extend_grace/' . $p['id'])); ?>
                      <p class="small text-muted">للعميل اللي محتاج وقت أكتر يخلص الريلز والتصميمات اللي فاضلة — الباقة بتفضل (أو بترجع) شغالة وتقدر تحجز له لحد آخر يوم. <b>مفيش رسالة بتتبعت للعميل.</b></p>
                      <div class="row">
                        <div class="col-xs-6 col-sm-3 form-group"><label>المدة</label>
                          <select name="weeks" class="form-control"><option value="1">أسبوع</option><option value="2">أسبوعين</option><option value="3">3 أسابيع</option><option value="4">4 أسابيع</option></select></div>
                        <?php if (!empty($p['historic'])) { ?>
                          <?php foreach (dse_types() as $t => $info) { ?>
                            <div class="col-xs-6 col-sm-2 form-group"><label>فاضله <?= $info['name']; ?></label><input type="number" name="left[<?= $t; ?>]" min="0" step="0.5" value="<?= dse_num(max(0, ($bal[$t]['total'] ?? 0) - ($bal[$t]['used'] ?? 0))); ?>" class="form-control"></div>
                          <?php } ?>
                        <?php } ?>
                        <div class="col-xs-12 col-sm-<?= !empty($p['historic']) ? '3' : '9'; ?> form-group"><label>السبب (اختياري)</label><input name="note" class="form-control" placeholder="العميل كان مسافر…"></div>
                      </div>
                      <?php if (!empty($p['historic'])) { ?><p class="small text-muted">باقة قديمة: اكتب العميل لسه فاضله كام ريل / تصميم من الباقة دي — هو ده الرصيد اللي هيتحجز عليه.</p><?php } ?>
                      <button class="btn btn-warning btn-sm">مدّ</button>
                    <?= form_close(); ?>
                  </details>
                <?php } ?>

                <?php if ($can_pkg && in_array($p['status'], ['active', 'expired', 'pending'], true)) { $days = (int) round((strtotime($p['end_date']) - strtotime($p['start_date'])) / 86400) + 1; ?>
                  <details class="dse-box">
                    <summary>🔄 جدّد الاشتراك (الشهر الجاي)</summary>
                    <?= form_open(admin_url('dse_studio/renew_package/' . $p['id'])); ?>
                      <p class="small text-muted">باقة جديدة بنفس الخدمات والسعر (الإعلانات بتتجدد، والويب سايت والأبلكيشن والأوتوميشن لأ) — بتبدأ بعد ما دي تخلص، وبتتفعل لما تسجّل الدفعة عليها. اللي فاضل في الباقة دي بيفضل فيها لحد آخر يوم.</p>
                      <div class="row">
                        <div class="col-xs-6 col-sm-3 form-group"><label>تبدأ</label><input type="date" name="start_date" value="<?= max(date('Y-m-d'), date('Y-m-d', strtotime($p['end_date'] . ' +1 day'))); ?>" class="form-control"></div>
                        <div class="col-xs-6 col-sm-3 form-group"><label>المدة (أيام)</label><input type="number" name="validity_days" min="1" value="<?= $days; ?>" class="form-control"></div>
                        <?php $oneoff = array_sum(array_map(function ($x) { return empty(dse_services()[$x['service']]['monthly']) ? (float) $x['amount'] + (float) $x['ad_budget'] : 0; }, $svcs)); ?>
                        <div class="col-xs-12 col-sm-6 form-group"><label>السعر (ج.م)<?= $oneoff > 0 ? ' <span class="small text-muted">— من غير ' . dse_money($oneoff) . ' خدمات مرة واحدة</span>' : ''; ?></label><input type="number" name="price" min="0" value="<?= max(0, (float) $p['price'] - $oneoff); ?>" class="form-control"></div>
                        <?php foreach (dse_types() as $t => $info) { ?>
                          <div class="col-xs-4 form-group"><label><?= $info['name']; ?></label><input type="number" name="items[<?= $t; ?>]" min="0" step="0.5" value="<?= dse_num($bal[$t]['total'] ?? 0); ?>" class="form-control"></div>
                        <?php } ?>
                      </div>
                      <button class="btn btn-primary btn-sm">جدّد</button>
                    <?= form_close(); ?>
                  </details>
                <?php } ?>

                <?php if ($can_pkg) { ?>
                  <details class="dse-box">
                    <summary>✏️ تعديل بيانات الباقة (الاسم والتواريخ)</summary>
                    <?= form_open(admin_url('dse_studio/edit_package/' . $p['id'])); ?>
                      <div class="row">
                        <div class="col-xs-12 col-sm-4 form-group"><label>اسم الباقة</label><input name="name" value="<?= html_escape($p['name']); ?>" class="form-control" required></div>
                        <div class="col-xs-6 col-sm-4 form-group"><label>تبدأ</label><input type="date" name="start_date" value="<?= $p['start_date']; ?>" class="form-control" required></div>
                        <div class="col-xs-6 col-sm-4 form-group"><label>تخلص</label><input type="date" name="end_date" value="<?= $p['end_date']; ?>" class="form-control" required></div>
                        <div class="col-xs-12 form-group"><label>ملاحظات</label><input name="notes" value="<?= html_escape($p['notes']); ?>" class="form-control"></div>
                      </div>
                      <p class="small text-muted">عدد الريلز والتصميمات والسعر بيتعدّلوا من "ترقية / تعديل الباقة".</p>
                      <button class="btn btn-primary btn-sm">احفظ</button>
                    <?= form_close(); ?>
                  </details>
                <?php } ?>

                <?php if (is_admin()) { ?>
                  <details class="dse-box dse-box-fix">
                    <summary>🛠 تصحيح حر (أدمن) — عدّل أي حاجة من غير قيود لو السيستم هنج أو اتسجل غلط</summary>
                    <?= form_open(admin_url('dse_studio/fix_package/' . $p['id']), ['onsubmit' => "return confirm('التصحيح الحر بيتنفذ زي ما هو من غير أي فحص — متأكد؟')"]); ?>
                      <p class="small text-muted">سيب أي خانة زي ما هي لو مش عايز تغيّرها. الإجمالي ينفع يبقى أقل من المستخدم، و"اتستخدم" بيتظبط بسطر تعديل بالفرق (مش بيمسح جلسات ولا بوستات). كل تصحيح بيتسجل في سجل الباقة باسمك.</p>
                      <div class="row">
                        <div class="col-xs-12 col-sm-3 form-group"><label>الاسم</label><input name="name" value="<?= html_escape($p['name']); ?>" class="form-control input-sm"></div>
                        <div class="col-xs-6 col-sm-2 form-group"><label>تبدأ</label><input type="date" name="start_date" value="<?= $p['start_date']; ?>" class="form-control input-sm"></div>
                        <div class="col-xs-6 col-sm-2 form-group"><label>تخلص</label><input type="date" name="end_date" value="<?= $p['end_date']; ?>" class="form-control input-sm"></div>
                        <div class="col-xs-6 col-sm-2 form-group"><label>السعر (ج.م)</label><input type="number" name="price" min="0" step="0.01" value="<?= (float) $p['price']; ?>" class="form-control input-sm"></div>
                        <div class="col-xs-6 col-sm-2 form-group"><label>الحالة</label>
                          <select name="status" class="form-control input-sm"><?php foreach (dse_package_statuses() as $k => $l) { ?><option value="<?= $k; ?>" <?= $p['status'] === $k ? 'selected' : ''; ?>><?= $l; ?></option><?php } ?></select></div>
                        <div class="col-xs-6 col-sm-1 form-group"><label>سماح (يوم)</label><input type="number" name="grace_days" min="0" value="<?= isset($p['grace_days']) && $p['grace_days'] !== null && $p['grace_days'] !== '' ? (int) $p['grace_days'] : ''; ?>" placeholder="عام" class="form-control input-sm"></div>
                      </div>
                      <div class="row">
                        <?php foreach (dse_types() as $t => $info) { $cur = $bal[$t] ?? null; ?>
                          <div class="col-xs-6 col-sm-3 form-group">
                            <label><?= $info['name']; ?></label>
                            <div class="input-group input-group-sm">
                              <span class="input-group-addon">الكل</span><input type="number" name="items[<?= $t; ?>]" min="0" step="0.5" value="<?= $cur ? dse_num($cur['total']) : 0; ?>" class="form-control">
                              <span class="input-group-addon">اتستخدم</span><input type="number" name="used[<?= $t; ?>]" min="0" step="0.5" value="<?= $cur ? dse_num($cur['used']) : 0; ?>" class="form-control">
                            </div>
                            <?php if ($cur && $cur['reserved'] > 0) { ?><small class="text-muted">محجوز <?= dse_num($cur['reserved']); ?> (من الجلسات المحجوزة — بيتعدل من الجلسة نفسها)</small><?php } ?>
                          </div>
                        <?php } ?>
                      </div>
                      <div class="row">
                        <div class="col-xs-12 col-sm-6 form-group"><label>ملاحظات الباقة</label><input name="notes" value="<?= html_escape((string) $p['notes']); ?>" class="form-control input-sm"></div>
                        <div class="col-xs-12 col-sm-6 form-group"><label>سبب التصحيح (إجباري)</label><input name="note" class="form-control input-sm" placeholder="السيستم سجّل الجلسة مرتين / الباقة اتعملت بتواريخ غلط…" required></div>
                      </div>
                      <button class="btn btn-danger btn-sm">🛠 نفّذ التصحيح</button>
                    <?= form_close(); ?>
                  </details>
                <?php } ?>

                <div class="mtop10">
                  <?php if ($open && $p['status'] === 'pending' && is_admin()) { ?>
                    <?= form_open(admin_url('dse_studio/activate_package/' . $p['id']), ['class' => 'inline-block', 'onsubmit' => "return confirm('تفعّل الباقة من غير فاتورة مدفوعة؟')"]); ?><button class="btn btn-success btn-xs">فعّل يدوي</button><?= form_close(); ?>
                  <?php } ?>
                  <?php if ($open && staff_can('delete', DSE_STUDIO_MODULE_NAME)) { ?>
                    <details class="dse-box dse-box-sm inline-block"><summary class="text-danger">الغي الباقة</summary>
                      <?= form_open(admin_url('dse_studio/cancel_package/' . $p['id']), ['class' => 'form-inline', 'onsubmit' => "return confirm('تلغي الباقة؟ (تقدر ترجّعها بعدين)')"]); ?>
                        <?= dse_churn_select('reason'); ?>
                        <input name="reason_note" class="form-control input-sm" placeholder="قال إيه بالظبط؟" style="min-width:180px">
                        <button class="btn btn-danger btn-xs">الغي</button>
                      <?= form_close(); ?>
                    </details>
                  <?php } ?>
                  <?php if (staff_can('delete', DSE_STUDIO_MODULE_NAME)) { ?>
                    <?php if ($p['status'] === 'cancelled') { ?>
                      <?= form_open(admin_url('dse_studio/restore_package/' . $p['id']), ['class' => 'inline-block']); ?><button class="btn btn-default btn-xs">↩️ رجّع الباقة (اتلغت بالغلط)</button><?= form_close(); ?>
                    <?php } ?>
                    <?php if (empty($pkg_busy[$p['id']])) { ?>
                      <?= form_open(admin_url('dse_studio/delete_package/' . $p['id']), ['class' => 'inline-block', 'onsubmit' => "return confirm('تمسح الباقة دي نهائي؟ (الفواتير بتفضل في Perfex زي ما هي)')"]); ?><button class="btn btn-danger btn-xs">🗑 امسح الباقة (اتعملت بالغلط)</button><?= form_close(); ?>
                    <?php } else { ?>
                      <span class="small text-muted">مينفعش تتمسح — اتسجل عليها تصوير أو نشر (الغيها بدل كده)</span>
                    <?php } ?>
                  <?php } ?>
                </div>
              </details>
              <?php } ?>
            </div>
          <?php }; ?>

          <?php if ($open_pkgs) { ?>
            <h5 class="bold dse-sec">الباقات الشغالة (<?= count($open_pkgs); ?>)</h5>
            <?php foreach ($open_pkgs as $p) { $render_pkg($p); } ?>
          <?php } ?>

          <?php if (!$packages) { ?>
            <div class="alert alert-info">العميل مالوش باقات لسه. اعمل الباقة من تحت — وبعدها هيظهر تحتها <b>تسجيل الأقساط</b> و<b>الترقية</b>.</div>
          <?php } ?>

          <?php if ($can_pkg) { ?>
          <details class="dse-box" <?= $packages ? '' : 'open'; ?>>
          <summary>➕ باقة جديدة <span class="small text-muted">(للتجديد استخدم "🔄 جدّد الاشتراك" من إدارة الباقة نفسها)</span></summary>
          <?= form_open(admin_url('dse_studio/create_package/' . $cid)); ?>
            <div class="row">
              <div class="col-xs-6 form-group"><label>اسم الباقة</label><input name="name" class="form-control" placeholder="Growth" required></div>
              <div class="col-xs-6 form-group"><label>السعر الكلي (ج.م)</label><input type="number" name="price" min="0" class="form-control" placeholder="فاضي = مجموع الخدمات تحت"></div>
              <div class="col-xs-6 form-group"><label>تبدأ</label><input type="date" name="start_date" value="<?= date('Y-m-d'); ?>" class="form-control"></div>
              <div class="col-xs-6 form-group"><label>المدة (أيام)</label><input type="number" name="validity_days" value="30" min="1" class="form-control"></div>
              <?php foreach (dse_types() as $t => $info) { ?>
                <div class="col-xs-4 form-group"><label><?= $info['name']; ?></label><input type="number" name="items[<?= $t; ?>]" min="0" step="0.5" class="form-control"></div>
              <?php } ?>
              <div class="col-xs-12"><div class="small bold text-muted" style="margin:4px 0 6px">خدمات تانية (سيبها فاضية لو مش في الباقة)</div></div>
              <div class="col-xs-6 col-sm-3 form-group"><label>📣 ميزانية إعلانات (ج.م)</label><input type="number" min="0" name="svc[ads][ad_budget]" class="form-control"></div>
              <div class="col-xs-6 col-sm-3 form-group"><label>📣 أتعاب الإعلانات (ج.م)</label><input type="number" min="0" name="svc[ads][amount]" class="form-control"></div>
              <div class="col-xs-12 col-sm-6 form-group"><label>📣 المنصات</label><select name="svc[ads][platforms]" class="form-control"><?php foreach (dse_ad_platform_sets() as $k => $l) { ?><option value="<?= $k; ?>"><?= $l; ?></option><?php } ?></select></div>
              <?php foreach (['website', 'app', 'automation'] as $k) { ?>
                <div class="col-xs-4 form-group"><label><?= dse_services()[$k]['label']; ?> (ج.م)</label><input type="number" min="0" name="svc[<?= $k; ?>][amount]" class="form-control"></div>
              <?php } ?>
              <div class="col-xs-12 form-group"><label>الفاتورة (اعملها من Perfex الأول)</label>
                <select name="invoice_id" class="form-control">
                  <option value="">— بعدين —</option>
                  <?php foreach ($free_invoices as $i) { ?><option value="<?= (int) $i['id']; ?>"><?= html_escape($inv_name($i)) . ' — ' . dse_money($i['total']) . ' — ' . ($inv_status[(int) $i['status']] ?? ''); ?></option><?php } ?>
                </select>
              </div>
            </div>
            <div class="form-group">
              <label>نوع الباقة</label>
              <select name="historic" class="form-control" onchange="var d=this.form.querySelector('[name=start_date]');d.max=this.value==='1'?'<?= date('Y-m-d', strtotime('-1 day')); ?>':'';this.form.querySelector('.dse-hist-hint').style.display=this.value==='1'?'block':'none'">
                <option value="0">باقة جديدة (بتتفعل لما تسجّل الدفعة)</option>
                <option value="1">باقة قديمة — خلصت قبل السيستم (اتدفعت واتصرفت برا)</option>
              </select>
              <p class="small text-muted dse-hist-hint" style="display:none;margin:4px 0 0">اكتب تاريخ بداية آخر باقة كانت معاه ومدتها — الرصيد الباقي بيتصفّر (الريلز والتصميمات بتتحسب اتعملت كلها)، وعدد الريلز اختياري. العميل هيظهر في "🔄 مستنيين تجديد" علشان نطالبه يجدد.</p>
            </div>
            <button class="btn btn-primary">اعمل الباقة</button>
            <a class="btn btn-default" href="<?= admin_url('invoices/invoice?customer_id=' . $cid); ?>" target="_blank">اعمل فاتورة في Perfex</a>
          <?= form_close(); ?>
          </details>
          <?php } ?>

          <?php if ($closed_pkgs) { ?>
            <details class="dse-box mtop10">
              <summary>📁 الباقات القديمة (<?= count($closed_pkgs); ?>) — خلصت أو اتلغت</summary>
              <?php foreach ($closed_pkgs as $p) { $render_pkg($p); } ?>
            </details>
          <?php } ?>
          </div>

          <!-- ===================== الجلسات ===================== -->
          <div class="tab-pane" id="tab-sessions">
            <span id="book"></span>
            <div class="row">
              <div class="col-md-5">
                <?php if ($can_book) { ?>
                <div class="dse-sub">
                  <h5 class="bold">📅 احجز جلسة</h5>
                  <?= form_open(admin_url('dse_studio/book/' . $cid)); ?>
                    <div class="row">
                      <div class="col-xs-6 form-group"><label>الميعاد</label><input type="datetime-local" name="start_at" class="form-control" required></div>
                      <div class="col-xs-6 form-group"><label>الاستوديو</label>
                        <select name="studio_id" class="form-control" required><?php foreach ($studios as $s) { ?><option value="<?= (int) $s['id']; ?>"><?= html_escape($s['name']); ?></option><?php } ?></select></div>
                      <div class="col-xs-6 form-group"><label>النوع</label>
                        <select name="type" class="form-control"><?php foreach (dse_types() as $t => $info) { if ($info['session']) { ?><option value="<?= $t; ?>"><?= $info['name']; ?> (<?= $info['unit']; ?>)</option><?php } } ?></select></div>
                      <div class="col-xs-6 form-group"><label>العدد</label><input type="number" name="qty" min="0.5" step="0.5" class="form-control" required></div>
                      <div class="col-xs-12 form-group"><label>المصور</label>
                        <select name="photographer_id" class="form-control" required><option value="">— مين هيصوّر؟ —</option><?php foreach ($staff as $s) { ?><option value="<?= (int) $s['staffid']; ?>"><?= html_escape($s['firstname'] . ' ' . $s['lastname']); ?></option><?php } ?></select></div>
                      <div class="col-xs-12 form-group"><label>ملاحظات</label><input name="notes" class="form-control"></div>
                    </div>
                    <p class="text-muted small">المدة واللبسات بتتحسب لوحدها (حلقة البودكاست ساعتين بالكتير · فيديو اليوتيوب بعدد الساعات)، والعميل بتوصله رسالة "تم الحجز" في الجروب.</p>
                    <button class="btn btn-primary">احجز</button>
                  <?= form_close(); ?>
                </div>
                <?php } ?>
              </div>
              <div class="col-md-7">
                <h5 class="bold">سجل الجلسات</h5>
                <p class="small">
                  <span class="dse-chip">✅ جه <b><?= (int) $vis['done']; ?></b> مرة</span>
                  <span class="dse-chip">📅 محجوز <b><?= (int) $vis['booked']; ?></b></span>
                  <span class="dse-chip <?= $vis['no_show'] ? 'is-danger' : ''; ?>">🚫 مجاش <b><?= (int) $vis['no_show']; ?></b></span>
                  <span class="dse-chip">✖ ملغي <b><?= (int) $vis['cancelled']; ?></b><?= $vis['late_cancel'] ? ' (' . (int) $vis['late_cancel'] . ' متأخر)' : ''; ?></span>
                  <?php if ($vis['first_done']) { ?><span class="text-muted">أول تصوير <?= dse_day($vis['first_done']); ?> · آخر تصوير <?= dse_day($vis['last_done']); ?></span><?php } ?>
                </p>
                <?php foreach ($sessions as $s) { ?>
                  <div class="dse-row dse-sess is-<?= $s['status']; ?>">
                    <div>
                      <span class="label label-<?= $sess_status[$s['status']]; ?>"><?= dse_session_statuses()[$s['status']]; ?></span>
                      <b><?= dse_day($s['start_at']) . ' ' . dse_time($s['start_at']); ?></b> · <?= html_escape($s['studio']); ?> ·
                      <?= dse_num($s['qty']) . ' ' . dse_unit($s['type']); ?><?= $s['outfits'] ? ' · ' . (int) $s['outfits'] . ' لبس' : ''; ?>
                      <?= $s['status'] === 'done' ? ' (اتصور ' . dse_num($s['actual_qty']) . ')' : ''; ?><?= $s['late_cancel'] ? ' · إلغاء متأخر' : ''; ?>
                      <?php if ($s['notes']) { ?><div class="small text-muted" style="white-space:pre-line"><?= html_escape($s['notes']); ?></div><?php } ?>
                    </div>
                    <?php if ($s['status'] === 'done' && $can_book) { ?>
                      <details class="dse-box dse-box-sm">
                        <summary>✏️ صحّح العدد</summary>
                        <?= form_open(admin_url('dse_studio/correct_qty/' . $s['id']), ['class' => 'form-inline']); ?>
                          <label class="small">اتصور فعلًا</label>
                          <input type="number" name="actual_qty" min="0.5" step="0.5" value="<?= dse_num($s['actual_qty']); ?>" class="form-control input-sm" style="width:80px" required>
                          <input name="reason" class="form-control input-sm" placeholder="السبب (اتكتب غلط…)" required style="min-width:180px">
                          <button class="btn btn-primary btn-xs">صحّح</button>
                        <?= form_close(); ?>
                      </details>
                    <?php } ?>
                    <?php if ($s['status'] === 'booked' && $can_book) { ?>
                      <div class="dse-actions">
                        <?= form_open(admin_url('dse_studio/complete/' . $s['id']), ['class' => 'form-inline']); ?>
                          <input type="number" name="actual_qty" min="0.5" step="0.5" value="<?= dse_num($s['qty']); ?>" class="form-control input-sm" style="width:70px" required>
                          <button class="btn btn-success btn-xs">اتصورت</button>
                        <?= form_close(); ?>
                        <?php $ri = $s['resched'] ?? ['late' => false, 'suggest' => 0, 'avail' => (float) $s['qty'], 'hours' => 24]; $u = dse_unit($s['type']); ?>
                        <details class="dse-box dse-box-sm" style="flex-basis:100%">
                          <summary>🔁 اعتذر / غيّر الميعاد</summary>
                          <?= form_open(admin_url('dse_studio/reschedule/' . $s['id'])); ?>
                            <?php if ($ri['late']) { ?><div class="text-warning small mbot5">⚠️ اعتذار متأخر (قبل الميعاد بأقل من <?= dse_num($ri['hours']); ?> ساعة) — المقترح يتخصم <?= dse_num($ri['suggest']) . ' ' . $u; ?>، وانت اللي تقرر.</div><?php } ?>
                            <div class="row">
                              <div class="col-xs-12 col-sm-6 form-group"><label class="small">الميعاد الجديد</label><input type="datetime-local" name="start_at" class="form-control input-sm" required></div>
                              <div class="col-xs-6 col-sm-3 form-group"><label class="small">عدد <?= $u; ?> في الجلسة</label><input type="number" name="qty" min="0.5" step="0.5" max="<?= dse_num($ri['avail']); ?>" value="<?= dse_num($s['qty']); ?>" class="form-control input-sm" required></div>
                              <div class="col-xs-6 col-sm-3 form-group"><label class="small">يتخصم من رصيده</label><input type="number" name="deduct" min="0" step="0.5" max="<?= dse_num($ri['avail']); ?>" value="<?= dse_num($ri['suggest']); ?>" class="form-control input-sm"></div>
                            </div>
                            <input name="reason" class="form-control input-sm mbot5" placeholder="السبب (اعتذر عشان…)">
                            <div class="small text-muted mbot5">متاح لـ <?= $u; ?> مع الجلسة دي: <?= dse_num($ri['avail']); ?> — الجلسة + الخصم لازم ميعدّوش الرقم ده. 0 خصم = الرصيد زي ما هو.</div>
                            <button class="btn btn-primary btn-xs">احفظ الميعاد الجديد</button>
                          <?= form_close(); ?>
                        </details>
                        <?= form_open(admin_url('dse_studio/no_show/' . $s['id']), ['class' => 'form-inline', 'onsubmit' => "return confirm('العميل مجاش؟ هيتخصم من رصيده')"]); ?>
                          <button class="btn btn-warning btn-xs">مجاش</button>
                        <?= form_close(); ?>
                        <?= form_open(admin_url('dse_studio/cancel_session/' . $s['id']), ['class' => 'form-inline', 'onsubmit' => "return confirm('تلغي الجلسة؟ لو قبل الميعاد بأقل من 24 ساعة هيتخصم')"]); ?>
                          <input name="reason" placeholder="السبب" class="form-control input-sm">
                          <button class="btn btn-danger btn-xs">الغي</button>
                        <?= form_close(); ?>
                      </div>
                    <?php } ?>
                  </div>
                <?php } ?>
                <?php if (!$sessions) { ?><p class="text-muted">لسه مفيش جلسات</p><?php } ?>
              </div>
            </div>
          </div>

          <!-- ===================== المحتوى والنشر ===================== -->
          <div class="tab-pane" id="tab-content">
            <div class="row">
              <div class="col-md-6">
                <div class="dse-sub" id="publish-slots">
                  <h5 class="bold">📅 مواعيد التنزيل ومخزون المحتوى</h5>
                  <?php foreach ((array) ($runways ?? []) as $runway) { ?>
                    <div class="mbot10">
                      <span class="dse-chip"><?= $runway['type'] === 'podcast' ? '🎙' : '🎬'; ?> <?= $runway['type_name']; ?> جاهز للنشر: <b><?= dse_num($runway['ready']); ?></b> <?= $runway['unit']; ?></span>
                      <span class="dse-chip">اتصوّر <?= dse_num($runway['filmed']); ?> · نزل <?= (int) $runway['published']; ?></span>
                      <?php if ($runway['runout']) { ?>
                        <span class="label label-<?= $runway['days_left'] <= 7 ? 'danger' : 'default'; ?>">بيخلص <?= dse_day($runway['runout']); ?><?= $runway['days_left'] ? ' (بعد ' . (int) $runway['days_left'] . ' يوم)' : ' (النهارده)'; ?></span>
                      <?php } elseif ($runway['from_schedule']) { ?>
                        <span class="label label-success">مكفّي</span>
                      <?php } ?>
                    </div>
                  <?php } ?>
                  <?php if (!empty($runways)) { $runway = $runways[0]; ?>
                    <div class="small text-muted mbot10">آخر تصوير: <?= $runway['last_film'] ? dse_day($runway['last_film']) . ' (من ' . (int) $runway['days_since_film'] . ' يوم)' : 'مصوّرش لسه'; ?><?= $runway['next_session'] ? ' · 📅 جاي يصوّر ' . dse_day($runway['next_session']) : ''; ?>
                      <?php if ($runway['upcoming']) { ?><br>الجاي: <?php foreach ($runway['upcoming'] as $u) { echo (dse_post_types()[$u['type']]['label'] ?? $u['type']) . ' ' . dse_day($u['day']) . ' &nbsp; '; } ?><?php } ?></div>
                  <?php } ?>
                  <?php if ($can_pkg) { ?>
                    <?= form_open(admin_url('dse_studio/publish_slots/' . $cid)); ?>
                      <div class="row">
                        <?php foreach (dse_weekdays() as $wd => $dname) { $cur = ($slots ?? [])[$wd] ?? ''; ?>
                          <div class="col-xs-6 col-sm-3 form-group" style="margin-bottom:8px"><label class="small"><?= $dname; ?></label>
                            <select name="days[<?= $wd; ?>]" class="form-control input-sm">
                              <option value="">—</option>
                              <?php foreach (dse_post_types() as $t => $pt) { ?><option value="<?= $t; ?>" <?= $cur === $t ? 'selected' : ''; ?>><?= $pt['label']; ?></option><?php } ?>
                            </select></div>
                        <?php } ?>
                      </div>
                      <button class="btn btn-primary btn-sm">احفظ مواعيد التنزيل</button>
                      <span class="small text-muted">التصوير من كالندر الاستوديو، والتنزيل من "نزل على السوشيال" — والسيستم بيحسب المحتوى بيخلص إمتى.</span>
                    <?= form_close(); ?>
                  <?php } elseif (empty($slots)) { ?><p class="text-muted small">مفيش مواعيد تنزيل لسه</p><?php } ?>
                </div>

                <div class="dse-sub">
                  <h5 class="bold">🎬 نزل على السوشيال</h5>
                  <?php if ($can_book) { ?>
                    <?= form_open(admin_url('dse_studio/publish/' . $cid)); ?>
                      <div class="row">
                        <div class="col-xs-4"><select name="type" class="form-control"><?php foreach (dse_post_types() as $t => $pt) { ?><option value="<?= $t; ?>"><?= $pt['label']; ?></option><?php } ?><optgroup label="🚨 طوارئ — مصوّرش"><option value="em_repost">🔁 ريل قديم تاني (مش بيتخصم)</option><option value="em_design">🎨 تصميم / صورة (مش بيتخصم)</option><option value="em_voice">🎙 ريل على فويس (بيتخصم ريل)</option></optgroup></select></div>
                        <div class="col-xs-8"><input name="post_url" class="form-control" dir="ltr" placeholder="https://instagram.com/p/..." required></div>
                        <div class="col-xs-12 mtop5"><label class="small">ميعاد النزول (فاضي = نزل دلوقتي)</label><input type="datetime-local" name="publish_at" class="form-control" min="<?= date('Y-m-d\TH:i'); ?>"></div>
                      </div>
                      <p class="text-muted small mtop5">العميل بتوصله رسالة فيها لينك البوست ولينك التقييم والرصيد الباقي. التصميم بيتخصم من الرصيد.</p>
                      <button class="btn btn-primary btn-sm">سجّل إنه نزل</button>
                    <?= form_close(); ?>
                  <?php } ?>
                  <?php foreach ($posts as $p) { ?>
                    <div class="small"><?= !empty($p['scheduled']) && strtotime($p['published_at']) > time() ? '🗓 ' : ''; ?><?= ['design' => '🎨', 'youtube' => '📺', 'podcast' => '🎙'][$p['type']] ?? '🎬'; ?> <a href="<?= html_escape($p['post_url']); ?>" target="_blank" dir="ltr"><?= html_escape(mb_substr($p['post_url'], 0, 50)); ?></a> <span class="text-muted"><?= dse_day($p['published_at']); ?></span></div>
                  <?php } ?>
                  <?php if (!$posts) { ?><p class="text-muted small">لسه منزلش حاجة</p><?php } ?>
                </div>
              </div>

              <div class="col-md-6">
                <div class="dse-sub">
                  <h5 class="bold">📝 السكربتات</h5>
                  <?php foreach ($scripts as $s) { ?>
                    <div class="dse-row">
                      <div><b><?= html_escape($s['title']); ?></b>
                        <span class="label label-<?= ['draft' => 'default', 'sent' => 'info', 'approved' => 'success', 'changes' => 'warning'][$s['status']]; ?>"><?= ['draft' => 'مسودة', 'sent' => 'اتبعت', 'approved' => 'العميل وافق', 'changes' => 'طالب تعديل'][$s['status']]; ?></span>
                        <div class="small text-muted" style="white-space:pre-line"><?= html_escape(mb_substr($s['body'], 0, 200)); ?></div>
                      </div>
                      <?php if ($can_book && $s['status'] !== 'approved') { ?>
                        <div class="dse-actions">
                          <?php foreach (['send' => 'ابعت للعميل', 'approved' => 'وافق', 'changes' => 'طالب تعديل'] as $a => $l) { ?>
                            <?= form_open(admin_url('dse_studio/script_action/' . $s['id'] . '/' . $a), ['class' => 'inline-block']); ?><button class="btn btn-default btn-xs"><?= $l; ?></button><?= form_close(); ?>
                          <?php } ?>
                        </div>
                      <?php } ?>
                    </div>
                  <?php } ?>
                  <?php if ($can_book) { ?>
                    <?= form_open(admin_url('dse_studio/add_script/' . $cid)); ?>
                      <input name="title" class="form-control mbot5" placeholder="عنوان السكربت" required>
                      <textarea name="body" rows="5" class="form-control mbot5" placeholder="نص السكربت" required></textarea>
                      <button name="send" value="1" class="btn btn-primary btn-sm">احفظ وابعت للعميل</button>
                      <button class="btn btn-default btn-sm">احفظ بس</button>
                    <?= form_close(); ?>
                  <?php } ?>
                </div>
              </div>
            </div>
          </div>

          <!-- ===================== الواتساب ===================== -->
          <div class="tab-pane" id="tab-wa">
            <h5 class="bold">💬 واتساب العميل</h5>
            <?php if ($client['wa_group_jid']) { ?>
              <p>✅ الجروب متربط <?php if ($client['wa_group_link']) { ?>· <a href="<?= html_escape($client['wa_group_link']); ?>" target="_blank">لينك الجروب</a><?php } ?></p>
            <?php } elseif ($client['wa_group_link']) { ?>
              <p>✅ لينك الجروب اتحفظ · <a href="<?= html_escape($client['wa_group_link']); ?>" target="_blank">لينك الجروب</a>
                <br><span class="small text-muted">⏳ السيستم بيدخل الجروب ويربطه لوحده (بيجرّب كل شوية). لو الجروب فيه موافقة على الأعضاء الجداد، وافق على رقم السيستم.</span>
                <?php if ($client['wa_link_error']) { ?><br><span class="small text-warning">آخر محاولة: <?= html_escape($client['wa_link_error']); ?></span><?php } ?></p>
            <?php } else { ?>
              <p class="text-warning">⚠️ لسه مفيش جروب واتساب للعميل ده.</p>
            <?php } ?>
            <?php if ($can_book) { ?>
              <?= form_open(admin_url('dse_studio/wa/' . $cid . '/phone'), ['class' => 'form-inline mbot10']); ?>
                <input name="wa_phone" value="<?= html_escape($client['wa_phone']); ?>" placeholder="01xxxxxxxxx" class="form-control input-sm" dir="ltr">
                <button class="btn btn-default btn-sm">احفظ رقم الواتساب</button>
              <?= form_close(); ?>
              <?php if (!$client['wa_group_jid']) { ?>
                <?php if (!$client['wa_group_link']) { ?><?= form_open(admin_url('dse_studio/wa/' . $cid . '/create_group'), ['class' => 'inline-block']); ?><button class="btn btn-success btn-sm">اعمل جروب واتساب</button><?= form_close(); ?><?php } ?>
                <?= form_open(admin_url('dse_studio/wa/' . $cid . '/link_group'), ['class' => 'form-inline mtop5']); ?>
                  <input name="link" value="<?= html_escape((string) $client['wa_group_link']); ?>" placeholder="حط لينك جروب العميل https://chat.whatsapp.com/..." class="form-control input-sm" dir="ltr" style="min-width:260px">
                  <button class="btn btn-default btn-sm">اربط</button>
                <?= form_close(); ?>
              <?php } else { ?>
                <?= form_open(admin_url('dse_studio/wa/' . $cid . '/add_team'), ['class' => 'inline-block']); ?><button class="btn btn-default btn-sm">ضيف أرقام الفريق للجروب</button><?= form_close(); ?>
              <?php } ?>
              <hr>
              <h6 class="bold">مانوال العميل الجديد</h6>
              <?php foreach (dse_manual_keys() as $k => $label) { ?>
                <?= form_open(admin_url('dse_studio/wa/' . $cid . '/manual'), ['class' => 'inline-block mbot5']); ?>
                  <input type="hidden" name="key" value="<?= $k; ?>"><button class="btn btn-default btn-xs">ابعت: <?= $label; ?></button>
                <?= form_close(); ?>
              <?php } ?>
            <?php } ?>
            <?php if ($outbox) { ?>
              <hr><h6 class="bold">آخر الرسايل</h6>
              <?php foreach ($outbox as $o) { ?>
                <div class="small"><span class="label label-<?= ['sent' => 'success', 'queued' => 'info', 'sending' => 'info', 'failed' => 'danger'][$o['status']] ?? 'default'; ?>"><?= $o['status']; ?></span>
                  <?= html_escape(mb_substr($o['body'], 0, 70)); ?>… <span class="text-muted"><?= dse_day($o['created_at']) . ' ' . dse_time($o['created_at']); ?></span></div>
              <?php } ?>
            <?php } ?>
          </div>

          <!-- ===================== إدارة (أدمن) ===================== -->
          <?php if (is_admin() && isset($data_counts)) { ?>
          <div class="tab-pane" id="tab-admin">
            <details class="mbot15">
              <summary class="bold" style="cursor:pointer;color:#4f46e5">🔗 ادمج عميل متكرر في العميل ده (<?= html_escape($client['code']); ?>)</summary>
              <p class="mtop10">لو نفس العميل متسجل مرتين: اكتب كود العميل <b>المكرر</b>، وكل حاجته في الاستوديو هتتنقل هنا —
                الباقات والرصيد والجلسات والبوستات والتصميمات والسكربتات والرسايل والتنبيهات وخطط المحتوى والتقييمات وجروب الواتساب — والمكرر <b>يتشال من الاستوديو</b>.
                <br><span class="text-muted">لو الاتنين ليهم خطة لنفس الشهر، المواضيع بتتجمع هنا. لو العميل ده ليه مواعيد تنزيل، بتفضل زي ما هي. مفيش رجوع.</span></p>
              <?= form_open(admin_url('dse_studio/merge_client/' . $cid), ['onsubmit' => "return confirm('متأكد إنك عايز تدمج العميل المكرر هنا؟ مفيش رجوع')"]); ?>
                <div class="row">
                  <div class="col-sm-3 form-group"><label>كود العميل المكرر</label><input name="from" class="form-control input-sm" dir="ltr" placeholder="C024" required autocomplete="off"></div>
                  <div class="col-sm-3 form-group"><label>اكتبه تاني للتأكيد</label><input name="confirm" class="form-control input-sm" dir="ltr" placeholder="C024" required autocomplete="off"></div>
                  <div class="col-sm-6 form-group"><label>العميل المكرر في Perfex</label>
                    <select name="perfex" class="form-control input-sm">
                      <option value="merge">انقل فواتيره وعروض الأسعار هنا وامسحه من Perfex (لو مالوش مشاريع / عقود / تذاكر)</option>
                      <option value="keep">سيبه في Perfex زي ما هو (الاستوديو بس)</option>
                    </select></div>
                </div>
                <button class="btn btn-primary btn-sm">🔗 ادمج في <?= html_escape($client['code']); ?></button>
              <?= form_close(); ?>
            </details>
            <details>
              <summary class="text-danger bold" style="cursor:pointer">🗑 امسح العميل من الاستوديو (اتضاف أو اتسجل بالغلط)</summary>
              <p class="mtop10">هيتمسح من الـ module: <b><?= (int) $data_counts['packages']; ?></b> باقة (جديدة وقديمة) · <b><?= (int) $data_counts['sessions']; ?></b> جلسة · <b><?= (int) $data_counts['scripts']; ?></b> سكربت · <b><?= (int) $data_counts['posts']; ?></b> بوست · <b><?= (int) $data_counts['messages']; ?></b> رسالة واتساب · والتنبيهات وربط الجروب.
                <br><span class="text-muted">العميل نفسه وفواتيره ودفعاته في Perfex <b>مش هيتمسحوا</b> (لو عايز تمسحه خالص امسحه من العملاء في Perfex). مفيش رجوع.</span></p>
              <?= form_open(admin_url('dse_studio/delete_client/' . $cid), ['class' => 'form-inline', 'onsubmit' => "return confirm('متأكد؟ مفيش رجوع')"]); ?>
                <label>للتأكيد اكتب كود العميل <b dir="ltr"><?= html_escape($client['code']); ?></b></label>
                <input name="confirm" class="form-control input-sm" dir="ltr" style="width:100px" required autocomplete="off">
                <button class="btn btn-danger btn-sm">امسح العميل من الاستوديو</button>
              <?= form_close(); ?>
            </details>
          </div>
          <?php } ?>

          </div><!-- /tab-content -->
        </div></div>
      </div>
    </div>
  </div>
</div>
<?php init_tail(); ?>
<style>
.dse .dse-title{display:flex;align-items:center;flex-wrap:wrap;gap:6px}
.dse .dse-title .pull-left{margin-inline-start:auto;display:flex;gap:6px;flex-wrap:wrap}
.dse .dse-card{padding-bottom:5px}
.dse .dse-stat{border:1px solid #e5e7eb;border-radius:10px;padding:12px 10px;margin-bottom:10px;text-align:center;background:#fff;min-height:112px}
.dse .dse-stat.is-warn{border-color:#fcd34d;background:#fffbeb}
.dse .dse-stat.is-danger{border-color:#fca5a5;background:#fef2f2}
.dse .dse-stat-num{font-size:30px;font-weight:700;line-height:1.1;margin-bottom:4px}
.dse .dse-stat-num.dse-stat-sm{font-size:20px}
.dse .dse-stat small{display:block;margin-top:4px;line-height:1.5}
.dse .dse-alert{margin:4px 0 8px}
.dse .dse-tabs{margin-bottom:0;border-bottom:1px solid #e2e8f0}
.dse .dse-tabs>li>a{font-weight:600;color:#475569;padding:10px 14px}
.dse .dse-tabs>li.active>a{color:#1d4ed8;border-bottom-color:#fff}
.dse .dse-tabs .badge{background:#e2e8f0;color:#1e293b;margin-inline-start:4px}
.dse .dse-tabs .badge.dse-badge-danger{background:#dc2626;color:#fff}
.dse .dse-tab-content{padding-top:14px}
.dse .dse-sec{margin:4px 0 8px;color:#334155}
.dse .dse-sub{border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;margin-bottom:12px;background:#fff}
.dse .dse-row{border-bottom:1px solid #f1f5f9;padding:8px 0}
.dse .dse-sess.is-done{border-inline-start:3px solid #16a34a;padding-inline-start:8px}
.dse .dse-sess.is-booked{border-inline-start:3px solid #2563eb;padding-inline-start:8px}
.dse .dse-sess.is-no_show{border-inline-start:3px solid #dc2626;padding-inline-start:8px}
.dse .dse-sess.is-cancelled{border-inline-start:3px solid #cbd5e1;padding-inline-start:8px;opacity:.75}
.dse .dse-pkg{border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;margin-bottom:12px;background:#fff}
.dse .dse-pkg.is-closed{opacity:.75;background:#f8fafc}
.dse .dse-pkg-head{font-size:14px;margin-bottom:6px}
.dse .dse-kpis{background:#f8fafc;border-radius:8px;padding:8px 0;margin:0 0 6px}
.dse .dse-kpi-label{font-size:11px;color:#64748b;font-weight:600;margin-bottom:3px}
.dse .dse-chip{display:inline-block;background:#f1f5f9;border-radius:999px;padding:2px 9px;margin:0 0 3px 4px}
.dse .dse-chip.is-danger{background:#fee2e2;color:#991b1b}
.dse .dse-bar{height:6px;background:#e2e8f0;border-radius:99px;overflow:hidden;margin:4px 0}
.dse .dse-bar div{height:100%;background:#16a34a}
.dse .dse-inst{padding:3px 0;border-bottom:1px dashed #f1f5f9}
.dse details.dse-box{border:1px solid #e2e8f0;border-radius:8px;padding:8px 12px;margin-top:8px;background:#fff}
.dse details.dse-box[open]{background:#f8fafc}
.dse details.dse-box>summary{cursor:pointer;font-weight:600;color:#1d4ed8;list-style:none}
.dse details.dse-box>summary::-webkit-details-marker{display:none}
.dse details.dse-box[open]>summary{margin-bottom:8px}
.dse details.dse-box-sm{padding:4px 10px;margin-top:4px;font-size:12px}
.dse details.dse-box-pay{border-color:#86efac;background:#f0fdf4}
.dse details.dse-box-pay>summary{color:#15803d}
.dse details.dse-box-manage>summary{color:#64748b}
.dse details.dse-box-fix{border-color:#fca5a5}
.dse details.dse-box-fix>summary{color:#b91c1c}
.dse .input-group-addon{padding:3px 6px;font-size:11px}
.dse .dse-actions{margin-top:6px}
.dse .dse-actions form,.dse .inline-block{display:inline-block;margin:2px}
</style>
<script>
(function(){
  // #book / #packages / #publish-slots → افتح التاب اللي فيه الجزء ده، وافتكر آخر تاب
  function show(id){var a=document.querySelector('.dse-tabs a[href="#'+id+'"]');if(!a)return false;if(window.jQuery&&jQuery.fn.tab){jQuery(a).tab('show');}else{document.querySelectorAll('.dse-tabs li').forEach(function(l){l.classList.remove('active')});document.querySelectorAll('.dse-tab-content>.tab-pane').forEach(function(p){p.classList.remove('active')});a.parentNode.classList.add('active');document.getElementById(id).classList.add('active');}return true;}
  function fromHash(){var h=(location.hash||'').replace('#','');if(!h)return false;var el=document.getElementById(h);if(!el)return false;var pane=el.closest?el.closest('.tab-pane'):null;if(pane&&show(pane.id)){setTimeout(function(){el.scrollIntoView({block:'start',behavior:'smooth'})},50);return true;}return false;}
  var key='dse_client_tab_<?= $cid; ?>';
  if(!fromHash()){try{var t=localStorage.getItem(key);if(t)show(t);}catch(e){}}
  document.querySelectorAll('.dse-tabs a[data-toggle="tab"]').forEach(function(a){a.addEventListener('click',function(){try{localStorage.setItem(key,a.getAttribute('href').replace('#',''));}catch(e){}});});
  document.querySelectorAll('a[data-dse-tab]').forEach(function(a){a.addEventListener('click',function(ev){ev.preventDefault();show(a.getAttribute('data-dse-tab'));var el=document.getElementById(a.getAttribute('href').replace('#',''));if(el){setTimeout(function(){el.scrollIntoView({block:'start',behavior:'smooth'})},50);}});});
  window.addEventListener('hashchange',fromHash);
})();
</script>
</body></html>
