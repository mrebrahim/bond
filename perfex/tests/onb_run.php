<?php
// اختبارات بلاجين "فتح ملف عميل" — من غير Perfex: داتابيز مزيّفة على SQLite
// php perfex/tests/onb_run.php

define('BASEPATH', __DIR__);
$mod = __DIR__ . '/../modules/dse_onboarding';
set_error_handler(function ($n, $s, $f, $l) { throw new ErrorException("$s in " . basename($f) . ":$l"); });

$OPT = ['dse_kpi_roles' => '{"7":"production","8":"production","2":"team_lead","15":"content","16":"account","3":"hr"}', 'dse_kpi_weekend' => '5,6'];
function db_prefix() { return 'tbl'; }
function get_option($k) { global $OPT; return $OPT[$k] ?? ''; }
function add_option($k, $v, $a = 1) { global $OPT; if (!isset($OPT[$k])) { $OPT[$k] = $v; } }
function update_option($k, $v) { global $OPT; $OPT[$k] = $v; }
function admin_url($u = '') { return 'https://crm.test/admin/' . $u; }
$ME = 1;
function get_staff_user_id() { global $ME; return $ME; }
$ADMIN = true;
function is_admin() { global $ADMIN; return $ADMIN; }
function staff_can($c, $f) { global $ADMIN; return $ADMIN; }
$NOTIF = [];
function add_notification($d) { global $NOTIF; $NOTIF[] = $d; return true; }
function log_message($l, $m) {}
$HOOKS = [];
function register_activation_hook($m, $f) { $GLOBALS['HOOKS']['activate'] = $f; }
function register_language_files() {}
function register_cron_task($f) { $GLOBALS['HOOKS']['cron'] = $f; }
function hooks() { return new class { function add_action($h, $f) { $GLOBALS['HOOKS'][$h] = $f; } }; }
// helpers بتوع الـ views
function html_escape($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function init_head() {}
function init_tail() {}
function form_open($u, $a = []) { return '<form action="' . $u . '">'; }
function form_close() { return '</form>'; }

class R { private $r; function __construct($r) { $this->r = $r; } function result_array() { return $this->r; } function row_array() { return $this->r[0] ?? null; } }
class DB
{
    public $pdo; public $dbdriver = 'sqlite';
    function __construct() { $this->pdo = new PDO('sqlite::memory:'); $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
    function query($sql, $b = []) { $st = $this->pdo->prepare(str_replace('`', '"', $sql)); $st->execute(array_values($b)); return new R($st->columnCount() ? $st->fetchAll(PDO::FETCH_ASSOC) : []); }
    function table_exists($t) { return (bool) $this->pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name=" . $this->pdo->quote($t))->fetch(); }
    function insert($t, $d) { $this->query("INSERT INTO $t (" . implode(',', array_map(function ($k) { return '"' . $k . '"'; }, array_keys($d))) . ') VALUES (' . implode(',', array_fill(0, count($d), '?')) . ')', array_values($d)); }
    function insert_id() { return (int) $this->pdo->lastInsertId(); }
    function update($t, $d, $w) { $this->query("UPDATE $t SET " . implode(',', array_map(function ($k) { return '"' . $k . '" = ?'; }, array_keys($d))) . ' WHERE ' . implode(' AND ', array_map(function ($k) { return '"' . $k . '" = ?'; }, array_keys($w))), array_merge(array_values($d), array_values($w))); }
}
class Loader { function model($m) { global $CI; $CI->dse_onboarding_model = $GLOBALS['M']; } }
$CI = new class { public $db; public $load; public $dse_onboarding_model; };
$CI->db = new DB();
$CI->load = new Loader();
function &get_instance() { global $CI; return $CI; }
class App_Model { public $db; function __construct() { global $CI; $this->db = $CI->db; } }

$db = $CI->db;
$db->pdo->exec('CREATE TABLE tblclients (userid INTEGER PRIMARY KEY AUTOINCREMENT, company TEXT, datecreated TEXT, active INT DEFAULT 1)');
$db->pdo->exec('CREATE TABLE tblstaff (staffid INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, email TEXT, active INT, admin INT)');
$db->pdo->exec("INSERT INTO tblstaff VALUES (1,'إبراهيم','خليل','i@x',1,1),(2,'مينا','مجدي','m@x',1,0),(15,'مادونا','','md@x',1,0),(16,'مارينا','','mr@x',1,0),(7,'أندرو','إسحاق','a@x',1,0)");
$db->pdo->exec('CREATE TABLE tbltasks (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, description TEXT, priority INT, dateadded TEXT, startdate TEXT, duedate TEXT, datefinished TEXT, addedfrom INT, status INT, rel_id INT, rel_type TEXT, is_public INT, billable INT, visible_to_client INT)');
$db->pdo->exec('CREATE TABLE tbltask_assigned (id INTEGER PRIMARY KEY AUTOINCREMENT, staffid INT, taskid INT, assigned_from INT)');
$db->pdo->exec('CREATE TABLE tblinvoices (id INTEGER PRIMARY KEY AUTOINCREMENT, clientid INT, total REAL, status INT)');
$db->pdo->exec('CREATE TABLE tblinvoicepaymentrecords (id INTEGER PRIMARY KEY AUTOINCREMENT, invoiceid INT, amount REAL, date TEXT)');
// جداول الاستوديو اللي البلاجين بتقرا منها
$db->pdo->exec('CREATE TABLE tbldse_clients (clientid INT PRIMARY KEY, wa_group_jid TEXT, wa_group_link TEXT)');
$db->pdo->exec('CREATE TABLE tbldse_wa_outbox (id INTEGER PRIMARY KEY AUTOINCREMENT, clientid INT, msg_key TEXT, dedupe_key TEXT UNIQUE, destination TEXT, body TEXT, manual INT, status TEXT, error TEXT, created_by INT, created_at TEXT, sent_at TEXT)');
$db->pdo->exec('CREATE TABLE tbldse_content_plans (id INTEGER PRIMARY KEY AUTOINCREMENT, clientid INT, month TEXT, task_id INT, review_status TEXT)');

$passed = 0; $failed = 0;
function test($n, $f) { global $passed, $failed, $M; try { $f(); $passed++; echo "  ✔ $n\n"; } catch (Throwable $e) { $failed++; echo "  ✘ $n\n      " . $e->getMessage() . ' @' . $e->getLine() . "\n"; } $GLOBALS['ME'] = 1; $GLOBALS['ADMIN'] = true; }
function ok($c, $m = 'assertion failed') { if (!$c) { $bt = debug_backtrace(); throw new Exception($m . ' (سطر ' . ($bt[0]['line'] ?? '?') . ')'); } }
function throws($fn, $inc) { try { $fn(); } catch (Exception $e) { if (strpos($e->getMessage(), $inc) === false) { throw new Exception('error غلط: ' . $e->getMessage()); } return; } throw new Exception('كان المفروض يرمي error: ' . $inc); }
function q($s, $b = []) { global $db; return $db->query($s, $b)->result_array(); }
function render($view, $vars) { extract($vars); ob_start(); try { include __DIR__ . '/../modules/dse_onboarding/views/' . $view . '.php'; } finally { $h = ob_get_clean(); } return $h; }
function step_of($fid, $key) { return q('SELECT * FROM tbldse_onb_steps WHERE file_id = ? AND step_key = ?', [$fid, $key])[0]; }

echo "فتح ملف عميل:\n";
require $mod . '/dse_onboarding.php';
require $mod . '/models/Dse_onboarding_model.php';
$M = new Dse_onboarding_model();
$M->fixed_time = strtotime('2026-12-21 10:00:00'); // الاتنين

test('التفعيل: الجداول + الإعدادات + تاريخ البداية للفتح الأوتوماتيك', function () {
    global $HOOKS, $OPT;
    $OPT['__now'] = 1;
    call_user_func($HOOKS['activate']);
    ok($GLOBALS['db']->table_exists('tbldse_onb_files') && $GLOBALS['db']->table_exists('tbldse_onb_steps'));
    ok(get_option('dse_onb_auto_open') === '1' && get_option('dse_onb_auto_since') !== '' && strpos(get_option('dse_onb_form_msg'), '{link}') !== false);
    ok(isset($HOOKS['after_payment_added'], $HOOKS['cron'], $HOOKS['admin_init']));
    update_option('dse_onb_auto_since', '2026-12-01 00:00:00');
    $since = get_option('dse_onb_auto_since');
    call_user_func($HOOKS['activate']);
    ok(get_option('dse_onb_auto_since') === $since, 'التفعيل تاني مبيغيرش التاريخ');
});

test('أيام الشغل بتعدّي الجمعة والسبت', function () {
    global $M;
    ok($M->add_workdays('2026-12-21', 0) === '2026-12-21');
    ok($M->add_workdays('2026-12-24', 1) === '2026-12-27', 'الخميس + 1 = الأحد');
    ok($M->add_workdays('2026-12-25', 0) === '2026-12-27', 'الجمعة ← الأحد');
    ok($M->add_workdays('2026-12-21', 3) === '2026-12-24');
});

test('فتح ملف: كل الخطوات + المرحلة الأولى بس نزلت تاسكات للمسؤولين بمواعيد', function () {
    global $M, $db, $NOTIF;
    $db->insert('tblclients', ['company' => 'د. سارة حسن', 'datecreated' => '2026-12-20 10:00:00']);
    $GLOBALS['c1'] = $db->insert_id();
    $NOTIF = [];
    $fid = $M->open_file($GLOBALS['c1'], 'manual', 'دفعت 3000 من 6000');
    $GLOBALS['f1'] = $fid;
    $steps = q('SELECT * FROM tbldse_onb_steps WHERE file_id = ? ORDER BY sort', [$fid]);
    ok(implode(',', array_column($steps, 'step_key')) === 'customer,invoice,package,group,form,plan,scripts,shoot', implode(',', array_column($steps, 'step_key')));
    ok(implode(',', array_column($steps, 'status')) === 'open,open,open,waiting,waiting,waiting,waiting,waiting');
    ok((int) $steps[0]['staff_id'] === 16 && $steps[0]['due_date'] === '2026-12-21' && $steps[1]['due_date'] === '2026-12-22', 'مارينا (account) — النهارده وبكرة');
    $tasks = q('SELECT * FROM tbltasks ORDER BY id');
    ok(count($tasks) === 3, 'تاسكات المرحلة الأولى بس');
    ok($tasks[0]['name'] === '📂 د. سارة حسن: بيانات العميل كاملة في Perfex' && $tasks[0]['rel_type'] === 'customer' && (int) $tasks[0]['rel_id'] === $GLOBALS['c1']);
    ok(strpos($tasks[2]['description'], 'dse_studio/client/' . $GLOBALS['c1'] . '#tab-pkg') !== false && strpos($tasks[2]['description'], 'dse_onboarding/file/' . $fid) !== false);
    ok((int) q('SELECT staffid FROM tbltask_assigned WHERE taskid = ?', [$tasks[0]['id']])[0]['staffid'] === 16);
    ok((int) q('SELECT task_id FROM tbldse_onb_steps WHERE id = ?', [$steps[0]['id']])[0]['task_id'] === (int) $tasks[0]['id']);
    ok(count($NOTIF) === 1 && (int) $NOTIF[0]['touserid'] === 16 && strpos(unserialize($NOTIF[0]['additional_data'])[0], 'الفاتورة') !== false, 'تنبيه واحد لمارينا بالـ 3 خطوات');
    throws(function () use ($M) { $M->open_file($GLOBALS['c1']); }, 'ليه ملف مفتوح بالفعل');
});

test('الخطوة متتعلّمش غير من المسؤول (أو صلاحية تعديل)، واللي مرحلتها مانزلتش لأ', function () {
    global $M;
    $s = step_of($GLOBALS['f1'], 'customer');
    $GLOBALS['ME'] = 7; $GLOBALS['ADMIN'] = false;
    throws(function () use ($M, $s) { $M->tick($s['id'], null, false, false); }, 'الخطوة دي على مارينا');
    $g = step_of($GLOBALS['f1'], 'group');
    $GLOBALS['ME'] = 1;
    throws(function () use ($M, $g) { $M->tick($g['id'], null, false, true); }, 'لسه مرحلتها مانزلتش');
    throws(function () use ($M, $s) { $M->tick($s['id'], '', true, true); }, 'اكتب ليه');
});

test('✔ يقفل التاسك · لما المرحلة تخلص ← اللي بعدها تنزل', function () {
    global $M, $NOTIF;
    $GLOBALS['ME'] = 16; $GLOBALS['ADMIN'] = false;
    $s = step_of($GLOBALS['f1'], 'customer');
    ok($M->tick($s['id'], 'الموبايل اتضاف', false, false) === '✅ الخطوة اتعلّمت');
    $s = step_of($GLOBALS['f1'], 'customer');
    ok($s['status'] === 'done' && (int) $s['done_by'] === 16 && $s['note'] === 'الموبايل اتضاف');
    $t = q('SELECT status, datefinished FROM tbltasks WHERE id = ?', [$s['task_id']])[0];
    ok((int) $t['status'] === 5 && $t['datefinished'] !== null);
    ok(step_of($GLOBALS['f1'], 'group')['status'] === 'waiting', 'لسه المرحلة مخلصتش');
    $M->tick(step_of($GLOBALS['f1'], 'invoice')['id'], null, false, false);
    $NOTIF = [];
    $msg = $M->tick(step_of($GLOBALS['f1'], 'package')['id'], 'باقة 3 شهور', true, false);
    ok(strpos($msg, 'المرحلة خلصت') !== false && strpos($msg, 'الجروب') !== false, $msg);
    ok(step_of($GLOBALS['f1'], 'package')['status'] === 'skipped');
    ok(step_of($GLOBALS['f1'], 'group')['status'] === 'open' && step_of($GLOBALS['f1'], 'form')['status'] === 'open' && step_of($GLOBALS['f1'], 'plan')['status'] === 'waiting');
    ok((int) q('SELECT phase FROM tbldse_onb_files WHERE id = ?', [$GLOBALS['f1']])[0]['phase'] === 2);
    ok(count(q('SELECT id FROM tbltasks')) === 5);
    ok(count($NOTIF) === 0, 'مارينا هي اللي علّمت ← مفيش تنبيه لنفسها');
});

test('فورم الدكاترة: محتاج اللينك والجروب، وبيروح طابور واتساب الاستوديو', function () {
    global $M, $db;
    $f = step_of($GLOBALS['f1'], 'form');
    throws(function () use ($M, $f) { $M->send_form($f['id']); }, 'حط لينك فورم الدكاترة');
    update_option('dse_onb_form_url', 'https://forms.gle/abc');
    throws(function () use ($M, $f) { $M->send_form($f['id']); }, 'مالوش جروب واتساب');
    $db->insert('tbldse_clients', ['clientid' => $GLOBALS['c1'], 'wa_group_jid' => '1203@g.us']);
    ok(strpos($M->send_form($f['id']), 'طابور الواتساب') !== false);
    $o = q('SELECT * FROM tbldse_wa_outbox')[0];
    ok($o['destination'] === '1203@g.us' && (int) $o['manual'] === 1 && $o['status'] === 'queued' && $o['msg_key'] === 'onb_form');
    ok(strpos($o['body'], 'أهلًا د. سارة حسن') !== false && strpos($o['body'], 'https://forms.gle/abc') !== false, $o['body']);
    ok(strpos(step_of($GLOBALS['f1'], 'form')['last_action'], 'الفورم اتبعت') === 0);
    ok(step_of($GLOBALS['f1'], 'form')['status'] === 'open', 'الإرسال مش بيعلّم صح — لازم حد يأكد إن الدكتور ملاه');
});

test('قفل التاسك من Perfex (Complete) ← الخطوة تتعلّم لوحدها · البلان بيستخدم تاسك الاستوديو لو موجود', function () {
    global $M, $db;
    $g = step_of($GLOBALS['f1'], 'group');
    $db->query('UPDATE tbltasks SET status = 5 WHERE id = ?', [$g['task_id']]);
    ok($M->sync_tasks() === 1);
    $g = step_of($GLOBALS['f1'], 'group');
    ok($g['status'] === 'done' && $g['note'] === 'اتقفلت من التاسك في Perfex');
    // الاستوديو طلب الخطة خلاص لمادونا بتاسك
    $db->insert('tbltasks', ['name' => 'خطة يناير لـ د. سارة حسن', 'status' => 1, 'rel_id' => $GLOBALS['c1'], 'rel_type' => 'customer']);
    $pt = $db->insert_id();
    $db->insert('tbldse_content_plans', ['clientid' => $GLOBALS['c1'], 'month' => '2027-01', 'task_id' => $pt, 'review_status' => 'requested']);
    $n = count(q('SELECT id FROM tbltasks'));
    $M->tick(step_of($GLOBALS['f1'], 'form')['id'], 'الردود وصلت', false, true);
    $p = step_of($GLOBALS['f1'], 'plan');
    ok($p['status'] === 'open' && (int) $p['task_id'] === $pt && (int) $p['staff_id'] === 15, 'تاسك الخطة نفسه — مش تاسك مكرر لمادونا');
    ok(count(q('SELECT id FROM tbltasks')) === $n + 1, 'تاسك السكربتات بس اللي اتعمل');
});

test('نقل الخطوة لموظف تاني بينقل التاسك · والأدمن يرجّع خطوة', function () {
    global $M, $NOTIF;
    $s = step_of($GLOBALS['f1'], 'scripts');
    $NOTIF = [];
    ok($M->reassign($s['id'], 2) === 'الخطوة اتنقلت لـ مينا مجدي');
    ok((int) q('SELECT staffid FROM tbltask_assigned WHERE taskid = ?', [$s['task_id']])[0]['staffid'] === 2 && count(q('SELECT id FROM tbltask_assigned WHERE taskid = ?', [$s['task_id']])) === 1);
    ok((int) $NOTIF[0]['touserid'] === 2);
    throws(function () use ($M, $s) { $M->reassign($s['id'], 999); }, 'اختار موظف');
    $g = step_of($GLOBALS['f1'], 'group');
    ok($M->reopen($g['id']) === 'الخطوة رجعت مفتوحة');
    ok(step_of($GLOBALS['f1'], 'group')['status'] === 'open' && (int) q('SELECT status FROM tbltasks WHERE id = ?', [$g['task_id']])[0]['status'] === 1);
    $M->tick($g['id'], null, false, true);
});

test('آخر خطوة ← الملف خلص وإبراهيم بيوصله تنبيه', function () {
    global $M, $NOTIF;
    $M->tick(step_of($GLOBALS['f1'], 'plan')['id'], null, false, true);
    $M->tick(step_of($GLOBALS['f1'], 'scripts')['id'], null, false, true);
    $sh = step_of($GLOBALS['f1'], 'shoot');
    ok($sh['status'] === 'open' && (int) $sh['staff_id'] === 2, 'التيم ليدر');
    $GLOBALS['ME'] = 2;
    $NOTIF = [];
    ok($M->tick($sh['id'], null, false, false) === '✅ الخطوة اتعلّمت — والملف كله خلص 🎉');
    $f = q('SELECT * FROM tbldse_onb_files WHERE id = ?', [$GLOBALS['f1']])[0];
    ok($f['status'] === 'done' && $f['closed_at'] !== null);
    ok(in_array(1, array_map('intval', array_column($NOTIF, 'touserid')), true));
    throws(function () use ($M, $sh) { $M->tick($sh['id']); }, 'الملف ده مقفول');
});

test('الفتح الأوتوماتيك: عميل جديد دفع ← ملف · القديم أو اللي ليه ملف ← لأ', function () {
    global $M, $db, $HOOKS;
    $db->insert('tblclients', ['company' => 'د. قديم', 'datecreated' => '2025-05-01 10:00:00']); $old = $db->insert_id();
    $db->insert('tblclients', ['company' => 'د. جديد', 'datecreated' => '2026-12-21 09:00:00']); $new = $db->insert_id();
    $db->insert('tblinvoices', ['clientid' => $old, 'total' => 5000, 'status' => 2]); $io = $db->insert_id();
    $db->insert('tblinvoicepaymentrecords', ['invoiceid' => $io, 'amount' => 5000, 'date' => '2026-12-21']);
    $db->insert('tblinvoices', ['clientid' => $new, 'total' => 6000, 'status' => 3]); $in = $db->insert_id();
    $db->insert('tblinvoicepaymentrecords', ['invoiceid' => $in, 'amount' => 3000, 'date' => '2026-12-21']); $pay = $db->insert_id();
    $db->insert('tblinvoicepaymentrecords', ['invoiceid' => $io + 100, 'amount' => 1, 'date' => '2026-12-21']);
    call_user_func($HOOKS['after_payment_added'], $pay);
    $f = q('SELECT * FROM tbldse_onb_files WHERE clientid = ?', [$new]);
    ok(count($f) === 1 && $f[0]['source'] === 'payment' && $f[0]['note'] === 'اتفتح لوحده مع أول دفعة');
    ok(!q('SELECT id FROM tbldse_onb_files WHERE clientid = ?', [$old]), 'العميل القديم مبيتفتحلوش');
    ok($M->auto_open() === [], 'مبيتكررش');
    // العميل الأول ملفه خلص ودفع تاني (تجديد) ← مفيش ملف جديد
    $db->query('UPDATE tblclients SET datecreated = ? WHERE userid = ?', ['2026-12-20 10:00:00', $GLOBALS['c1']]);
    $db->insert('tblinvoices', ['clientid' => $GLOBALS['c1'], 'total' => 6000, 'status' => 2]); $i1 = $db->insert_id();
    $db->insert('tblinvoicepaymentrecords', ['invoiceid' => $i1, 'amount' => 6000, 'date' => '2026-12-21']);
    ok($M->auto_open() === [] && count(q('SELECT id FROM tbldse_onb_files WHERE clientid = ?', [$GLOBALS['c1']])) === 1);
    update_option('dse_onb_auto_open', '0');
    $db->insert('tblclients', ['company' => 'د. تالت', 'datecreated' => '2026-12-21 09:00:00']); $c3 = $db->insert_id();
    $db->insert('tblinvoices', ['clientid' => $c3, 'total' => 1, 'status' => 2]); $i3 = $db->insert_id();
    $db->insert('tblinvoicepaymentrecords', ['invoiceid' => $i3, 'amount' => 1, 'date' => '2026-12-21']);
    ok($M->auto_open() === [], 'الإعداد مقفول');
    update_option('dse_onb_auto_open', '1');
    $GLOBALS['c3'] = $c3;
});

test('إلغاء الملف بيقفل التاسكات المفتوحة · ويتفتح تاني بالزرار', function () {
    global $M;
    $f = q("SELECT id FROM tbldse_onb_files WHERE source = 'payment'")[0]['id'];
    throws(function () use ($M, $f) { $M->cancel($f, ''); }, 'اكتب سبب');
    $open = q("SELECT task_id FROM tbldse_onb_steps WHERE file_id = ? AND status = 'open'", [$f]);
    ok($M->cancel($f, 'رجع في كلامه') === 'الملف اتلغى');
    foreach ($open as $o) { ok((int) q('SELECT status FROM tbltasks WHERE id = ?', [$o['task_id']])[0]['status'] === 5); }
    $cid = q('SELECT clientid FROM tbldse_onb_files WHERE id = ?', [$f])[0]['clientid'];
    ok($M->open_file($cid) > $f);
});

test('الإعدادات: مسؤول ثابت وأيام وخطوة مش محتاجينها', function () {
    global $M;
    $M->save_steps_config([
        'customer' => ['title' => 'بيانات العميل كاملة في Perfex', 'staff_id' => '', 'days' => '0'],
        'invoice'  => ['title' => 'الفاتورة', 'staff_id' => '1', 'days' => '2'],
        'package'  => ['off' => '1'],
    ]);
    $cfg = $M->steps_config();
    ok($cfg['invoice']['title'] === 'الفاتورة' && $cfg['invoice']['staff_id'] === 1 && $cfg['invoice']['days'] === 2 && $cfg['package']['off']);
    ok($cfg['customer']['title'] === 'بيانات العميل كاملة في Perfex' && strpos(get_option('dse_onb_steps_cfg'), '"customer":{"title":""') !== false, 'العنوان الافتراضي مبيتحفظش');
    ok($cfg['package']['title'] === 'الباقة في الاستوديو والباقات', 'الفاضي بيرجع للافتراضي');
    $fid = $M->open_file($GLOBALS['c3']);
    $keys = array_column(q('SELECT step_key FROM tbldse_onb_steps WHERE file_id = ?', [$fid]), 'step_key');
    ok(!in_array('package', $keys, true) && count($keys) === 7);
    $inv = step_of($fid, 'invoice');
    ok((int) $inv['staff_id'] === 1 && $inv['due_date'] === '2026-12-23' && $inv['title'] === 'الفاتورة');
    update_option('dse_onb_steps_cfg', '');
});

test('الصفحات بتترسم: الملف · القائمة · الإعدادات · تاب العميل', function () {
    global $M, $CI;
    $CI->dse_onboarding_model = $M;
    $fid = $GLOBALS['f1'];
    $h = render('file', ['f' => $M->file($fid), 'steps' => $M->steps($fid), 'cfg' => $M->steps_config(), 'progress' => $M->progress($fid), 'staff' => $M->staff_list(), 'can_edit' => true, 'm' => $M]);
    ok(strpos($h, 'ملف د. سارة حسن') !== false && strpos($h, '✅ خلص') !== false && strpos($h, '8/8') !== false && strpos($h, 'مش محتاجة') !== false, 'ملف خلصان');
    $open = q("SELECT id FROM tbldse_onb_files WHERE status = 'open' ORDER BY id DESC")[0]['id'];
    $h = render('file', ['f' => $M->file($open), 'steps' => $M->steps($open), 'cfg' => $M->steps_config(), 'progress' => $M->progress($open), 'staff' => $M->staff_list(), 'can_edit' => true, 'm' => $M]);
    ok(strpos($h, 'شغالين فيها دلوقتي') !== false && strpos($h, '✔ خلصت') !== false && strpos($h, '⏳ بتنزل لما اللي قبلها تخلص') !== false && strpos($h, '🔗 اعملها من هنا') !== false);
    $h = render('index', ['mine' => $M->my_steps(16), 'files' => $M->files('all'), 'status' => 'all', 'can_view' => true, 'can_create' => true, 'clients' => q('SELECT userid, company FROM tblclients')]);
    ok(strpos($h, 'خطواتي') !== false && strpos($h, 'د. سارة حسن') !== false && strpos($h, 'د. جديد') !== false);
    $h = render('settings', ['cfg' => $M->steps_config(), 'staff' => $M->staff_list(), 'roles' => ['account' => 16, 'content' => 15, 'team_lead' => 2, 'production' => 7], 'm' => $M]);
    ok(strpos($h, 'فورم الدكاترة') !== false && strpos($h, 'تلقائي (المحتوى: مادونا)') !== false);
    $client = (object) ['userid' => $GLOBALS['c1']];
    $h = render('customer_tab', ['client' => $client]);
    ok(strpos($h, '✅ الملف خلص') !== false);
    $GLOBALS['db']->insert('tblclients', ['company' => 'د. من غير ملف', 'datecreated' => '2026-01-01']);
    $h = render('customer_tab', ['client' => (object) ['userid' => $GLOBALS['db']->insert_id()]]);
    ok(strpos($h, '📂 افتح ملف') !== false);
});

echo "\n$passed passed / $failed failed\n";
exit($failed ? 1 : 0);
