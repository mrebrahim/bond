<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php init_head(); ?>
<div id="wrapper">
  <div class="content">
    <div class="panel_s"><div class="panel-body">
      <h4 class="tw-font-semibold">💵 متابعة التحصيل</h4>
      <p class="text-muted">
        فواتير عملاء بوند الشغالين بس (باقة شغالة أو مستنية دفع أو خلصت من أقل من شهر): فواتير الباقات، وأي فاتورة تانية ليهم من آخر <?= (int) (get_option('dse_collect_max_age') ?: 60); ?> يوم. بيوصلك ملخص <b>إيميل + جرس + واتساب</b> بالفواتير اللي ميعاد استحقاقها قرّب أو عدّى، ولو ماتدفعتش بيفكّرك تاني بعد
        <?= (int) (get_option('dse_collect_gap_days') !== '' ? get_option('dse_collect_gap_days') : 2); ?> يوم شغل. الإرسال من <?= html_escape(get_option('dse_collect_hours') ?: '9-17'); ?> بتوقيت القاهرة، والجمعة والسبت أجازة.
        لو العميل طلب يأجّل، سجّلي <b>مد</b> لحد <?= (int) (get_option('dse_collect_max_snooze') ?: 7); ?> أيام، وأول ما ميعاده ييجي هفكّرك.
      </p>
      <?php if (is_admin()) { ?>
        <?= form_open(admin_url('dse_studio/collections'), ['class' => 'inline-block']); ?><input type="hidden" name="run_now" value="1"><button class="btn btn-default btn-xs">ابعت الملخص دلوقتي (تجربة)</button><?= form_close(); ?>
      <?php } ?>
    </div></div>

    <?php $groups = ['late' => ['🔴 متأخرة', []], 'due' => ['🟡 استحقاقها النهارده / قرّب', []], 'snooze' => ['⏰ عليها مد', []], 'later' => ['⚪ لسه بدري', []]];
    $before = max(0, (int) (get_option('dse_collect_before_days') !== '' ? get_option('dse_collect_before_days') : 2));
    foreach ($items as $x) {
        $g = $x['snoozed'] ? 'snooze' : ($x['late'] > 0 ? 'late' : (-$x['late'] <= $before ? 'due' : 'later'));
        $groups[$g][1][] = $x;
    }
    if (!$items) { ?><div class="panel_s"><div class="panel-body"><p class="text-muted">مفيش فواتير عليها فلوس 🎉</p></div></div><?php } ?>

    <?php foreach ($groups as $gk => [$label, $list]) { if (!$list) { continue; } ?>
      <div class="panel_s"><div class="panel-body">
        <h5 class="bold"><?= $label; ?> (<?= count($list); ?> · <?= dse_money(array_sum(array_column($list, 'left'))); ?>)</h5>
        <?php foreach ($list as $x) { $st = $x['state']; ?>
          <div style="border:1px solid #e5e7eb;border-radius:6px;padding:8px 10px;margin-bottom:8px;<?= $x['snooze_due'] ? 'background:#fff7ed' : ''; ?>">
            <div>
              <b><a href="<?= admin_url('dse_studio/client/' . (int) $x['clientid']); ?>"><?= html_escape($x['company']); ?></a></b>
              · <a href="<?= admin_url('invoices/list_invoices/' . (int) $x['id']); ?>" target="_blank" dir="ltr"><?= html_escape($x['code']); ?></a>
              · الباقي <b><?= dse_money($x['left']); ?></b>
              · <?= $x['late'] > 0 ? '<span class="text-danger bold">متأخرة ' . $x['late'] . ' يوم</span> (كان ' . dse_day($x['due']) . ')' : ($x['late'] === 0 ? '<b>استحقاقها النهارده</b>' : 'استحقاقها ' . dse_day($x['due'])); ?>
              <?php if (!empty($x['dup'])) { ?><div class="small text-danger">⚠️ شكلها مكررة: فيه فاتورة مدفوعة بنفس المبلغ (<?= html_escape($x['dup']); ?>) قريبة منها — لو كده دوس "مش هتتحصل" واكتب "مكررة"</div><?php } ?>
              <?php if ($x['package']) { ?><span class="small text-muted"> · باقة <?= html_escape($x['package']['name']); ?> (<?= dse_day($x['package']['start_date']); ?> ← <?= dse_day($x['package']['end_date']); ?>)</span><?php } ?>
            </div>
            <div class="small text-muted">
              <?= !empty($st['snooze_until']) ? '⏰ مد لحد ' . dse_day($st['snooze_until']) . ($x['snooze_due'] ? ' <b class="text-danger">— الميعاد جه، كلّميه</b>' : '') . (!empty($st['snooze_note']) ? ' — "' . html_escape($st['snooze_note']) . '"' : '') . ' · ' : ''; ?>
              <?= !empty($st['last_contact_at']) ? '📞 آخر متابعة ' . dse_day($st['last_contact_at']) . (!empty($st['last_contact_note']) ? ': ' . html_escape($st['last_contact_note']) : '') : '📞 لسه محدش كلّمه'; ?>
              <?= !empty($st['notify_count']) ? ' · اتفكّرتي بيها ' . (int) $st['notify_count'] . ' مرة' : ''; ?>
            </div>
            <details class="mtop5"><summary class="small">📋 الرسالة الجاهزة للعميل</summary>
              <textarea class="form-control input-sm mtop5" rows="6" readonly onclick="this.select()"><?= html_escape($x['msg']); ?></textarea>
              <p class="small text-muted">تتعدّل من "الرسايل" ← تذكير فاتورة.</p>
            </details>
            <div class="mtop5">
              <?= form_open(admin_url('dse_studio/collect/' . (int) $x['id'] . '/send'), ['class' => 'inline-block', 'onsubmit' => "return confirm('تبعت رسالة التذكير لجروب العميل؟')"]); ?><button class="btn btn-primary btn-xs">📨 ابعتها لجروب العميل</button><?= form_close(); ?>
              <?= form_open(admin_url('dse_studio/collect/' . (int) $x['id'] . '/contacted'), ['class' => 'inline-block']); ?>
                <input name="note" class="form-control input-sm inline-block" style="width:180px" placeholder="قال إيه؟"><button class="btn btn-default btn-xs">📞 كلّمته</button>
              <?= form_close(); ?>
              <details class="inline-block"><summary class="btn btn-warning btn-xs">⏰ مد / تأجيل</summary>
                <?= form_open(admin_url('dse_studio/collect/' . (int) $x['id'] . '/snooze'), ['class' => 'form-inline mtop5']); ?>
                  <label class="small">هيدفع يوم</label>
                  <input type="date" name="until" class="form-control input-sm" required min="<?= date('Y-m-d', strtotime($today . ' +1 day')); ?>" max="<?= date('Y-m-d', strtotime($today . ' +' . (is_admin() ? 30 : (int) (get_option('dse_collect_max_snooze') ?: 7)) . ' days')); ?>" value="<?= date('Y-m-d', strtotime($today . ' +7 days')); ?>">
                  <input name="note" class="form-control input-sm" style="min-width:200px" placeholder="اتفقتوا على إيه؟" required>
                  <button class="btn btn-warning btn-xs">سجّل المد</button>
                <?= form_close(); ?>
              </details>
              <details class="inline-block"><summary class="small text-muted">مش هتتحصل</summary>
                <?= form_open(admin_url('dse_studio/collect/' . (int) $x['id'] . '/ignore'), ['class' => 'form-inline mtop5']); ?>
                  <input name="note" class="form-control input-sm" placeholder="ليه؟ (فاتورة قديمة / اتلغت / عميل مشي …)" required>
                  <button class="btn btn-danger btn-xs">شيلها من المتابعة</button>
                <?= form_close(); ?>
              </details>
              <?php if (!empty($st['snooze_until'])) { ?>
                <?= form_open(admin_url('dse_studio/collect/' . (int) $x['id'] . '/unsnooze'), ['class' => 'inline-block']); ?><button class="btn btn-link btn-xs">شيل المد</button><?= form_close(); ?>
              <?php } ?>
            </div>
          </div>
        <?php } ?>
      </div></div>
    <?php } ?>
  </div>
</div>
<?php init_tail(); ?>
</body></html>
