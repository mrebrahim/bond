<?php defined('BASEPATH') or exit('No direct script access allowed'); ?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>قيّم الشغل — Digital Solution</title>
<style>
:root{--bg:#f6f7fb;--card:#fff;--ink:#0f172a;--muted:#64748b;--line:#e2e8f0;--star:#f59e0b;--brand:#4f46e5}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font-family:"IBM Plex Sans Arabic",Tahoma,Arial,sans-serif;line-height:1.7}
.wrap{max-width:460px;margin:0 auto;padding:20px 16px}
.card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:20px;box-shadow:0 1px 2px rgba(0,0,0,.04)}
h1{font-size:20px;margin:0 0 4px}.muted{color:var(--muted);font-size:14px}
.q{margin:18px 0 6px;font-weight:700}
.stars{display:flex;flex-direction:row-reverse;justify-content:flex-end;gap:6px}
.stars input{position:absolute;opacity:0;width:1px;height:1px}
.stars label{font-size:38px;line-height:1;cursor:pointer;color:#cbd5e1;user-select:none}
.stars label:hover,.stars label:hover~label,.stars input:checked~label{color:var(--star)}
.stars input:focus-visible+label{outline:2px solid var(--brand);border-radius:6px}
textarea{width:100%;min-height:80px;border:1px solid var(--line);border-radius:10px;padding:10px;font:inherit;margin-top:6px}
button{width:100%;margin-top:16px;background:var(--brand);color:#fff;border:0;border-radius:12px;padding:14px;font:inherit;font-weight:700;font-size:16px;cursor:pointer}
.ok{background:#f0fdf4;border:1px solid #86efac;color:#166534;border-radius:10px;padding:12px;margin-bottom:12px}
.err{background:#fef2f2;border:1px solid #fca5a5;color:#991b1b;border-radius:10px;padding:12px;margin-bottom:12px}
a{color:var(--brand)}
</style>
</head>
<body><div class="wrap"><div class="card">
<?php if (!$post) { ?>
  <h1>اللينك ده مش شغال</h1>
  <p class="muted">ممكن يكون اتنسخ ناقص. ابعتلنا على الجروب وهنظبطه.</p>
<?php } else {
    $aspects = dse_rating_aspects($post['type']);
    $have    = [];
    foreach ($post['ratings'] as $r) { $have[$r['aspect']] = (int) $r['score']; }
    $note    = $post['ratings'][0]['note'] ?? '';
?>
  <h1>رأيك يفرق معانا ⭐</h1>
  <p class="muted"><?= html_escape($post['company']); ?> · <?= html_escape(dse_post_types()[$post['type']]['label'] ?? 'البوست'); ?> اللي نزل <?= date('d/m', strtotime($post['published_at'])); ?> · <a href="<?= html_escape($post['post_url']); ?>" target="_blank" rel="noopener">شوفه</a></p>
  <?php if ($msg) { ?><div class="ok"><?= html_escape($msg); ?></div><?php } ?>
  <?php if ($err) { ?><div class="err"><?= html_escape($err); ?></div><?php } ?>
  <?= form_open(site_url('dse_studio/rate/p/' . $token)); ?>
    <?php foreach ($aspects as $k => $label) { ?>
      <div class="q"><?= html_escape($label); ?></div>
      <div class="stars" role="radiogroup" aria-label="<?= html_escape($label); ?>">
        <?php for ($i = 5; $i >= 1; $i--) { $id = 's_' . $k . '_' . $i; ?>
          <input type="radio" id="<?= $id; ?>" name="score[<?= $k; ?>]" value="<?= $i; ?>" <?= ($have[$k] ?? 0) === $i ? 'checked' : ''; ?> required>
          <label for="<?= $id; ?>" title="<?= $i; ?> من 5">★</label>
        <?php } ?>
      </div>
    <?php } ?>
    <div class="q">عايز تقولنا حاجة؟ <span class="muted">(اختياري)</span></div>
    <textarea name="note" maxlength="500" placeholder="أي ملاحظة على التصوير أو المونتاج أو الفكرة"><?= html_escape((string) $note); ?></textarea>
    <button><?= $have ? 'عدّل التقييم' : 'ابعت التقييم'; ?></button>
  <?= form_close(); ?>
<?php } ?>
</div></div></body></html>
