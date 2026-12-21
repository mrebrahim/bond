<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<?php init_head(); ?>
<?php $today = date('Y-m-d'); $phases = dse_onb_phases(); ?>
<div id="wrapper"><div class="content">
  <div class="row">
    <div class="col-md-4">
      <?php if ($can_create) { ?>
      <div class="panel_s"><div class="panel-body">
        <h4 class="tw-font-semibold" style="margin-top:0">📂 افتح ملف لعميل جديد</h4>
        <p class="text-muted small">العميل لازم يكون متسجل في Perfex الأول (Customers ← New Customer). أول ما تفتح الملف، تاسكات المرحلة الأولى بتنزل على التيم بمواعيدها.</p>
        <?= form_open(admin_url('dse_onboarding/open')); ?>
          <div class="form-group">
            <select name="clientid" class="form-control selectpicker" data-live-search="true" required>
              <option value="">— اختار العميل —</option>
              <?php foreach ($clients as $c) { ?><option value="<?= (int) $c['userid']; ?>"><?= html_escape($c['company']); ?></option><?php } ?>
            </select>
          </div>
          <div class="form-group"><input name="note" class="form-control" placeholder="ملاحظة (مثلًا: دفع 3000 من 6000 والباقي على قسطين)"></div>
          <button class="btn btn-primary btn-block">📂 افتح الملف</button>
        <?= form_close(); ?>
        <p class="small text-muted" style="margin-top:8px">💡 العميل الجديد بيتفتحله ملف لوحده كمان أول ما تتسجل له دفعة (لو محدش فتحه).</p>
      </div></div>
      <?php } ?>

      <div class="panel_s"><div class="panel-body">
        <h4 class="tw-font-semibold" style="margin-top:0">✋ خطواتي</h4>
        <?php if (!$mine) { ?><p class="text-muted">مفيش حاجة عليك دلوقتي 👌</p><?php } ?>
        <?php foreach ($mine as $s) { $late = $s['due_date'] && $s['due_date'] < $today; ?>
          <a href="<?= admin_url('dse_onboarding/file/' . (int) $s['file_id'] . '#step-' . (int) $s['id']); ?>" style="display:block;padding:8px 0;border-bottom:1px solid #f1f5f9;color:inherit">
            <b><?= html_escape($s['company']); ?></b> — <?= html_escape($s['title']); ?><br>
            <small class="<?= $late ? 'text-danger' : 'text-muted'; ?>">⏱ <?= date('d/m', strtotime($s['due_date'])); ?><?= $late ? ' — متأخرة' : ''; ?></small>
          </a>
        <?php } ?>
      </div></div>
    </div>

    <div class="col-md-8">
      <?php if ($can_view) { ?>
      <div class="panel_s"><div class="panel-body">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
          <h4 class="tw-font-semibold" style="margin:0">الملفات</h4>
          <div class="btn-group btn-group-sm">
            <?php foreach (['open' => 'المفتوحة', 'done' => 'خلصت', 'cancelled' => 'اتلغت', 'all' => 'الكل'] as $k => $l) { ?>
              <a class="btn btn-<?= $status === $k ? 'primary' : 'default'; ?>" href="<?= admin_url('dse_onboarding?status=' . $k); ?>"><?= $l; ?></a>
            <?php } ?>
          </div>
        </div>
        <?php if (!$files) { ?><p class="text-muted">مفيش ملفات هنا.</p><?php } ?>
        <table class="table table-hover" style="<?= $files ? '' : 'display:none'; ?>">
          <thead><tr><th>العميل</th><th>المرحلة</th><th style="width:28%">التقدم</th><th>مستني مين</th></tr></thead>
          <tbody>
          <?php foreach ($files as $f) { ?>
            <tr onclick="location.href='<?= admin_url('dse_onboarding/file/' . (int) $f['id']); ?>'" style="cursor:pointer">
              <td><b><?= html_escape($f['company']); ?></b><br><small class="text-muted">من <?= date('d/m', strtotime($f['opened_at'])); ?><?= $f['source'] === 'payment' ? ' · مع أول دفعة' : ''; ?></small></td>
              <td><?= $f['status'] === 'open' ? ($phases[(int) $f['phase']] ?? '') : ($f['status'] === 'done' ? '✅ خلص' : 'اتلغى'); ?></td>
              <td>
                <div style="height:8px;background:#e5e7eb;border-radius:5px;overflow:hidden"><div style="height:100%;width:<?= (int) $f['pct']; ?>%;background:#22c55e"></div></div>
                <small><?= (int) $f['done']; ?>/<?= (int) $f['total']; ?></small>
                <?php if ($f['late']) { ?><span class="label label-danger"><?= (int) $f['late']; ?> متأخر</span><?php } ?>
              </td>
              <td class="small">
                <?php foreach ($f['open_steps'] as $s) { ?>
                  <div class="<?= $s['late'] ? 'text-danger' : ''; ?>"><?= html_escape($s['title']); ?> ← <?= html_escape(get_instance()->dse_onboarding_model->staff_name($s['staff_id'])); ?></div>
                <?php } ?>
              </td>
            </tr>
          <?php } ?>
          </tbody>
        </table>
      </div></div>
      <?php } ?>
    </div>
  </div>
</div></div>
<?php init_tail(); ?>
</body></html>
