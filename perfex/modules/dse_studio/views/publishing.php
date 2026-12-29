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
                <optgroup label="🚨 بوست طوارئ — العميل مصوّرش">
                  <option value="em_repost">🔁 ريل قديم بيتنزل تاني (مش بيتخصم)</option>
                  <option value="em_design">🎨 تصميم / صورة طوارئ (مش بيتخصم — حتى لو مالوش تصميمات)</option>
                  <option value="em_voice">🎙 ريل على فويس العميل (بيتخصم ريل)</option>
                </optgroup>
              </select>
              <p class="small text-muted" style="margin:4px 0 0">🚨 الريل القديم والتصميم: <?= (int) (get_option('dse_emergency_week_max') !== '' && get_option('dse_emergency_week_max') !== false ? get_option('dse_emergency_week_max') : 1); ?> في الأسبوع و<?= (int) (get_option('dse_emergency_month_max') ?: 4); ?> في الشهر بالكتير لكل عميل (الريل على الفويس مالوش حد). الطوارئ بيتحسب في "البوستات نزلت في مواعيدها" لمادونا عادي، وبيقفل ميعاد الريل بتاع اليوم.</p>
            </div>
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
        <div class="panel_s" id="rescue"><div class="panel-body">
          <h5 class="bold">🆘 مواعيد ريل محتاجة إنقاذ <span class="text-muted small">(العميل معندوش تصوير جاهز)</span></h5>
          <p class="small text-muted" style="margin-bottom:8px">قبل الميعاد بـ <?= (int) (get_option('dse_rescue_days') ?: 3); ?> أيام: ابعت سكربت يسجّل عليه فويس ونعمل عليه B-roll (بيتخصم ريل) · آخر ميعاد للفويس اليوم اللي قبله · مجاش ← تصميم بدل الريل (مش بيتخصم من رصيده). الميعاد بيتحسب في "البوستات نزلت في مواعيدها" في الحالتين.</p>
          <?php $rescues = $rescues ?? []; if (!$rescues) { ?><p class="text-muted">مفيش مواعيد محتاجة إنقاذ 👌</p><?php } ?>
          <?php $rs = Dse_studio_model::rescue_statuses(); foreach ($rescues as $r) { $open = in_array($r['status'], ['open', 'voice', 'filmed', 'design'], true); ?>
            <div class="dse-box" style="border:1px solid #e5e7eb;border-radius:6px;padding:8px 10px;margin-bottom:8px;<?= $r['status'] === 'design' ? 'background:#fff7ed' : ($open ? '' : 'opacity:.65'); ?>">
              <div>
                <b><?= html_escape($r['company']); ?></b> · ريل <?= dse_day($r['slot_day']); ?> · آخر يوم للفويس <?= dse_day($r['deadline']); ?>
                <span class="label label-<?= ['open' => 'warning', 'voice' => 'info', 'filmed' => 'info', 'design' => 'danger', 'done' => 'success', 'cancelled' => 'default'][$r['status']] ?? 'default'; ?>"><?= $rs[$r['status']] ?? $r['status']; ?></span>
                <?php if ($r['status'] === 'done' && $r['outcome']) { ?><span class="small text-muted"><?= ['reel_film' => 'ريل', 'reel_voice' => 'ريل على الفويس', 'design' => 'تصميم بدل الريل'][$r['outcome']] ?? ''; ?></span><?php } ?>
              </div>
              <div class="small text-muted">
                <?= $r['script_sent_at'] ? '📨 السكربت اتبعت ' . dse_day($r['script_sent_at']) : '📨 السكربت لسه ماتبعتش'; ?>
                · <?= $r['chased_at'] ? '📞 اتكلّم ' . dse_day($r['chased_at']) : '📞 لسه محدش كلّمه'; ?>
                <?= $r['voice_at'] ? ' · 🎙 الفويس وصل ' . dse_day($r['voice_at']) : ''; ?><?= $r['note'] ? ' — ' . html_escape($r['note']) : ''; ?>
              </div>
              <?php if ($open) { ?>
                <div class="mtop5">
                  <?php if (in_array($r['status'], ['open', 'design'], true)) { ?>
                    <details class="inline-block"><summary class="btn btn-default btn-xs">📨 ابعت السكربت للجروب</summary>
                      <?= form_open(admin_url('dse_studio/rescue/' . $r['id'] . '/send_script')); ?>
                        <input name="title" class="form-control input-sm mtop5" placeholder="عنوان الريل" value="<?= html_escape($r['script']['topic'] ?? ''); ?>">
                        <textarea name="body" class="form-control input-sm mtop5" rows="5" placeholder="نص السكربت اللي هيسجّل عليه" required><?= html_escape($r['script']['script'] ?? ''); ?></textarea>
                        <button class="btn btn-primary btn-xs mtop5">ابعت</button>
                      <?= form_close(); ?>
                    </details>
                  <?php } ?>
                  <?php foreach (['chased' => ['📞 كلّمته', 'default'], 'voice' => ['🎙 الفويس وصل', 'info'], 'filmed' => ['🎬 هيصوّر / صوّر', 'default'], 'design' => ['🎨 تصميم بدل الريل', 'warning']] as $a => $b) {
                      if (($a === 'voice' && $r['status'] === 'voice') || ($a === 'filmed' && $r['status'] === 'filmed') || ($a === 'design' && $r['status'] === 'design')) { continue; } ?>
                    <?= form_open(admin_url('dse_studio/rescue/' . $r['id'] . '/' . $a), ['class' => 'inline-block']); ?>
                      <?php if ($a === 'chased') { ?><input name="note" class="form-control input-sm inline-block" style="width:150px" placeholder="قال إيه؟"><?php } ?>
                      <button class="btn btn-<?= $b[1]; ?> btn-xs"><?= $b[0]; ?></button>
                    <?= form_close(); ?>
                  <?php } ?>
                  <details class="inline-block"><summary class="small text-muted">الغي</summary>
                    <?= form_open(admin_url('dse_studio/rescue/' . $r['id'] . '/cancel'), ['class' => 'form-inline']); ?>
                      <input name="note" class="form-control input-sm" placeholder="ليه؟ (العميل موقف النشر …)" required>
                      <button class="btn btn-danger btn-xs">الغي</button>
                    <?= form_close(); ?>
                  </details>
                </div>
              <?php } ?>
            </div>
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
</body></html>
