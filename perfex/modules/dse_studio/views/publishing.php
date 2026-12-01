<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php init_head(); ?>
<div id="wrapper">
  <div class="content">
    <div class="row">
      <div class="col-md-5">
        <div class="panel_s"><div class="panel-body">
          <h4 class="tw-font-semibold">🎬 نزل على السوشيال</h4>
          <p class="text-muted">حط لينك البوست — بيتبعت لجروب العميل على الواتساب ومعاه لينك التقييم والرصيد الباقي.</p>
          <?= form_open(admin_url('dse_studio/publish')); ?>
            <input type="hidden" name="back" value="publishing">
            <div class="form-group">
              <label>العميل</label>
              <select name="clientid" class="form-control selectpicker" data-live-search="true" required>
                <option value="">اختار العميل…</option>
                <?php foreach ($clients as $c) { ?>
                  <option value="<?= (int) $c['userid']; ?>" <?= $selected === (int) $c['userid'] ? 'selected' : ''; ?>
                    data-subtext="<?= $c['wa_group_jid'] ? '' : '⚠️ مفيش جروب'; ?>"><?= html_escape($c['company']); ?></option>
                <?php } ?>
              </select>
            </div>
            <div class="form-group">
              <label>النوع</label>
              <select name="type" class="form-control">
                <?php foreach (dse_post_types() as $t => $pt) { ?><option value="<?= $t; ?>"><?= $pt['label']; ?><?= $t === 'design' ? ' (بيتخصم من الرصيد)' : ''; ?></option><?php } ?>
              </select>
            </div>
            <div class="row">
              <div class="col-xs-6"><div class="form-group dse-crew-shooter_id"><label>📷 مين صوّر</label><select name="shooter_id" class="form-control" ><option value="">— اختار —</option><?php foreach (($staff ?? []) as $s) { ?><option value="<?= (int) $s['staffid']; ?>" <?= (int) ($crew[$selected]['shooter_id'] ?? 0) === (int) $s['staffid'] ? 'selected' : ''; ?>><?= html_escape($s['firstname'] . ' ' . $s['lastname']); ?></option><?php } ?></select></div></div>
              <div class="col-xs-6"><div class="form-group dse-crew-editor_id"><label>✂️ مين عمل المونتاج / التصميم</label><select name="editor_id" class="form-control" required><option value="">— اختار —</option><?php foreach (($staff ?? []) as $s) { ?><option value="<?= (int) $s['staffid']; ?>" <?= (int) ($crew[$selected]['editor_id'] ?? 0) === (int) $s['staffid'] ? 'selected' : ''; ?>><?= html_escape($s['firstname'] . ' ' . $s['lastname']); ?></option><?php } ?></select></div></div>
            </div>
            <p class="small text-muted" style="margin-top:-8px">تقييم العميل للبوست ده بيتحسب في الـ KPI بتاعهم.</p>
            <div class="form-group">
              <label>لينك البوست</label>
              <input name="post_url" class="form-control" dir="ltr" placeholder="https://www.instagram.com/p/..." required>
            </div>
            <div class="form-group">
              <label>ميعاد النزول <span class="text-muted small">(فاضي = نزل دلوقتي · لو عامل Schedule حط الميعاد)</span></label>
              <input type="datetime-local" name="publish_at" class="form-control" min="<?= date('Y-m-d\TH:i'); ?>">
              <p class="small text-muted" style="margin:4px 0 0">العميل بتوصله الرسالة دلوقتي وفيها: "🗓 هينزل الخميس 05/11 الساعة 8:00 م" + اللينك.</p>
            </div>
            <div class="form-group">
              <label>عنوان (اختياري)</label>
              <input name="title" class="form-control">
            </div>
            <button class="btn btn-primary btn-block">ابعت لجروب العميل</button>
          <?= form_close(); ?>
        </div></div>
      </div>

      <div class="col-md-7">
        <div class="panel_s"><div class="panel-body">
          <h5 class="bold">🗓 لازم ينزل النهارده <span class="text-muted small">(من مواعيد التنزيل في بروفايل كل عميل)</span></h5>
          <?php if (empty($due)) { ?><p class="text-muted">مفيش مواعيد تنزيل النهارده</p><?php } else { ?>
          <table class="table table-condensed"><tbody>
            <?php foreach ($due as $d) { ?>
              <tr class="<?= $d['done'] ? 'success' : ''; ?>">
                <td><?= dse_post_types()[$d['type']]['label'] ?? $d['type']; ?></td>
                <td><a href="<?= admin_url('dse_studio/publishing?client=' . (int) $d['clientid']); ?>"><b><?= html_escape($d['company']); ?></b></a></td>
                <td><?= $d['done'] ? '<span class="label label-success">✅ نزل</span>' : '<span class="label label-warning">⏳ لسه</span>'; ?></td>
              </tr>
            <?php } ?>
          </tbody></table>
          <?php } ?>
        </div></div>
        <div class="panel_s"><div class="panel-body">
          <h5 class="bold">آخر اللي نزل</h5>
          <?php if (!$recent) { ?><p class="text-muted">لسه مفيش</p><?php } ?>
          <table class="table table-condensed">
            <tbody>
            <?php foreach ($recent as $p) { ?>
              <tr>
                <td><?= ['design' => '🎨', 'youtube' => '📺', 'podcast' => '🎙'][$p['type']] ?? '🎬'; ?></td>
                <td><b><?= html_escape($p['company']); ?></b><?= $p['title'] ? '<div class="small text-muted">' . html_escape($p['title']) . '</div>' : ''; ?></td>
                <td><a href="<?= html_escape($p['post_url']); ?>" target="_blank" dir="ltr">اللينك</a></td>
                <td class="small"><?= !empty($p['scheduled']) && strtotime($p['published_at']) > time() ? '🗓 متجدول ' : ''; ?><?= dse_day($p['published_at']) . ' ' . dse_time($p['published_at']); ?></td>
                <td>
                  <?php $st = $p['wa_status']; ?>
                  <span class="label label-<?= ['sent' => 'success', 'queued' => 'info', 'sending' => 'info', 'failed' => 'danger'][$st] ?? 'warning'; ?>">
                    <?= ['sent' => 'وصل الجروب', 'queued' => 'مستني', 'sending' => 'بيتبعت', 'failed' => 'فشل'][$st] ?? 'ماتبعتش (مفيش جروب)'; ?>
                  </span>
                </td>
              </tr>
            <?php } ?>
            </tbody>
          </table>
        </div></div>
      </div>
    </div>
  </div>
</div>
<?php init_tail(); ?>
<script>
// العميل اتغيّر ← المصوّر = مصوّر آخر جلسة · المونتير = آخر مونتير اشتغل له · التصميم مالوش مصوّر
(function () {
  var crew = <?= json_encode($crew ?? new stdClass()); ?>, f = document.querySelector('select[name=clientid]');
  var sh = document.querySelector('select[name=shooter_id]'), ed = document.querySelector('select[name=editor_id]'), ty = document.querySelector('select[name=type]');
  if (!f || !sh || !ed) { return; }
  var apply = function () { var c = crew[f.value] || {}; if (c.shooter_id) { sh.value = c.shooter_id; } if (c.editor_id) { ed.value = c.editor_id; } };
  var t = function () { var d = ty && ty.value === 'design'; document.querySelector('.dse-crew-shooter_id').style.display = d ? 'none' : ''; if (d) { sh.value = ''; } };
  (window.jQuery ? jQuery(f).on('change', apply) : f.addEventListener('change', apply));
  if (ty) { ty.addEventListener('change', t); t(); }
})();
</script>
</body></html>
