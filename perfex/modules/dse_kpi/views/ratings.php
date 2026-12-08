<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php init_head(); ?>
<?php
$names  = [];
foreach ($staff as $s) { $names[(int) $s['staffid']] = trim($s['firstname'] . ' ' . $s['lastname']); }
$icons  = ['design' => '🎨', 'youtube' => '📺', 'podcast' => '🎙'];
$labels = ['reel' => 'ريل', 'design' => 'تصميم', 'youtube' => 'فيديو يوتيوب', 'podcast' => 'حلقة بودكاست'];
$sel = function ($name, $cur, $required = true) use ($names) {
    $h = '<select name="' . $name . '" class="form-control input-sm"' . ($required ? ' required' : '') . '><option value="">— اختار —</option>';
    foreach ($names as $id => $n) { $h .= '<option value="' . $id . '"' . ((int) $cur === $id ? ' selected' : '') . '>' . html_escape($n) . '</option>'; }
    return $h . '</select>';
};
$stars = function ($name) {
    $h = '<select name="' . $name . '" class="form-control input-sm" required><option value="">—</option>';
    foreach ([5 => '★★★★★ 5 مبسوط جدًا', 4 => '★★★★☆ 4 كويس', 3 => '★★★☆☆ 3 طلب تعديل', 2 => '★★☆☆☆ 2 مش راضي', 1 => '★☆☆☆☆ 1 رفض'] as $v => $l) { $h .= '<option value="' . $v . '">' . $l . '</option>'; }
    return $h . '</select>';
};
?>
<style>
.dse-rt .row-item{border:1px solid #e5e7eb;border-radius:12px;padding:12px;margin-bottom:10px;background:#fff}
.dse-rt .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:8px;margin-top:8px}
.dse-rt label{font-size:12px;margin:0 0 2px;display:block}
</style>
<div id="wrapper"><div class="content dse-rt">
  <div class="panel_s"><div class="panel-body">
    <h4 class="tw-font-semibold" style="margin-top:0">⭐ تقييمات العملاء</h4>
    <p class="text-muted" style="margin:0">كل فيديو بينزل بيظهر هنا. اسأل العميل على الواتساب: <b>"رأيك في الفيديو اللي نزل من 5؟ التصوير · المونتاج · الفكرة"</b> وسجّل رده.
      التصوير بيتحسب للمصوّر · المونتاج للمونتير · السكربت لموظف المحتوى. الموظف بيشوف النجوم وكلام العميل في الـ KPI بتاعه — من غير ما يعرف مين سجّل. الصفحة دي للمديرين بس.</p>
    <p class="small text-muted" style="margin:6px 0 0">لو العميل قيّم بنفسه من اللينك اللي في الرسالة، الفيديو بيختفي من هنا لوحده.</p>
    <?php if (!empty($since)) { ?>
      <p class="small" style="margin:6px 0 0">📅 التقييمات بدأت من <b><?= date('d/m/Y', strtotime($since)); ?></b> — اللي نزل قبل كده مش ظاهر ومش محسوب.
        <?php if (is_admin()) { ?><?= form_open(admin_url('dse_kpi/ratings'), ['class' => 'inline-block', 'onsubmit' => "return confirm('تبدأ التقييمات من النهارده؟ أي فيديو نزل قبل دلوقتي ومتقيّمش هيتشال من هنا.')"]); ?><input type="hidden" name="restart" value="1"><button class="btn btn-link btn-xs">ابدأ من النهارده</button><?= form_close(); ?><?php } ?></p>
    <?php } ?>
  </div></div>

  <?php $dl = json_decode((string) get_option('dse_kpi_digest_log'), true); ?>
  <div class="panel_s"><div class="panel-body small" style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between">
    <div>📧 <b>تذكير "زنّي على العملاء":</b> كل يوم شغل الساعة <?= html_escape(get_option('dse_kpi_rating_ask_hours') ?: '9,14'); ?> · ولو فيديو عدّى عليه <?= (int) (get_option('dse_kpi_rating_escalate_days') ?: 5); ?> أيام بيوصل لإبراهيم.
      <?php if ($dl) { ?><br>آخر تذكير: <?= date('d/m H:i', strtotime($dl['at'])); ?> —
        <?= !empty($dl['note']) ? html_escape($dl['note']) : ((int) $dl['count'] . ' فيديو · اتبعت لـ ' . html_escape(implode('، ', $dl['sent']) ?: '—')); ?>
        <?php foreach (($dl['failed'] ?? []) as $n => $why) { ?><span class="text-danger"> · ❌ <?= html_escape($n . ': ' . $why); ?></span><?php } ?>
        <?= !empty($dl['escalated']) ? ' · ⚠️ اتصعّد لـ ' . html_escape(implode('، ', $dl['escalated'])) : ''; ?>
      <?php } else { ?><br><span class="text-muted">لسه مفيش تذكير اتبعت.</span><?php } ?>
    </div>
    <?= form_open(admin_url('dse_kpi/ratings')); ?><input type="hidden" name="remind" value="1"><button class="btn btn-warning btn-sm">📧 ابعت التذكير لمارينا دلوقتي</button><?= form_close(); ?>
  </div></div>

  <h5 class="bold">⏳ مستني رأي العميل (<?= count($pending); ?>)</h5>
  <?php if (!$pending) { ?><div class="panel_s"><div class="panel-body text-success">✅ كل الفيديوهات اتسجل رأي العميل فيها</div></div><?php } ?>
  <?php foreach ($pending as $p) { $design = $p['type'] === 'design'; ?>
    <div class="row-item" id="p<?= (int) $p['id']; ?>">
      <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between">
        <div><?= $icons[$p['type']] ?? '🎬'; ?> <b><?= html_escape($p['company']); ?></b> · <?= $labels[$p['type']] ?? $p['type']; ?> · نزل <?= date('d/m', strtotime($p['published_at'])); ?>
          · <a href="<?= html_escape($p['post_url']); ?>" target="_blank" rel="noopener">شوف البوست</a></div>
        <?php if ($p['days'] >= 2) { ?><span class="label label-danger">من <?= (int) $p['days']; ?> يوم</span><?php } elseif ($p['days'] >= 1) { ?><span class="label label-warning">امبارح</span><?php } else { ?><span class="label label-info">النهارده</span><?php } ?>
      </div>
      <?= form_open(admin_url('dse_kpi/ratings')); ?>
        <input type="hidden" name="post_id" value="<?= (int) $p['id']; ?>">
        <div class="grid">
          <?php if (!$design) { ?>
            <div><label>📷 مين صوّر <span class="text-muted">(من حجز الجلسة)</span></label><?= $sel('shooter_id', $p['shooter_id']); ?></div>
            <div><label>⭐ التصوير</label><?= $stars('score[shoot]'); ?></div>
          <?php } ?>
          <div><label>✂️ مين <?= $design ? 'صمّم' : 'منتج'; ?><?= $p['editor_suggest'] ? ' <span class="text-muted">(مقترح)</span>' : ''; ?></label><?= $sel('editor_id', $p['editor_suggest']); ?></div>
          <div><label>⭐ <?= $design ? 'التصميم' : 'المونتاج'; ?></label><?= $stars('score[edit]'); ?></div>
          <div><label>⭐ <?= $design ? 'الفكرة والكلام' : 'الفكرة والسكربت'; ?></label><?= $stars('score[content]'); ?></div>
        </div>
        <input name="note" class="form-control input-sm mtop5" placeholder="العميل قال إيه؟ (إجباري لو أي تقييم 3 أو أقل)" maxlength="500">
        <button class="btn btn-primary btn-sm mtop5">سجّل رأي العميل</button>
      <?= form_close(); ?>
    </div>
  <?php } ?>

  <h5 class="bold mtop20">✅ اتسجل مؤخرًا</h5>
  <div class="panel_s"><div class="panel-body" style="overflow-x:auto">
    <?php if (!$recent) { ?><p class="text-muted">لسه مفيش</p><?php } else { ?>
    <table class="table table-condensed"><thead><tr><th>العميل</th><th>التصوير</th><th>المونتاج</th><th>الفكرة</th><th>الملاحظة</th><th>اتسجل</th></tr></thead><tbody>
      <?php foreach ($recent as $r) { ?>
        <tr>
          <td><?= $icons[$r['type']] ?? '🎬'; ?> <a href="<?= html_escape($r['post_url']); ?>" target="_blank" rel="noopener"><?= html_escape($r['company']); ?></a><div class="small text-muted">نزل <?= date('d/m', strtotime($r['published_at'])); ?></div></td>
          <?php foreach (['shoot', 'edit', 'content'] as $a) { $x = $r['aspects'][$a] ?? null; ?>
            <td><?= $x ? '<b style="color:#d97706">' . str_repeat('★', $x['score']) . '</b><span style="color:#cbd5e1">' . str_repeat('★', 5 - $x['score']) . '</span><div class="small text-muted">' . html_escape($x['staff']) . '</div>' : '—'; ?></td>
          <?php } ?>
          <td class="small"><?= html_escape((string) $r['note']); ?></td>
          <td class="small text-muted"><?= $r['source'] === 'client' ? 'العميل من اللينك' : html_escape((string) $r['by']); ?><br><?= date('d/m', strtotime($r['created_at'])); ?></td>
        </tr>
      <?php } ?>
    </tbody></table>
    <?php } ?>
  </div></div>
</div></div>
<?php init_tail(); ?>
</body></html>
