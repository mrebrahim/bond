<?php
// اختبارات الـ module بتاع Perfex — من غير Perfex: CodeIgniter db مزيّف على SQLite + Evolution مزيّف
// php perfex/tests/run.php

define('BASEPATH', __DIR__);
$mod = __DIR__ . '/../modules/dse_studio';
require $mod . '/helpers/dse_studio_setup.php';
require $mod . '/helpers/dse_studio_helper.php';
require $mod . '/libraries/Dse_evolution.php';

// ---- بيئة شبه Perfex ----
$OPTIONS = dse_studio_default_options();
$OPTIONS['dse_evo_key'] = 'test';
$STAFF = 1;
function db_prefix() { return 'tbl'; }
function get_option($k) { global $OPTIONS; return $OPTIONS[$k] ?? ''; }
function update_option($k, $v) { global $OPTIONS; $OPTIONS[$k] = $v; }
function get_staff_user_id() { global $STAFF; return $STAFF; }
if (!function_exists("log_message")) { function log_message($l, $m) { $GLOBALS["LOGS"][] = $m; } }
function add_option($k, $v, $a = 1) { global $OPTIONS; if (!array_key_exists($k, $OPTIONS)) { $OPTIONS[$k] = $v; } }

class FakeResult
{
    private $rows;
    public function __construct($rows) { $this->rows = $rows; }
    public function result_array() { return $this->rows; }
    public function row_array() { return $this->rows[0] ?? null; }
}

class FakeDb
{
    public $pdo;
    public $dbdriver = 'sqlite';
    private $affected = 0;
    public function __construct() { $this->pdo = new PDO('sqlite::memory:'); $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
    public function query($sql, $binds = [])
    {
        $st = $this->pdo->prepare(str_replace('`', '"', $sql));
        $st->execute(array_values($binds));
        $this->affected = $st->rowCount();
        return new FakeResult($st->columnCount() ? $st->fetchAll(PDO::FETCH_ASSOC) : []);
    }
    public function insert($table, $data)
    {
        $cols = array_keys($data);
        $this->query('INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')', array_values($data));
        return true;
    }
    public function update($table, $data, $where)
    {
        $set = implode(',', array_map(function ($k) { return $k . ' = ?'; }, array_keys($data)));
        $w   = implode(' AND ', array_map(function ($k) { return $k . ' = ?'; }, array_keys($where)));
        $this->query('UPDATE ' . $table . ' SET ' . $set . ' WHERE ' . $w, array_merge(array_values($data), array_values($where)));
        return true;
    }
    public function insert_id() { return (int) $this->pdo->lastInsertId(); }
    public function table_exists($t) { return (bool) $this->pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name=" . $this->pdo->quote($t))->fetch(); }
    public function affected_rows() { return $this->affected; }
    public function field_exists($f, $t) { foreach ($this->pdo->query('PRAGMA table_info("' . $t . '")')->fetchAll() as $c) { if ($c['name'] === $f) { return true; } } return false; }
}

class App_Model { public $db; }
require $mod . '/models/Dse_studio_model.php';

$db = new FakeDb();
foreach (dse_studio_schema() as $t => $def) {
    foreach (dse_studio_create_sql($t, $def, 'tbl', 'sqlite') as $sql) {
        $db->pdo->exec(str_replace('`', '"', $sql));
    }
}
// جداول Perfex اللي بنقرا منها
$db->pdo->exec('CREATE TABLE tblclients (userid INTEGER PRIMARY KEY AUTOINCREMENT, company TEXT, phonenumber TEXT, default_currency INT DEFAULT 0)');
$db->pdo->exec('CREATE TABLE tblcontacts (id INTEGER PRIMARY KEY AUTOINCREMENT, userid INT, firstname TEXT, lastname TEXT, is_primary INT)');
$db->pdo->exec('CREATE TABLE tblstaff (staffid INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, email TEXT, active INT, admin INT)');
$db->pdo->exec("INSERT INTO tblstaff VALUES (7, 'أندرو', 'إسحاق', 'a@x.com', 1, 0)");
$db->pdo->exec('CREATE TABLE tblinvoicepaymentrecords (id INTEGER PRIMARY KEY AUTOINCREMENT, invoiceid INT, amount REAL, paymentmode TEXT, date TEXT, daterecorded TEXT, note TEXT)');
$db->pdo->exec('CREATE TABLE tblitemable (id INTEGER PRIMARY KEY AUTOINCREMENT, rel_id INT, rel_type TEXT, description TEXT, long_description TEXT, qty REAL, rate REAL, item_order INT)');
$db->pdo->exec('CREATE TABLE tblexpenses (id INTEGER PRIMARY KEY AUTOINCREMENT, category INT, amount REAL, date TEXT, expense_name TEXT)');
$db->pdo->exec('CREATE TABLE tblexpenses_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
$db->pdo->exec('CREATE TABLE tblpayment_modes (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, active INT)');
$db->pdo->exec("INSERT INTO tblpayment_modes (name, active) VALUES ('كاش', 1), ('فودافون كاش', 1), ('قديمة', 0)");
$db->pdo->exec('CREATE TABLE tblinvoices (id INTEGER PRIMARY KEY AUTOINCREMENT, clientid INT, total REAL, status INT, prefix TEXT DEFAULT "INV-", number INT DEFAULT 1, date TEXT, currency INT DEFAULT 3)');
$db->pdo->exec('CREATE TABLE tblcurrencies (id INTEGER PRIMARY KEY, name TEXT, symbol TEXT, isdefault INT)');
$db->pdo->exec("INSERT INTO tblcurrencies VALUES (1, 'USD', '$', 1), (2, 'EUR', '€', 0), (3, 'EGP', 'LE', 0)");

$sent = [];
$evo  = new Dse_evolution();
$evo->transport = function ($method, $url, $body) use (&$sent) {
    if (strpos($url, '/message/sendText/') !== false) {
        if (strpos($body['text'], 'FAIL') !== false) { return [500, ['error' => 'boom']]; }
        $sent[] = $body;
        return [201, ['key' => ['id' => 'x']]];
    }
    if (strpos($url, '/instance/connectionState/') !== false) {
        if (($GLOBALS['evo_state'] ?? 'open') === 'down') { return [502, ['error' => 'bad gateway']]; }
        return [200, ['instance' => ['state' => $GLOBALS['evo_state'] ?? 'open']]];
    }
    if (strpos($url, '/group/create/') !== false) { $GLOBALS['group_members'] = $body['participants']; return [201, ['id' => '120363000000000001@g.us']]; }
    if (strpos($url, '/group/inviteCode/') !== false) { return [200, ['inviteCode' => 'AbCdEfGhIj12']]; }
    if (strpos($url, '/group/fetchAllGroups/') !== false) { return [200, [['id' => '120363000000000888@g.us', 'subject' => 'عيادات الشهيد × DS', 'size' => 6], ['id' => '120363000000000777@g.us', 'subject' => 'جروب تاني', 'size' => 3], ['id' => '2010@s.whatsapp.net', 'subject' => 'مش جروب']]]; }
    if (!empty($GLOBALS['evo_join_fails']) && (strpos($url, '/group/acceptInviteCode/') !== false || strpos($url, '/group/inviteInfo/') !== false)) { return [403, ['error' => 'not-authorized']]; }
    if (strpos($url, '/group/acceptInviteCode/') !== false) { return [200, ['accepted' => true, 'groupJid' => '120363000000000555@g.us']]; }
    if (strpos($url, '/group/updateParticipant/') !== false) { return [200, ['ok' => true, 'n' => count($body['participants'])]]; }
    return [404, []];
};

$m = new Dse_studio_model();
$GLOBALS['dbx'] = $db;
$m->db  = $db;
$m->evo = $evo;
$m->fixed_time = strtotime('2026-11-02 10:00:00'); // الاتنين

$passed = 0; $failed = 0;
function test($name, $fn) { global $passed, $failed; try { $fn(); $passed++; echo "  ✔ $name\n"; } catch (Throwable $e) { $failed++; echo "  ✘ $name\n      " . $e->getMessage() . ' @' . $e->getLine() . "\n"; } }
function ok($c, $msg = 'assertion failed') { if (!$c) { $bt = debug_backtrace(); throw new Exception($msg . ' (سطر ' . ($bt[0]['line'] ?? '?') . ')'); } }
function throws($fn, $includes) { try { $fn(); } catch (Exception $e) { if (strpos($e->getMessage(), $includes) === false) { throw new Exception('error غلط: ' . $e->getMessage()); } return; } throw new Exception('كان المفروض يرمي error: ' . $includes); }
function q($sql, $b = []) { global $db; return $db->query($sql, $b)->result_array(); }

$db->insert('tblclients', ['company' => 'مطعم الشيف', 'phonenumber' => '01012345678']);
$client = 1;
$db->insert('tblclients', ['company' => 'جيم', 'phonenumber' => '123']);
$client2 = 2;
$db->pdo->exec("ALTER TABLE tblclients ADD COLUMN active INT DEFAULT 1");
$db->insert('tblclients', ['company' => '', 'phonenumber' => '⁦+20 12 10010360⁩']);
$db->insert('tblcontacts', ['userid' => 3, 'firstname' => 'دكتورة', 'lastname' => 'سارة', 'is_primary' => 0]);
$db->insert('tblcontacts', ['userid' => 3, 'firstname' => 'سارة', 'lastname' => 'محمود', 'is_primary' => 1]);
$db->insert('tblclients', ['company' => '', 'phonenumber' => '']);
$studio  = $m->add_studio('استوديو 1');
$studio2 = $m->add_studio('استوديو 2');

echo "العملاء والباقات:\n";
test('اسم العميل: الشركة ولو فاضية جهة الاتصال الأساسية ولو مفيش الرقم', function () use ($m) {
    ok($m->client(3)['company'] === 'سارة محمود', $m->client(3)['company']);
    ok($m->client(3)['wa_phone'] === '201210010360', $m->client(3)['wa_phone']);
    ok($m->client(4)['company'] === 'عميل #4', $m->client(4)['company']);
    // الاسم متكتب كامل في الخانتين ← ميتكررش
    $db = $GLOBALS['db'];
    $db->insert('tblclients', ['company' => '', 'phonenumber' => '']);
    $dup = $db->insert_id();
    $db->insert('tblcontacts', ['userid' => $dup, 'firstname' => 'د/ميشيل كرم', 'lastname' => 'د/ميشيل كرم', 'is_primary' => 1]);
    ok($m->client($dup)['company'] === 'د/ميشيل كرم', $m->client($dup)['company']);
    $db->insert('tblclients', ['company' => '', 'phonenumber' => '']);
    $half = $db->insert_id();
    $db->insert('tblcontacts', ['userid' => $half, 'firstname' => 'محمد', 'lastname' => 'محمد احمد', 'is_primary' => 1]);
    ok($m->client($half)['company'] === 'محمد احمد', $m->client($half)['company']);
    $names = array_column($m->clients_list(), 'company');
    ok(in_array('سارة محمود', $names, true) && in_array('مطعم الشيف', $names, true), json_encode($names, JSON_UNESCAPED_UNICODE));
});
test('كود العميل C001 ورقم الواتساب بيتظبط من 01...', function () use ($m, $client, $client2) {
    $c = $m->client($client);
    ok($c['code'] === 'C001' && $c['wa_phone'] === '201012345678', json_encode($c));
    ok($m->client($client2)['wa_phone'] === null);
    throws(function () use ($m, $client2) { $m->set_wa_phone($client2, '555'); }, 'رقم الواتساب');
});
$pkg = null; $inv = null;
test('الباقة بتبدأ مستنية الدفع وبتتفعل لما الفاتورة تتدفع', function () use ($m, $db, $client, &$pkg, &$inv) {
    $db->insert('tblinvoices', ['clientid' => 1, 'total' => 15000, 'status' => 1]);
    $inv = $db->insert_id();
    $pkg = $m->create_package($client, 'Growth', 15000, '2026-11-01', 30, ['reel' => 10, 'design' => 8, 'bogus' => 3], $inv);
    ok($m->package($pkg)['status'] === 'pending');
    ok($m->package($pkg)['end_date'] === '2026-11-30', $m->package($pkg)['end_date']);
    ok(!isset($m->balance($pkg)['bogus']), 'نوع مش معروف');
    ok($m->active_package($client) === null);
    $db->update('tblinvoices', ['status' => 2], ['id' => $inv]);
    ok($m->active_package($client)['id'] == $pkg, 'اتفعلت');
});
test('فاتورة عميل تاني مينفعش تتربط', function () use ($m, $db, $pkg) {
    $db->insert('tblinvoices', ['clientid' => 2, 'total' => 1, 'status' => 2]);
    throws(function () use ($m, $pkg, $db) { $m->link_invoice($pkg, $db->insert_id()); }, 'مش بتاعة العميل');
});
test('باقة من غير خدمات بتترفض', function () use ($m, $client) {
    throws(function () use ($m, $client) { $m->create_package($client, 'x', 1, null, 30, []); }, 'ضيف خدمة');
});

echo "\nالجروب:\n";
test('من غير جروب: مفيش رسايل على الخاص خالص — تنبيه للفريق بدالها', function () use ($m, $client, $studio) {
    $m->new_alerts = [];
    $sid = $m->book_session($client, $studio, '2026-11-25 12:00', 'reel', 1);
    ok(count(q('SELECT id FROM tbldse_wa_outbox')) === 0, 'مفيش رسالة');
    $a = q("SELECT * FROM tbldse_alerts WHERE alert_key = 'no_group'");
    ok(count($a) === 1 && strpos($a[0]['message'], 'تم الحجز') !== false && count($m->new_alerts) === 1, json_encode($a, JSON_UNESCAPED_UNICODE));
    throws(function () use ($m, $client) { $m->send_manual($client, 'welcome'); }, 'مالوش جروب');
    $m->cancel_session($sid);
    $m->resolve_alert($a[0]['id'], 'اتعمل');
});
test('الجروب: العميل + أرقام الفريق، والرسايل بتروح الجروب بعد كده', function () use ($m, $client) {
    $g = $m->create_group($client);
    ok($g['jid'] === '120363000000000001@g.us' && $g['link'] === 'https://chat.whatsapp.com/AbCdEfGhIj12', json_encode($g));
    ok(count($GLOBALS['group_members']) === 5 && $GLOBALS['group_members'][0] === '201012345678', json_encode($GLOBALS['group_members']));
    throws(function () use ($m, $client) { $m->create_group($client); }, 'عنده جروب');
    $m->send_manual($client, 'rules');
    $o = q("SELECT * FROM tbldse_wa_outbox WHERE msg_key = 'rules'");
    ok($o[0]['destination'] === '120363000000000001@g.us' && $o[0]['manual'] == 1 && strpos($o[0]['body'], 'قواعد التعامل') !== false);
    throws(function () use ($m, $client) { $m->send_manual($client, 'spam'); }, 'نوع رسالة غير معروف');
});

echo "\nالحجز:\n";
$s1 = null;
test('الحجز بيحسب المدة واللبسات ويحجز من الرصيد + رسالة "تم الحجز"', function () use ($m, $client, $studio, $pkg, &$s1) {
    $s1 = $m->book_session($client, $studio, '2026-11-04 12:00', 'reel', 4, 7);
    $s  = $m->session($s1);
    ok($s['end_at'] === '2026-11-04 13:20:00', $s['end_at']);
    ok((int) $s['outfits'] === 2);
    ok($m->balance($pkg)['reel']['remaining'] == 6 && $m->balance($pkg)['reel']['reserved'] == 4);
    $o = q("SELECT * FROM tbldse_wa_outbox WHERE msg_key = 'session_booked'");
    ok(count($o) === 1 && strpos($o[0]['body'], 'تم حجز ميعاد التصوير') === 0 && strpos($o[0]['body'], 'هات 2 لبس') !== false, $o[0]['body'] ?? '');
});
test('تعارض نفس الاستوديو بيترفض', function () use ($m, $client, $studio) {
    throws(function () use ($m, $client, $studio) { $m->book_session($client, $studio, '2026-11-04 13:00', 'reel', 1); }, 'محجوز في الوقت ده');
});
test('تعارض نفس المصور في استوديو تاني بيترفض', function () use ($m, $client, $studio2) {
    throws(function () use ($m, $client, $studio2) { $m->book_session($client, $studio2, '2026-11-04 12:30', 'reel', 1, 7); }, 'المصور عنده جلسة');
});
test('الحجز أكتر من الرصيد (بعد الحجوزات التانية) بيترفض', function () use ($m, $client, $studio2) {
    throws(function () use ($m, $client, $studio2) { $m->book_session($client, $studio2, '2026-11-05 12:00', 'reel', 7); }, 'فاضل 6');
});
test('عميل من غير باقة شغالة مينفعش يحجز / بعد نهاية الباقة + فترة السماح (15 يوم) مينفعش', function () use ($m, $client, $client2, $studio2) {
    throws(function () use ($m, $client2, $studio2) { $m->book_session($client2, $studio2, '2026-11-05 12:00', 'reel', 1); }, 'مفيش عنده باقة شغالة');
    throws(function () use ($m, $client, $studio2) { $m->book_session($client, $studio2, '2026-12-16 12:00', 'reel', 1); }, '15/12 (بفترة السماح)');
    throws(function () use ($m, $client, $studio2) { $m->book_session($client, $studio2, '2026-11-05 12:00', 'design', 1); }, 'نوع الجلسة غلط');
});
test('تغيير الميعاد: رسالة "اتغيّر" مرة واحدة والتعارض بيتشيّك', function () use ($m, $client, $studio, $studio2, &$s1) {
    $other = $m->book_session($client, $studio2, '2026-11-06 12:00', 'reel', 1);
    throws(function () use ($m, $other) { $m->reschedule_session($other, '2026-11-04 12:30', null, 7); }, 'المصور');
    $m->reschedule_session($s1, '2026-11-05 15:00');
    $m->reschedule_session($s1, '2026-11-05 15:00');
    $o = q("SELECT body FROM tbldse_wa_outbox WHERE msg_key = 'session_booked' AND body LIKE 'ميعاد التصوير اتغيّر%'");
    ok(count($o) === 1, count($o));
    ok($m->session($s1)['end_at'] === '2026-11-05 16:20:00');
    $m->cancel_session($other);
});
test('العميل اعتذر متأخر: ميعاد جديد + عدد الريلز اتغيّر + خصم يدوي (الموظف بيقرر) · أكتر من الرصيد بيترفض', function () use ($m, $client, $studio2, $pkg, $db) {
    $id = $m->book_session($client, $studio2, '2026-11-02 20:00', 'reel', 2);
    ok($m->balance($pkg)['reel']['remaining'] == 4);
    $ri = $m->reschedule_info($m->session($id));
    ok($ri['late'] && $ri['suggest'] == 1 && $ri['avail'] == 6, json_encode($ri));
    throws(function () use ($m, $id) { $m->reschedule_session($id, '2026-11-07 12:00', null, null, 5, 2); }, 'الرصيد مش مكفي');
    $r = $m->reschedule_session($id, '2026-11-07 12:00', null, null, 3, 1, 'عنده ظرف');
    $s = $m->session($id);
    ok($r['late'] && $r['deducted'] == 1 && $s['qty'] == 3 && $s['end_at'] === '2026-11-07 13:00:00' && (int) $s['outfits'] === 1, json_encode($s, JSON_UNESCAPED_UNICODE));
    ok(strpos($s['notes'], 'اعتذار متأخر') !== false && strpos($s['notes'], 'عنده ظرف') !== false && strpos($s['notes'], '2 ← 3') !== false && strpos($s['notes'], 'اتخصم 1') !== false, $s['notes']);
    $b = $m->balance($pkg)['reel'];
    ok($b['used'] == 1 && $b['reserved'] == 7 && $b['remaining'] == 2, json_encode($b));
    // من غير خصم: الرصيد زي ما هو
    $m->reschedule_session($id, '2026-11-08 12:00', null, null, 3, 0);
    ok($m->balance($pkg)['reel']['used'] == 1);
    $m->cancel_session($id);
    $db->query('DELETE FROM tbldse_usage WHERE session_id = ?', [$id]);
    ok($m->balance($pkg)['reel']['remaining'] == 6);
});
test('خلصت الجلسة: بيخصم اللي اتصور فعلًا ويرجّع الباقي للرصيد', function () use ($m, $pkg, $s1) {
    throws(function () use ($m, $s1) { $m->complete_session($s1, 20); }, 'أكتر من رصيد');
    $m->complete_session($s1, 3);
    $b = $m->balance($pkg)['reel'];
    ok($b['used'] == 3 && $b['reserved'] == 0 && $b['remaining'] == 7, json_encode($b));
    throws(function () use ($m, $s1) { $m->complete_session($s1, 3); }, 'مش محجوزة');
});
test('مجاش: بيخصم وحدة', function () use ($m, $client, $studio, $pkg) {
    $s = $m->book_session($client, $studio, '2026-11-07 12:00', 'reel', 2);
    ok($m->mark_no_show($s) == 1);
    ok($m->balance($pkg)['reel']['remaining'] == 6);
});
test('الإلغاء المتأخر بيخصم والبدري لأ', function () use ($m, $client, $studio, $pkg) {
    $late = $m->book_session($client, $studio, '2026-11-02 20:00', 'reel', 1);
    $r    = $m->cancel_session($late, 'ظروف');
    ok($r['late'] && $r['penalty'] == 1, json_encode($r));
    $early = $m->book_session($client, $studio, '2026-11-20 12:00', 'reel', 2);
    $r     = $m->cancel_session($early);
    ok(!$r['late'] && $r['penalty'] == 0);
    ok($m->balance($pkg)['reel']['remaining'] == 5);
});

echo "\nالسكربتات والنشر:\n";
test('السكربت: رسالة واحدة لكل نسخة', function () use ($m, $client) {
    $s = $m->add_script($client, 'افتتاح الفرع', 'أهلا بيكم...');
    $m->send_script($s);
    $m->set_script_status($s, 'changes');
    $m->update_script($s, 'افتتاح الفرع', 'أهلا بيكم 2');
    $m->send_script($s);
    $o = q("SELECT body FROM tbldse_wa_outbox WHERE msg_key = 'script_sent'");
    ok(count($o) === 2 && strpos($o[1]['body'], 'أهلا بيكم 2') !== false, json_encode($o, JSON_UNESCAPED_UNICODE));
    $m->set_script_status($s, 'approved');
    throws(function () use ($m, $s) { $m->send_script($s); }, 'وافق عليه');
});
test('البوست نزل: رسالة فيها اللينك والتقييم والرصيد — والتصميم بيتخصم', function () use ($m, $client, $pkg) {
    throws(function () use ($m, $client) { $m->publish_post($client, 'reel', 'instagram.com/p/x'); }, 'لينك البوست');
    $p = $m->publish_post($client, 'reel', 'https://instagram.com/p/abc');
    $m->publish_post($client, 'design', 'https://instagram.com/p/def');
    ok($m->balance($pkg)['design']['remaining'] == 7);
    $o = q("SELECT body FROM tbldse_wa_outbox WHERE msg_key = 'published' ORDER BY id");
    ok(count($o) === 2, count($o));
    ok(strpos($o[0]['body'], 'https://instagram.com/p/abc') !== false && strpos($o[0]['body'], 'entry.878760930=C001&entry.220082110=' . $p) !== false, $o[0]['body']);
    ok(strpos($o[0]['body'], 'فاضلك 5 ريل · 8 تصميم') !== false, $o[0]['body']);
    ok(strpos($o[1]['body'], 'التصميم بتاعك نزل') === 0);
});

echo "\nالدفع الجزئي:\n";
test('دافع 50%: الباقة بتتفعل، ولما الشغل يوصل 50% تنبيه + إيميل لإنجي ومريم (مرة واحدة)', function () use ($m, $db, $client2) {
    $m->save_client_wa($client2, ['wa_group_jid' => '120363000000000002@g.us']);
    $db->insert('tblinvoices', ['clientid' => $client2, 'total' => 10000, 'status' => 1]);
    $inv = $db->insert_id();
    $pkg = $m->create_package($client2, 'Starter', 10000, '2026-11-01', 30, ['reel' => 4, 'design' => 4], $inv);
    $db->insert('tblinvoicepaymentrecords', ['invoiceid' => $inv, 'amount' => 3000]);
    $db->update('tblinvoices', ['status' => 3], ['id' => $inv]);
    ok($m->sync_package_status($pkg) === 'pending', '30% مش كفاية');
    $db->insert('tblinvoicepaymentrecords', ['invoiceid' => $inv, 'amount' => 2000]);
    ok($m->sync_package_status($pkg) === 'active', '50% بتفعّل');
    ok(abs($m->package_paid_ratio($m->package($pkg)) - 0.5) < 0.001);
    $m->new_alerts = [];
    $m->publish_post($client2, 'design', 'https://instagram.com/p/d1');
    ok(count(q("SELECT id FROM tbldse_alerts WHERE alert_key = 'payment_due'")) === 0, '25% لسه');
    $m->publish_post($client2, 'design', 'https://instagram.com/p/d2');
    $a = q("SELECT * FROM tbldse_alerts WHERE alert_key = 'payment_due'");
    $pay_new = array_filter($m->new_alerts, function ($id) { return q('SELECT alert_key FROM tbldse_alerts WHERE id = ?', [$id])[0]['alert_key'] === 'payment_due'; });
    ok(count($a) === 1 && $a[0]['priority'] === 'urgent' && count($pay_new) === 1, json_encode($a, JSON_UNESCAPED_UNICODE));
    ok(strpos($a[0]['message'], 'دافع 50%') !== false && strpos($a[0]['message'], '2 من 4 تصميم') !== false && strpos($a[0]['message'], '5,000 ج.م من 10,000 ج.م') !== false, $a[0]['message']);
    $m->publish_post($client2, 'reel', 'https://instagram.com/p/r1');
    $m->publish_post($client2, 'reel', 'https://instagram.com/p/r2');
    ok(count(q("SELECT id FROM tbldse_alerts WHERE alert_key = 'payment_due'")) === 1, 'مرة واحدة');
    ok(count($m->check_all_payments()) === 0);
    $o = q("SELECT destination FROM tbldse_wa_outbox WHERE clientid = ?", [$client2]);
    ok(count($o) === 4 && $o[0]['destination'] === '120363000000000002@g.us', 'كله على الجروب');
    $db->insert('tblinvoicepaymentrecords', ['invoiceid' => $inv, 'amount' => 5000]);
    $db->update('tblinvoices', ['status' => 2], ['id' => $inv]);
    $m->publish_post($client2, 'design', 'https://instagram.com/p/d3');
    ok(count(q("SELECT id FROM tbldse_alerts WHERE alert_key = 'payment_due'")) === 1, 'دفع الباقي');
    $m->cancel_package($pkg);
});

echo "\nالأقساط والترقية:\n";
test('مثال: 5000 (8 ريل + 4 تصميم) اتدفعوا ← ترقية لـ 20 ريل والسعر 13000 ← فاتورة الفرق على قسطين', function () use ($m, $db) {
    $db->insert('tblclients', ['company' => 'كافيه الترقية', 'phonenumber' => '01099999999']);
    $cl = $db->insert_id();
    $m->save_client_wa($cl, ['wa_group_jid' => '120363000000000009@g.us']);
    $db->insert('tblinvoices', ['clientid' => $cl, 'total' => 5000, 'status' => 2]);
    $inv1 = $db->insert_id();
    $pkg = $m->create_package($cl, 'Basic', 5000, '2026-11-01', 30, ['reel' => 8, 'design' => 4], $inv1);
    ok($m->package($pkg)['status'] === 'active' && $m->package_paid_ratio($m->package($pkg)) == 1.0);
    // صوّر 6 ريل
    $st = $m->add_studio('استوديو الترقية');
    $sid = $m->book_session($cl, $st, '2026-11-03 12:00', 'reel', 6);
    $m->complete_session($sid, 6);
    // الترقية: مينفعش ينزل أقل من اللي اتستخدم
    throws(function () use ($m, $pkg) { $m->upgrade_package($pkg, ['reel' => 5, 'design' => 4], 5000); }, 'مينفعش أقل من 6');
    $db->insert('tblinvoices', ['clientid' => $cl, 'total' => 8000, 'status' => 1]);
    $inv2 = $db->insert_id();
    $m->new_alerts = [];
    ok($m->upgrade_package($pkg, ['reel' => 20, 'design' => 4], 13000, 0, $inv2, 'ترقية لـ 20 ريل') === 'upgrade');
    $b = $m->balance($pkg);
    ok($b['reel']['total'] == 20 && $b['reel']['used'] == 6 && $b['reel']['remaining'] == 14, json_encode($b));
    ok(abs($m->package_paid_amount($m->package($pkg)) - 5000) < 0.01);
    ok(count($m->package_invoices($pkg)) === 2 && $m->package_invoices($pkg)[1]['note'] === 'فرق الترقية');
    ok(count($m->package_events($pkg)) === 1);
    // دافع 5000/13000 = 38% والريلز 6/20 = 30% ← لسه مفيش تنبيه
    ok(count(q("SELECT id FROM tbldse_alerts WHERE alert_key = 'payment_due' AND clientid = ?", [$cl])) === 0, 'لسه');
    // القسط الأول من الفرق 3000 ← 8000/13000 = 62%
    $db->insert('tblinvoicepaymentrecords', ['invoiceid' => $inv2, 'amount' => 3000]);
    $db->update('tblinvoices', ['status' => 3], ['id' => $inv2]);
    ok(abs($m->package_paid_amount($m->package($pkg)) - 8000) < 0.01);
    // صوّر لحد 13 ريل (65%) ← تنبيه "الباقي 5000"
    $sid = $m->book_session($cl, $st, '2026-11-05 12:00', 'reel', 7);
    $m->complete_session($sid, 7);
    $a = q("SELECT message FROM tbldse_alerts WHERE alert_key = 'payment_due' AND clientid = ?", [$cl]);
    ok(count($a) === 1 && strpos($a[0]['message'], 'دافع 62%') !== false && strpos($a[0]['message'], 'الباقي 5,000 ج.م') !== false && strpos($a[0]['message'], '13 من 20 ريل') !== false, json_encode($a, JSON_UNESCAPED_UNICODE));
    // دفع الباقي ← مفيش تنبيهات تانية
    $db->insert('tblinvoicepaymentrecords', ['invoiceid' => $inv2, 'amount' => 5000]);
    $db->update('tblinvoices', ['status' => 2], ['id' => $inv2]);
    ok($m->package_paid_ratio($m->package($pkg)) == 1.0);
    ok(count($m->check_all_payments()) === 0);
    // نفس الفاتورة مينفعش تتربط مرتين
    throws(function () use ($m, $pkg, $inv2) { $m->link_invoice($pkg, $inv2); }, 'متربطة');
});
test('باقة جديدة على قسطين: بتتفعل بعد 50% من السعر', function () use ($m, $db) {
    $db->insert('tblclients', ['company' => 'أقساط', 'phonenumber' => '']);
    $cl = $db->insert_id();
    $db->insert('tblinvoices', ['clientid' => $cl, 'total' => 3000, 'status' => 2]);
    $i1 = $db->insert_id();
    $pkg = $m->create_package($cl, 'X', 10000, '2026-11-01', 30, ['reel' => 10], $i1);
    ok($m->package($pkg)['status'] === 'pending', '30%');
    $db->insert('tblinvoices', ['clientid' => $cl, 'total' => 2000, 'status' => 2]);
    ok($m->link_invoice($pkg, $db->insert_id(), 'القسط التاني') === 'active', '50%');
});

echo "\nتصحيح الغلط:\n";
test('تعديل بيانات الباقة / مسح باقة اتعملت غلط / رجوع باقة اتلغت', function () use ($m, $db) {
    $db->insert('tblclients', ['company' => 'غلطة', 'phonenumber' => '']);
    $cl = $db->insert_id();
    $db->insert('tblinvoices', ['clientid' => $cl, 'total' => 4000, 'status' => 2]);
    $inv = $db->insert_id();
    $pkg = $m->create_package($cl, 'غلط', 4000, '2026-11-01', 30, ['reel' => 5], $inv);
    // تعديل الاسم والتواريخ
    $m->edit_package($pkg, 'Starter', '2026-11-02', '2026-12-15', 'اتصلحت');
    $p = $m->package($pkg);
    ok($p['name'] === 'Starter' && $p['start_date'] === '2026-11-02' && $p['end_date'] === '2026-12-15', json_encode($p, JSON_UNESCAPED_UNICODE));
    throws(function () use ($m, $pkg) { $m->edit_package($pkg, 'x', '2026-12-01', '2026-11-01'); }, 'بعد البداية');
    // مسح: مفيش عليها شغل ← تتمسح والفاتورة تتفك
    ok(!$m->package_has_activity($pkg));
    $m->delete_package($pkg);
    throws(function () use ($m, $pkg) { $m->package($pkg); }, 'مش موجودة');
    ok(count(q('SELECT id FROM tbldse_package_invoices WHERE invoice_id = ?', [$inv])) === 0, 'الفاتورة اتفكت');
    // الفاتورة ترجع تتربط بباقة صح
    $pkg2 = $m->create_package($cl, 'صح', 4000, '2026-11-01', 30, ['reel' => 5], $inv);
    ok($m->package($pkg2)['status'] === 'active');
    // اتصوّر عليها ← مينفعش تتمسح، تتلغي وترجع
    $st  = $m->studios()[0]['id'];
    $sid = $m->book_session($cl, $st, '2026-11-12 09:00', 'reel', 1);
    throws(function () use ($m, $pkg2) { $m->edit_package($pkg2, 'صح', '2026-11-01', '2026-11-10'); }, 'خارج التواريخ');
    $m->complete_session($sid, 1);
    throws(function () use ($m, $pkg2) { $m->delete_package($pkg2); }, 'مينفعش تتمسح');
    $m->cancel_package($pkg2);
    ok($m->package($pkg2)['status'] === 'cancelled');
    ok($m->restore_package($pkg2) === 'active', 'رجعت');
});

test('صحّح العدد: الجلسة اتقفلت بعدد غلط ← الرصيد يتظبط والسبب يتسجل', function () use ($m, $db) {
    $db->insert('tblclients', ['company' => 'تصحيح', 'phonenumber' => '']);
    $cl = $db->insert_id();
    $db->insert('tblinvoices', ['clientid' => $cl, 'total' => 1000, 'status' => 2]);
    $pkg = $m->create_package($cl, 'P', 1000, '2026-11-01', 30, ['reel' => 10], $db->insert_id());
    $st  = $m->studios()[0]['id'];
    $sid = $m->book_session($cl, $st, '2026-11-13 09:00', 'reel', 4);
    throws(function () use ($m, $sid) { $m->correct_session_qty($sid, 3, 'x'); }, 'اللي اتقفلت بس');
    $m->complete_session($sid, 8); // اتكتب 8 بدل 3
    ok($m->balance($pkg)['reel']['remaining'] == 2);
    throws(function () use ($m, $sid) { $m->correct_session_qty($sid, 3, ''); }, 'سبب التصحيح');
    throws(function () use ($m, $sid) { $m->correct_session_qty($sid, 11, 'x'); }, 'أكبر من رصيد');
    ok($m->correct_session_qty($sid, 3, 'اتكتب غلط') == 8);
    $b = $m->balance($pkg)['reel'];
    ok($b['used'] == 3 && $b['remaining'] == 7, json_encode($b));
    $s = $m->session($sid);
    ok($s['actual_qty'] == 3 && strpos($s['notes'], 'تصحيح العدد 8 ← 3: اتكتب غلط') !== false, $s['notes']);
    ok(count(q("SELECT id FROM tbldse_usage WHERE session_id = ? AND reason = 'session'", [$sid])) === 1, 'مفيش تكرار في الخصم');
    // تصحيح لفوق برضه
    $m->correct_session_qty($sid, 5, 'نسيت ريلين');
    ok($m->balance($pkg)['reel']['remaining'] == 5);
});

echo "\nالواتساب:\n";
test('مقفول: مفيش ولا رسالة بتتبعت', function () use ($m, &$sent) {
    $r = $m->process_outbox(50);
    ok($r['sent'] === 0 && count($sent) === 0);
});
test('الإرسال: بيحجز قبل ما يبعت (مفيش تكرار) + 6 أوتوماتيك في اليوم + اليدوي مش بيتحسب', function () use ($m, $client, &$sent) {
    update_option('dse_wa_enabled', '1');
    for ($i = 0; $i < 8; $i++) { $m->queue_wa($client, 'published', 'burst:' . $i, ['post_url' => 'https://x/' . $i, 'type' => 'reel']); }
    $m->queue_wa($client, 'published', 'burst:0', ['post_url' => 'dup', 'type' => 'reel']);
    $r1 = $m->process_outbox(50);
    $r2 = $m->process_outbox(50);
    $auto_to_old_dest = count(q("SELECT id FROM tbldse_wa_outbox WHERE manual = 0 AND status = 'sent'"));
    ok($r1['failed'] === 0 && $r2['sent'] === 0, json_encode([$r1, $r2]));
    $per_dest = q("SELECT destination, COUNT(*) n FROM tbldse_wa_outbox WHERE manual = 0 AND status = 'sent' GROUP BY destination");
    foreach ($per_dest as $d) { ok($d['n'] <= 6, json_encode($per_dest)); }
    ok(count(q("SELECT id FROM tbldse_wa_outbox WHERE manual = 1 AND status = 'sent'")) === 1, 'اليدوي اتبعت');
    ok(count(q("SELECT id FROM tbldse_wa_outbox WHERE status = 'queued'")) > 0, 'الزيادة مستنية');
    ok(count($sent) === $r1['sent'], 'كل رسالة اتبعتت مرة');
    ok(count(q("SELECT id FROM tbldse_wa_outbox WHERE dedupe_key = 'burst:0'")) === 1);
    update_option('dse_wa_enabled', '0');
});
test('الفشل بيتسجل ومبيتعادش لوحده', function () use ($m, $client, $db) {
    update_option('dse_wa_enabled', '1');
    $db->query("UPDATE tbldse_wa_outbox SET status = 'sent' WHERE status = 'queued'");
    $id = $m->queue_wa($client, 'welcome', 'fail-test', ['client_name' => 'FAIL'], true);
    $m->process_outbox(5);
    $r = q('SELECT status, error FROM tbldse_wa_outbox WHERE id = ?', [$id])[0];
    ok($r['status'] === 'failed' && strpos($r['error'], 'Evolution 500') === 0, json_encode($r));
    $m->process_outbox(5);
    ok(q('SELECT status FROM tbldse_wa_outbox WHERE id = ?', [$id])[0]['status'] === 'failed');
    update_option('dse_wa_enabled', '0');
});


echo "\nالدفعات (أقساط من غير حد) + التجديد:\n";
test('باقة من غير فاتورة: 4 أقساط · أول دفعة بتعمل فاتورة الباقة لوحدها · بتتفعل عند 50% · الباقة تبقى خالصة · أكتر من الباقي بيترفض', function () use ($m, $db) {
    $db->insert('tblclients', ['company' => 'عيادة الأقساط']); $c = $db->insert_id();
    $pkg = $m->create_package($c, 'Growth', 8000, '2026-11-01', 30, ['reel' => 8, 'design' => 4]);
    ok($m->package($pkg)['status'] === 'pending');
    $r = $m->record_payment($pkg, 2000, '2026-11-01', 2, 'القسط الأول');
    ok($r['status'] === 'pending' && $r['left'] == 6000, json_encode($r));
    $inv = q('SELECT * FROM tblinvoices WHERE clientid = ?', [$c]);
    ok(count($inv) === 1 && (float) $inv[0]['total'] === 8000.0 && (int) $inv[0]['status'] === 3, json_encode($inv));
    $r = $m->record_payment($pkg, 2000, '2026-11-02');
    ok($r['status'] === 'active', 'اتفعلت عند 50%');
    $m->record_payment($pkg, 1500, '2026-11-02');
    $r = $m->record_payment($pkg, 2500, null, null, 'آخر قسط');
    ok($r['left'] == 0 && (int) q('SELECT status FROM tblinvoices WHERE clientid = ?', [$c])[0]['status'] === 2, json_encode($r));
    $pays = $m->package_payments($pkg);
    ok(count($pays) === 4 && $pays[0]['mode_name'] === 'فودافون كاش' && $pays[0]['note'] === 'القسط الأول' && $pays[1]['mode_name'] === 'كاش', json_encode($pays, JSON_UNESCAPED_UNICODE));
    ok(count(q('SELECT id FROM tblinvoices WHERE clientid = ?', [$c])) === 1, 'فاتورة واحدة بس');
    throws(function () use ($m, $pkg) { $m->record_payment($pkg, 100); }, 'أكبر من الباقي');
    throws(function () use ($m, $pkg) { $m->record_payment($pkg, 0); }, 'اكتب المبلغ');
    throws(function () use ($m, $pkg) { $m->record_payment($pkg, 1, '2026-12-30'); }, 'المستقبل');
});
test('باقة عليها فاتورة أقل من سعرها (بعد ترقية): الدفعة بتملا الفاتورة وبعدها فاتورة "باقي الباقة"', function () use ($m, $db) {
    $db->insert('tblclients', ['company' => 'ترقية']); $c = $db->insert_id();
    $db->insert('tblinvoices', ['clientid' => $c, 'total' => 5000, 'status' => 1]); $i1 = $db->insert_id();
    $pkg = $m->create_package($c, 'Basic', 5000, '2026-11-01', 30, ['reel' => 8, 'design' => 4], $i1);
    $m->record_payment($pkg, 5000);
    $m->upgrade_package($pkg, ['reel' => 20, 'design' => 4], 13000, 0, null, 'ترقية');
    $r = $m->record_payment($pkg, 6000, null, null, 'فرق الترقية');
    $inv = q('SELECT total, status FROM tblinvoices WHERE clientid = ? ORDER BY id', [$c]);
    ok(count($inv) === 2 && (float) $inv[1]['total'] === 8000.0 && (int) $inv[1]['status'] === 3 && $r['left'] == 2000, json_encode([$inv, $r]));
    $m->record_payment($pkg, 2000);
    ok((int) q('SELECT status FROM tblinvoices WHERE clientid = ? ORDER BY id DESC', [$c])[0]['status'] === 2 && count($m->package_payments($pkg)) === 3);
});
test('حالة الصورة: باقة خلصت (Customize 15,000) ومدفوع منها دفعتين ← الدفعة التالتة بتتسجل · فترة سماح 15 يوم لو فيها رصيد', function () use ($m, $db) {
    $save = $m->fixed_time;
    $db->insert('tblclients', ['company' => 'Customize']); $c = $db->insert_id();
    $m->fixed_time = strtotime('2026-09-16 10:00:00');
    $pkg = $m->create_package($c, 'Customize', 15000, '2026-09-16', 30, ['reel' => 3, 'design' => 2]);
    $m->record_payment($pkg, 2000, '2026-09-16');
    $m->fixed_time = strtotime('2026-09-29 10:00:00');
    $m->record_payment($pkg, 5500, '2026-09-29');
    ok($m->package($pkg)['status'] === 'active');
    // بعد نهايتها (15/10) بأسبوع: لسه فيها 3 ريلز ← شغالة (فترة سماح)
    $m->fixed_time = strtotime('2026-10-22 10:00:00');
    ok($m->sync_package_status($pkg) === 'active' && (int) $m->active_package($c)['id'] === $pkg, 'فترة السماح');
    ok($m->effective_end($m->package($pkg)) === '2026-10-30');
    $st = q('SELECT id FROM tbldse_studios LIMIT 1')[0]['id'];
    $m->book_session($c, $st, '2026-10-25 12:00:00', 'reel', 1);
    throws(function () use ($m, $c, $st) { $m->book_session($c, $st, '2026-11-02 12:00:00', 'reel', 1); }, 'بفترة السماح');
    // بعد فترة السماح ← خلصت، والدفعة التالتة لسه بتتسجل
    $m->fixed_time = strtotime('2026-11-01 10:00:00');
    $db->query("UPDATE tbldse_sessions SET status = 'cancelled' WHERE package_id = ?", [$pkg]);
    ok($m->sync_package_status($pkg) === 'expired', 'بعد السماح');
    $r = $m->record_payment($pkg, 3000, '2026-11-01', null, 'القسط التالت');
    ok($r['left'] == 4500 && count($m->package_payments($pkg)) === 3, json_encode($r));
    $m->record_payment($pkg, 4500);
    ok(count($m->package_payments($pkg)) === 4 && $m->package_paid_amount($m->package($pkg)) == 15000);
    // مدّ فترة السماح للعميل ده بس (أسبوع): خلصت 30/10 والنهارده 01/11 ← من النهارده لحد 08/11 · شغالة تاني والحجز ماشي · مفيش واتساب
    throws(function () use ($m, $pkg) { $m->extend_grace($pkg, 0); }, 'اختار المدة');
    $wa = count(q('SELECT id FROM tbldse_wa_outbox'));
    $end = $m->extend_grace($pkg, 7, 'العميل كان مسافر');
    ok($end === '2026-11-08' && $m->package($pkg)['status'] === 'active' && (int) $m->package($pkg)['grace_days'] === 24, json_encode($m->package($pkg)));
    ok(count(q('SELECT id FROM tbldse_wa_outbox')) === $wa, 'مفيش رسالة للعميل');
    $ev = q("SELECT * FROM tbldse_package_events WHERE package_id = ? AND event = 'grace'", [$pkg]);
    ok(count($ev) === 1 && $ev[0]['old_end_date'] === '2026-10-30' && $ev[0]['new_end_date'] === '2026-11-08' && $ev[0]['note'] === 'العميل كان مسافر');
    $m->book_session($c, $st, '2026-11-05 12:00:00', 'reel', 1);
    throws(function () use ($m, $c, $st) { $m->book_session($c, $st, '2026-11-10 12:00:00', 'reel', 1); }, '08/11 (بفترة السماح)');
    ok($m->extend_grace($pkg, 14) === '2026-11-22', 'أسبوعين كمان من آخر يوم سماح');
    ok($m->grace_days() === 15, 'الباقي على الإعداد العام');
    $db->query("UPDATE tbldse_sessions SET status = 'cancelled' WHERE package_id = ?", [$pkg]);
    // باقة خلصت ومفيهاش رصيد ← بتقفل في ميعادها من غير سماح
    $m->fixed_time = strtotime('2026-09-01 10:00:00');
    $p2 = $m->create_package($c, 'Done', 1000, '2026-09-01', 10, ['design' => 1]);
    $m->record_payment($p2, 1000);
    $db->insert('tbldse_usage', ['package_id' => $p2, 'type' => 'design', 'qty' => 1, 'reason' => 'post', 'created_at' => '2026-09-05 10:00:00']);
    $m->fixed_time = strtotime('2026-09-12 10:00:00');
    ok($m->sync_package_status($p2) === 'expired', 'من غير رصيد');
    throws(function () use ($m, $p2) { $m->extend_grace($p2, 10); }, 'مفيهاش رصيد');
    // باقة قديمة اتقفلت قبل التحديث ولسه في السماح وفيها رصيد ← بترجع شغالة
    $m->fixed_time = strtotime('2026-09-01 10:00:00');
    $p3 = $m->create_package($c, 'Old', 1000, '2026-09-01', 10, ['reel' => 2]);
    $m->record_payment($p3, 1000);
    $db->query("UPDATE tbldse_packages SET status = 'expired' WHERE id = ?", [$p3]);
    $m->fixed_time = strtotime('2026-09-15 10:00:00');
    $m->sync_client_packages($c);
    ok($m->package($p3)['status'] === 'active', 'رجعت شغالة');
    $db->query("UPDATE tbldse_packages SET status = 'cancelled' WHERE clientid = ?", [$c]); // ميأثرش على اختبارات التنبيهات
    $m->fixed_time = $save;
});
test('جدّد الاشتراك: نفس الخدمات والسعر والمدة · بيبدأ بعد القديمة · مستني الدفع · القديمة تكمل لآخر يوم · تقدر تغيّر السعر والعدد', function () use ($m, $db) {
    $db->insert('tblclients', ['company' => 'تجديد']); $c = $db->insert_id();
    $old = $m->create_package($c, 'Growth', 8000, '2026-11-01', 30, ['reel' => 8, 'design' => 4]);
    $m->record_payment($old, 8000);
    $new = $m->renew_package($old);
    $n = $m->package($new);
    ok($n['start_date'] === '2026-12-01' && $n['end_date'] === '2026-12-30' && (float) $n['price'] === 8000.0 && $n['status'] === 'pending' && $n['name'] === 'Growth', json_encode($n, JSON_UNESCAPED_UNICODE));
    ok(array_map(function ($b) { return $b['total']; }, $m->balance($new)) == ['reel' => 8.0, 'design' => 4.0], json_encode($m->balance($new)));
    ok(strpos($n['notes'], 'تجديد') === 0 && q("SELECT event FROM tbldse_package_events WHERE package_id = ?", [$new])[0]['event'] === 'renew', 'event');
    $m->record_payment($new, 4000);
    ok($m->package($new)['status'] === 'active', 'الجديدة اتفعلت'); ok((int) $m->active_package($c)['id'] === $old, 'القديمة لسه هي الشغالة');
    $save = $m->fixed_time; $m->fixed_time = strtotime('2026-12-02 10:00:00');
    ok((int) $m->active_package($c)['id'] === $old, 'القديمة فيها 8 ريلز ← فترة سماح، ورصيدها بيتسحب الأول');
    $m->fixed_time = strtotime('2026-12-16 10:00:00');
    ok((int) $m->active_package($c)['id'] === $new && $m->package($old)['status'] === 'expired', 'بعد السماح الجديدة لوحدها');
    $m->fixed_time = $save;
    $x = $m->package($m->renew_package($new, ['price' => 9000, 'items' => ['reel' => 12, 'design' => ''], 'start_date' => '2026-12-31', 'validity_days' => 31]));
    ok((float) $x['price'] === 9000.0 && $x['end_date'] === '2027-01-30' && $m->balance($x['id'])['reel']['total'] === 12.0 && $m->balance($x['id'])['design']['total'] === 4.0, json_encode($x, JSON_UNESCAPED_UNICODE));
    $m->cancel_package($x['id']);
    throws(function () use ($m, $x) { $m->renew_package($x['id']); }, 'ملغية');
    throws(function () use ($m, $x) { $m->record_payment($x['id'], 10); }, 'اتلغت');
});

test('العملاء القدام: باقة قديمة (خلصت) ← "مستنيين تجديد" · طلب التجديد على الجروب · المتابعة · لما يجدد بيختفي · تنبيه للسيلز', function () use ($m, $db) {
    $save = $m->fixed_time;
    $db->insert('tblclients', ['company' => 'عميل قديم']); $c = $db->insert_id();
    throws(function () use ($m, $c) { $m->create_package($c, 'Old', 6000, '2026-10-25', 30, ['reel' => 6], null, null, true); }, 'لازم تكون خلصت');
    $old = $m->create_package($c, 'Growth', 6000, '2026-08-01', 30, ['reel' => 6, 'design' => 4], null, null, true);
    $p = $m->package($old);
    ok($p['status'] === 'expired' && (int) $p['historic'] === 1 && $m->balance($old)['reel']['remaining'] == 0 && $m->balance($old)['design']['remaining'] == 0, json_encode($p));
    // فواتير ودفعات على الباقة القديمة: بتتسجل وبتتجمع، والباقة بتفضل خلصت ومن غير تنبيه دفع
    $alerts = count(q('SELECT id FROM tbldse_alerts'));
    $r = $m->record_payment($old, 2000, '2026-08-01', null, 'دفعة قديمة');
    $db->insert('tblinvoices', ['clientid' => $c, 'total' => 1500, 'status' => 2, 'date' => '2026-08-15']); $oi = $db->insert_id();
    $m->link_invoice($old, $oi, 'فاتورة قديمة');
    $p = $m->package($old);
    ok($m->package_paid_amount($p) == 3500 && $r['left'] == 4000 && $p['status'] === 'expired' && count($m->package_payments($old)) === 1, json_encode([$m->package_paid_amount($p), $r, $p['status']]));
    ok(count(q('SELECT id FROM tbldse_alerts')) === $alerts, 'مفيش تنبيه دفع على القديمة');
    $m->unlink_invoice($old, $oi);
    ok($m->package_paid_amount($m->package($old)) == 2000);
    // مدّ السماح على الباقة القديمة: لازم يكتب فاضله كام · بترجع شغالة برصيد 2 ريل لحد أسبوعين من النهارده
    throws(function () use ($m, $old) { $m->extend_grace($old, 14); }, 'فاضله كام');
    $wa = count(q('SELECT id FROM tbldse_wa_outbox'));
    $e = $m->extend_grace($old, 14, '', ['reel' => 2, 'design' => '']);
    $b = $m->balance($old);
    ok($e === '2026-11-16' && $m->package($old)['status'] === 'active' && $b['reel']['remaining'] == 2 && $b['design']['remaining'] == 0 && count(q('SELECT id FROM tbldse_wa_outbox')) === $wa, json_encode([$e, $b, $m->package($old)['status']]));
    ok(strpos(q("SELECT note FROM tbldse_package_events WHERE package_id = ? AND event = 'grace'", [$old])[0]['note'], '2 ريل') !== false);
    $db->query("UPDATE tbldse_packages SET status = 'expired', grace_days = NULL WHERE id = ?", [$old]); // نرجّعها زي ما كانت لباقي الاختبار
    $db->query("UPDATE tbldse_usage SET qty = 6 WHERE package_id = ? AND type = 'reel'", [$old]);
    $noitems = $m->create_package($c, 'من غير عدد', 3000, '2026-07-01', 30, [], null, null, true);
    $e2 = $m->extend_grace($noitems, 7, '', ['reel' => 3]);
    ok($m->balance($noitems)['reel']['remaining'] == 3 && $m->package($noitems)['status'] === 'active', 'القديمة من غير عدد ← الرصيد اتضاف');

    $db->query('DELETE FROM tbldse_packages WHERE id = ?', [$noitems]);
    $m->sync_client_packages($c);
    ok($m->package($old)['status'] === 'expired' && !$m->active_package($c), 'مبترجعش بفترة السماح');
    $r = array_values(array_filter($m->renewals(), function ($x) use ($c) { return $x['clientid'] === $c; }));
    ok(count($r) === 1 && $r[0]['ended'] && $r[0]['days'] === 64 && $r[0]['historic'] && $r[0]['renewal_status'] === '', json_encode($r, JSON_UNESCAPED_UNICODE));
    // طلب التجديد: من غير جروب ← error · بالجروب ← في الطابور بالنص + المتابعة بقت "اتكلمنا"
    throws(function () use ($m, $c) { $m->send_manual($c, 'renewal_request'); }, 'مالوش جروب');
    $m->save_client_wa($c, ['wa_group_jid' => '120363000000000099@g.us']);
    $m->send_manual($c, 'renewal_request');
    $o = q("SELECT body FROM tbldse_wa_outbox WHERE clientid = ? AND msg_key = 'renewal_request'", [$c]);
    ok(count($o) === 1 && strpos($o[0]['body'], 'باقة *Growth* خلصت يوم') !== false && strpos($o[0]['body'], 'عميل قديم') !== false, $o[0]['body'] ?? '');
    $r = array_values(array_filter($m->renewals(), function ($x) use ($c) { return $x['clientid'] === $c; }))[0];
    ok($r['renewal_status'] === 'contacted' && $r['last_msg'], json_encode($r, JSON_UNESCAPED_UNICODE));
    // "مش هيجدد" ← بيختفي من المفتوحين وبيظهر في lost
    $m->set_renewal_status($c, 'lost', 'راح لوكالة تانية');
    ok(!array_filter($m->renewals('open'), function ($x) use ($c) { return $x['clientid'] === $c; }) && count(array_filter($m->renewals('lost'), function ($x) use ($c) { return $x['clientid'] === $c; })) === 1);
    $m->set_renewal_status($c, 'later');
    // باقة قربت تخلص (خلال 7 أيام) بتظهر · باقة خلصت من 5 أيام ← تنبيه مرة واحدة (القديمة اللي اتضافت بإيدك لأ)
    $db->insert('tblclients', ['company' => 'قربت تخلص']); $c2 = $db->insert_id();
    $m->fixed_time = strtotime('2026-10-01 10:00:00');
    $p2 = $m->create_package($c2, 'Starter', 4000, '2026-10-06', 30, ['reel' => 4]);
    $m->record_payment($p2, 4000);
    $m->fixed_time = strtotime('2026-11-01 10:00:00');
    $r2 = array_values(array_filter($m->renewals(), function ($x) use ($c2) { return $x['clientid'] === $c2; }));
    ok(count($r2) === 1 && !$r2[0]['ended'] && $r2[0]['days'] === -3, json_encode($r2));
    $m->fixed_time = strtotime('2026-11-09 10:00:00');
    $db->insert('tbldse_usage', ['package_id' => $p2, 'type' => 'reel', 'qty' => 4, 'reason' => 'manual', 'created_at' => '2026-11-01 10:00:00']);
    $a = $m->check_renewals();
    ok(count(array_filter($a, function ($id) use ($c2) { return q('SELECT clientid FROM tbldse_alerts WHERE id = ?', [$id])[0]['clientid'] == $c2; })) === 1, 'تنبيه');
    ok(!array_filter($a, function ($id) use ($c) { return q('SELECT clientid FROM tbldse_alerts WHERE id = ?', [$id])[0]['clientid'] == $c; }), 'القديمة من غير تنبيه');
    ok(count($m->check_renewals()) === 0, 'مرة واحدة');
    // جدّد ← بيختفي
    $m->renew_package($p2);
    ok(!array_filter($m->renewals(''), function ($x) use ($c2) { return $x['clientid'] === $c2; }), 'جدد ← اختفى');
    $m->renew_package($old);
    ok(!array_filter($m->renewals(''), function ($x) use ($c) { return $x['clientid'] === $c; }), 'القديم جدد ← اختفى');
    $db->query("UPDATE tbldse_packages SET status = 'cancelled' WHERE clientid IN (?, ?)", [$c, $c2]);
    $m->fixed_time = $save;
});

test('مسح: الباقة القديمة بتتمسح (الخصم الوهمي مش شغل) · امسح العميل من الاستوديو بكود التأكيد وPerfex زي ما هو', function () use ($m, $db) {
    $db->insert('tblclients', ['company' => 'اتضاف غلط']); $c = $db->insert_id();
    $h = $m->create_package($c, 'Old', 5000, '2026-08-01', 30, ['reel' => 6], null, null, true);
    ok(!$m->package_has_activity($h), 'القديمة ينفع تتمسح');
    $m->delete_package($h);
    ok(!q('SELECT id FROM tbldse_packages WHERE id = ?', [$h]) && !q('SELECT id FROM tbldse_usage WHERE package_id = ?', [$h]));
    $h = $m->create_package($c, 'Old', 5000, '2026-08-01', 30, ['reel' => 6], null, null, true);
    $n = $m->create_package($c, 'New', 3000, '2026-11-01', 30, ['reel' => 4]);
    $m->record_payment($n, 3000);
    $m->save_client_wa($c, ['wa_group_jid' => '120363000000000111@g.us']);
    $st = q('SELECT id FROM tbldse_studios LIMIT 1')[0]['id'];
    $m->book_session($c, $st, '2026-11-20 12:00:00', 'reel', 1);
    $code = dse_client_code($c);
    throws(function () use ($m, $c) { $m->delete_client_data($c, 'غلط'); }, 'اكتب كود العميل');
    $cnt = $m->delete_client_data($c, strtolower($code));
    ok($cnt['packages'] === 2 && $cnt['sessions'] === 1 && $cnt['messages'] >= 1, json_encode($cnt));
    foreach (['dse_packages', 'dse_sessions', 'dse_wa_outbox', 'dse_clients', 'dse_alerts'] as $t) { ok(!q("SELECT * FROM tbl$t WHERE clientid = ?", [$c]), $t); }
    ok(q('SELECT userid FROM tblclients WHERE userid = ?', [$c]) && q('SELECT id FROM tblinvoices WHERE clientid = ?', [$c]), 'العميل وفواتيره في Perfex موجودين');
    ok(!q('SELECT id FROM tbldse_package_items WHERE package_id IN (?, ?)', [$h, $n]));
});
test('ربط جروب لعميل باقته خلصت: رقم السيستم مش في الجروب ← بيدخل باللينك ويتربط · أو بالـ JID على طول', function () use ($m, $db) {
    $db->insert('tblclients', ['company' => 'جروب قديم']); $c = $db->insert_id();
    $m->create_package($c, 'Old', 5000, '2026-08-01', 30, ['reel' => 6], null, null, true);
    $jid = $m->link_group($c, 'https://chat.whatsapp.com/AbCdEfGhIj12XyZ');
    ok($jid === '120363000000000555@g.us' && $m->client($c)['wa_group_jid'] === $jid, $jid);
    $db->query('DELETE FROM tbldse_clients WHERE clientid = ?', [$c]);
    ok($m->link_group($c, '120363000000000777@g.us') === '120363000000000777@g.us');
    throws(function () use ($m, $c) { $m->link_group($c, 'مش لينك'); }, 'مش لينك جروب');
    // اختار من جروبات رقم السيستم: الجروبات بس (مش الشاتات) · المربوط بعميل تاني متعلّم ومينفعش يتربط مرتين
    $g = $m->system_groups();
    ok(count($g) === 2 && $g[0]['subject'] === 'جروب تاني' && (int) $g[0]['linked']['clientid'] === $c && $g[1]['linked'] === null, json_encode($g, JSON_UNESCAPED_UNICODE));
    $db->insert('tblclients', ['company' => 'عيادات الشهيد']); $c2 = $db->insert_id();
    ok($m->link_group($c2, '120363000000000777@g.us') === null && strpos($m->client($c2)['wa_link_error'], 'مربوط بعميل تاني') !== false, 'جروب عميل تاني');
    $m->link_group($c2, '120363000000000888@g.us');
    ok($m->client($c2)['wa_group_jid'] === '120363000000000888@g.us');
    $GLOBALS['pick'] = [$m->client($c2), $m->system_groups()];
    $db->query("UPDATE tbldse_packages SET status = 'cancelled' WHERE clientid = ?", [$c]);
});

test('حط اللينك وبس: لو رقم السيستم مش قادر يدخل دلوقتي اللينك بيتحفظ، والرسايل بتستنى، وأول ما يدخل بيتربط ويتبعت لوحده', function () use ($m, $db, &$sent) {
    $db->insert('tblclients', ['company' => 'لينك بس']); $c = $db->insert_id();
    throws(function () use ($m, $c) { $m->link_group($c, 'https://example.com/abc'); }, 'مش لينك جروب واتساب');
    $GLOBALS['evo_join_fails'] = true;
    $r = $m->link_group($c, 'https://chat.whatsapp.com/KxYz1234567890abc?mode=ac_t');
    $cl = $m->client($c);
    ok($r === null && $cl['wa_group_link'] === 'https://chat.whatsapp.com/KxYz1234567890abc' && !$cl['wa_group_jid'] && strpos($cl['wa_link_error'], 'مقدرتش أوصل للجروب') === 0, json_encode($cl, JSON_UNESCAPED_UNICODE));
    $id = $m->send_manual($c, 'welcome'); // مبيرميش "مالوش جروب"
    ok(q('SELECT destination, status FROM tbldse_wa_outbox WHERE id = ?', [$id])[0] === ['destination' => 'pending', 'status' => 'queued']);
    update_option('dse_wa_enabled', '1');
    $res = $m->process_outbox(10);
    ok(q('SELECT status FROM tbldse_wa_outbox WHERE id = ?', [$id])[0]['status'] === 'queued' && $res['waiting'] >= 1, 'لسه مستنية');
    $GLOBALS['evo_join_fails'] = false; // رقم السيستم دخل الجروب
    $before = count($sent);
    $m->process_outbox(10);
    $o = q('SELECT destination, status FROM tbldse_wa_outbox WHERE id = ?', [$id])[0];
    ok($o['destination'] === '120363000000000555@g.us' && $o['status'] === 'sent' && count($sent) > $before && $m->client($c)['wa_group_jid'] === '120363000000000555@g.us' && !$m->client($c)['wa_link_error'], json_encode($o));
    $db->query('DELETE FROM tbldse_clients WHERE clientid = ?', [$c]);
});

test('مين محتاج ييجي يصوّر: الجاهز = اتصوّر − نزل · معدل النشر · بقاله أسبوع · مع ملحوظة السكربت والـ B-roll · مرة في الأسبوع · الباقة اللي هتخلص', function () use ($m, $db) {
    $save = $m->fixed_time;
    $m->fixed_time = strtotime('2026-10-29 10:00:00');
    $st = q('SELECT id FROM tbldse_studios LIMIT 1')[0]['id'];
    $sess = function ($c, $p, $qty, $day, $status = 'done') use ($db, $st) {
        $db->insert('tbldse_sessions', ['clientid' => $c, 'package_id' => $p, 'studio_id' => $st, 'type' => 'reel', 'qty' => $qty, 'actual_qty' => $status === 'done' ? $qty : null,
            'start_at' => $day . ' 12:00:00', 'end_at' => $day . ' 13:00:00', 'status' => $status, 'created_at' => $day . ' 09:00:00']);
    };
    $post = function ($c, $n, $day) use ($db) { for ($i = 0; $i < $n; $i++) { $db->insert('tbldse_posts', ['clientid' => $c, 'type' => 'reel', 'post_url' => 'https://x/' . $c . $day . $i, 'published_at' => $day . ' 18:00:00']); } };
    // (أ) اتصوّر 4 ونزلوا 4 ← مفيش جاهز ← urgent
    $db->insert('tblclients', ['company' => 'خلص محتواه']); $a = $db->insert_id();
    $pa = $m->create_package($a, 'G', 8000, '2026-10-01', 60, ['reel' => 10]); $m->record_payment($pa, 8000, '2026-10-01');
    $sess($a, $pa, 4, '2026-10-26'); $post($a, 4, '2026-10-27');
    // (ب) اتصوّر 6 ونزل 2 (في 4 أسابيع) وصوّر من 3 أيام ← كفاية ← مفيش تنبيه
    $db->insert('tblclients', ['company' => 'عنده محتوى']); $b = $db->insert_id();
    $pb = $m->create_package($b, 'G', 8000, '2026-10-01', 60, ['reel' => 10]); $m->record_payment($pb, 8000, '2026-10-01');
    $sess($b, $pb, 6, '2026-10-26'); $post($b, 2, '2026-10-27');
    // (ج) مصوّرش من 10 أيام بس عنده ميعاد جاي ← مفيش تنبيه
    $db->insert('tblclients', ['company' => 'جاي يصوّر']); $cc = $db->insert_id();
    $pc = $m->create_package($cc, 'G', 8000, '2026-10-01', 60, ['reel' => 10]); $m->record_payment($pc, 8000, '2026-10-01');
    $sess($cc, $pc, 2, '2026-10-19'); $sess($cc, $pc, 2, '2026-11-02', 'booked');
    // (د) 2.10.3: نزله 5 ريلز قبل أول تصوير في السيستم (تصوير قديم) وبعدين صوّر 3 ← الجاهز 3 مش 0
    $db->insert('tblclients', ['company' => 'قبل السيستم']); $dd = $db->insert_id();
    $pd = $m->create_package($dd, 'G', 8000, '2026-10-01', 60, ['reel' => 10]); $m->record_payment($pd, 8000, '2026-10-01');
    $post($dd, 5, '2026-10-05'); $sess($dd, $pd, 3, '2026-10-27');
    $rw = []; foreach ($m->content_runway() as $r) { $rw[$r['clientid']] = $r; }
    ok($rw[$dd]['ready'] == 3, json_encode($rw[$dd], JSON_UNESCAPED_UNICODE));
    // (هـ) 2.10.4: اتصوّر 6 ونزل 9 (تسجيل ناقص قديم) وبعدين جه صوّر 4 من يومين ← الـ 4 جاهزين مش صفر
    $db->insert('tblclients', ['company' => 'زي ميشيل']); $ee = $db->insert_id();
    $pe = $m->create_package($ee, 'G', 8000, '2026-10-01', 60, ['reel' => 20]); $m->record_payment($pe, 8000, '2026-10-01');
    $sess($ee, $pe, 6, '2026-10-02'); $post($ee, 9, '2026-10-10'); $sess($ee, $pe, 4, '2026-10-27');
    $rw = []; foreach ($m->content_runway() as $r) { $rw[$r['clientid']] = $r; }
    ok($rw[$ee]['ready'] == 4 && $rw[$ee]['filmed'] == 10 && $rw[$ee]['published'] === 9, json_encode($rw[$ee], JSON_UNESCAPED_UNICODE));
    $post($ee, 1, '2026-10-28');
    $rw = []; foreach ($m->content_runway() as $r) { $rw[$r['clientid']] = $r; }
    ok($rw[$ee]['ready'] == 3, 'نزل واحد بعد التصوير ← فاضل 3');
    ok($rw[$a]['ready'] == 0 && $rw[$b]['ready'] == 4 && $rw[$b]['rate'] == 0.5 && $rw[$b]['days_left'] === 56 && $rw[$cc]['next_session'], json_encode([$rw[$a], $rw[$b]], JSON_UNESCAPED_UNICODE));
    $new = $m->check_content_runway();
    $mine = function ($ids, $c) { return array_values(array_filter($ids, function ($id) use ($c) { return q('SELECT clientid FROM tbldse_alerts WHERE id = ?', [$id])[0]['clientid'] == $c; })); };
    ok(count($mine($new, $a)) === 1 && !$mine($new, $b) && !$mine($new, $cc), 'بس اللي خلص محتواه');
    $al = q('SELECT * FROM tbldse_alerts WHERE id = ?', [$mine($new, $a)[0]])[0];
    ok($al['alert_key'] === 'no_content' && $al['priority'] === 'urgent' && strpos($al['message'], 'مفيش ولا ريل متصوّر جاهز') !== false && strpos($al['message'], 'B-roll') !== false && strpos($al['message'], 'يسجّل عليه فويس') !== false, $al['message']);
    ok(!$mine($m->check_content_runway(), $a), 'مرة في الأسبوع');
    // بعد أسبوع: (ب) بقاله 10 أيام مصوّرش ← تنبيه عادي، و(أ) بيتفكّر تاني
    $m->fixed_time = strtotime('2026-11-05 10:00:00');
    $new = $m->check_content_runway();
    ok(count($mine($new, $b)) === 1 && count($mine($new, $a)) === 1, 'بقاله أسبوع');
    ok(q('SELECT priority FROM tbldse_alerts WHERE id = ?', [$mine($new, $b)[0]])[0]['priority'] === 'normal');
    // الباقة اللي هتخلص خلال 7 أيام ← تنبيه مرة واحدة · لو جدد ← لأ
    $m->fixed_time = strtotime('2026-11-25 10:00:00');
    $e = $m->check_packages_ending();
    ok(count($mine($e, $a)) === 1 && strpos(q('SELECT message FROM tbldse_alerts WHERE id = ?', [$mine($e, $a)[0]])[0]['message'], 'هتخلص') !== false, json_encode($e));
    ok(!$m->check_packages_ending(), 'مرة واحدة');
    $m->renew_package($pb);
    $db->query("DELETE FROM tbldse_alerts WHERE alert_key = 'package_ending'");
    $e = $m->check_packages_ending();
    ok(!$mine($e, $b) && count($mine($e, $a)) === 1, 'اللي جدد مبيتنبهش');
    $db->query("UPDATE tbldse_packages SET status = 'cancelled' WHERE clientid IN (?, ?, ?)", [$a, $b, $cc]);
    $m->fixed_time = $save;
});

test('مواعيد التنزيل (الأحد ريل · التلات تصميم · الخميس ريل): المحتوى بيخلص يوم إيه · لازم ينزل النهارده · التنبيه بالتاريخ', function () use ($m, $db) {
    $save = $m->fixed_time;
    $m->fixed_time = strtotime('2026-10-29 10:00:00'); // خميس
    $st = q('SELECT id FROM tbldse_studios LIMIT 1')[0]['id'];
    $db->insert('tblclients', ['company' => 'مواعيد ثابتة']); $c = $db->insert_id();
    $p = $m->create_package($c, 'G', 8000, '2026-10-01', 60, ['reel' => 12, 'design' => 4]); $m->record_payment($p, 8000, '2026-10-01');
    $db->insert('tbldse_sessions', ['clientid' => $c, 'package_id' => $p, 'studio_id' => $st, 'type' => 'reel', 'qty' => 2, 'actual_qty' => 2, 'start_at' => '2026-10-27 12:00:00', 'end_at' => '2026-10-27 13:00:00', 'status' => 'done', 'created_at' => '2026-10-27 09:00:00']);
    ok($m->save_publish_slots($c, [0 => 'reel', 1 => '', 2 => 'design', 4 => 'reel', 9 => 'reel', 5 => 'video']) === 3, 'التلاتة الصح بس');
    ok($m->publish_slots($c) === [0 => 'reel', 2 => 'design', 4 => 'reel']);
    $r = $m->content_runway($c)[0];
    // جاهز 2: النهارده (الخميس) + الأحد ← الخميس الجاي 05/11 مفيش
    ok($r['ready'] == 2 && $r['rate'] == 2 && $r['from_schedule'] && $r['runout'] === '2026-11-05' && $r['days_left'] === 7, json_encode($r, JSON_UNESCAPED_UNICODE));
    ok(array_column($r['upcoming'], 'day') === ['2026-10-29', '2026-11-01', '2026-11-03', '2026-11-05'] && $r['upcoming'][2]['type'] === 'design');
    $due = array_values(array_filter($m->due_today(), function ($d) use ($c) { return (int) $d['clientid'] === $c; }));
    ok(count($due) === 1 && $due[0]['type'] === 'reel' && !$due[0]['done']);
    // نزل ريل النهارده ← الميعاد اتعلّم ✅ والمحتوى بيكفي لحد الأحد 08/11
    $db->insert('tbldse_posts', ['clientid' => $c, 'type' => 'reel', 'post_url' => 'https://x/today', 'published_at' => '2026-10-29 09:00:00']);
    $due = array_values(array_filter($m->due_today(), function ($d) use ($c) { return (int) $d['clientid'] === $c; }));
    ok($due[0]['done'], 'نزل');
    $r = $m->content_runway($c)[0];
    ok($r['ready'] == 1 && $r['runout'] === '2026-11-05' && $r['upcoming'][0]['day'] === '2026-11-01', json_encode($r, JSON_UNESCAPED_UNICODE));
    // التنبيه: بيخلص خلال أسبوع ← "بتخلص يوم الخميس 05/11 … (حسب مواعيد التنزيل)"
    $ids = $m->check_content_runway();
    $a = array_values(array_filter($ids, function ($id) use ($c) { return q('SELECT clientid FROM tbldse_alerts WHERE id = ?', [$id])[0]['clientid'] == $c; }));
    $msg = q('SELECT message FROM tbldse_alerts WHERE id = ?', [$a[0]])[0]['message'];
    ok(strpos($msg, 'بتخلص يوم الخميس 05/11') !== false && strpos($msg, '(حسب مواعيد التنزيل)') !== false, 'MSG=' . $msg . json_encode($a));
    $GLOBALS['slot_client'] = $c;
    $m->fixed_time = $save;
});

test('الأنواع الأربعة: ريل · تصميم · فيديو يوتيوب (بالساعات) · بودكاست (بالعدد — الحلقة ساعتين بالكتير)', function () use ($m, $db) {
    $save = $m->fixed_time;
    $m->fixed_time = strtotime('2026-10-29 10:00:00');
    ok($m->session_minutes('podcast', 2) === 240 && $m->session_minutes('trainer_hours', 1.5) === 90 && $m->session_minutes('reel', 3) === 60);
    update_option('dse_minutes_per_podcast', '200');
    ok($m->session_minutes('podcast', 1) === 120, 'أقصاها ساعتين');
    update_option('dse_minutes_per_podcast', '120');
    $db->insert('tblclients', ['company' => 'أكاديمية المدرس']); $c = $db->insert_id();
    $p = $m->create_package($c, 'Edu', 20000, '2026-10-01', 60, ['trainer_hours' => 10, 'podcast' => 4, 'reel' => 4]);
    $m->record_payment($p, 20000, '2026-10-01');
    $st = q('SELECT id FROM tbldse_studios LIMIT 1')[0]['id'];
    $s1 = $m->book_session($c, $st, '2026-11-01 10:00:00', 'podcast', 2);
    ok(q('SELECT end_at FROM tbldse_sessions WHERE id = ?', [$s1])[0]['end_at'] === '2026-11-01 14:00:00' && $m->balance($p)['podcast']['reserved'] == 2);
    $s2 = $m->book_session($c, $st, '2026-11-01 15:00:00', 'trainer_hours', 3);
    ok(q('SELECT end_at FROM tbldse_sessions WHERE id = ?', [$s2])[0]['end_at'] === '2026-11-01 18:00:00');
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
    $m->complete_session($s1, 2);
    $m->complete_session($s2, 3);
    // التنزيل: يوتيوب وبودكاست مبيتخصموش (اتخصموا في التصوير) · الرسالة بنوعها
    $m->save_client_wa($c, ['wa_group_jid' => '120363000000000444@g.us']);
    $m->publish_post($c, 'youtube', 'https://youtube.com/watch?v=1');
    $m->publish_post($c, 'podcast', 'https://youtube.com/watch?v=2');
    throws(function () use ($m, $c) { $m->publish_post($c, 'tiktok', 'https://x'); }, 'نوع البوست غلط');
    ok($m->balance($p)['podcast']['used'] == 2 && $m->balance($p)['trainer_hours']['used'] == 3);
    $o = array_column(q("SELECT body FROM tbldse_wa_outbox WHERE clientid = ? AND msg_key = 'published' ORDER BY id", [$c]), 'body');
    ok(strpos($o[0], 'الفيديو بتاعك نزل على اليوتيوب 📺') === 0 && strpos($o[1], 'حلقة البودكاست بتاعتك نزلت 🎙') === 0, json_encode($o, JSON_UNESCAPED_UNICODE));
    // المخزون: بودكاست اتصوّر 2 ونزل 1 ← جاهز 1 · مواعيد: الاتنين بودكاست (نزلت النهارده) ← الجاهزة تغطي 09/11 وبيخلص 16/11
    ok($m->save_publish_slots($c, [1 => 'podcast', 3 => 'youtube', 5 => 'reel']) === 3);
    $rows = []; foreach ($m->content_runway($c) as $r) { $rows[$r['type']] = $r; }
    ok(isset($rows['podcast'], $rows['reel']) && !isset($rows['trainer_hours']) && $rows['podcast']['ready'] == 1 && $rows['podcast']['runout'] === '2026-11-16' && $rows['podcast']['unit'] === 'حلقة', json_encode($rows['podcast'] ?? null, JSON_UNESCAPED_UNICODE));
    $db->query("UPDATE tbldse_packages SET status = 'cancelled' WHERE clientid = ?", [$c]);
    $m->fixed_time = $save;
});

test('كالندر المحتوى: هدف الشهر + CTA · المواضيع بتواريخ الشهر · املا من مواعيد التنزيل بتوزيع الهدف · السكربت والحالات · النتيجة', function () use ($m, $db) {
    $save = $m->fixed_time;
    $m->fixed_time = strtotime('2026-10-31 10:00:00');
    $db->insert('tblclients', ['company' => 'عيادة د. منى']); $c = $db->insert_id();
    $pk = $m->create_package($c, 'G', 8000, '2026-11-01', 30, ['reel' => 8, 'design' => 4]);
    $rq = $m->content_plan($c, '2026-11'); // اشتراك جديد ← خطة مطلوبة من مادونا بعد 3 أيام شغل (السبت 31/10 ← التلات 3/11)
    ok($rq && $rq['review_status'] === 'requested' && $rq['due_date'] === '2026-11-03' && $rq['request_reason'] === 'new', json_encode($rq, JSON_UNESCAPED_UNICODE));
    throws(function () use ($m, $c) { $m->content_plan($c, '2026-13', true); }, 'الشهر غلط');
    $p = $m->content_plan($c, '2026-11', true);
    ok($p['goal'] === 'sales' && strpos($p['cta'], 'احجز') !== false, 'الافتراضي مبيعات');
    $m->save_content_plan($c, '2026-11', ['goal' => 'sales', 'target' => '30', 'cta' => 'اكتب "احجز" وهنبعتلك لينك العيادة', 'cta_link' => 'https://wa.me/201000000000', 'notes' => 'عرض تبييض نوفمبر']);
    $p = $m->content_plan($c, '2026-11');
    ok((int) $p['target'] === 30 && $p['cta_link'] === 'https://wa.me/201000000000');
    // الأحد ريل · التلات تصميم · الخميس ريل ← نوفمبر 2026: 5 أحد + 4 تلات + 4 خميس = 13
    $m->save_publish_slots($c, [0 => 'reel', 2 => 'design', 4 => 'reel']);
    ok($m->fill_plan_from_schedule($p['id']) === 13);
    ok($m->fill_plan_from_schedule($p['id']) === 0, 'مبيكررش');
    $items = $m->content_items($p['id']);
    ok(count($items) === 13 && $items[0]['publish_date'] === '2026-11-01' && $items[0]['type'] === 'reel' && $items[0]['cta'] === 'اكتب "احجز" وهنبعتلك لينك العيادة', json_encode($items[0], JSON_UNESCAPED_UNICODE));
    $sum = $m->content_summary($p, $items);
    ok($sum['total'] === 13 && $sum['no_topic'] === 13 && $sum['mix']['offer']['count'] >= 3 && $sum['mix']['educational']['count'] >= 3, json_encode($sum['mix']));
    // الحالات: مينفعش "السكربت جاهز" من غير موضوع وسكربت · مينفعش "نزل" من غير لينك · التاريخ جوه الشهر
    $id = (int) $items[0]['id'];
    throws(function () use ($m, $p, $id) { $m->save_content_item($p['id'], ['status' => 'script'], $id); }, 'اكتب الموضوع');
    throws(function () use ($m, $p, $id) { $m->save_content_item($p['id'], ['topic' => '3 غلطات في تنضيف السنان', 'status' => 'script'], $id); }, 'اكتب السكربت');
    $m->save_content_item($p['id'], ['topic' => '3 غلطات في تنضيف السنان', 'hook' => 'إنت بتغسل سنانك غلط', 'script' => 'الهوك… المشكلة… الحل… اكتب احجز', 'status' => 'script'], $id);
    throws(function () use ($m, $p, $id) { $m->save_content_item($p['id'], ['status' => 'published'], $id); }, 'لينك البوست');
    $m->save_content_item($p['id'], ['status' => 'published', 'post_url' => 'https://instagram.com/p/1'], $id);
    throws(function () use ($m, $p) { $m->save_content_item($p['id'], ['publish_date' => '2026-12-02', 'topic' => 'x']); }, 'جوه فترة الخطة');
    $new = $m->save_content_item($p['id'], ['publish_date' => '2026-11-15', 'type' => 'podcast', 'pillar' => 'trust', 'topic' => 'حلقة: قصة حالة']);
    ok($m->content_item($new)['cta'] === 'اكتب "احجز" وهنبعتلك لينك العيادة', 'الـ CTA الفاضي = CTA الشهر');
    $m->delete_content_item($new);
    // النتيجة آخر الشهر
    $m->save_content_plan($c, '2026-11', ['goal' => 'sales', 'result' => '24', 'result_note' => 'أحسن موضوع: الغلطات']);
    $p = $m->content_plan($c, '2026-11');
    ok($m->content_summary($p, $m->content_items($p['id']))['achieved'] === 80);
    // الشهر الجاي بياخد الهدف والـ CTA من اللي قبله · تغيير الهدف بيغيّر الـ CTA
    $d = $m->content_plan($c, '2026-12', true);
    ok($d['goal'] === 'sales' && (int) $d['target'] === 30 && $d['cta'] === 'اكتب "احجز" وهنبعتلك لينك العيادة' && $d['result'] === null);
    $m->save_content_plan($c, '2026-12', ['goal' => 'followers']);
    ok(strpos($m->content_plan($c, '2026-12')['cta'], 'تابعني') === 0);
    ok(count(dse_script_manual('sales')) === 10 && strpos(implode(' ', dse_script_manual('engagement')), 'سؤال') !== false);
    $ov = array_values(array_filter($m->content_overview('2026-11'), function ($r) use ($c) { return $r['clientid'] === $c; }));
    ok(count($ov) === 1 && $ov[0]['summary']['published'] === 1 && $ov[0]['slots'] === 3);
    $GLOBALS['media'] = [$c, $m->client($c), $m->content_plan($c, '2026-11')];
    $m->fixed_time = $save;
});

test('تخصص العميل + علامة Viral + مكتبة الـ viral بالتخصص + خد الموضوع لعميل تاني', function () use ($m, $db) {
    [$c, , $p] = $GLOBALS['media'];
    throws(function () use ($m, $c) { $m->set_specialty($c, 'astronaut'); }, 'اختار التخصص');
    throws(function () use ($m, $c) { $m->set_specialty($c, 'other', ''); }, 'اكتب التخصص');
    $m->set_specialty($c, 'dentist');
    ok($m->client($c)['specialty_label'] === 'دكتور أسنان');
    $items = $m->content_items($p['id']);
    $v = (int) $items[0]['id'];
    throws(function () use ($m, $p, $items) { $m->save_content_item($p['id'], ['viral' => '1'], (int) $items[1]['id']); }, 'اكتب الموضوع قبل');
    $m->save_content_item($p['id'], ['viral' => '1', 'views' => '250,000'], $v);
    ok((int) $m->content_item($v)['viral'] === 1 && (int) $m->content_item($v)['views'] === 250000);
    // عميل تاني: أسنان برضه · وعميلة hair stylist بتخصص "أخرى"
    $db->insert('tblclients', ['company' => 'د. كريم للأسنان']); $c2 = $db->insert_id();
    $m->set_specialty($c2, 'dentist');
    $db->insert('tblclients', ['company' => 'سارة ميكب']); $c3 = $db->insert_id();
    $m->set_specialty($c3, 'other', 'Nail artist');
    ok($m->client($c3)['specialty_label'] === 'Nail artist');
    $lib = $m->content_library('dentist');
    ok(count($lib) === 1 && $lib[0]['topic'] === '3 غلطات في تنضيف السنان' && $lib[0]['specialty_label'] === 'دكتور أسنان', json_encode($lib, JSON_UNESCAPED_UNICODE));
    ok($m->content_library('gyn') === [] && count($m->content_library('', 'reel', 'سنانك')) === 1 && $m->content_library('', 'design') === []);
    ok(($m->library_counts()['dentist'] ?? 0) === 1);
    $p2 = $m->content_plan($c2, '2026-11', true);
    $nid = $m->copy_from_library($v, $p2['id'], '2026-11-20');
    $n = $m->content_item($nid);
    ok($n['topic'] === '3 غلطات في تنضيف السنان' && $n['script'] !== '' && $n['status'] === 'script' && (int) $n['viral'] === 0 && (int) $n['clientid'] === $c2 && strpos($n['notes'], 'من المكتبة') === 0, json_encode($n, JSON_UNESCAPED_UNICODE));
    throws(function () use ($m, $nid, $p2) { $m->copy_from_library($nid, $p2['id'], '2026-11-21'); }, 'مش في المكتبة');
    // الإلغاء: بيطلع من المكتبة
    $m->save_content_item($p['id'], ['viral' => '0'], $v);
    ok($m->content_library('dentist') === []);
    $m->save_content_item($p['id'], ['viral' => '1'], $v);
    $GLOBALS['viral'] = [$c2, $p2];
});

test('خدمات الباقة: إعلانات ممولة (ميزانية + أتعاب بالجنيه) · ويب سايت / أبلكيشن / أوتوميشن · باقة خدمات بس · ترقية · التجديد بياخد الإعلانات بس', function () use ($m, $db) {
    $save = $m->fixed_time;
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
    $db->insert('tblclients', ['company' => 'شركة البرمجة']); $c = $db->insert_id();
    // ويب سايت بس — السعر الفاضي = مجموع الخدمات
    throws(function () use ($m, $c) { $m->create_package($c, 'x', '', '2026-11-01', 30, []); }, 'ضيف خدمة واحدة');
    $w = $m->create_package($c, 'موقع', '', '2026-11-01', 60, [], null, null, false, [['service' => 'website', 'title' => 'موقع الشركة', 'amount' => 15000], ['service' => 'app', 'amount' => '']]);
    ok((float) $m->package($w)['price'] === 15000.0 && count($m->package_services($w)) === 1 && $m->package_services($w)[0]['status'] === 'pending' && $m->balance($w) === [], json_encode($m->package_services($w), JSON_UNESCAPED_UNICODE));
    // ريلز + إعلانات: ميزانية 10,000 للمنصة + أتعاب 2,500 ثابتة
    $r = $m->create_package($c, 'Growth + Ads', 8000, '2026-11-01', 30, ['reel' => 8], null, null, false, [['service' => 'ads', 'ad_budget' => 10000, 'amount' => 2500, 'platforms' => 'facebook,instagram']]);
    $ads = $m->package_services($r)[0];
    ok((float) $m->package($r)['price'] === 8000.0 && (float) $ads['ad_budget'] === 10000.0 && (float) $ads['amount'] === 2500.0 && $ads['status'] === 'running' && dse_platforms_label($ads['platforms']) === 'فيسبوك + إنستجرام', 'السعر الكلي اللي اتكتب بيفضل');
    ok(strpos($m->services_text($r), '📣 إعلانات ممولة 10,000') !== false, $m->services_text($r));
    // ترقية: ضيف أوتوميشن ← السعر بيزيد ويتسجل
    throws(function () use ($m, $r) { $m->add_package_service($r, ['service' => 'automation', 'amount' => 0]); }, 'سعر الخدمة');
    $sid = $m->add_package_service($r, ['service' => 'automation', 'title' => 'بوت حجز واتساب n8n', 'amount' => 6000]);
    ok((float) $m->package($r)['price'] === 14000.0 && q("SELECT event FROM tbldse_package_events WHERE package_id = ? AND event = 'service'", [$r]));
    $m->update_service($sid, ['status' => 'delivered']);
    ok($m->package_services($r)[1]['status'] === 'delivered');
    throws(function () use ($m, $sid) { $m->update_service($sid, ['status' => 'x']); }, 'حالة غلط');
    // التجديد: الإعلانات بتتجدد · الأوتوميشن (مرة واحدة) لأ وسعره بيتشال
    $m->record_payment($r, 14000);
    $n = $m->renew_package($r);
    $ns = $m->package_services($n);
    ok(count($ns) === 1 && $ns[0]['service'] === 'ads' && (float) $m->package($n)['price'] === 8000.0, json_encode([$ns, $m->package($n)['price']], JSON_UNESCAPED_UNICODE));
    // شيل خدمة ← السعر بيقل
    $m->remove_service($sid);
    ok((float) $m->package($r)['price'] === 8000.0 && count($m->package_services($r)) === 1);
    // مسح الباقة بيمسح خدماتها
    $m->delete_package($w);
    ok(!q('SELECT id FROM tbldse_package_services WHERE package_id = ?', [$w]));
    $GLOBALS['svc_pkg'] = [$c, $r];
    $m->fixed_time = $save;
});

test('اللوحة المالية (مارس 2027): كاش · مصروفات · ربح وهامش · مبيعات جديد وتجديد · توزيع الخدمات · التجديد والفقد · الفلوس برا بعمرها', function () use ($m, $db) {
    $save = $m->fixed_time;
    $snap = q('SELECT id, status FROM tbldse_packages'); // الاختبار بيقدّم الساعة لـ 2027 — نرجّع حالات باقات الاختبارات التانية بعده
    $pay  = function ($pkg, $amount, $day) use ($m) { $m->fixed_time = strtotime($day . ' 12:00:00'); $m->record_payment($pkg, $amount, $day); };
    $db->insert('tblclients', ['company' => 'فين A']); $a = $db->insert_id();
    $db->insert('tblclients', ['company' => 'فين B']); $b = $db->insert_id();
    $db->insert('tblclients', ['company' => 'فين C']); $c = $db->insert_id();
    $m->fixed_time = strtotime('2027-02-01 10:00:00');
    $b1 = $m->create_package($b, 'B1', 8000, '2027-02-01', 30, ['design' => 4]); $pay($b1, 8000, '2027-02-01');
    $c1 = $m->create_package($c, 'C1', 5000, '2027-02-01', 30, ['design' => 4]); $pay($c1, 5000, '2027-02-02');
    $m->fixed_time = strtotime('2027-03-01 10:00:00');
    $a1 = $m->create_package($a, 'A1', 10000, '2027-03-01', 30, ['design' => 4], null, null, false, [['service' => 'ads', 'ad_budget' => 2000, 'amount' => 1000]]);
    $pay($a1, 6000, '2027-03-05');
    $m->fixed_time = strtotime('2027-03-03 10:00:00');
    $b2 = $m->renew_package($b1); $pay($b2, 8000, '2027-03-03');
    // كل البنود اتصرفت علشان ميبقاش فيه فترة سماح
    foreach ([$a1, $b1, $b2, $c1] as $pp) { $db->insert('tbldse_usage', ['package_id' => $pp, 'type' => 'design', 'qty' => 4, 'reason' => 'manual', 'created_at' => '2027-03-01 10:00:00']); }
    $db->insert('tblexpenses_categories', ['name' => 'إيجار']); $rent = $db->insert_id();
    $db->insert('tblexpenses', ['category' => $rent, 'amount' => 3000, 'date' => '2027-03-10']);
    $db->insert('tblexpenses', ['category' => null, 'amount' => 1000, 'date' => '2027-03-12']);
    $m->fixed_time = strtotime('2027-04-15 10:00:00');
    $f = $m->finance_dashboard('2027-03');
    ok($f['cash']['all'] == 14000 && $f['cash']['studio'] == 14000, json_encode($f['cash']));
    ok($f['expenses']['total'] == 4000 && $f['expenses']['by']['إيجار'] == 3000 && $f['expenses']['by']['من غير تصنيف'] == 1000, json_encode($f['expenses'], JSON_UNESCAPED_UNICODE));
    ok($f['profit'] == 10000 && $f['margin'] === 71, $f['profit'] . ' ' . $f['margin']);
    ok($f['booked']['new'] == 10000 && $f['booked']['new_count'] === 1 && $f['booked']['renew'] == 8000 && $f['booked']['renew_count'] === 1, json_encode($f['booked']));
    ok($f['booked']['mix'] == ['content' => 15000.0, 'ads_fee' => 1000.0, 'ads_budget' => 2000.0, 'programming' => 0.0], json_encode($f['booked']['mix']));
    ok($f['renewals']['due'] === 3 && $f['renewals']['pending'] === 1 && $f['renewals']['renewed'] === 1 && $f['renewals']['churned'] === 1 && $f['renewals']['renewal_rate'] === 50 && $f['renewals']['churn_rate'] === 50, json_encode($f['renewals']));
    $ra = array_values(array_filter($f['receivables']['rows'], function ($r) use ($a) { return $r['clientid'] === $a; }));
    ok(count($ra) === 1 && $ra[0]['left'] == 4000 && $ra[0]['age'] === 45 && $f['receivables']['aging']['31-60'] >= 4000, json_encode($ra));
    ok(count($f['trend']) === 12 && end($f['trend'])['month'] === '2027-03' && end($f['trend'])['profit'] == 10000 && $f['trend'][10]['cash'] == 13000, json_encode(array_slice($f['trend'], -2)));
    ok(in_array(['clientid' => $b, 'company' => 'فين B', 'paid' => 16000.0], $f['top']), json_encode($f['top'], JSON_UNESCAPED_UNICODE));
    // الصفحة (أدمن)
    $GLOBALS['fin'] = $f;
    foreach ($snap as $r) { $db->query('UPDATE tbldse_packages SET status = ? WHERE id = ?', [$r['status'], $r['id']]); }
    $db->query("UPDATE tbldse_packages SET status = 'cancelled' WHERE clientid IN (?, ?, ?)", [$a, $b, $c]);
    $m->fixed_time = $save;
});

test('تفاصيل الشهر: الإيراد حسب المصدر من بنود الفواتير (الدفعة متوزعة على البنود) · المصروفات بالتصنيف ومقارنة بالشهر اللي قبله · البنود المش متصنفة', function () use ($m, $db) {
    ok($m->classify_line('دبلومة n8n المستوى الأول') === 'course_n8n' && $m->classify_line('بوت حجز واتساب n8n') === 'automation' && $m->classify_line('Vibe Coding Bootcamp') === 'course_vibe'
        && $m->classify_line('باقة 8 ريلز') === 'reels' && $m->classify_line('Website design') === 'website' && $m->classify_line('حاجة غريبة') === null);
    $db->insert('tblclients', ['company' => 'إيراد']); $c = $db->insert_id();
    $inv = function ($lines, $date) use ($db, $c) {
        $db->insert('tblinvoices', ['clientid' => $c, 'total' => array_sum(array_map(function ($l) { return $l[1]; }, $lines)), 'status' => 1, 'date' => $date]); $id = $db->insert_id();
        foreach ($lines as $i => $l) { $db->insert('tblitemable', ['rel_id' => $id, 'rel_type' => 'invoice', 'description' => $l[0], 'long_description' => '', 'qty' => 1, 'rate' => $l[1], 'item_order' => $i]); }
        return $id;
    };
    $pay = function ($id, $amount, $date) use ($db) { $db->insert('tblinvoicepaymentrecords', ['invoiceid' => $id, 'amount' => $amount, 'date' => $date]); };
    $i1 = $inv([['كورس n8n', 3000], ['باقة 8 ريلز', 5000]], '2027-05-02'); $pay($i1, 4000, '2027-05-03');
    $i2 = $inv([['Website', 10000]], '2027-05-05'); $pay($i2, 10000, '2027-05-06');
    $i3 = $inv([['حاجة غريبة', 1000]], '2027-05-07'); $pay($i3, 1000, '2027-05-08');
    $i4 = $inv([['باقة 8 ريلز', 5000]], '2027-04-02'); $pay($i4, 5000, '2027-04-03');
    $cat = function ($name) use ($db) { $db->insert('tblexpenses_categories', ['name' => $name]); return $db->insert_id(); };
    $ads = $cat('إعلانات'); $sal = $cat('مرتبات');
    $db->insert('tblexpenses', ['category' => $sal, 'amount' => 6000, 'date' => '2027-05-01', 'expense_name' => 'مرتبات مايو']);
    $db->insert('tblexpenses', ['category' => $ads, 'amount' => 2000, 'date' => '2027-05-10', 'expense_name' => 'فيسبوك']);
    $db->insert('tblexpenses', ['category' => $sal, 'amount' => 5000, 'date' => '2027-04-01', 'expense_name' => 'مرتبات أبريل']);
    $f = $m->finance_month('2027-05');
    $by = []; foreach ($f['streams'] as $x) { $by[$x['key']] = $x; }
    ok(round($by['website']['cash']) == 10000 && round($by['course_n8n']['cash']) == 1500 && round($by['reels']['cash']) == 2500 && round($by['other']['cash']) == 1000, json_encode($by, JSON_UNESCAPED_UNICODE));
    ok($f['streams'][0]['key'] === 'website' && $by['website']['share'] === 67 && $by['reels']['invoiced'] == 5000 && $by['reels']['change'] === -50, json_encode($by['reels']));
    ok(isset($f['unclassified']['حاجة غريبة']) && round($f['unclassified']['حاجة غريبة']) == 1000);
    ok($f['cash'] == 15000 && $f['expenses'] == 8000 && $f['profit'] == 7000 && $f['prev_cash'] == 5000 && $f['cash_change'] === 200, json_encode([$f['cash'], $f['expenses'], $f['prev_cash']]));
    ok($f['categories'][0]['name'] === 'مرتبات' && $f['categories'][0]['share'] === 75 && $f['categories'][0]['change'] === 20 && $f['categories'][1]['change'] === null);
    ok($f['top_expenses'][0]['expense_name'] === 'مرتبات مايو' && $f['invoices']['count'] === 3 && $f['invoices']['total'] == 19000 && $f['invoices']['paid'] == 15000);
    // تعديل التصنيف: "غريبة" ← مصدر جديد
    $defs = $m->revenue_streams();
    $post = []; foreach ($defs as $k => $x) { $post[$k] = ['label' => $x['label'], 'keywords' => implode(', ', $x['keywords'])]; }
    $post['x9'] = ['label' => '🧪 استشارات', 'keywords' => 'غريبة، استشارة'];
    ok($m->save_revenue_streams($post) === 8);
    $f = $m->finance_month('2027-05');
    ok(!$f['unclassified'] && in_array('🧪 استشارات', array_column($f['streams'], 'label'), true));
    throws(function () use ($m) { $m->save_revenue_streams(['a' => ['label' => '', 'keywords' => '']]); }, 'مصدر واحد');
    $GLOBALS['fm'] = $f;
    update_option('dse_revenue_streams', '');
});

test('العملات: إيرادات بالجنيه والدولار واليورو بتتحول لجنيه بسعر الصرف · المصروفات جنيه زي ما هي · العملة اللي مالهاش سعر بتتعلّم', function () use ($m, $db) {
    $db->insert('tblclients', ['company' => 'عميل دولار', 'default_currency' => 1]); $c = $db->insert_id();
    $inv = function ($total, $cur, $desc) use ($db, $c) {
        $db->insert('tblinvoices', ['clientid' => $c, 'total' => $total, 'status' => 2, 'date' => '2027-07-02', 'currency' => $cur]); $id = $db->insert_id();
        $db->insert('tblitemable', ['rel_id' => $id, 'rel_type' => 'invoice', 'description' => $desc, 'long_description' => '', 'qty' => 1, 'rate' => $total, 'item_order' => 0]);
        $db->insert('tblinvoicepaymentrecords', ['invoiceid' => $id, 'amount' => $total, 'date' => '2027-07-03']);
    };
    $inv(100, 1, 'Vibe Coding Bootcamp');   // دولار
    $inv(50, 2, 'كورس AI Video');            // يورو
    $inv(3000, 3, 'باقة ريلز');              // جنيه
    $db->insert('tblexpenses', ['category' => null, 'amount' => 2000, 'date' => '2027-07-05', 'expense_name' => 'إيجار']);
    update_option('dse_fx_rates', '');
    $f = $m->finance_dashboard('2027-07');
    $fx = $f['fx'];
    ok($fx[1]['missing'] && $fx[2]['missing'] && !$fx[3]['missing'] && $fx[3]['egp'] && $f['cash']['all'] == 3150, 'من غير أسعار: 1 = 1 ومتعلّمة');
    $m->save_fx_settings(['USD' => 48.5, 'eur' => 52, 'XX' => 0]);
    ok($m->fx_settings() == ['USD' => 48.5, 'EUR' => 52], json_encode($m->fx_settings()));
    $f = $m->finance_dashboard('2027-07');
    ok($f['cash']['all'] == 4850 + 2600 + 3000 && $f['cash']['by_currency'] == ['USD' => 100.0, 'EUR' => 50.0, 'EGP' => 3000.0], json_encode($f['cash']));
    ok($f['expenses']['total'] == 2000 && $f['profit'] == 8450, 'المصروفات جنيه زي ما هي');
    $mo = $m->finance_month('2027-07');
    $by = []; foreach ($mo['streams'] as $x) { $by[$x['key']] = $x['cash']; }
    ok(round($by['course_vibe']) == 4850 && round($by['course_ai']) == 2600 && round($by['reels']) == 3000 && $mo['invoices']['total'] == 10450, json_encode([$by, $mo['invoices']], JSON_UNESCAPED_UNICODE));
    ok(in_array(['clientid' => $c, 'company' => 'عميل دولار', 'paid' => 10450.0], $f['top']), json_encode($f['top'], JSON_UNESCAPED_UNICODE));
    // فاتورة الباقة اللي الموديول بيعملها بالجنيه حتى لو العميل عملته دولار
    $m->fixed_time = strtotime('2027-07-10 10:00:00');
    $pk = $m->create_package($c, 'G', 5000, '2027-07-10', 30, ['reel' => 4]);
    $m->record_payment($pk, 1000);
    ok((int) q('SELECT i.currency FROM tblinvoices i JOIN tbldse_package_invoices pi ON pi.invoice_id = i.id WHERE pi.package_id = ?', [$pk])[0]['currency'] === 3, 'فاتورة الباقة بالجنيه');
    $db->query("UPDATE tbldse_packages SET status = 'cancelled' WHERE id = ?", [$pk]);
    $m->fixed_time = strtotime('2026-11-02 10:00:00'); // رجوع لتاريخ الاختبارات الثابت (مش النهارده الحقيقي)
    update_option('dse_fx_rates', '');
});

test('البوست المتجدول: الرسالة بتروح دلوقتي وفيها "هينزل … الساعة …" · بيتحسب على يوم نزوله · الماضي = نزل دلوقتي', function () use ($m, $db) {
    $save = $m->fixed_time;
    $m->fixed_time = strtotime('2026-11-05 17:30:00'); // الخميس 5:30 م — الموظفين بيمشوا 6
    $db->insert('tblclients', ['company' => 'جدولة']); $c = $db->insert_id();
    $pk = $m->create_package($c, 'G', 4000, '2026-11-01', 30, ['reel' => 8, 'design' => 4]); $m->record_payment($pk, 4000);
    $m->save_client_wa($c, ['wa_group_jid' => '120363000000000666@g.us']);
    throws(function () use ($m, $c) { $m->publish_post($c, 'reel', 'https://ig/p/1', null, '2027-03-01T20:00'); }, 'بعيد قوي');
    $id = $m->publish_post($c, 'reel', 'https://ig/p/1', null, '2026-11-05T20:00');
    $p = q('SELECT * FROM tbldse_posts WHERE id = ?', [$id])[0];
    ok($p['published_at'] === '2026-11-05 20:00:00' && (int) $p['scheduled'] === 1);
    $o = q("SELECT body FROM tbldse_wa_outbox WHERE dedupe_key = ?", ['published:' . $id])[0]['body'];
    ok(strpos($o, 'الريل بتاعك جاهز ومتجدول 🎬') === 0 && strpos($o, '🗓 هينزل الخميس 05/11 الساعة 8:00 م') !== false && strpos($o, 'https://ig/p/1') !== false, $o);
    $id2 = $m->publish_post($c, 'design', 'https://ig/p/2', null, '');
    $o2 = q("SELECT body FROM tbldse_wa_outbox WHERE dedupe_key = ?", ['published:' . $id2])[0]['body'];
    ok(strpos($o2, 'التصميم بتاعك نزل 🎨') === 0 && strpos($o2, 'هينزل') === false && (int) q('SELECT scheduled FROM tbldse_posts WHERE id = ?', [$id2])[0]['scheduled'] === 0, $o2);
    $id3 = $m->publish_post($c, 'reel', 'https://ig/p/3', null, '2026-11-05T10:00'); // وقت فات ← نزل دلوقتي
    ok(q('SELECT published_at, scheduled FROM tbldse_posts WHERE id = ?', [$id3])[0] === ['published_at' => '2026-11-05 17:30:00', 'scheduled' => 0]);
    // رسالة متعدّلة من غير {scheduled}: الميعاد مايضيعش
    update_option('dse_wa_tpl_published', "{headline}\n{post_url}");
    ok(strpos(dse_wa_text('published', ['type' => 'reel', 'post_url' => 'u', 'scheduled_at' => '2026-11-05 20:00:00']), "🗓 هينزل الخميس 05/11 الساعة 8:00 م") !== false);
    update_option('dse_wa_tpl_published', '');
    $db->query("UPDATE tbldse_packages SET status = 'cancelled' WHERE clientid = ?", [$c]);
    $m->fixed_time = $save;
});
test('مواعيد الأقساط: الدفعات بتغطي الأقدم الأول · النهارده / متأخر / اتدفع · تقسيم الباقي شهري · تنبيه يوم الاستحقاق وبعد أسبوع (لإنجي ومريم)', function () use ($m, $db) {
    $save = $m->fixed_time;
    $m->fixed_time = strtotime('2026-11-01 10:00:00');
    $db->insert('tblclients', ['company' => 'أقساط مواعيد']); $c = $db->insert_id();
    $pk = $m->create_package($c, 'G', 12000, '2026-11-01', 90, ['reel' => 8]);
    $m->record_payment($pk, 3000, '2026-11-01');
    throws(function () use ($m, $pk) { $m->add_installment($pk, '2026-12-01', 0); }, 'مبلغ القسط');
    ok($m->split_installments($pk, 3, '2026-12-01') === 3);
    $l = $m->package_installments($pk);
    ok(array_column($l, 'due_date') === ['2026-12-01', '2027-01-01', '2027-02-01'] && array_sum(array_column($l, 'amount')) == 9000 && $l[0]['state'] === 'upcoming', json_encode($l, JSON_UNESCAPED_UNICODE));
    // يوم أول قسط ← تنبيه "النهارده ميعاد قسط" مرة واحدة
    $m->fixed_time = strtotime('2026-12-01 09:00:00');
    $a = $m->check_installments();
    ok(count($a) === 1 && $m->package_installments($pk)[0]['state'] === 'due', json_encode($a));
    $al = q('SELECT * FROM tbldse_alerts WHERE id = ?', [$a[0]])[0];
    ok($al['alert_key'] === 'installment_due' && strpos($al['message'], 'النهارده ميعاد قسط') !== false && strpos($al['message'], '3,000') !== false, $al['message']);
    ok(!$m->check_installments(), 'مرة واحدة');
    // دفع جزء (1000) ← لسه 2000 فاضلين · بعد أسبوع ← تنبيه عاجل
    $m->fixed_time = strtotime('2026-12-03 09:00:00');
    $m->record_payment($pk, 1000, '2026-12-03');
    $m->fixed_time = strtotime('2026-12-08 09:00:00');
    $l = $m->package_installments($pk);
    ok($l[0]['state'] === 'overdue' && $l[0]['unpaid'] == 2000 && $l[0]['days'] === -7, json_encode($l[0]));
    $a = $m->check_installments();
    ok(count($a) === 1 && q('SELECT priority FROM tbldse_alerts WHERE id = ?', [$a[0]])[0]['priority'] === 'urgent' && strpos(q('SELECT message FROM tbldse_alerts WHERE id = ?', [$a[0]])[0]['message'], 'متأخر 7 يوم') !== false);
    // دفع الباقي ← القسط اتدفع ومفيش تنبيهات
    $m->record_payment($pk, 2000, '2026-12-08');
    ok($m->package_installments($pk)[0]['state'] === 'paid' && $m->package_installments($pk)[1]['state'] === 'upcoming');
    $m->delete_installment($m->package_installments($pk)[2]['id']);
    ok(count($m->package_installments($pk)) === 2);
    $GLOBALS['inst_client'] = $c;
    $db->query("UPDATE tbldse_packages SET status = 'cancelled' WHERE clientid = ?", [$c]);
    $m->fixed_time = $save;
});

test('ليه العملاء بيمشوا: الإلغاء ومش هيجدد بسبب إجباري · "اتعملت بالغلط" مش خسارة · الرجوع بيشيل الحالة · التقرير بالسبب والفلوس وهنعمل إيه', function () use ($m, $db) {
    $save = $m->fixed_time;
    $m->fixed_time = strtotime('2026-11-04 10:00:00');
    $db->query('DELETE FROM tbldse_churn');
    $mk = function ($name, $price) use ($m, $db) { $db->insert('tblclients', ['company' => $name]); $c = $db->insert_id(); return [$c, $m->create_package($c, 'G', $price, '2026-11-01', 30, ['reel' => 4])]; };
    [$a, $pa] = $mk('مشي سعر', 6000);
    [$b, $pb] = $mk('مشي نتيجة', 8000);
    [$c, $pc] = $mk('غلط', 3000);
    [$d, $pd] = $mk('مش هيجدد', 5000);
    throws(function () use ($m, $pa) { $m->cancel_package($pa, '', '', true); }, 'اختار سبب الإلغاء');
    throws(function () use ($m, $pa) { $m->cancel_package($pa, 'other', '', true); }, 'اكتب السبب');
    $m->cancel_package($pa, 'price', 'لقى أرخص', true);
    $m->cancel_package($pb, 'no_results', 'مفيش حجوزات', true);
    $m->cancel_package($pc, 'mistake', '', true);
    ok(count(q('SELECT id FROM tbldse_churn')) === 2, 'الغلط مش خسارة');
    // رجّعها (اتلغت بالغلط) ← الحالة بتتشال
    $m->restore_package($pb);
    ok(count(q('SELECT id FROM tbldse_churn')) === 1);
    $m->cancel_package($pb, 'no_results', 'مفيش حجوزات', true);
    // مش هيجدد: السبب إجباري ومتسجلش مرتين
    throws(function () use ($m, $d) { $m->set_renewal_status($d, 'lost', '', '', true); }, 'اختار ليه مش هيجدد');
    $m->set_renewal_status($d, 'lost', 'هيوقف شهرين', 'pause', true);
    $m->set_renewal_status($d, 'lost', 'هيوقف شهرين', 'pause', true);
    ok(count(q("SELECT id FROM tbldse_churn WHERE kind = 'not_renewed'")) === 1);
    $m->set_renewal_status($d, 'later'); // الحالة اتغيرت ← مبيمسحش التاريخ
    $r = $m->churn_report();
    ok($r['total'] === 3 && $r['value'] == 19000 && $r['by'][0]['reason'] === 'no_results' && $r['by'][0]['value'] == 8000 && strpos($r['by'][0]['fix'], 'تقرير') !== false, json_encode($r['by'], JSON_UNESCAPED_UNICODE));
    ok($r['recent'][0]['company'] !== '' && in_array('لقى أرخص', array_column($r['recent'], 'note'), true));
    $GLOBALS['churn'] = $r;
    $db->query("UPDATE tbldse_packages SET status = 'cancelled' WHERE clientid IN (?, ?, ?, ?)", [$a, $b, $c, $d]);
    $m->fixed_time = $save;
});
echo "\nالتنبيهات:\n";
test('العميل بقاله فترة مابيصوّرش → تنبيه مرة واحدة، urgent لو مفيش نشر', function () use ($m, $client, $db) {
    ok(count($m->check_inactive_clients()) === 0, 'لسه بادئ');
    $m->fixed_time = strtotime('2026-11-27 10:00:00');
    $new = $m->check_inactive_clients();
    $mine = array_values(array_filter($new, function ($id) use ($client) { return q('SELECT clientid FROM tbldse_alerts WHERE id = ?', [$id])[0]['clientid'] == $client; }));
    ok(count($mine) === 1, count($mine));
    $a = q('SELECT * FROM tbldse_alerts WHERE id = ?', [$mine[0]])[0];
    ok($a['priority'] === 'urgent' && strpos($a['message'], 'بقاله 22 يوم') !== false && strpos($a['message'], 'المحتوى خلص') !== false, $a['message']);
    ok(count($m->check_inactive_clients()) === 0, 'مرة واحدة');
    throws(function () use ($m, $a) { $m->resolve_alert($a['id'], ''); }, 'حصل إيه');
    $m->resolve_alert($a['id'], 'كلمته وحجز');
    ok(count(array_filter($m->alerts(true), function ($x) { return $x['alert_key'] === 'client_inactive' && $x['clientid'] == $GLOBALS['client']; })) === 0, 'اتقفل');
});
test('الباقة بتخلص لوحدها بعد مدتها — ولو فيها رصيد بعد 15 يوم سماح', function () use ($m, $pkg) {
    $m->fixed_time = strtotime('2026-12-01 10:00:00');
    $m->sync_all_packages();
    ok($m->package($pkg)['status'] === 'active', 'فيها رصيد ← سماح');
    $m->fixed_time = strtotime('2026-12-16 10:00:00');
    $m->sync_all_packages();
    ok($m->package($pkg)['status'] === 'expired');
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
});

echo "\nالصفحات (render):\n";
define('DSE_STUDIO_MODULE_NAME', 'dse_studio');
function init_head() {} function init_tail() {}
function _l($k) { return $k; }
function admin_url($p = '') { return '/admin/' . $p; }
function form_open($a, $attrs = []) { return '<form action="' . $a . '">'; }
function form_close() { return '</form>'; }
function staff_can($c, $f) { return true; }
function is_admin() { return empty($GLOBALS["NOT_ADMIN"]); }
function html_escape($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function &get_instance() { global $CIStub; return $CIStub; }
$CIStub = new class { public $dse_studio_model; public $load; public $db; };
$CIStub->db = $db;
$CIStub->dse_studio_model = $m;
$CIStub->load = new class { public function model($x) {} };
function render($view, $vars) {
    extract($vars);
    ob_start();
    include __DIR__ . '/../modules/dse_studio/views/' . $view . '.php';
    $html = ob_get_clean();
    ok(strlen($html) > 200, $view . ' فاضي');
    return $html;
}
set_error_handler(function ($no, $str, $file, $line) { throw new ErrorException($str . ' in ' . basename($file) . ':' . $line); });
test('كل الصفحات بتترسم من غير أخطاء', function () use ($m, $client, $db) {
    $sum = $m->client_summary($client);
    $balances = [];
    $pi = $pe = $pp = $pb = [];
    foreach ($sum['packages'] as $p) { $balances[$p['id']] = $m->balance($p['id']); $pi[$p['id']] = $m->package_invoices($p['id']); $pe[$p['id']] = $m->package_events($p['id']); $pp[$p['id']] = $m->package_paid_amount($p); $pb[$p['id']] = $m->package_has_activity($p['id']); }
    render('client', $sum + ['studios' => $m->studios(), 'staff' => [['staffid' => 7, 'firstname' => 'أندرو', 'lastname' => 'إسحاق']],
        'sessions' => $m->client_sessions($client), 'scripts' => $m->client_scripts($client), 'posts' => $m->client_posts($client),
        'outbox' => $m->outbox(20, $client), 'invoices' => [['id' => 1, 'prefix' => 'INV-', 'number' => 5, 'total' => 15000, 'status' => 2, 'date' => '2026-11-01']],
        'balances' => $balances, 'pkg_invoices' => $pi, 'pkg_events' => $pe, 'pkg_paid' => $pp, 'pkg_busy' => $pb, 'free_invoices' => []]);
    // جلسة محجوزة: فورم الاعتذار / تغيير الميعاد بالعدد والخصم
    $bk = $m->book_session($client, $m->studios()[0]['id'], '2026-11-02 21:00', 'reel', 1);
    $hb = render('client', $sum + ['studios' => $m->studios(), 'staff' => [], 'sessions' => $m->client_sessions($client), 'scripts' => [], 'posts' => [], 'outbox' => [],
        'invoices' => [], 'balances' => $balances, 'pkg_invoices' => $pi, 'pkg_events' => $pe, 'pkg_paid' => $pp, 'pkg_busy' => $pb, 'free_invoices' => []]);
    ok(strpos($hb, 'اعتذر / غيّر الميعاد') !== false && strpos($hb, 'name="deduct"') !== false && strpos($hb, 'اعتذار متأخر') !== false, 'فورم التأجيل');
    $m->cancel_session($bk);
    $db->query('DELETE FROM tbldse_usage WHERE session_id = ?', [$bk]);
    // صفحة عميل اترقّى
    $up = q("SELECT clientid FROM tbldse_packages WHERE name = 'Basic'")[0]['clientid'];
    $db->query("UPDATE tbldse_packages SET status = 'active' WHERE name = 'Basic'");
    $m->fixed_time = strtotime('2026-11-10 10:00:00');
    $sum = $m->client_summary($up);
    $pi = $pe = $pp = $pb = $balances = [];
    foreach ($sum['packages'] as $p) { $balances[$p['id']] = $m->balance($p['id']); $pi[$p['id']] = $m->package_invoices($p['id']); $pe[$p['id']] = $m->package_events($p['id']); $pp[$p['id']] = $m->package_paid_amount($p); $pb[$p['id']] = $m->package_has_activity($p['id']); }
    $html = render('client', $sum + ['studios' => $m->studios(), 'staff' => [], 'sessions' => $m->client_sessions($up), 'scripts' => [], 'posts' => [],
        'outbox' => [], 'invoices' => [], 'balances' => $balances, 'pkg_invoices' => $pi, 'pkg_events' => $pe, 'pkg_paid' => $pp, 'pkg_busy' => $pb, 'free_invoices' => [], 'pay_modes' => $m->payment_modes(), 'pkg_payments' => array_map(function ($p) use ($m) { return $m->package_payments($p['id']); }, array_column($sum['packages'], null, 'id'))]);
    file_put_contents(sys_get_temp_dir() . '/dse_client.html', $html);
    ok(strpos($html, 'سجّل الدفعة') !== false && strpos($html, 'جدّد الاشتراك') !== false && strpos($html, 'مدّ فترة السماح') !== false, 'زرار الدفعة والتجديد ومدّ السماح');
    ok(strpos($html, '<select name="historic"') !== false && strpos($html, 'type="checkbox" name="historic"') === false, 'نوع الباقة select مش checkbox (CSS بتاع Perfex بيخفي الـ checkbox)');
    ok(strpos($html, 'اربط فاتورة عملتها') !== false && strpos($html, 'ترقية / تعديل الباقة') !== false && strpos($html, 'احفظ الترقية') !== false, 'الزراير على الباقة الشغالة');
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
    ok(strpos($html, 'ترقية') !== false && strpos($html, 'ريلز 8←20') !== false && strpos($html, 'فرق الترقية') !== false, 'تاريخ الترقية');
    $rw = $m->content_runway();
    $bd = $m->client_board($rw);
    $ix = render('index', ['runway' => $rw, 'clients' => [['userid' => 1, 'company' => 'x']], 'packages' => $m->clients_with_packages(),
        'today' => $m->sessions_between('2026-11-01', '2026-12-01'), 'alerts' => 2, 'board' => $bd]);
    file_put_contents(sys_get_temp_dir() . '/dse_index.html', $ix);
    // لوحة العملاء: كل عميل مرة واحدة · 3 خانات · كروت بتفلتر · الأخطر فوق
    $ids = array_column($bd['rows'], 'clientid');
    ok(count($ids) === count(array_unique($ids)) && count($ids) > 0, 'مفيش عميل متكرر');
    foreach ($bd['rows'] as $r) { foreach (['content', 'money', 'renewal'] as $kk) { ok(isset($r[$kk]['level'], $r[$kk]['text']) && in_array($r[$kk]['level'], ['red', 'yellow', 'ok', 'none'], true), json_encode($r, JSON_UNESCAPED_UNICODE)); } }
    for ($i = 1; $i < count($bd['rows']); $i++) { ok($bd['rows'][$i - 1]['score'] >= $bd['rows'][$i]['score'], 'الترتيب'); }
    ok(array_sum(array_map(function ($r) { return $r['all_ok'] ? 1 : 0; }, $bd['rows'])) === $bd['counts']['ok']);
    ok(strpos($ix, 'محتاج تصوير') !== false && strpos($ix, 'عليه فلوس') !== false && strpos($ix, 'محتاج يجدد') !== false && strpos($ix, 'data-f="content"') !== false && substr_count($ix, 'data-content=') === count($bd['rows']), 'الكروت والقايمة');
    ok(strpos($ix, 'التفاصيل الكاملة') !== false, 'الجداول القديمة تحت التفاصيل');
    ok(strpos($ix, 'مين محتاج ييجي يصوّر') !== false && (strpos($ix, '<td><b>') !== false || strpos($ix, 'مفيش عملاء بباقة ريلز') !== false) && strpos($ix, 'B-roll') !== false || strpos($ix, 'مفيش عملاء بباقة ريلز') !== false, 'جدول التصوير');
    $cal = render('calendar', ['start' => '2026-10-31', 'studio' => 0, 'cancelled' => true, 'studios' => $m->studios(),
        'sessions' => $m->sessions_between('2026-10-31', '2026-11-07')]);
    file_put_contents(sys_get_temp_dir() . '/dse_calendar.html', $cal);
    ok(strpos($cal, 'مطعم الشيف') !== false && strpos($cal, '📷 أندرو إسحاق') !== false, 'الاسم والمصور');
    ok(count($m->sessions_between('2026-10-31', '2026-11-30', null, 999)) === 0, 'فلتر الاستوديو');
    ok(count($m->sessions_between('2026-10-31', '2026-11-30', null, null, false)) < count($m->sessions_between('2026-10-31', '2026-11-30')), 'من غير الملغية');
    render('alerts', ['all' => true, 'alerts' => $m->alerts(false)]);
    $db->insert('tblclients', ['company' => 'عيادة د. سامي']); $rc = $db->insert_id();
    $m->create_package($rc, 'Growth', 6000, '2026-08-01', 30, ['reel' => 6], null, null, true);
    $m->save_client_wa($rc, ['wa_group_jid' => '120363000000000077@g.us']);
    $m->send_manual($rc, 'renewal_request');
    $hp = q('SELECT id FROM tbldse_packages WHERE clientid = ?', [$rc])[0]['id'];
    $m->record_payment($hp, 2500, '2026-08-02', null, 'قسط قديم');
    $m->extend_grace($hp, 28, '', ['reel' => 1]); // حدث "مدّ السماح" من غير old_items (كان بيطلع json_decode deprecated في PHP 8.1+)
    $hs = $m->client_summary($rc);
    $one = function ($f) use ($hs) { $o = []; foreach ($hs['packages'] as $p) { $o[$p['id']] = $f($p); } return $o; };
    $hh = render('client', $hs + ['studios' => $m->studios(), 'staff' => [], 'sessions' => [], 'scripts' => [], 'posts' => [], 'outbox' => [], 'invoices' => [['id' => 99, 'prefix' => 'INV-', 'number' => 9, 'total' => 1000, 'status' => 2, 'date' => '2026-08-20']],
        'balances' => $one(function ($p) use ($m) { return $m->balance($p['id']); }), 'pkg_invoices' => $one(function ($p) use ($m) { return $m->package_invoices($p['id']); }),
        'pkg_events' => $one(function ($p) use ($m) { return $m->package_events($p['id']); }), 'pkg_paid' => $one(function ($p) use ($m) { return $m->package_paid_amount($p); }),
        'pkg_busy' => $one(function ($p) use ($m) { return $m->package_has_activity($p['id']); }), 'pkg_payments' => $one(function ($p) use ($m) { return $m->package_payments($p['id']); }),
        'free_invoices' => [['id' => 99, 'prefix' => 'INV-', 'number' => 9, 'total' => 1000, 'status' => 2]], 'pay_modes' => $m->payment_modes(), 'data_counts' => $m->client_data_counts($rc),
        'slots' => [0 => 'reel', 2 => 'design', 4 => 'podcast'], 'runways' => [['type' => 'reel', 'type_name' => 'ريلز', 'unit' => 'ريل', 'ready' => 1, 'filmed' => 2, 'published' => 1, 'runout' => '2026-11-05', 'days_left' => 7, 'from_schedule' => true, 'last_film' => '2026-10-27 12:00:00', 'days_since_film' => 2, 'next_session' => null, 'upcoming' => [['day' => '2026-11-01', 'type' => 'reel'], ['day' => '2026-11-05', 'type' => 'podcast']]]]]);
    ok(strpos($hh, 'مواعيد التنزيل ومخزون المحتوى') !== false && strpos($hh, 'بيخلص الخميس 05/11') !== false && substr_count($hh, 'name="days[') === 7 && strpos($hh, '<option value="design" selected>') !== false && strpos($hh, '<option value="podcast" selected>') !== false && strpos($hh, '🎙 بودكاست الخميس') !== false && strpos($hh, 'value="trainer_hours">فيديو يوتيوب (بالعرض) (ساعة)') !== false && strpos($hh, 'name="items[podcast]"') !== false, 'مواعيد التنزيل في البروفايل');
    file_put_contents(sys_get_temp_dir() . '/dse_client_historic.html', $hh);
    ok(strpos($hh, 'حط ميعاد قسط') !== false, 'الباقة القديمة اللي عليها باقي: ينفع نحط ميعاد تحصيل');
    ok(strpos($hh, 'مدفوع <b>2,500') !== false && strpos($hh, 'سجّل دفعة') !== false && strpos($hh, 'اربط فاتورة عملتها في Perfex') !== false && strpos($hh, 'قسط قديم') !== false && strpos($hh, 'name="left[reel]"') !== false && strpos($hh, '<option value="4">4 أسابيع') !== false && strpos($hh, 'امسح العميل من الاستوديو') !== false && strpos($hh, '⏳ مدّ السماح') !== false && strpos($hh, ': · ') === false, 'القديمة: دفعات وفواتير ومدّ السماح');
    $pg = render('pick_group', ['client' => $GLOBALS['pick'][0], 'groups' => $GLOBALS['pick'][1]]);
    ok(strpos($pg, 'مربوط بالعميل ده') !== false && strpos($pg, 'مربوط بـ جروب قديم') !== false, 'صفحة اختيار الجروب');
    $fmv = render('finance_month', ['f' => $GLOBALS['fm']]);
    file_put_contents(sys_get_temp_dir() . '/dse_finance_month.html', $fmv);
    ok(strpos($fmv, 'الإيرادات جاية منين') !== false && strpos($fmv, '🥇') !== false && strpos($fmv, 'ويب سايت') !== false && strpos($fmv, 'صرفنا في إيه') !== false && strpos($fmv, 'مرتبات مايو') !== false && strpos($fmv, '▲ 20%') !== false, 'تفاصيل الشهر');
    $fv = render('finance', ['f' => $GLOBALS['fin']]);
    file_put_contents(sys_get_temp_dir() . '/dse_finance.html', $fv);
    ok(strpos($fv, 'اللوحة المالية') !== false && strpos($fv, '10,000') !== false && strpos($fv, 'هامش 71%') !== false && strpos($fv, 'بتكسب') !== false && strpos($fv, 'جدد 1 من 2') !== false && strpos($fv, 'إيجار') !== false, 'اللوحة المالية');
    [$sc, $sp] = $GLOBALS['svc_pkg'];
    $ss = $m->client_summary($sc);
    $sone = function ($f) use ($ss) { $o = []; foreach ($ss['packages'] as $p) { $o[$p['id']] = $f($p); } return $o; };
    $sh = render('client', $ss + ['studios' => $m->studios(), 'staff' => [], 'sessions' => [], 'scripts' => [], 'posts' => [], 'outbox' => [], 'invoices' => [],
        'balances' => $sone(function ($p) use ($m) { return $m->balance($p['id']); }), 'pkg_invoices' => $sone(function ($p) use ($m) { return $m->package_invoices($p['id']); }),
        'pkg_events' => $sone(function ($p) use ($m) { return $m->package_events($p['id']); }), 'pkg_paid' => $sone(function ($p) use ($m) { return $m->package_paid_amount($p); }),
        'pkg_busy' => $sone(function ($p) use ($m) { return $m->package_has_activity($p['id']); }), 'pkg_payments' => $sone(function ($p) use ($m) { return $m->package_payments($p['id']); }),
        'pkg_services' => $sone(function ($p) use ($m) { return $m->package_services($p['id']); }),
        'pkg_installments' => $sone(function ($p) use ($m) { return $m->package_installments($p['id']); }),
        'free_invoices' => [], 'pay_modes' => $m->payment_modes(), 'data_counts' => $m->client_data_counts($sc), 'slots' => [], 'runways' => []]);
    file_put_contents(sys_get_temp_dir() . '/dse_client_services.html', $sh);
    ok(strpos($sh, 'حط ميعاد قسط') !== false && strpos($sh, 'أقساط شهرية') !== false && strpos($sh, 'name="publish_at"') !== false, 'الأقساط وميعاد النزول في صفحة العميل');
    ok(strpos($sh, 'ميزانية 10,000') !== false && strpos($sh, 'أتعاب 2,500') !== false && strpos($sh, 'فيسبوك + إنستجرام') !== false && strpos($sh, 'ضيف خدمة (إعلانات ممولة') !== false && strpos($sh, 'name="svc[ads][ad_budget]"') !== false && strpos($sh, '➕ خدمة') !== false, 'الخدمات في صفحة العميل');
    [$mc, $mcl, $mp] = $GLOBALS['media'];
    $mi = $m->content_items($mp['id']);
    $mv = render('media', ['month' => '2026-11', 'rows' => $m->content_overview('2026-11')]);
    $mpv = render('media_plan', ['client' => $mcl, 'month' => '2026-11', 'plan' => $mp, 'items' => $mi, 'summary' => $m->content_summary($mp, $mi), 'slots' => $m->publish_slots($mc), 'clients' => $m->content_overview('2026-11'), 'open' => (int) $mi[0]['id']]);
    file_put_contents(sys_get_temp_dir() . '/dse_media_plan.html', $mpv);
    [$vc2, $vp2] = $GLOBALS['viral'];
    $vcl = $m->client($vc2); $vi = $m->content_items($vp2['id']);
    $lp = render('media_plan', ['client' => $vcl, 'month' => '2026-11', 'plan' => $vp2, 'items' => $vi, 'summary' => $m->content_summary($vp2, $vi), 'slots' => [], 'clients' => [], 'open' => 0,
        'library' => $m->content_library('dentist')]);
    ok(strpos($lp, 'مواضيع عملت viral لنفس التخصص (دكتور أسنان) · 1') !== false && strpos($lp, 'خده للشهر ده') !== false && strpos($lp, 'name="viral"') !== false, 'اقتراحات الـ viral في الكالندر');
    ok(strpos($mpv, '🔥 Viral · 250,000') !== false, 'علامة الـ viral');
    $lv = render('library', ['specialty' => 'dentist', 'type' => '', 'q' => '', 'rows' => $m->content_library('dentist'), 'counts' => $m->library_counts()]);
    file_put_contents(sys_get_temp_dir() . '/dse_library.html', $lv);
    ok(strpos($lv, 'دكتور أسنان (1)') !== false && strpos($lv, 'دكتور نسا وتوليد (0)') !== false && strpos($lv, 'مستشفى (0)') !== false && strpos($lv, '250,000 مشاهدة') !== false && strpos($lv, 'انسخ السكربت') !== false, 'صفحة المكتبة');
    file_put_contents(sys_get_temp_dir() . '/dse_media.html', $mv);
    ok(strpos($mv, 'عيادة د. منى') !== false && strpos($mv, 'افتح الكالندر') !== false, 'صفحة الميديا');
    ok(strpos($mpv, 'هدف الشهر') !== false && strpos($mpv, 'وصلنا 80%') !== false && strpos($mpv, 'مانوال السكربت') !== false && strpos($mpv, '3 غلطات في تنضيف السنان') !== false && strpos($mpv, 'املا الشهر من مواعيد التنزيل') !== false && substr_count($mpv, 'class="panel_s dse-item"') === 13 && strpos($mpv, 'action="/admin/dse_studio/media_plan/' . $mc . '?month=2026-11"') !== false, 'كالندر العميل');
    $cv = render('renewals', ['rows' => [], 'status' => 'churn', 'churn' => $GLOBALS['churn']]);
    ok(strpos($cv, 'ليه العملاء بيمشوا') !== false && strpos($cv, 'هنعمل إيه') !== false && strpos($cv, 'لقى أرخص') !== false && strpos($cv, '🔺') !== false, 'تقرير ليه بيمشوا');
    $rn = render('renewals', ['rows' => $m->renewals(''), 'status' => '', 'churn' => null]);
    ok(strpos($rn, 'عيادة د. سامي') !== false && strpos($rn, 'ابعت طلب التجديد') !== false && strpos($rn, 'آخر طلب') !== false && strpos($rn, 'قديمة') !== false, 'صف التجديد');
    file_put_contents(sys_get_temp_dir() . '/dse_renewals.html', $rn);
    render('outbox', ['outbox' => $m->outbox(), 'enabled' => false]);
    $ob = array_map(function ($o) use ($m) { $o['reason'] = $m->queue_reason($o); return $o; }, $m->outbox());
    $ov = render('outbox', ['outbox' => array_merge($ob, [['clientid' => 1, 'company' => 'x', 'body' => 'y', 'status' => 'queued', 'manual' => 0, 'error' => null, 'created_at' => '2026-11-02 10:00:00', 'id' => 0, 'reason' => 'جروب العميل لسه مااتربطش']]),
        'enabled' => true, 'health' => ['down' => true, 'since' => '2026-11-02 09:00:00', 'error' => 'حالة الرقم في Evolution: close', 'gap' => 30, 'queued' => 3, 'state' => 'close']]);
    ok(strpos($ov, 'واتساب السيستم مش بيبعت') !== false && strpos($ov, '⏳ جروب العميل لسه مااتربطش') !== false, 'صفحة الرسايل بتقول ليه مستنية');
    $pub = render('publishing', ['clients' => $m->clients_for_publishing(), 'recent' => $m->recent_posts(), 'selected' => 1, 'due' => [['clientid' => 1, 'company' => 'مطعم الشيف', 'type' => 'reel', 'done' => false], ['clientid' => 2, 'company' => 'x', 'type' => 'design', 'done' => true]]]);
    ok(strpos($pub, 'name="publish_at"') !== false && strpos($pub, 'هينزل الخميس') !== false, 'ميعاد النزول في صفحة النشر');
    ok(strpos($pub, 'لازم ينزل النهارده') !== false && strpos($pub, '⏳ لسه') !== false && strpos($pub, '✅ نزل') !== false, 'مواعيد النهارده');
    ok(strpos($pub, 'وصل الجروب') !== false || strpos($pub, 'مستني') !== false, 'حالة الرسالة');
    ok(strpos($pub, '⚠️ مفيش جروب') !== false, 'العملاء من غير جروب متعلّمين');
    render('settings', ['studios' => $m->studios(false), 'staff' => [['staffid' => 1, 'firstname' => 'Ibrahim']], 'state' => 'open']);
    $client = (object) ['userid' => 1];
    render('customer_tab', ['client' => $client]);
});
restore_error_handler();

echo "\nتحديث النسخة:\n";
test('لو Perfex ماشغّلش الـ migration: الجداول الناقصة بتتعمل لوحدها والفواتير القديمة بتتنقل', function () use ($m, $db) {
    global $OPTIONS;
    // نسخة 1.0.0: الفاتورة كانت على الباقة نفسها
    $db->insert('tblinvoices', ['clientid' => 1, 'total' => 1000, 'status' => 2]);
    $old_inv = $db->insert_id();
    $db->query('UPDATE tbldse_packages SET invoice_id = ? WHERE id = (SELECT MIN(id) FROM tbldse_packages)', [$old_inv]);
    $db->pdo->exec('DROP TABLE tbldse_package_invoices');
    $db->pdo->exec('DROP TABLE tbldse_package_events');
    unset($OPTIONS['dse_schema_version']);
    dse_studio_ensure_schema();
    ok($db->table_exists('tbldse_package_invoices') && $db->table_exists('tbldse_package_events'), 'اتعملت');
    ok($OPTIONS['dse_schema_version'] === DSE_STUDIO_SCHEMA_VERSION);
    dse_studio_ensure_schema(); // مرة تانية مبتعملش حاجة
    ok(count(q('SELECT id FROM tbldse_package_invoices WHERE invoice_id = ?', [$old_inv])) === 1, 'الفاتورة القديمة اتنقلت');
    ok(count(q('SELECT id FROM tbldse_package_invoices')) === 1, 'مفيش تكرار');
});


echo "\nرسايل الواتساب (تتعدّل):\n";
test('النص الأصلي زي ما كان · التعديل بيمشي على الرسايل الجاية · السطر اللي متغيراته فاضية بيتشال · رجوع للأصلي · متغير غلط بيترفض', function () use ($m) {
    $p = ['start' => '2026-11-03 17:00:00', 'qty' => 3, 'type' => 'reel', 'studio' => '', 'outfits' => 0];
    ok(dse_wa_text('session_booked', $p) === "تم حجز ميعاد التصوير ✅\n📅 " . dse_day('2026-11-03 17:00:00') . ' الساعة ' . dse_time('2026-11-03 17:00:00') . "\n🎬 3 ريل", dse_wa_text('session_booked', $p));
    update_option('dse_wa_tpl_session_booked', "يا {client_name} 👋\n{headline}\nيوم {date} الساعة {time}\nفي {studio}\nهات معاك: {outfits}");
    $t = dse_wa_text('session_booked', $p + ['client_name' => 'مطعم الشيف']);
    ok($t === "يا مطعم الشيف 👋\nتم حجز ميعاد التصوير\nيوم " . dse_day('2026-11-03 17:00:00') . ' الساعة ' . dse_time('2026-11-03 17:00:00'), $t);
    try { dse_wa_validate('session_booked', 'الساعة {وقت}'); ok(false); } catch (Exception $e) { ok(strpos($e->getMessage(), 'متغير مش معروف: {وقت}') === 0, $e->getMessage()); }
    try { dse_wa_validate('session_booked', '  '); ok(false); } catch (Exception $e) { ok(strpos($e->getMessage(), 'فاضية') !== false); }
    ok(dse_wa_validate('published', '{headline} {post_url} {balance}') === true);
    update_option('dse_wa_tpl_session_booked', '');
    ok(strpos(dse_wa_text('session_booked', $p), 'تم حجز ميعاد التصوير ✅') === 0, 'رجع للأصلي');
    // الصفحة
    $list = [];
    foreach (dse_wa_defaults() as $k => $def) {
        $list[$k] = ['label' => dse_wa_labels()[$k], 'auto' => !isset(dse_manual_keys()[$k]), 'body' => dse_wa_template($k), 'default' => $def, 'edited' => false, 'vars' => dse_wa_vars($k), 'preview' => dse_wa_text($k, dse_wa_sample($k))];
    }
    set_error_handler(function ($no, $str, $file, $line) { throw new ErrorException($str . ' in ' . basename($file) . ':' . $line); });
    $h = render('messages', ['list' => $list]);
    restore_error_handler();
    file_put_contents(sys_get_temp_dir() . '/dse_messages.html', $h);
    ok(substr_count($h, '<textarea name="body"') === 13 && strpos($h, 'تم حجز') !== false && strpos($h, 'DSE_SAMPLE') !== false && strpos($h, '{client_name}') !== false);
});

echo "\nصحة الواتساب:\n";
test('الرقم خرج: تنبيه urgent للأدمن مرة واحدة + الرسايل مبتتبعتش ومبتفشلش', function () use ($m, $client, $db, &$sent) {
    update_option('dse_wa_enabled', '1');
    $db->query("UPDATE tbldse_wa_outbox SET status = 'sent' WHERE status IN ('queued','failed')");
    $m->fixed_time = strtotime('2026-11-03 09:00:00');
    ok($m->wa_health_check(true) === [] && $m->wa_health() === null, 'متصل: مفيش حاجة');
    $GLOBALS['evo_state'] = 'close';
    $a = $m->wa_health_check(true);
    ok(count($a) === 1, 'تنبيه');
    $al = q('SELECT * FROM tbldse_alerts WHERE id = ?', [$a[0]])[0];
    ok($al['alert_key'] === 'wa_down' && $al['priority'] === 'urgent' && $al['clientid'] === null && strpos($al['message'], 'Scan') !== false, json_encode($al, JSON_UNESCAPED_UNICODE));
    ok($m->wa_health_check(true) === [], 'مفيش تكرار');
    $n = count($sent);
    for ($i = 0; $i < 3; $i++) { $m->queue_wa($client, 'published', 'down:' . $i, ['post_url' => 'https://x/d' . $i, 'type' => 'reel']); }
    $r = $m->process_outbox(10);
    ok(count($sent) === $n && $r['sent'] === 0 && count(q("SELECT id FROM tbldse_wa_outbox WHERE status = 'queued'")) === 3, json_encode($r));
    ok($m->wa_health()['down'] === true);
    // بعد 6 ساعات تذكير
    $m->fixed_time = strtotime('2026-11-03 15:05:00');
    ok(count($m->wa_health_check(true)) === 1, 'تذكير بعد 6 ساعات');
    // Evolution نفسه مش بيرد
    ok(strpos($m->queue_reason(q("SELECT * FROM tbldse_wa_outbox WHERE status = 'queued' LIMIT 1")[0]), 'واقف') !== false);
    $GLOBALS['evo_state'] = 'down';
    $m->wa_health_check(true);
    ok(get_option('dse_wa_down_state') === 'close', 'غلطة واحدة عابرة مبتغيّرش الحالة');
    $m->wa_health_check(true);
    ok(strpos(get_option('dse_wa_last_error'), 'Evolution مش بيرد') === 0, get_option('dse_wa_last_error'));
});
test('رجع: تنبيه "رجع" + المتراكم بيتبعت رسالة واحدة كل نص ساعة', function () use ($m, $db, &$sent) {
    $GLOBALS['evo_state'] = 'open';
    $m->fixed_time = strtotime('2026-11-03 16:00:00');
    $a = $m->wa_health_check(true);
    $al = q('SELECT * FROM tbldse_alerts WHERE id = ?', [$a[0]])[0];
    ok($al['alert_key'] === 'wa_up' && strpos($al['message'], 'كل 30 دقيقة') !== false, $al['message']);
    ok(count(q("SELECT id FROM tbldse_alerts WHERE alert_key = 'wa_down' AND handled_at IS NULL")) === 0, 'تنبيهات الوقعة اتقفلت');
    $n = count($sent);
    $r = $m->process_outbox(10);
    ok($r['sent'] === 1 && count($sent) === $n + 1, json_encode($r));
    $m->fixed_time += 10 * 60;
    ok($m->process_outbox(10)['sent'] === 0, 'لسه مفاتش نص ساعة');
    ok(strpos($m->queue_reason(q("SELECT * FROM tbldse_wa_outbox WHERE status = 'queued' LIMIT 1")[0]), 'واحدة كل 30') !== false);
    // بوست جديد نزل دلوقتي: رسالته بتتبعت على طول ومبتستناش ورا المتراكم
    $nid = $m->queue_wa(1, 'welcome', 'fresh-after-up', ['client_name' => 'جديد'], true);
    $r = $m->process_outbox(10);
    ok($r['sent'] === 1 && q('SELECT status FROM tbldse_wa_outbox WHERE id = ?', [$nid])[0]['status'] === 'sent', json_encode($r));
    // رسالة مستنية جروب لسه مااتربطش مبتعلّقش الإرسال بالراحة للأبد
    $GLOBALS['dbx']->query("INSERT INTO tbldse_wa_outbox (clientid, msg_key, dedupe_key, destination, body, status, created_at) VALUES (1, 'x', 'pend-old', 'pending', 'x', 'queued', '2026-11-01 00:00:00')");
    $m->fixed_time += 21 * 60;
    ok($m->process_outbox(10)['sent'] === 0, 'نص الساعة بتتحسب من آخر رسالة اتبعتت (حتى الجديدة)');
    $m->fixed_time += 10 * 60;
    ok($m->process_outbox(10)['sent'] === 1, 'بعد نص ساعة');
    ok($m->wa_health()['down'] === false && $m->wa_health()['queued'] === 2, 'واحدة متراكمة + واحدة مستنية ربط الجروب');
    $m->fixed_time += 31 * 60;
    $m->process_outbox(10);
    ok(get_option('dse_wa_paced_before') === '', 'الرسالة اللي مستنية ربط الجروب مبتعلّقش الإرسال بالراحة');
    $GLOBALS['dbx']->query("DELETE FROM tbldse_wa_outbox WHERE dedupe_key = 'pend-old'");
    ok($m->wa_health() === null);
});
test('الرقم متصل بس آخر 3 رسايل فشلت = وقعة · ولما رسالة تتبعت يرجع', function () use ($m, $client, $db) {
    $m->fixed_time += 3600;
    for ($i = 0; $i < 3; $i++) { $m->queue_wa($client, 'welcome', 'ff:' . $i, ['client_name' => 'FAIL ' . $i], true); }
    $m->process_outbox(10);
    ok(count(q("SELECT id FROM tbldse_wa_outbox WHERE status = 'failed' AND dedupe_key LIKE 'ff:%'")) === 3);
    $a = $m->wa_health_check(true);
    ok(count($a) === 1 && get_option('dse_wa_down_state') === 'failing' && strpos(get_option('dse_wa_last_error'), 'آخر 3 رسايل فشلت') !== false, get_option('dse_wa_last_error'));
    $db->query("UPDATE tbldse_wa_outbox SET body = 'تمام' WHERE dedupe_key LIKE 'ff:%'");
    $m->fixed_time += 31 * 60;
    $m->queue_wa($client, 'welcome', 'ff:ok', ['client_name' => 'تمام'], true);
    ok($m->process_outbox(10)['sent'] === 1, 'بنجرب رسالة واحدة');
    $a = $m->wa_health_check(true);
    ok(q('SELECT alert_key FROM tbldse_alerts WHERE id = ?', [$a[0]])[0]['alert_key'] === 'wa_up');
    ok(count(q("SELECT id FROM tbldse_wa_outbox WHERE status = 'queued' AND dedupe_key LIKE 'ff:%'")) === 3, 'اللي فشلوا رجعوا للطابور');
    $db->query("UPDATE tbldse_wa_outbox SET status = 'sent' WHERE status = 'queued'");
    update_option('dse_wa_paced_before', '');
    update_option('dse_wa_enabled', '0');
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
});

test('السيرفر بنسخة قديمة من الداتابيز (من غير renewal_status / historic) والـ version متسجلة: صفحة التجديد بتضيف الأعمدة لوحدها بدل ما تقع', function () use ($m, $db) {
    $db->pdo->exec('ALTER TABLE tbldse_clients RENAME TO tbldse_clients_bak');
    $db->pdo->exec('CREATE TABLE tbldse_clients (clientid INTEGER PRIMARY KEY, wa_phone TEXT, wa_group_jid TEXT, wa_group_link TEXT, updated_at TEXT)');
    $db->pdo->exec('INSERT INTO tbldse_clients (clientid, wa_phone, wa_group_jid, wa_group_link, updated_at) SELECT clientid, wa_phone, wa_group_jid, wa_group_link, updated_at FROM tbldse_clients_bak');
    ok(!$db->field_exists('renewal_status', 'tbldse_clients'));
    update_option('dse_schema_version', DSE_STUDIO_SCHEMA_VERSION); // ensure_schema مش هيعمل حاجة
    dse_studio_ensure_schema();
    Dse_studio_model::$renewal_cols_checked = false; // طلب جديد
    $rows = $m->renewals('');
    ok($db->field_exists('renewal_status', 'tbldse_clients') && $db->field_exists('renewal_updated_at', 'tbldse_clients') && is_array($rows), 'اتضافت');
    $miss = dse_studio_add_missing_columns(); ok($miss === [], json_encode($miss));
});

echo "\nKPI الموظفين:\n";
require_once __DIR__ . '/../modules/dse_kpi/helpers/dse_kpi_setup.php';
require_once __DIR__ . '/../modules/dse_kpi/helpers/dse_kpi_helper.php';
require_once __DIR__ . '/../modules/dse_kpi/models/Dse_kpi_model.php';
require_once __DIR__ . '/../modules/dse_studio/models/Dse_ratings_model.php';
foreach (dse_kpi_schema() as $t => $def) { foreach (dse_kpi_create_sql($t, $def, 'tbl', 'sqlite') as $sql) { $db->pdo->exec(str_replace('`', '"', $sql)); } }
foreach (dse_kpi_default_options() as $ok => $ov) { add_option($ok, $ov); }
update_option('dse_kpi_month_start_day', '1'); // اختبارات المؤشرات على الشهر العادي — شهر المرتبات (26 لـ 25) ليه اختبار لوحده
function renderk($view, $vars) {
    extract($vars);
    ob_start();
    include __DIR__ . '/../modules/dse_kpi/views/' . $view . '.php';
    $html = ob_get_clean();
    ok(strlen($html) > 200, $view . ' فاضي');
    return $html;
}
if (!function_exists('site_url')) { function site_url($p = '') { return 'https://crm.test/' . $p; } }
$db->pdo->exec('CREATE TABLE tbltasks (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, description TEXT, priority INT, dateadded TEXT, startdate TEXT, duedate TEXT, datefinished TEXT, status INT, addedfrom INT, rel_id INT, rel_type TEXT, is_public INT, billable INT, visible_to_client INT)');
$db->pdo->exec('CREATE TABLE tbltask_assigned (id INTEGER PRIMARY KEY AUTOINCREMENT, staffid INT, taskid INT, assigned_from INT)');
$db->pdo->exec('CREATE TABLE tbltags (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
$db->pdo->exec('CREATE TABLE tbltaggables (rel_id INT, rel_type TEXT, tag_id INT, tag_order INT)');
$db->pdo->exec('CREATE TABLE tblnotes (id INTEGER PRIMARY KEY AUTOINCREMENT, rel_id INT, rel_type TEXT, description TEXT, addedfrom INT, dateadded TEXT)');
$db->pdo->exec('ALTER TABLE tblexpenses ADD COLUMN addedfrom INT');
$db->pdo->exec('ALTER TABLE tblexpenses ADD COLUMN dateadded TEXT');
foreach ([[8, 'أندرو', 'أيمن'], [2, 'مينا', 'غبريال'], [15, 'مادونا', 'كرم'], [16, 'مارينا', 'سامح'], [3, 'ميلاد', 'رياض']] as $st) { $db->insert('tblstaff', ['staffid' => $st[0], 'firstname' => $st[1], 'lastname' => $st[2], 'email' => 's' . $st[0] . '@x.com', 'active' => 1, 'admin' => 0]); }
$k = new Dse_kpi_model();
$k->db = $db;
$k->studio = $m;
$rt = new Dse_ratings_model();
$rt->db = $db;
$GLOBALS['kpi_rt'] = $rt;
$kt = function ($when) use ($k, $m, $rt) { $k->fixed_time = strtotime($when); $m->fixed_time = strtotime($when); $rt->fixed_time = strtotime($when); };
$task = function ($sid, $name, $added, $due, $finished = null) use ($db) {
    $db->insert('tbltasks', ['name' => $name, 'dateadded' => $added, 'startdate' => substr($added, 0, 10), 'duedate' => $due, 'datefinished' => $finished, 'status' => $finished ? 5 : 4, 'addedfrom' => $sid]);
    $id = $db->insert_id();
    $db->insert('tbltask_assigned', ['staffid' => $sid, 'taskid' => $id]);
    return $id;
};

test('الميعاد الأصلي بيتحفظ والترحيل بيتعد', function () use ($k, $kt, $task, $db) {
    $kt('2028-03-01 09:00:00');
    $GLOBALS['kpi_b'] = $task(7, 'مونتاج 4 ريلز د/فادي', '2028-03-02 08:30:00', '2028-03-05');
    ok($k->track_tasks() >= 1);
    $db->query('UPDATE tbltasks SET duedate = ? WHERE id = ?', ['2028-03-08', $GLOBALS['kpi_b']]);
    $kt('2028-03-04 10:00:00');
    $k->track_tasks();
    $r = q('SELECT * FROM tbldse_kpi_tasks WHERE task_id = ?', [$GLOBALS['kpi_b']])[0];
    ok($r['original_due'] === '2028-03-05' && $r['current_due'] === '2028-03-08' && (int) $r['changes'] === 1, json_encode($r));
    $k->track_tasks();
    ok((int) q('SELECT changes FROM tbldse_kpi_tasks WHERE task_id = ?', [$GLOBALS['kpi_b']])[0]['changes'] === 1, 'مبيتعدش مرتين');
});

test('الديدلاين بالميعاد الأصلي · التسليم · التعديلات · خطة الصبح · تاسك السجل (5 دقايق) مبتتحسبش', function () use ($k, $kt, $task, $db) {
    $task(7, 'تصوير ميري 4 ريلز', '2028-03-01 09:00:00', '2028-03-02', '2028-03-02 17:00:00');         // في ميعادها
    $db->query("UPDATE tbltasks SET status = 5, datefinished = '2028-03-08 15:00:00' WHERE id = ?", [$GLOBALS['kpi_b']]); // اترحّلت واتقفلت متأخر 3 أيام
    $task(7, 'تصميم كريستين', '2028-03-03 13:00:00', '2028-03-10');                                    // متقفلتش ← 10 أيام تأخير = 0
    $task(7, 'مونتاج بكرة', '2028-03-18 09:30:00', '2028-03-25');                                       // ميعادها لسه
    $task(7, 'عمل تصميم هناء', '2028-03-15 19:30:00', '2028-03-15', '2028-03-15 19:31:00');            // سجل شغل (دقيقة) ← مش ديدلاين
    $task(7, 'تعديل ريل د/فادي', '2028-03-09 10:00:00', '2028-03-09', '2028-03-09 12:00:00');         // تعديل رجع
    $kt('2028-03-20 10:00:00');
    $k->track_tasks();
    $r = $k->compute(7, '2028-03');
    $d = $r['metrics']['deadline'];
    // في ميعادها 100 · التعديل في ميعاده 100 · متأخرة 3 أيام 25 · مفتوحة 10 أيام 0 ← 225 / 4
    ok(abs($d['score'] - 56.3) < 0.1, json_encode($d, JSON_UNESCAPED_UNICODE));
    ok(strpos(implode(' ', $d['items']), 'اترحّلت 1 مرة') !== false && strpos(implode(' ', $d['items']), 'ولسه متقفلتش') !== false, json_encode($d['items'], JSON_UNESCAPED_UNICODE));
    ok(abs($r['metrics']['completion']['score'] - 80) < 0.1, json_encode($r['metrics']['completion'], JSON_UNESCAPED_UNICODE)); // 4 من 5 (فيهم السجل)
    $rt = $r['metrics']['returns']; // تعديل واحد على 3 شغلانات اتسلمت (ميري · د/فادي · هناء) = 33% ← 41.7
    ok(abs($rt['score'] - 41.7) < 0.1 && strpos($rt['value'], '1 تعديل على 3') === 0, json_encode($rt, JSON_UNESCAPED_UNICODE));
    $pm = $r['metrics']['plan_morning']; // 13 يوم شغل (الأحد للخميس) · قبل 11: يوم 1 · 2 · 9 (يوم 18 سبت ويوم 3 الضهر)
    ok(strpos($pm['value'], '3 من 13') === 0 && abs($pm['score'] - 23.1) < 0.1, json_encode($pm, JSON_UNESCAPED_UNICODE));
    ok($r['metrics']['manager']['score'] === null && $r['metrics']['client_rating']['score'] === null, 'لسه مفيش تقييمات');
    ok($r['total'] !== null && abs($r['coverage'] - 65) < 0.01, 'المؤشرات اللي مالهاش داتا مش داخلة: ' . $r['coverage']);
});

test('تقييم العميل: لينك في رسالة "البوست نزل" · بيتحسب للمصوّر والمونتير · يتعدّل أسبوع · مكالمة لو ماقيّمش · تنبيه بعد 3 أيام', function () use ($k, $kt, $m, $db, $rt) {
    $kt('2028-02-25 10:00:00');
    $db->insert('tblclients', ['company' => 'عيادة KPI']); $c = $db->insert_id();
    $m->create_package($c, 'شهري', 9000, '2028-03-01', 30, ['reel' => 10, 'design' => 4]);
    $GLOBALS['kpi_c'] = $c;
    $kt('2028-03-05 18:00:00');
    $p1 = $m->publish_post($c, 'reel', 'https://instagram.com/p/k1', null, null, 7, 8);
    $p2 = $m->publish_post($c, 'reel', 'https://instagram.com/p/k2', null, null, 7, 8);
    $post = q('SELECT * FROM tbldse_posts WHERE id = ?', [$p1])[0];
    ok((int) $post['shooter_id'] === 7 && (int) $post['editor_id'] === 8 && strlen($post['rate_token']) === 20);
    $msg = q("SELECT body FROM tbldse_wa_outbox WHERE dedupe_key = ?", ['published:' . $p1]);
    ok(!$msg || strpos($msg[0]['body'], 'https://crm.test/dse_studio/rate/p/' . $post['rate_token']) !== false, $msg[0]['body'] ?? '');
    ok($rt->post_by_token('xyz') === null && $rt->post_by_token($post['rate_token'])['company'] === 'عيادة KPI');
    throws(function () use ($rt, $p1) { $rt->save_rating($p1, ['shoot' => 5, 'edit' => 9, 'content' => 4]); }, 'اختار تقييم المونتاج');
    $rt->save_rating($p1, ['shoot' => 5, 'edit' => 3, 'content' => 4], 'الإضاءة حلوة بس القطع سريع');
    $kt('2028-03-06 10:00:00');
    $rt->save_rating($p1, ['shoot' => 5, 'edit' => 4, 'content' => 4], 'عدّلت رأيي'); // بيتعدّل
    ok(count(q('SELECT id FROM tbldse_kpi_ratings WHERE post_id = ?', [$p1])) === 3);
    throws(function () use ($rt, $p1) { $rt->save_rating($p1, ['shoot' => 1, 'edit' => 1, 'content' => 1], '', 'call'); }, 'العميل قيّم');
    // البوست التاني ماقيّمش ← بعد 3 أيام تنبيه ← مارينا تكلمه وتسجل
    $kt('2028-03-09 10:00:00');
    $a = $rt->check_missing_ratings($m);
    ok(count($a) === 1 && q('SELECT alert_key FROM tbldse_alerts WHERE id = ?', [$a[0]])[0]['alert_key'] === 'rating_missing');
    ok($rt->check_missing_ratings($m) === [], 'مرة واحدة');
    $GLOBALS['STAFF'] = 16;
    $rt->save_rating($p2, ['shoot' => 4, 'edit' => 2, 'content' => 5], 'قال المونتاج بطيء', 'call');
    $GLOBALS['STAFF'] = 1;
    ok(q('SELECT handled_at FROM tbldse_alerts WHERE id = ?', [$a[0]])[0]['handled_at'] !== null, 'التنبيه اتقفل');
    $kt('2028-03-20 10:00:00');
    $k = new Dse_kpi_model(); $k->db = $db; $k->studio = $m; $k->fixed_time = strtotime('2028-03-20 10:00:00');
    $r7 = $k->compute(7, '2028-03')['metrics']['client_rating']; // تصوير 5 · 4
    $r8 = $k->compute(8, '2028-03')['metrics']['client_rating']; // مونتاج 4 · 2
    ok($r7['score'] == 90 && $r8['score'] == 60, json_encode([$r7, $r8], JSON_UNESCAPED_UNICODE));
    // الموظف بيشوف النجوم وكلام العميل — من غير مين سجّل (مفيش "من مكالمة")
    ok(strpos(implode(' ', $r8['items']), '★★☆☆☆ المونتاج — عيادة KPI') === 0 && strpos(implode(' ', $r8['items']), 'قال المونتاج بطيء') !== false && strpos(implode(' ', $r8['items']), 'مكالمة') === false, json_encode($r8['items'], JSON_UNESCAPED_UNICODE));
    ok(count($rt->client_ratings($c)) === 2);
    $GLOBALS['kpi_k'] = $k;
});

test('تقييم المدير بتعليق إجباري · مبيتسجلش لبند مش يدوي · الحساب بيدخله', function () use ($kt) {
    $k = $GLOBALS['kpi_k'];
    throws(function () use ($k) { $k->save_manual(7, '2028-03', 'manager', 90, ''); }, 'اكتب السبب');
    throws(function () use ($k) { $k->save_manual(7, '2028-03', 'deadline', 90, 'تمام تمام'); }, 'مش يدوي');
    throws(function () use ($k) { $k->save_manual(7, '2028-03', 'manager', 120, 'تمام تمام'); }, 'من 0 لـ 100');
    throws(function () use ($k) { $k->save_manual(99, '2028-03', 'manager', 80, 'تمام تمام'); }, 'مالوش دور');
    $k->save_manual(7, '2028-03', 'manager', 80, 'ساعد في تصوير د/فادي بس اتأخر مرتين');
    $r = $k->compute(7, '2028-03');
    ok($r['metrics']['manager']['score'] == 80 && strpos($r['metrics']['manager']['items'][0], 'ساعد') !== false);
    $sum = 0; $w = 0; foreach ($r['metrics'] as $mm) { if ($mm['score'] !== null) { $sum += $mm['score'] * $mm['weight']; $w += $mm['weight']; } }
    ok(abs($r['total'] - round($sum / $w, 1)) < 0.01 && $w == 100, $r['total'] . ' / ' . $w);
    ok($r['tier'][0] === dse_kpi_tier($r['total'])[0]);
});

test('التيم ليدر: متوسط التيم وديدلاين التيم', function () use ($task) {
    $k = $GLOBALS['kpi_k'];
    $r = $k->compute(2, '2028-03');
    $t7 = $k->compute(7, '2028-03')['total']; $t8 = $k->compute(8, '2028-03')['total'];
    ok(abs($r['metrics']['team_avg']['score'] - ($t7 + $t8) / 2) < 0.1, json_encode($r['metrics']['team_avg'], JSON_UNESCAPED_UNICODE));
    ok($r['metrics']['team_deadline']['score'] == $k->compute(7, '2028-03')['metrics']['deadline']['score'], 'أندرو أيمن مالوش تاسكات بميعاد');
});

test('المحتوى والمتابعة: نزل في مواعيده · السكربتات · الخطة قبل الشهر · متابعة أسبوعية · محدش محتواه خلص · التنبيهات 24 ساعة · التجديد · المصروفات', function () use ($kt, $m, $db) {
    $k = $GLOBALS['kpi_k']; $c = $GLOBALS['kpi_c'];
    // عملاء تانيين: واحد جدد وواحد لأ
    $kt('2028-02-05 10:00:00');
    $db->insert('tblclients', ['company' => 'جدد']); $c2 = $db->insert_id();
    $db->insert('tblclients', ['company' => 'مجددش']); $c3 = $db->insert_id();
    $p2 = $m->create_package($c2, 'شهري', 5000, '2028-02-10', 30, ['reel' => 8]);
    $p3 = $m->create_package($c3, 'شهري', 5000, '2028-02-15', 30, ['reel' => 8]);
    $db->query("UPDATE tbldse_packages SET status = 'active' WHERE id IN (?, ?)", [$p2, $p3]);
    $m->create_package($c2, 'تجديد', 5000, date('Y-m-d', strtotime(q('SELECT end_date FROM tbldse_packages WHERE id = ?', [$p2])[0]['end_date'] . ' +1 day')), 30, ['reel' => 8]);
    // الخطة: اتعملت قبل أول الشهر للعميل الأول بس
    $kt('2028-02-25 12:00:00');
    $pl = $m->content_plan($c, '2028-03', true);
    $m->save_content_item($pl['id'], ['publish_date' => '2028-03-05', 'topic' => 'غلطات', 'script' => 'الهوك …', 'status' => 'script']);
    $m->save_content_item($pl['id'], ['publish_date' => '2028-03-12', 'topic' => 'عرض']);
    $m->save_publish_slots($c, [0 => 'reel']); // الأحد: 5 · 12 · 19 ← 3 مواعيد ونزل 2
    $kt('2028-03-20 10:00:00');
    $k = new Dse_kpi_model(); $k->db = $db; $k->studio = $m; $k->fixed_time = strtotime('2028-03-20 10:00:00');
    $r = $k->compute(15, '2028-03')['metrics'];
    ok(abs($r['posts_on_time']['score'] - 66.7) < 0.1, json_encode($r['posts_on_time'], JSON_UNESCAPED_UNICODE));
    ok($r['scripts_ready']['score'] == 50 && array_key_exists('plans_on_time', $r) && !isset($r['plan_ready']), json_encode([$r['scripts_ready'], $r['plans_on_time'] ?? null], JSON_UNESCAPED_UNICODE));
    // مارينا: متابعة أسبوعية (ملاحظة · تنبيه اتقفل)
    $db->insert('tblnotes', ['rel_id' => $c, 'rel_type' => 'customer', 'description' => 'كلمته', 'addedfrom' => 16, 'dateadded' => '2028-03-02 11:00:00']);
    $db->insert('tblnotes', ['rel_id' => $c, 'rel_type' => 'customer', 'description' => 'كلمته', 'addedfrom' => 16, 'dateadded' => '2028-03-09 11:00:00']);
    $db->insert('tbldse_alerts', ['clientid' => $c3, 'alert_key' => 'no_content', 'dedupe_key' => 'k:nc', 'message' => 'محتاج يصوّر', 'priority' => 'normal', 'created_at' => '2028-03-03 09:00:00', 'handled_at' => '2028-03-03 11:00:00', 'handled_by' => 16]);
    $db->insert('tbldse_alerts', ['clientid' => $c2, 'alert_key' => 'payment_due', 'dedupe_key' => 'k:pd', 'message' => 'يدفع', 'priority' => 'normal', 'created_at' => '2028-03-04 09:00:00', 'handled_at' => '2028-03-07 09:00:00', 'handled_by' => 16]);
    $db->insert('tbldse_alerts', ['clientid' => $c2, 'alert_key' => 'payment_due', 'dedupe_key' => 'k:pd2', 'message' => 'يدفع تاني', 'priority' => 'normal', 'created_at' => '2028-03-10 09:00:00']);
    $db->insert('tbldse_alerts', ['clientid' => null, 'alert_key' => 'wa_down', 'dedupe_key' => 'k:wa', 'message' => 'واتساب', 'priority' => 'urgent', 'created_at' => '2028-03-10 09:00:00']);
    $db->insert('tblexpenses', ['category' => 1, 'amount' => 500, 'date' => '2028-03-01', 'expense_name' => 'إعلانات', 'addedfrom' => 16, 'dateadded' => '2028-03-02 10:00:00']);
    $db->insert('tblexpenses', ['category' => 1, 'amount' => 900, 'date' => '2028-03-03', 'expense_name' => 'إيجار', 'addedfrom' => 16, 'dateadded' => '2028-03-10 10:00:00']);
    $a = $k->compute(16, '2028-03')['metrics'];
    // 3 عملاء × أسبوعين كاملين = 6: الأول (أسبوع 1 و 2) + مجددش (أسبوع 1 — التنبيه) + جدد (أسبوع 1 — تنبيه اتقفل 7/3) = 4 ← والتاسع (أسبوع 2) لجدد؟ لأ
    ok(abs($a['client_followup']['score'] - 66.7) < 0.1, json_encode($a['client_followup'], JSON_UNESCAPED_UNICODE));
    // التنبيه (مجددش) + محتواه خلصان دلوقتي فعلًا ومفيش تصوير (جدد) — 1.9.6
    ok(abs($a['runway']['score'] - 33.3) < 0.1 && strpos($a['runway']['items'][0], 'مجددش') === 0 && strpos($a['runway']['items'][1], 'المحتوى خلصان دلوقتي') !== false, json_encode($a['runway'], JSON_UNESCAPED_UNICODE));
    // 4 تنبيهات (الواتساب مش محسوب): اتقفل في ساعتين ✓ · بعد 72 ساعة ✗ · مفتوح ✗ · "مالوش جروب" (من نشر البوست) مفتوح ✗
    ok($a['alerts_24h']['score'] == 25 && strpos(implode(' ', $a['alerts_24h']['items']), 'مالوش جروب') !== false && count($a['alerts_24h']['items']) === 3, json_encode($a['alerts_24h'], JSON_UNESCAPED_UNICODE));
    ok($a['renewal']['score'] == 50 && strpos($a['renewal']['items'][0], 'مجددش') === 0, json_encode($a['renewal'], JSON_UNESCAPED_UNICODE));
    ok($a['finance_entry']['score'] == 50 && strpos($a['finance_entry']['items'][0], 'إيجار') === 0, json_encode($a['finance_entry'], JSON_UNESCAPED_UNICODE));
    ok($a['rating_all']['score'] !== null);
    $GLOBALS['kpi_k'] = $k;
});

test('تقييمات العملاء (مارينا): مادونا مش بتختار حد · تنبيه لمارينا · المصوّر من الحجز والمونتير مقترح من التاسكات · السكربت لمادونا · رأي العميل بيقفل التنبيه', function () use ($kt, $m, $db, $task) {
    $kt('2028-03-15 10:00:00');
    $db->insert('tblclients', ['company' => 'د/سامي عبدالله']); $c = $db->insert_id();
    $m->create_package($c, 'شهري', 6000, '2028-03-10', 30, ['reel' => 8]);
    $db->insert('tbldse_sessions', ['clientid' => $c, 'package_id' => 0, 'studio_id' => 1, 'photographer_id' => 7, 'type' => 'reel', 'qty' => 3, 'start_at' => '2028-03-12 10:00:00', 'end_at' => '2028-03-12 11:00:00', 'status' => 'done', 'actual_qty' => 3, 'created_at' => '2028-03-11 10:00:00']);
    $task(8, 'مونتاج 3 ريلز سامي', '2028-03-13 09:00:00', '2028-03-14', '2028-03-14 15:00:00');
    $m->new_alerts = [];
    $pid = $m->publish_post($c, 'reel', 'https://instagram.com/p/sami1'); // من غير مين صوّر ومين منتج
    $post = q('SELECT * FROM tbldse_posts WHERE id = ?', [$pid])[0];
    ok((int) $post['shooter_id'] === 7 && $post['editor_id'] === null, 'المصوّر من آخر جلسة');
    ok(q("SELECT id FROM tbldse_alerts WHERE alert_key = 'rating_ask'") === [], 'مفيش إيميل وقت النشر — بييجي في إيميل الصبح');
    // تنبيه قديم من نسخة 2.0.2 (اتعمل وقت النشر) ← بيتقفل لما رأي العميل يتسجل
    $db->insert('tbldse_alerts', ['clientid' => $c, 'alert_key' => 'rating_ask', 'dedupe_key' => 'rating_ask:' . $pid, 'message' => 'اسأل العميل', 'priority' => 'normal', 'created_at' => '2028-03-15 10:00:00']);
    ok(!array_filter($m->alerts(false, 500), function ($a) { return in_array($a['alert_key'], ['rating_ask', 'rating_missing'], true); }), 'مش ظاهرة في تنبيهات الاستوديو (الموظفين)');
    $k = new Dse_kpi_model(); $k->db = $db; $k->studio = $m; $k->fixed_time = strtotime('2028-03-16 12:00:00');
    $pend = array_values(array_filter($k->pending_ratings(), function ($p) use ($pid) { return (int) $p['id'] === $pid; }));
    ok(count($pend) === 1 && (int) $pend[0]['shooter_id'] === 7 && $pend[0]['editor_suggest'] === 8 && $pend[0]['days'] === 1, json_encode($pend, JSON_UNESCAPED_UNICODE));
    throws(function () use ($k, $pid) { $k->save_client_rating($pid, 7, 8, ['shoot' => 5, 'edit' => 3, 'content' => 5], ''); }, 'اكتب العميل قال إيه');
    throws(function () use ($k, $pid) { $k->save_client_rating($pid, 7, 0, ['shoot' => 5, 'edit' => 5, 'content' => 5], ''); }, 'اختار مين منتج');
    $GLOBALS['STAFF'] = 16;
    $k->save_client_rating($pid, 7, 8, ['shoot' => 5, 'edit' => 3, 'content' => 4], 'المونتاج محتاج قطع أسرع');
    $GLOBALS['STAFF'] = 1;
    $rs = []; foreach (q('SELECT * FROM tbldse_kpi_ratings WHERE post_id = ?', [$pid]) as $r) { $rs[$r['aspect']] = $r; }
    ok((int) $rs['shoot']['staff_id'] === 7 && (int) $rs['edit']['staff_id'] === 8 && (int) $rs['content']['staff_id'] === 15 && (int) $rs['edit']['created_by'] === 16, 'التصوير لأندرو · المونتاج لأندرو أيمن · السكربت لمادونا');
    ok((int) q('SELECT editor_id FROM tbldse_posts WHERE id = ?', [$pid])[0]['editor_id'] === 8);
    $closed = q('SELECT handled_at, handled_by FROM tbldse_alerts WHERE dedupe_key = ?', ['rating_ask:' . $pid])[0];
    ok($closed['handled_at'] !== null && (int) $closed['handled_by'] === 16, 'تنبيه مارينا اتقفل');
    ok(!array_filter($k->pending_ratings(), function ($p) use ($pid) { return (int) $p['id'] === $pid; }), 'اختفى من المستني');
    $rec = $k->recent_ratings();
    ok($rec[0]['post_id'] === $pid && $rec[0]['aspects']['edit']['score'] === 3 && $rec[0]['by'] === 'مارينا', json_encode($rec[0], JSON_UNESCAPED_UNICODE));
    // العميل قيّم بنفسه ← مارينا متقدرش تغيّر
    $pid2 = $m->publish_post($c, 'reel', 'https://instagram.com/p/sami2');
    $GLOBALS['kpi_rt']->save_rating($pid2, ['shoot' => 5, 'edit' => 5, 'content' => 5]);
    ok((int) q("SELECT staff_id FROM tbldse_kpi_ratings WHERE post_id = ? AND aspect = 'content'", [$pid2])[0]['staff_id'] === 15, 'تقييم العميل من اللينك: السكربت لمادونا');
    throws(function () use ($k, $pid2) { $k->save_client_rating($pid2, 7, 8, ['shoot' => 1, 'edit' => 1, 'content' => 1], 'تجربة'); }, 'العميل قيّم');
    // متسجل في ميعاده (خلال يومين) — مؤشر مارينا
    $k->fixed_time = strtotime('2028-03-20 10:00:00');
    $rl = $k->compute(16, '2028-03')['metrics']['ratings_logged'];
    ok($rl['score'] !== null && strpos($rl['value'], 'فيديو') !== false, json_encode($rl, JSON_UNESCAPED_UNICODE));
    // صفحة التقييمات + كارت الأحد
    $m->fixed_time = strtotime('2028-03-19 18:00:00');
    $m->publish_post($c, 'reel', 'https://instagram.com/p/sami3');
    $h = renderk('ratings', ['pending' => $k->pending_ratings(), 'recent' => $k->recent_ratings(), 'staff' => q('SELECT staffid, firstname, lastname FROM tblstaff')]);
    ok(strpos($h, 'مستني رأي العميل') !== false && strpos($h, 'name="score[shoot]"') !== false && strpos($h, 'المونتاج محتاج قطع أسرع') !== false, 'صفحة التقييمات');
    file_put_contents(sys_get_temp_dir() . '/dse_kpi_ratings.html', $h);
    $card = $k->staff_card_html(8, '2028-03');
    ok(strpos($card, 'الـ KPI بتاعك يا أندرو أيمن') !== false && strpos($card, 'تقييم العميل') !== false && strpos($card, 'المونتاج محتاج قطع أسرع') !== false, 'إيميل الأحد');
    // المديرين
    ok(dse_kpi_is_manager(16) && dse_kpi_is_manager(2) && !dse_kpi_is_manager(7) && !dse_kpi_is_manager(15));
});

test('إيميل الصبح لمارينا: الفيديوهات اللي نزلت امبارح (مش النهارده) ولسه رأي العميل ماتسجلش', function () use ($m, $db) {
    $k = new Dse_kpi_model(); $k->db = $db; $k->studio = $m;
    $k->fixed_time = strtotime('2028-03-19 20:00:00');
    $d0 = $k->morning_digest(); // sami3 نزل النهارده 19/03 ← لسه مش في الإيميل
    ok($d0 === null || strpos($d0['html'], 'sami3') === false, 'اللي نزل النهارده بيستنى لبكرة');
    $k->fixed_time = strtotime('2028-03-20 09:30:00');
    $d = $k->morning_digest();
    ok($d && $d['count'] >= 1 && strpos($d['html'], 'زنّي على العملاء') !== false && strpos($d['html'], 'sami3') !== false && strpos($d['html'], 'د/سامي عبدالله') !== false
        && strpos($d['html'], 'ابعتي على الجروب') !== false && strpos($d['html'], 'التصوير · المونتاج · الفكرة') !== false && strpos($d['subject'], 'أقدمهم من 1 يوم') !== false, json_encode($d, JSON_UNESCAPED_UNICODE));
    ok($k->morning_digest(5) === null, 'مفيش حاجة عدّى عليها 5 أيام ← مفيش تصعيد');
    $k->fixed_time = strtotime('2028-03-26 09:30:00');
    $e = $k->morning_digest(5);
    ok($e && strpos($e['subject'], '5+ أيام') !== false && strpos($e['html'], 'ابعتي على الجروب') === false, 'التصعيد للمدير من غير رسالة العميل');
    $k->fixed_time = strtotime('2028-03-20 09:30:00');
    update_option('dse_kpi_ratings_since', '2028-03-20 00:00:00');
    ok($k->morning_digest() === null, 'القديم مش في الإيميل');
    update_option('dse_kpi_ratings_since', '');
});

test('التقييمات بتبدأ من تاريخ معيّن: القديم مش ظاهر ومش محسوب ومبيجيلوش تنبيه · "ابدأ من النهارده" بيقفل تنبيهاته', function () use ($m, $db) {
    $k = new Dse_kpi_model(); $k->db = $db; $k->studio = $m; $k->fixed_time = strtotime('2028-03-20 10:00:00');
    $before = count($k->pending_ratings());
    ok($before >= 1, 'فيه فيديو مستني');
    update_option('dse_kpi_ratings_since', '2028-03-20 00:00:00');
    ok($k->pending_ratings() === [], 'اللي نزل قبل البداية اتشال');
    $old = q("SELECT id FROM tbldse_posts WHERE post_url = 'https://instagram.com/p/sami3'")[0]['id'];
    throws(function () use ($k, $old) { $k->save_client_rating($old, 7, 8, ['shoot' => 5, 'edit' => 5, 'content' => 5], ''); }, 'قبل ما نبدأ');
    $rt = $GLOBALS['kpi_rt']; $rt->fixed_time = strtotime('2028-03-25 10:00:00');
    ok($rt->check_missing_ratings($m) === [], 'مفيش تنبيه "ماقيّمش" للقديم');
    ok($k->compute(16, '2028-03')['metrics']['ratings_logged']['score'] === null, 'مش محسوب على مارينا');
    $db->insert('tbldse_alerts', ['clientid' => 1, 'alert_key' => 'rating_ask', 'dedupe_key' => 'rating_ask:' . $old, 'message' => 'من نسخة 2.0.2', 'priority' => 'normal', 'created_at' => '2028-03-19 18:00:00']);
    $a = q("SELECT id FROM tbldse_alerts WHERE dedupe_key = ? AND handled_at IS NULL", ['rating_ask:' . $old]);
    ok(count($a) === 1, 'تنبيه قديم مفتوح');
    $k->fixed_time = strtotime('2028-03-21 09:00:00');
    $k->restart_ratings();
    ok(get_option('dse_kpi_ratings_since') === '2028-03-21 09:00:00' && q('SELECT handled_at FROM tbldse_alerts WHERE id = ?', [$a[0]['id']])[0]['handled_at'] !== null, 'اتقفل');
    update_option('dse_kpi_ratings_since', '');
});

test('الخطة الشهرية: تاسك لمادونا (جديد / الشهر الجاي / عملاء مالهمش خطة) · ابعت للمراجعة يقفل التاسك · إبراهيم/مينا/أندرو يوافقوا أو يرجّعوا · الـ KPI بالميعاد بس', function () use ($m, $db) {
    $m->fixed_time = strtotime('2028-04-02 10:00:00'); // الأحد
    $db->insert('tblclients', ['company' => 'د/خطة جديدة']); $c = $db->insert_id();
    $m->create_package($c, 'شهري', 5000, '2028-04-02', 30, ['reel' => 8]);
    $p = $m->content_plan($c, '2028-04');
    ok($p['review_status'] === 'requested' && $p['due_date'] === '2028-04-05' && (int) $p['task_id'] > 0, json_encode($p, JSON_UNESCAPED_UNICODE)); // الأحد + 3 أيام شغل = الأربع
    $t = q('SELECT t.*, a.staffid FROM tbltasks t JOIN tbltask_assigned a ON a.taskid = t.id WHERE t.id = ?', [$p['task_id']])[0];
    ok($t['name'] === 'خطة أبريل لـ د/خطة جديدة' && (int) $t['staffid'] === 15 && $t['duedate'] === '2028-04-05' && (int) $t['status'] === 1, json_encode($t, JSON_UNESCAPED_UNICODE));
    ok($m->request_plan($c, '2028-04', '2028-04-10') === null, 'مبيتطلبش مرتين');
    // ابعت للمراجعة: لازم مواضيع
    throws(function () use ($m, $p) { $m->submit_plan($p['id']); }, 'الخطة فاضية');
    $m->save_content_item($p['id'], ['publish_date' => '2028-04-09', 'type' => 'reel', 'topic' => '']);
    throws(function () use ($m, $p) { $m->submit_plan($p['id']); }, 'من غير موضوع');
    $db->query("UPDATE tbldse_content_items SET topic = 'ابتسامة هوليود' WHERE plan_id = ?", [$p['id']]);
    $m->fixed_time = strtotime('2028-04-06 12:00:00'); // اتأخرت يوم
    $m->new_alerts = [];
    ok($m->submit_plan($p['id']) === 1);
    $p = $m->content_plan($c, '2028-04');
    ok($p['review_status'] === 'submitted' && (int) q('SELECT status FROM tbltasks WHERE id = ?', [$p['task_id']])[0]['status'] === 5, 'التاسك اتقفلت');
    $al = q("SELECT * FROM tbldse_alerts WHERE dedupe_key = ?", ['plan_review:' . $p['id']]);
    ok(count($al) === 1 && in_array((int) $al[0]['id'], $m->new_alerts, true), 'تنبيه للمراجعين');
    ok(!array_filter($m->alerts(false, 500), function ($a) { return in_array($a['alert_key'], ['plan_review', 'plan_returned'], true); }), 'مش في تنبيهات الاستوديو');
    // المراجعة: أندرو أيمن (8) مش مراجع · أندرو إسحاق (7) مراجع
    $GLOBALS['STAFF'] = 8;
    throws(function () use ($m, $p) { $m->review_plan($p['id'], true); }, 'لإبراهيم ومينا وأندرو');
    $GLOBALS['STAFF'] = 7;
    throws(function () use ($m, $p) { $m->review_plan($p['id'], false, ''); }, 'محتاجة تتعدّل');
    $m->review_plan($p['id'], false, 'زوّد مواضيع عروض');
    ok($m->content_plan($c, '2028-04')['review_status'] === 'returned' && q("SELECT id FROM tbldse_alerts WHERE dedupe_key = ?", ['plan_returned:' . $p['id']]));
    $GLOBALS['STAFF'] = 15;
    $m->fixed_time = strtotime('2028-04-09 12:00:00');
    $m->submit_plan($p['id']);
    ok($m->content_plan($c, '2028-04')['submitted_at'] === '2028-04-06 12:00:00', 'الميعاد بأول إرسال — التعديل مبيتخصمش');
    $GLOBALS['STAFF'] = 2;
    $m->review_plan($p['id'], true, 'تمام');
    $GLOBALS['STAFF'] = 1;
    ok($m->plan_state($m->content_plan($c, '2028-04'))[0] === '✅ اتبعتت واتوافق عليها');
    // الشهر الجاي: يوم 20 ← طلب لكل عميل مكمّل
    $m->fixed_time = strtotime('2028-04-20 10:00:00');
    $n = $m->request_monthly_plans();
    $nx = $m->content_plan($c, '2028-05');
    ok($n >= 1 && $nx['review_status'] === 'requested' && $nx['request_reason'] === 'monthly' && $nx['due_date'] === '2028-04-30', json_encode($nx, JSON_UNESCAPED_UNICODE)); // آخر يوم شغل في أبريل = الأحد 30
    ok($m->request_monthly_plans() === 0, 'مرة واحدة في الشهر');
    // عملاء شغالين مالهمش خطة ← 2 في اليوم
    $bl = $m->request_backlog_plans(2);
    $dues = array_column(q("SELECT due_date FROM tbldse_content_plans WHERE request_reason = 'backlog' ORDER BY due_date"), 'due_date');
    ok($bl === count($dues) && (!$dues || max(array_count_values($dues)) <= 2), json_encode($dues));
    // إيميل الصبح لمادونا: المتأخر (بيتخصم) · النهارده · بكرة
    $m->fixed_time = strtotime(min($dues ?: ['2028-04-23']) . ' 10:00:00');
    $dg = $m->plan_digest();
    ok($dg && strpos($dg['subject'], 'ميعادها النهارده') !== false && strpos($dg['html'], 'ابعت للمراجعة') !== false, json_encode($dg, JSON_UNESCAPED_UNICODE));
    $m->fixed_time = strtotime('2028-05-15 10:00:00');
    $dg2 = $m->plan_digest();
    ok($dg2 && $dg2['late'] >= 1 && strpos($dg2['subject'], 'خطة متأخرة') !== false && strpos($dg2['html'], 'بتتخصم 20 كل يوم') !== false, $dg2['subject'] ?? '');
    // الـ KPI: اتبعتت متأخر يوم ← 80
    $k = new Dse_kpi_model(); $k->db = $db; $k->studio = $m; $k->fixed_time = strtotime('2028-04-20 10:00:00');
    $po = $k->compute(15, '2028-04')['metrics']['plans_on_time'];
    ok($po['score'] !== null && strpos(implode(' ', $po['items']), 'د/خطة جديدة: ميعادها 05/04 واتبعتت 06/04 (1 يوم) −20') !== false, json_encode($po, JSON_UNESCAPED_UNICODE));
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
});

test('الأدوار والأوزان: الموظف اللي مشي مبيظهرش · الأوزان لازم 100% · قفل الشهر مبيتغيرش', function () use ($kt, $db) {
    $k = $GLOBALS['kpi_k'];
    ok(count($k->overview('2028-03')) === 6);
    $db->query('UPDATE tblstaff SET active = 0 WHERE staffid = 3');
    ok(!isset($k->staff_roles()[3]));
    throws(function () use ($k) { $k->save_weights(['production' => ['deadline' => 50, 'manager' => 20]]); }, 'لازم 100%');
    $k->save_weights(['production' => ['deadline' => 60, 'client_rating' => 30, 'manager' => 10]]);
    ok($k->weights('production') == ['deadline' => 60, 'client_rating' => 30, 'manager' => 10]);
    $k->save_weights([]);
    ok(isset($k->weights('production')['plan_morning']), 'رجع للافتراضي');
    throws(function () use ($k) { $k->snapshot_month('2028-03'); }, 'لسه مخلصش');
    $k->fixed_time = strtotime('2028-04-02 10:00:00');
    $before = $k->compute(7, '2028-03')['total'];
    ok($k->snapshot_month('2028-03') === 5 && $k->snapshot_month('2028-03') === 0);
    throws(function () use ($k) { $k->save_manual(7, '2028-03', 'manager', 10, 'تعديل متأخر'); }, 'اتقفل');
    $r = $k->result_for(7, '2028-03');
    ok($r['frozen'] && $r['total'] == $before);
    $db->query('UPDATE tblstaff SET active = 1 WHERE staffid = 3');
});

test('فلتر أسبوعي / من لـ: نفس المؤشرات على الأيام دي بس · تقييم المدير من الشهر · مفيش قفل', function () use ($m) {
    $k = $GLOBALS['kpi_k'];
    $k->fixed_time = strtotime('2028-03-20 10:00:00');
    throws(function () use ($k) { $k->month_ok('2028-03-10~2028-03-01'); }, 'البداية بعد');
    throws(function () use ($k) { $k->month_ok('2028-01-01~2028-06-01'); }, 'أطول من 100');
    throws(function () use ($k) { $k->month_ok('2028-02-30~2028-03-01'); }, 'التاريخ غلط');
    ok($k->week_of('2028-03-15') === '2028-03-12~2028-03-18', $k->week_of('2028-03-15'));
    ok($k->range('2028-03-12~2028-03-25') === ['2028-03-12', '2028-03-25', '2028-03-20']);
    ok($k->period_text('2028-03-12~2028-03-18') === 'من 12/03 لـ 18/03/2028');
    // الأسبوع الأول بس: تصوير ميري في ميعاده + مونتاج د/فادي (ميعاده الأصلي 5) اتقفل متأخر
    $w1 = $k->compute(7, '2028-03-01~2028-03-07');
    $mo = $k->compute(7, '2028-03');
    ok($w1['metrics']['deadline']['score'] !== null && $w1['metrics']['deadline']['score'] != $mo['metrics']['deadline']['score'], 'الأسبوع غير الشهر');
    ok(strpos($w1['metrics']['plan_morning']['value'], 'من 5') !== false, json_encode($w1['metrics']['plan_morning'], JSON_UNESCAPED_UNICODE)); // 5 أيام شغل (1-7 مارس من غير جمعة وسبت)
    ok($w1['metrics']['manager']['score'] === $mo['metrics']['manager']['score'], 'تقييم المدير من شهر مارس');
    ok($k->month_key('2028-03-01~2028-03-07') === '2028-03');
    throws(function () use ($k) { $k->snapshot_month('2028-03-01~2028-03-07'); }, 'بالشهر بس');
    $hist = $k->history(7, '2028-03-08~2028-03-14');
    ok(array_keys($hist)[2] === 'من 01/03 لـ 07/03/2028' && count($hist) === 3, json_encode($hist, JSON_UNESCAPED_UNICODE));
    $nav = ['custom' => true, 'mkey' => '2028-03', 'from' => '2028-03-01', 'to' => '2028-03-07', 'this_week' => '2028-03-19~2028-03-25', 'last_week' => '2028-03-12~2028-03-18',
        'prev' => '2028-02-23~2028-02-29', 'next' => '2028-03-08~2028-03-14', 'prev_text' => 'من 23/02', 'next_text' => 'من 08/03'];
    $h = renderk('index', ['month' => '2028-03-01~2028-03-07', 'rows' => $k->overview('2028-03-01~2028-03-07'), 'roles' => $k->staff_roles(), 'current' => '2028-03', 'period' => 'من 01/03 لـ 07/03/2028', 'nav' => $nav]);
    ok(strpos($h, 'فترة مخصوصة') !== false && strpos($h, 'name="from" value="2028-03-01"') !== false && strpos($h, 'الأسبوع اللي فات') !== false && strpos($h, 'اقفل شهر') === false);
    ok(strpos($h, 'month=2028-03-01~2028-03-07') !== false, 'لينك الكارت بالفترة');
    $s = renderk('staff', ['month' => '2028-03-01~2028-03-07', 'r' => $k->compute(7, '2028-03-01~2028-03-07'), 'history' => $hist, 'current' => '2028-03', 'period' => 'من 01/03 لـ 07/03/2028', 'nav' => $nav]);
    ok(strpos($s, 'الفترات اللي قبلها') !== false && strpos($s, 'تقييم المدير من شهر 2028-03') !== false);
});

test('صفحات الـ KPI وصفحة التقييم بتترسم', function () use ($m) {
    $k = $GLOBALS['kpi_k'];
    $k->fixed_time = strtotime('2028-03-20 10:00:00');
    $h = renderk('index', ['month' => '2028-03', 'rows' => $k->overview('2028-03'), 'roles' => $k->staff_roles()]);
    ok(strpos($h, 'أندرو إسحاق') !== false && strpos($h, 'الالتزام بالديدلاين') !== false && strpos($h, '🔒 مقفول') !== false, 'لوحة الـ KPI');
    $s = renderk('staff', ['month' => '2028-03', 'r' => $k->result_for(7, '2028-03'), 'history' => $k->history(7, '2028-03')]);
    ok(strpos($s, 'اترحّلت 1 مرة') !== false && strpos($s, 'ساعد في تصوير') !== false, 'كارت الموظف');
    $k2 = new Dse_kpi_model(); $k2->db = $GLOBALS['dbx']; $k2->studio = $m; $k2->fixed_time = strtotime('2028-03-20 10:00:00');
    $s2 = renderk('staff', ['month' => '2028-03', 'r' => $k2->compute(16, '2028-03'), 'history' => []]);
    ok(strpos($s2, 'name="comment"') !== false && strpos($s2, 'مارينا') !== false, 'فورم تقييم المدير');
    $st = renderk('settings', ['staff' => q('SELECT staffid, firstname, lastname FROM tblstaff'), 'roles' => $k->staff_roles(), 'weights' => array_map(function ($r) use ($k) { return $k->weights($r); }, array_combine(array_keys(dse_kpi_roles()), array_keys(dse_kpi_roles())))]);
    ok(strpos($st, 'name="w[production][deadline]"') !== false && strpos($st, '<option value="production" selected>') !== false, 'الإعدادات');
    file_put_contents(sys_get_temp_dir() . '/dse_kpi.html', $h);
    file_put_contents(sys_get_temp_dir() . '/dse_kpi_staff.html', $s);
    $tok = q('SELECT rate_token FROM tbldse_posts WHERE post_url = ?', ['https://instagram.com/p/k1'])[0]['rate_token'];
    $rp = render('rate', ['post' => $GLOBALS['kpi_rt']->post_by_token($tok), 'token' => $tok, 'msg' => null, 'err' => null]);
    ok(substr_count($rp, 'type="radio"') === 15 && strpos($rp, 'checked') !== false && strpos($rp, 'عدّل التقييم') !== false, 'صفحة التقييم');
    file_put_contents(sys_get_temp_dir() . '/dse_rate.html', $rp);
    $bad = render('rate', ['post' => null, 'token' => 'x', 'msg' => null, 'err' => null]);
    ok(strpos($bad, 'اللينك ده مش شغال') !== false);
});

test('شهر المرتبات من 26 لـ 25: الحدود · الشهر الحالي · التاسك يوم 28/11 بتتحسب في ديسمبر · القفل بعد يوم 25', function () {
    $d = new FakeDb();
    foreach (dse_kpi_schema() as $t => $def) { foreach (dse_kpi_create_sql($t, $def, 'tbl', 'sqlite') as $sql) { $d->pdo->exec(str_replace('`', '"', $sql)); } }
    $d->pdo->exec('CREATE TABLE tblstaff (staffid INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, email TEXT, active INT, admin INT)');
    $d->pdo->exec('CREATE TABLE tbltasks (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, description TEXT, priority INT, dateadded TEXT, startdate TEXT, duedate TEXT, datefinished TEXT, status INT, addedfrom INT, rel_id INT, rel_type TEXT, is_public INT, billable INT, visible_to_client INT)');
    $d->pdo->exec('CREATE TABLE tbltask_assigned (id INTEGER PRIMARY KEY AUTOINCREMENT, staffid INT, taskid INT, assigned_from INT)');
    $d->insert('tblstaff', ['staffid' => 7, 'firstname' => 'أندرو', 'lastname' => 'إسحاق', 'email' => 'a@x', 'active' => 1, 'admin' => 0]);
    update_option('dse_kpi_month_start_day', '26');
    $k = new Dse_kpi_model(); $k->db = $d;
    $k->fixed_time = strtotime('2026-12-10 12:00:00');
    ok($k->range('2026-12') === ['2026-11-26', '2026-12-25', '2026-12-10'], json_encode($k->range('2026-12')));
    ok($k->range('2027-01')[0] === '2026-12-26' && $k->range('2027-03')[1] === '2027-03-25');
    ok($k->period_of() === '2026-12' && $k->period_of('2026-12-25') === '2026-12' && $k->period_of('2026-12-26') === '2027-01' && $k->period_of('2026-11-26') === '2026-12');
    ok($k->period_text('2026-12') === '26/11 – 25/12/2026', $k->period_text('2026-12'));
    $d->insert('tbltasks', ['name' => 'تصوير', 'dateadded' => '2026-11-29 09:00:00', 'duedate' => '2026-11-29', 'datefinished' => '2026-11-29 16:00:00', 'status' => 5, 'addedfrom' => 7]);
    $d->insert('tbltask_assigned', ['staffid' => 7, 'taskid' => 1]);
    $r = $k->compute(7, '2026-12');
    ok(strpos($r['metrics']['deadline']['value'], '1 تاسك') === 0 && $r['metrics']['deadline']['score'] == 100, json_encode($r['metrics']['deadline'], JSON_UNESCAPED_UNICODE));
    // 26/11 (خميس) → 10/12 الساعة 12: الأحد للخميس = 11 يوم · الخطة يوم 29/11 بس
    ok(strpos($r['metrics']['plan_morning']['value'], '1 من 11') === 0, $r['metrics']['plan_morning']['value']);
    throws(function () use ($k) { $k->snapshot_month('2026-12'); }, 'لسه مخلصش');
    $k->fixed_time = strtotime('2026-12-26 08:00:00');
    ok($k->snapshot_month('2026-12') === 1, 'بيتقفل يوم 26');
    update_option('dse_kpi_month_start_day', '1');
});

test('إيميلات الـ KPI: كارت لكل موظف · لوحة الكل للمديرين · الـ SMTP لو رفض بيتسجل · اللي مالوش إيميل بيتخطى · تجربة لإيميلي بس', function () use ($db, $m) {
    if (!function_exists('register_cron_task')) { function register_cron_task($f) {} }
    if (!function_exists('register_activation_hook')) { function register_activation_hook($m, $f) {} }
    if (!function_exists('register_language_files')) { function register_language_files($m, $f = []) {} }
    if (!function_exists('hooks')) { function hooks() { return new class { function add_action($h, $f) {} }; } }
    require_once __DIR__ . '/../modules/dse_kpi/dse_kpi.php';
    $GLOBALS['mails'] = [];
    $GLOBALS['CIStub']->emails_model = new class { public function send_simple_email($to, $sub, $html) { if ($to === 's8@x.com') { return false; } $GLOBALS['mails'][] = [$to, $sub, $html]; return true; } };
    $db->query("UPDATE tblstaff SET email = '' WHERE staffid = 3");
    update_option('dse_kpi_report_ids', '1');
    $db->query("INSERT OR IGNORE INTO tblstaff (staffid, firstname, lastname, email, active, admin) VALUES (1, 'ibrahim', 'khalil', 'ibrahim@x.com', 1, 1)");
    $k = new Dse_kpi_model(); $k->db = $db; $k->studio = $m; $k->fixed_time = strtotime('2028-03-20 10:00:00');
    $log = dse_kpi_send_report($k);
    $to = array_column($GLOBALS['mails'], 0);
    ok(in_array('a@x.com', $to, true) && in_array('s16@x.com', $to, true) && in_array('ibrahim@x.com', $to, true), json_encode($to));
    ok(isset($log['failed']['أندرو أيمن']) && strpos($log['failed']['أندرو أيمن'], 'SMTP') !== false, json_encode($log, JSON_UNESCAPED_UNICODE));
    ok(isset($log['skipped']['ميلاد رياض']), 'مالوش إيميل');
    $saved = json_decode(get_option('dse_kpi_report_log'), true);
    ok(count($saved['sent']) === count($log['sent']) && $saved['sent'], 'السجل اتحفظ');
    $card = array_values(array_filter($GLOBALS['mails'], function ($x) { return $x[0] === 'a@x.com'; }))[0];
    ok(strpos($card[1], 'الـ KPI بتاعك') !== false && strpos($card[2], 'أندرو إسحاق') !== false, 'الكارت بتاعه هو');
    $GLOBALS['mails'] = [];
    $t = dse_kpi_send_report($k, 'ibrahim@x.com');
    ok(count($GLOBALS['mails']) === 1 && $GLOBALS['mails'][0][0] === 'ibrahim@x.com' && $t['test'], 'التجربة لإيميلي بس');
    $db->query("UPDATE tblstaff SET email = 's3@x.com' WHERE staffid = 3");
});

test('تذكير التقييم اليدوي: مين ناقص وإيه البنود · بيختفي لما يتقيّم · النتيجة النهائية بعد القفل', function () use ($db, $m) {
    $k = new Dse_kpi_model(); $k->db = $db; $k->studio = $m; $k->fixed_time = strtotime('2028-05-29 10:00:00');
    $miss = $k->missing_manual('2028-05');
    $by = []; foreach ($miss as $x) { $by[$x['name']] = $x['items']; }
    ok(isset($by['أندرو إسحاق']) && strpos($by['أندرو إسحاق'][0], 'تقييم المدير (10%)') === 0, json_encode($by, JSON_UNESCAPED_UNICODE));
    ok(count($by['ميلاد رياض'] ?? []) === 4, 'HR: المرتبات · الحضور · مراجعة الـ KPI · المدير');
    $r = $k->manual_reminder_html('2028-05');
    ok($r && strpos($r['subject'], 'محتاجين تقييمك اليدوي — فاضل 2 يوم') !== false && strpos($r['html'], 'أندرو إسحاق') !== false, $r['subject'] ?? '');
    $k->save_manual(7, '2028-05', 'manager', 85, 'شغل كويس الشهر ده');
    $by2 = array_column($k->missing_manual('2028-05'), 'name');
    ok(!in_array('أندرو إسحاق', $by2, true), 'اتقيّم ← اختفى');
    $k->fixed_time = strtotime('2028-06-02 10:00:00');
    $k->snapshot_month('2028-05');
    ok($k->is_frozen('2028-05') && !$k->is_frozen('2028-06'));
    $card = $k->staff_card_html(7, '2028-05', true);
    ok(strpos($card, '🏁 نتيجة الـ KPI النهائية') !== false && strpos($card, 'الشهر اتقفل') !== false, 'الكارت النهائي');
});

test('تذكير مارينا بيتبعت ويتسجل (مين وصله · التصعيد لإبراهيم)', function () use ($db, $m) {
    $k = new Dse_kpi_model(); $k->db = $db; $k->studio = $m; $k->fixed_time = strtotime('2028-03-26 09:30:00');
    $GLOBALS['mails'] = [];
    update_option('dse_kpi_rating_ask_ids', '16'); update_option('dse_kpi_rating_escalate_ids', '1'); update_option('dse_kpi_rating_escalate_days', '5');
    $log = dse_kpi_send_digest($k, true);
    $to  = array_column($GLOBALS['mails'], 0);
    ok($log['count'] >= 1 && in_array('s16@x.com', $to, true) && in_array('ibrahim@x.com', $to, true) && $log['escalated'], json_encode($log, JSON_UNESCAPED_UNICODE));
    ok(json_decode(get_option('dse_kpi_digest_log'), true)['count'] === $log['count'], 'السجل');
    $h = renderk('ratings', ['pending' => $k->pending_ratings(), 'recent' => [], 'staff' => q('SELECT staffid, firstname, lastname FROM tblstaff'), 'since' => '']);
    ok(strpos($h, 'آخر تذكير') !== false && strpos($h, 'ابعت التذكير لمارينا دلوقتي') !== false, 'السجل والزرار في صفحة التقييمات');
});

test('مهامك النهارده: كل موظف بيوصله اللي متأخر عليه بس (تاسكات · خطة اليوم · خطط · تقييمات · تنبيهات) + ملخص للمدير', function () use ($db, $m, $task) {
    $k = new Dse_kpi_model(); $k->db = $db; $k->studio = $m; $k->fixed_time = strtotime('2028-03-22 09:30:00'); // الأربع
    $task(7, 'مونتاج متأخر جدًا', '2028-03-19 09:00:00', '2028-03-20');
    $t7 = $k->todo(7);
    $titles = array_column($t7, 'title');
    ok(count(array_filter($titles, function ($x) { return strpos($x, 'تاسكات متأخرة') !== false; })) === 1, json_encode($titles, JSON_UNESCAPED_UNICODE));
    $late = array_values(array_filter($t7, function ($x) { return strpos($x['title'], 'متأخرة') !== false; }))[0];
    ok(strpos(implode(' ', $late['items']), 'مونتاج متأخر جدًا — كان ميعادها 20/03') !== false && strpos($late['impact'], 'الالتزام بالديدلاين (25%') === 0, json_encode($late, JSON_UNESCAPED_UNICODE));
    ok(in_array('🗓 خطة اليوم', $titles, true), 'تذكير خطة اليوم');
    $t16 = array_column($k->todo(16), 'title');
    ok((bool) array_filter($t16, function ($x) { return strpos($x, 'فيديوهات من غير رأي العميل') !== false; }), json_encode($t16, JSON_UNESCAPED_UNICODE));
    $t15 = array_column($k->todo(15), 'title');
    ok(!array_filter($t15, function ($x) { return strpos($x, 'فيديوهات من غير رأي العميل') !== false; }), 'مادونا مالهاش التقييمات');
    $html = $k->todo_html(7, $t7);
    ok(strpos($html, 'بتنقّص الـ KPI بتاعك') !== false && strpos($html, 'مونتاج متأخر جدًا') !== false);
    $GLOBALS['mails'] = [];
    $log = dse_kpi_send_todo($k);
    $to  = array_column($GLOBALS['mails'], 0);
    ok(in_array('a@x.com', $to, true) && in_array('ibrahim@x.com', $to, true) && in_array('أندرو إسحاق', $log['sent'], true), json_encode([$to, $log], JSON_UNESCAPED_UNICODE));
    $mgr = array_values(array_filter($GLOBALS['mails'], function ($x) { return $x[0] === 'ibrahim@x.com'; }))[0];
    ok(strpos($mgr[1], 'موظف عندهم حاجات متأخرة') !== false && strpos($mgr[2], 'أندرو إسحاق') !== false, 'ملخص المدير');
    ok(json_decode(get_option('dse_kpi_todo_log'), true)['sent'] === $log['sent']);
});

test('دمج عميل متكرر: كل حاجته بتتنقل للأساسي (باقات · رصيد · بوستات · خطط · جروب) والمكرر بيتشال من الاستوديو', function () use ($m, $db) {
    $m->fixed_time = strtotime('2028-06-05 10:00:00');
    $db->insert('tblclients', ['company' => 'د/مكرر الأساسي']); $a = $db->insert_id();
    $db->insert('tblclients', ['company' => 'د/مكرر التاني']); $b = $db->insert_id();
    $pa = $m->create_package($a, 'أ', 5000, '2028-06-01', 30, ['reel' => 8]);
    $pb = $m->create_package($b, 'ب', 6000, '2028-06-02', 30, ['reel' => 10, 'design' => 4]);
    $m->publish_post($b, 'reel', 'https://instagram.com/p/dup1');
    $m->save_client_wa($b, ['wa_group_jid' => '120363000000000999@g.us', 'specialty' => 'dentist']);
    $m->save_client_wa($a, ['wa_phone' => '201000000001']);
    $planA = $m->content_plan($a, '2028-06'); $planB = $m->content_plan($b, '2028-06');
    $m->save_content_item($planB['id'], ['publish_date' => '2028-06-10', 'topic' => 'موضوع من المكرر']);
    $m->save_content_item($planA['id'], ['publish_date' => '2028-06-11', 'topic' => 'موضوع من الأساسي']);
    $codeB = dse_client_code($b);
    throws(function () use ($m, $a) { $m->merge_clients($a, $a, 'x'); }, 'نفس العميل');
    throws(function () use ($m, $a, $b) { $m->merge_clients($b, $a, 'C999'); }, 'للتأكيد اكتب كود العميل المكرر');
    ok($m->client_id_from_code(strtolower($codeB)) === $b && $m->client_id_from_code((string) $b) === $b);
    $n = $m->merge_clients($b, $a, $codeB);
    ok($n['packages'] === 1 && $n['posts'] === 1 && $n['from_code'] === $codeB, json_encode($n, JSON_UNESCAPED_UNICODE));
    ok(count(q('SELECT id FROM tbldse_packages WHERE clientid = ?', [$a])) === 2 && !q('SELECT id FROM tbldse_packages WHERE clientid = ?', [$b]), 'الباقات');
    ok(count(q('SELECT id FROM tbldse_posts WHERE clientid = ?', [$a])) === 1, 'البوستات');
    $x = q('SELECT * FROM tbldse_clients WHERE clientid = ?', [$a])[0];
    ok($x['wa_group_jid'] === '120363000000000999@g.us' && $x['specialty'] === 'dentist' && $x['wa_phone'] === '201000000001' && !q('SELECT clientid FROM tbldse_clients WHERE clientid = ?', [$b]), json_encode($x, JSON_UNESCAPED_UNICODE));
    $plans = q("SELECT id FROM tbldse_content_plans WHERE clientid IN (?, ?) AND month = '2028-06'", [$a, $b]);
    ok(count($plans) === 1 && count(q('SELECT id FROM tbldse_content_items WHERE plan_id = ? AND clientid = ?', [$plans[0]['id'], $a])) === 2, 'خطة واحدة فيها مواضيع الاتنين');
    foreach (dse_studio_schema() as $t => $def) { foreach ($def['cols'] as $c) { if (strpos($c, '`clientid`') === 0) { ok(!q('SELECT 1 FROM tbl' . $t . ' WHERE clientid = ?', [$b]), $t . ' لسه فيه المكرر'); } } }
    $bal = $m->balance(q('SELECT id FROM tbldse_packages WHERE id = ?', [$pb])[0]['id']);
    ok(isset($bal['reel']), 'رصيد الباقة اتنقل معاها');
    // Perfex: الفواتير بتتنقل · المشاريع بتمنع المسح
    $db->insert('tblinvoices', ['clientid' => $b, 'total' => 100, 'status' => 2, 'date' => '2028-06-01']);
    $r = $m->merge_perfex_records($b, $a);
    ok($r['moved'] === ['1 فاتورة'] && !q('SELECT id FROM tblinvoices WHERE clientid = ?', [$b]), json_encode($r, JSON_UNESCAPED_UNICODE));
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
});

test('خطة المحتوى ماشية بفترة الباقة (17/12 → 16/1) مش بالشهر', function () use ($m, $db) {
    $m->fixed_time = strtotime('2028-12-17 10:00:00');
    $db->insert('tblclients', ['company' => 'د/فترة الباقة']); $c = $db->insert_id();
    $pkg = $m->create_package($c, 'Growth', 8000, '2028-12-17', 31, ['reel' => 8]);
    $end = q('SELECT end_date FROM tbldse_packages WHERE id = ?', [$pkg])[0]['end_date'];
    [$a, $b] = $m->plan_range($c, '2028-12');
    ok($a === '2028-12-17' && $b === $end && $b >= '2029-01-15', $a . ' → ' . $b);
    // يناير: بيبدأ بعد آخر يوم في باقة ديسمبر
    [$ja, $jb] = $m->plan_range($c, '2029-01');
    ok($ja === date('Y-m-d', strtotime($end) + 86400) && $jb === '2029-01-31', $ja . ' → ' . $jb);
    ok($m->plan_month_for_date($c, '2029-01-10') === '2028-12', '10/1 تبع خطة ديسمبر');
    ok($m->plan_month_for_date($c, '2028-12-20') === '2028-12');
    ok($m->plan_month_for_date($c, '2029-01-31') === '2029-01');
    // عميل من غير باقة ← الشهر كله
    $db->insert('tblclients', ['company' => 'د/من غير باقة']); $c2 = $db->insert_id();
    ok($m->plan_range($c2, '2028-12') === ['2028-12-01', '2028-12-31']);
    // املا الشهر: من 17/12 لحد آخر الباقة (الأحد ريل)
    $p = $m->content_plan($c, '2028-12', true);
    $m->save_publish_slots($c, [0 => 'reel']);
    $n = $m->fill_plan_from_schedule($p['id']);
    $dates = array_column($m->content_items($p['id']), 'publish_date');
    ok(min($dates) >= '2028-12-17' && max($dates) > '2028-12-31' && max($dates) <= $end, json_encode($dates));
    // موضوع يوم 10/1 بيتحفظ في خطة ديسمبر · يوم 10/12 مرفوض
    ok($m->save_content_item($p['id'], ['publish_date' => '2029-01-10', 'type' => 'reel', 'pillar' => 'educational', 'topic' => 'x']) > 0);
    throws(function () use ($m, $p) { $m->save_content_item($p['id'], ['publish_date' => '2028-12-10', 'type' => 'reel', 'pillar' => 'educational', 'topic' => 'x']); }, 'فترة الخطة');
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
});

test('بطاقة العميل: جه كام مرة · مجاش · محجوز · المدفوع والباقي · القسط الجاي والمتأخر (في الصفحة وفي تاب Perfex)', function () use ($m, $db) {
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
    $db->insert('tblclients', ['company' => 'د/بطاقة']); $c = $db->insert_id();
    $pkg = $m->create_package($c, 'Growth', 6000, '2026-11-01', 30, ['reel' => 6]);
    $m->record_payment($pkg, 3000, '2026-11-01', null, 'مقدم'); // 50% ← الباقة بتتفعل
    $m->add_installment($pkg, '2026-10-20', 1500, 'قسط 1');
    $m->add_installment($pkg, '2026-12-01', 1500, 'قسط 2');
    $s1 = $m->book_session($c, $m->studios()[0]['id'], '2026-11-05 12:00', 'reel', 2);
    $s2 = $m->book_session($c, $m->studios()[0]['id'], '2026-11-08 12:00', 'reel', 1);
    $s3 = $m->book_session($c, $m->studios()[0]['id'], '2026-11-20 12:00', 'reel', 1);
    $m->fixed_time = strtotime('2026-11-09 10:00:00');
    $m->complete_session($s1, 2);
    $m->mark_no_show($s2);
    $r = $m->client_report($c);
    ok($r['visits']['done'] === 1 && $r['visits']['no_show'] === 1 && $r['visits']['booked'] === 1 && $r['visits']['shot'] == 2 && substr((string) $r['visits']['last_done'], 0, 10) === '2026-11-05', json_encode($r['visits']));
    $mo = $r['money'];
    ok($mo['packages'] === 1 && $mo['price'] == 6000 && $mo['paid'] == 3000 && $mo['left'] == 3000, json_encode($mo));
    ok($mo['unpaid_count'] === 2 && $mo['overdue'] === 1 && $mo['overdue_amount'] == 1500 && $mo['next']['due_date'] === '2026-10-20' && $mo['next']['state'] === 'overdue' && $mo['next']['amount'] == 1500, json_encode($mo['next']));
    // الملخص بيرجع البطاقة · والصفحة بتعرضها بالتابات
    $sum = $m->client_summary($c);
    ok(isset($sum['report']['visits']) && $sum['report']['money']['left'] == 3000);
    $one = function ($f) use ($sum) { $o = []; foreach ($sum['packages'] as $p) { $o[$p['id']] = $f($p); } return $o; };
    $h = render('client', $sum + ['studios' => $m->studios(), 'staff' => [], 'sessions' => $m->client_sessions($c), 'scripts' => [], 'posts' => [], 'outbox' => [], 'invoices' => [],
        'balances' => $one(function ($p) use ($m) { return $m->balance($p['id']); }), 'pkg_invoices' => $one(function ($p) use ($m) { return $m->package_invoices($p['id']); }),
        'pkg_events' => $one(function ($p) use ($m) { return $m->package_events($p['id']); }), 'pkg_paid' => $one(function ($p) use ($m) { return $m->package_paid_amount($p); }),
        'pkg_busy' => $one(function ($p) use ($m) { return $m->package_has_activity($p['id']); }), 'pkg_payments' => $one(function ($p) use ($m) { return $m->package_payments($p['id']); }),
        'pkg_installments' => $one(function ($p) use ($m) { return $m->package_installments($p['id']); }), 'pkg_services' => [], 'free_invoices' => [], 'pay_modes' => $m->payment_modes(), 'data_counts' => $m->client_data_counts($c), 'slots' => [], 'runways' => []]);
    file_put_contents(sys_get_temp_dir() . '/dse_client_card.html', $h);
    ok(strpos($h, 'مرة جه يصوّر') !== false && strpos($h, 'مجاش 1') !== false && strpos($h, 'محجوز 1') !== false, 'الزيارات في البطاقة');
    ok(strpos($h, 'باقي عليه') !== false && strpos($h, 'مدفوع 3,000') !== false && strpos($h, '3,000') !== false, 'الفلوس في البطاقة');
    ok(strpos($h, 'القسط الجاي') !== false && strpos($h, 'فاضل 2 قسط') !== false && strpos($h, '1 متأخر') !== false, 'الأقساط في البطاقة');
    ok(strpos($h, 'id="tab-pkg"') !== false && strpos($h, 'id="tab-sessions"') !== false && strpos($h, 'id="book"') !== false && strpos($h, 'id="packages"') !== false && strpos($h, 'id="publish-slots"') !== false, 'التابات والروابط القديمة شغالة');
    ok(strpos($h, '⚙️ إدارة الباقة') !== false && strpos($h, 'سجّل الدفعة') !== false && strpos($h, '📜 سجل الباقة') !== false && strpos($h, 'مقدم') !== false, 'الفورمات اتلمّت تحت إدارة الباقة والسجل');
    ok(strpos($h, 'name="amount" min="1" max="3000" step="0.01" value="1500"') !== false, 'المبلغ الافتراضي في سجّل دفعة = القسط الجاي');
    ok(strpos($h, ': · ') === false);
    // باقة تانية مفتوحة (4 ساعات فيديو) ← الكارت فوق بيجمع الاتنين ومش بيعرض الأنواع اللي رصيدها 0
    $pkg2 = $m->create_package($c, 'Customize', 5000, '2026-11-20', 7, ['trainer_hours' => 4]);
    $sum2 = $m->client_summary($c);
    $two = function ($f) use ($sum2) { $o = []; foreach ($sum2['packages'] as $p) { $o[$p['id']] = $f($p); } return $o; };
    $h2 = render('client', $sum2 + ['studios' => $m->studios(), 'staff' => [], 'sessions' => [], 'scripts' => [], 'posts' => [], 'outbox' => [], 'invoices' => [],
        'balances' => $two(function ($p) use ($m) { return $m->balance($p['id']); }), 'pkg_invoices' => $two(function ($p) use ($m) { return $m->package_invoices($p['id']); }),
        'pkg_events' => $two(function ($p) use ($m) { return $m->package_events($p['id']); }), 'pkg_paid' => $two(function ($p) use ($m) { return $m->package_paid_amount($p); }),
        'pkg_busy' => $two(function ($p) use ($m) { return $m->package_has_activity($p['id']); }), 'pkg_payments' => $two(function ($p) use ($m) { return $m->package_payments($p['id']); }),
        'pkg_installments' => $two(function ($p) use ($m) { return $m->package_installments($p['id']); }), 'pkg_services' => [], 'free_invoices' => [], 'pay_modes' => $m->payment_modes(), 'slots' => [], 'runways' => []]);
    ok(strpos($h2, 'فاضل من 2 باقات') !== false && strpos($h2, '<b>4</b> ساعة') !== false && strpos($h2, '<b>2</b> ريل') !== false && strpos($h2, '<b>0</b> تصميم') === false, 'الكارت بيجمع الباقتين');
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
});

test('تصحيح حر (أدمن): إجمالي أقل من المستخدم · "اتستخدم" بيتظبط بالفرق · تواريخ وسعر وحالة من غير فحص · السبب إجباري · بيتسجل في السجل', function () use ($m, $db) {
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
    $db->insert('tblclients', ['company' => 'د/تصحيح']); $c = $db->insert_id();
    $pkg = $m->create_package($c, 'Growth', 8000, '2026-11-01', 30, ['reel' => 8]);
    $m->record_payment($pkg, 4000, '2026-11-01');
    $s1 = $m->book_session($c, $m->studios()[0]['id'], '2026-11-03 12:00', 'reel', 4);
    $m->fixed_time = strtotime('2026-11-04 10:00:00');
    $m->complete_session($s1, 4); // اتستخدم 4 (السيستم سجّلها مرتين مثلًا)
    $s2 = $m->book_session($c, $m->studios()[0]['id'], '2026-11-10 12:00', 'reel', 2); // محجوز 2
    // الترقية العادية بترفض أقل من المستخدم + المحجوز
    throws(function () use ($m, $pkg) { $m->upgrade_package($pkg, ['reel' => 5], 8000); }, 'مينفعش أقل من');
    // التصحيح الحر: من غير سبب مرفوض
    throws(function () use ($m, $pkg) { $m->fix_package($pkg, ['items' => ['reel' => 5]]); }, 'سبب التصحيح');
    // ينزّل الإجمالي لـ 5 ويخلي المستخدم 2 ويعدّل السعر والتواريخ والحالة
    $st = $m->fix_package($pkg, ['items' => ['reel' => 5], 'used' => ['reel' => 2], 'price' => 6000, 'start_date' => '2026-10-25', 'end_date' => '2026-12-10', 'status' => 'active', 'grace_days' => 7, 'note' => 'السيستم سجّل الجلسة مرتين']);
    ok($st === 'active');
    $b = $m->balance($pkg)['reel'];
    ok($b['total'] == 5 && $b['used'] == 2 && $b['reserved'] == 2 && $b['remaining'] == 1, json_encode($b));
    $p = $m->package($pkg);
    ok($p['price'] == 6000 && $p['start_date'] === '2026-10-25' && $p['end_date'] === '2026-12-10' && $p['status'] === 'active' && (int) $p['grace_days'] === 7, json_encode($p));
    $adj = q("SELECT * FROM tbldse_usage WHERE package_id = ? AND reason = 'adjust'", [$pkg]);
    ok(count($adj) === 1 && (float) $adj[0]['qty'] == -2 && strpos($adj[0]['note'], 'تصحيح: السيستم') === 0, json_encode($adj));
    $ev = q("SELECT * FROM tbldse_package_events WHERE package_id = ? AND event = 'fix'", [$pkg]);
    ok(count($ev) === 1 && strpos($ev[0]['note'], 'اتستخدم 4←2') !== false && strpos($ev[0]['note'], 'الحالة') === false && (float) $ev[0]['new_price'] == 6000, json_encode($ev));
    // الجلسات زي ما هي — مفيش حاجة اتمسحت
    ok(count(q("SELECT id FROM tbldse_sessions WHERE package_id = ? AND status <> 'cancelled'", [$pkg])) === 2);
    // يرجّع المستخدم لفوق تاني (الفرق موجب) ويقفل الباقة بإيده
    $m->fix_package($pkg, ['used' => ['reel' => 3], 'status' => 'expired', 'note' => 'رجّعت واحدة']);
    ok($m->balance($pkg)['reel']['used'] == 3 && $m->package($pkg)['status'] === 'expired');
    // الصفحة فيها الفورم للأدمن ومسجّلة التصحيح
    $sum = $m->client_summary($c);
    $one = function ($f) use ($sum) { $o = []; foreach ($sum['packages'] as $p) { $o[$p['id']] = $f($p); } return $o; };
    $h = render('client', $sum + ['studios' => $m->studios(), 'staff' => [], 'sessions' => [], 'scripts' => [], 'posts' => [], 'outbox' => [], 'invoices' => [],
        'balances' => $one(function ($p) use ($m) { return $m->balance($p['id']); }), 'pkg_invoices' => $one(function ($p) use ($m) { return $m->package_invoices($p['id']); }),
        'pkg_events' => $one(function ($p) use ($m) { return $m->package_events($p['id']); }), 'pkg_paid' => $one(function ($p) use ($m) { return $m->package_paid_amount($p); }),
        'pkg_busy' => $one(function ($p) use ($m) { return $m->package_has_activity($p['id']); }), 'free_invoices' => [], 'pay_modes' => $m->payment_modes()]);
    ok(strpos($h, 'تصحيح حر (أدمن)') !== false && strpos($h, 'name="used[reel]"') !== false && strpos($h, 'name="items[reel]"') !== false && strpos($h, '🛠 تصحيح') !== false && strpos($h, 'اتستخدم 4←2') !== false, 'فورم التصحيح الحر وسجله');
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
});

test('باقتين شغالين: الحجز بيتخصم من اللي فيها رصيد (القديمة فيها 0 ساعة والجديدة فيها 4) · ولو مفيش الرسالة بتقول كل باقة فاضل فيها كام', function () use ($m, $db) {
    $m->fixed_time = strtotime('2026-12-20 10:00:00');
    $db->insert('tblclients', ['company' => 'هناء']); $c = $db->insert_id();
    $old = $m->create_package($c, 'Customize', 30000, '2026-11-17', 30, ['podcast' => 1]);   // لحد 16/12 → في السماح، فيها حلقة بس
    $m->record_payment($old, 30000, '2026-11-17');
    $new = $m->create_package($c, 'Customize', 10000, '2026-12-20', 8, ['trainer_hours' => 4]);
    $m->record_payment($new, 5000, '2026-12-20');
    ok((int) $m->active_package($c)['id'] === $old, 'القديمة هي اللي بتخلص الأول');
    // قبل كده: "الرصيد مش مكفي: فاضل 0 ساعة" — دلوقتي بيحجز على الجديدة
    $sid = $m->book_session($c, $m->studios()[0]['id'], '2026-12-22 12:00', 'trainer_hours', 2);
    ok((int) q('SELECT package_id FROM tbldse_sessions WHERE id = ?', [$sid])[0]['package_id'] === $new, 'اتحجزت على الباقة الجديدة');
    ok($m->balance($new)['trainer_hours']['reserved'] == 2);
    // الحلقة لسه بتتحجز من القديمة (في السماح)
    $pid = $m->book_session($c, $m->studios()[0]['id'], '2026-12-23 12:00', 'podcast', 1);
    ok((int) q('SELECT package_id FROM tbldse_sessions WHERE id = ?', [$pid])[0]['package_id'] === $old, 'الحلقة من القديمة');
    // أكتر من الموجود في الاتنين ← رسالة بتشرح كل باقة
    throws(function () use ($m, $c) { $m->book_session($c, $m->studios()[0]['id'], '2026-12-24 12:00', 'trainer_hours', 3); }, 'فاضل 2 ساعة ومحجوز 2');
    try { $m->book_session($c, $m->studios()[0]['id'], '2026-12-24 12:00', 'trainer_hours', 3); } catch (Exception $e) { ok(strpos($e->getMessage(), 'مفيش باقة فيها 3 ساعة') === 0 && strpos($e->getMessage(), 'مفيهاش') !== false, $e->getMessage()); }
    // المعاينة بتقول الرصيد من الباقة الصح
    ok($m->preview_booking($c, 'trainer_hours', 1)['remaining'] == 2);
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
});

test('تفعيل على وعد دفع: نحجز ونصوّر قبل ما يدفع · قسط يوم الوعد · الميعاد عدّى ← مفيش حجز جديد · دفع ← الوعد يتقفل', function () use ($m, $db) {
    $m->fixed_time = strtotime('2026-12-20 10:00:00');
    $db->insert('tblclients', ['company' => 'سامح']); $c = $db->insert_id();
    $p = $m->create_package($c, 'Pro', 12000, '2026-12-20', 30, ['reel' => 8, 'trainer_hours' => 4]);
    throws(function () use ($m, $c) { $m->book_session($c, $m->studios()[0]['id'], '2026-12-21 12:00', 'trainer_hours', 1); }, 'على وعد دفع');
    throws(function () use ($m, $p) { $m->activate_on_promise($p, '2026-12-19', 6000); }, 'النهارده أو بعد كده');
    throws(function () use ($m, $p) { $m->activate_on_promise($p, '2027-01-20', 6000); }, 'أقصى وعد 14 يوم');
    throws(function () use ($m, $p) { $m->activate_on_promise($p, '2026-12-23', 20000); }, 'أكبر من الباقي');
    $msg = $m->activate_on_promise($p, '2026-12-23', 6000, 'هيحوّل إنستاباي');
    ok(strpos($msg, 'تقدر تحجز') !== false, $msg);
    $pk = $m->package($p);
    ok($pk['status'] === 'active' && $pk['promise_date'] === '2026-12-23' && (float) $pk['promise_target'] == 6000);
    ok($m->promise_state($pk) === 'waiting');
    $ins = $m->package_installments($p);
    ok(count($ins) === 1 && $ins[0]['due_date'] === '2026-12-23' && (float) $ins[0]['amount'] == 6000, 'قسط يوم الوعد');
    ok(!$m->check_payment_due($p), 'مفيش تنبيه "لازم يدفع" قبل ميعاد الوعد');
    $s1 = $m->book_session($c, $m->studios()[0]['id'], '2026-12-21 12:00', 'trainer_hours', 1);
    ok($s1 > 0, 'اتحجز قبل الدفع');
    $sum = $m->client_summary($c);
    $pi = $pe = $pp = $pb = $balances = [];
    foreach ($sum['packages'] as $x) { $balances[$x['id']] = $m->balance($x['id']); $pi[$x['id']] = $m->package_invoices($x['id']); $pe[$x['id']] = $m->package_events($x['id']); $pp[$x['id']] = $m->package_paid_amount($x); $pb[$x['id']] = $m->package_has_activity($x['id']); }
    $html = render('client', $sum + ['studios' => $m->studios(), 'staff' => [], 'sessions' => $m->client_sessions($c), 'scripts' => [], 'posts' => [],
        'outbox' => [], 'invoices' => [], 'balances' => $balances, 'pkg_invoices' => $pi, 'pkg_events' => $pe, 'pkg_paid' => $pp, 'pkg_busy' => $pb, 'free_invoices' => [], 'pay_modes' => $m->payment_modes(), 'pkg_payments' => []]);
    ok(strpos($html, '🤝 على وعد دفع 6,000') !== false || strpos($html, '⛔ كان واعد يدفع 6,000') !== false && strpos($html, 'مدّ وعد الدفع') !== false && strpos($html, 'promise_package/') !== false, 'الليبل وفورم مدّ الوعد');
    $db->insert('tblclients', ['company' => 'شغال']); $c2 = $db->insert_id();
    $p2 = $m->create_package($c2, 'Pro', 5000, '2026-12-20', 30, ['reel' => 4]); $m->record_payment($p2, 5000, '2026-12-20');
    throws(function () use ($m, $p2) { $m->activate_on_promise($p2, '2026-12-25', 1000); }, 'شغالة خلاص');
    // الميعاد عدّى ومدفعش
    $m->fixed_time = strtotime('2026-12-24 10:00:00');
    ok($m->promise_state($m->package($p)) === 'broken');
    throws(function () use ($m, $c) { $m->book_session($c, $m->studios()[0]['id'], '2026-12-26 12:00', 'trainer_hours', 1); }, 'ومدفعش');
    ok(q('SELECT status FROM tbldse_sessions WHERE id = ?', [$s1])[0]['status'] === 'booked', 'الحجز القديم فاضل');
    ok(count($m->check_installments()) >= 1, 'تنبيه قسط متأخر');
    // مدّ الوعد (أدمن): نفس القسط بيتعدل
    $m->activate_on_promise($p, '2026-12-27', '');
    ok(count($m->package_installments($p)) === 1 && $m->package_installments($p)[0]['due_date'] === '2026-12-27', 'القسط اتعدل مش اتكرر');
    ok($m->promise_state($m->package($p)) === 'waiting');
    $m->book_session($c, $m->studios()[0]['id'], '2026-12-26 12:00', 'trainer_hours', 1);
    // دفع ← الوعد يتقفل ويتسجل
    $m->fixed_time = strtotime('2026-12-26 10:00:00');
    $m->record_payment($p, 6000, '2026-12-26');
    $m->sync_package_status($p);
    $pk = $m->package($p);
    ok($pk['promise_date'] === null && $pk['status'] === 'active', 'الوعد اتقفل والباقة شغالة');
    $ev = array_column($m->package_events($p), 'event');
    ok(in_array('promise', $ev, true) && in_array('promise_extend', $ev, true) && in_array('promise_kept', $ev, true), implode(',', $ev));
    ok(!array_filter($m->package_installments($p), function ($x) { return $x['state'] !== 'paid'; }), 'قسط الوعد مبقاش متأخر');
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
});

test('إنقاذ ميعاد الريل: مفيش تصوير ← تنبيه لمادونا ومارينا · سكربت للجروب · فويس ← ريل بيتخصم · مفيش فويس ← تصميم مبيتخصمش وبيقفل الميعاد · KPI مارينا', function () use ($m, $db, $k) {
    global $OPTIONS, $STAFF;
    $old_roles = $OPTIONS['dse_kpi_roles'] ?? null;
    $OPTIONS['dse_kpi_roles'] = json_encode(['15' => 'content', '16' => 'account']);
    $m->fixed_time = strtotime('2029-01-07 10:00:00'); // أحد
    $k->fixed_time = $m->fixed_time;
    $db->insert('tblclients', ['company' => 'د. رامي']); $c = $db->insert_id();
    $m->save_client_wa($c, ['wa_group_jid' => '120363000000099@g.us']);
    $p = $m->create_package($c, 'Pro', 8000, '2029-01-01', 30, ['reel' => 8, 'design' => 0.5]);
    $m->record_payment($p, 8000, '2029-01-01');
    $m->save_publish_slots($c, [2 => 'reel', 4 => 'reel']); // التلات والخميس
    $new = $m->check_slot_rescue();
    $rs  = $m->rescues($c, true);
    ok(count($rs) === 1 && $rs[0]['slot_day'] === '2029-01-09' && $rs[0]['deadline'] === '2029-01-08', 'الخميس لسه بعد 3 أيام: ' . json_encode(array_column($rs, 'slot_day')));
    ok(count($new) === 2);
    ok(!$m->check_slot_rescue(), 'مبيتكررش');
    $m->fixed_time = strtotime('2029-01-08 10:00:00');
    $m->check_slot_rescue();
    $rs = $m->rescues($c, true);
    ok(count($rs) === 2 && $rs[1]['slot_day'] === '2029-01-11');
    $keys = array_column(q('SELECT alert_key FROM tbldse_alerts WHERE clientid = ?', [$c]), 'alert_key');
    ok(count(array_keys($keys, 'rescue_script')) === 2 && count(array_keys($keys, 'rescue_chase')) >= 2, implode(',', $keys));
    ok($m->rescue_chase_ids() === [16], 'التنبيه لمارينا من دور الـ KPI');
    // مادونا بتبعت السكربت · مارينا بتكلمه
    $STAFF = 15; $m->rescue_action($rs[0]['id'], 'send_script', ['title' => '3 أخطاء', 'body' => 'أول خطأ…']);
    $ob = q("SELECT body, manual FROM tbldse_wa_outbox WHERE clientid = ? AND msg_key = 'voice_request'", [$c]);
    ok(count($ob) === 1 && strpos($ob[0]['body'], 'أول خطأ') !== false && strpos($ob[0]['body'], 'الأربع') === false && (int) $ob[0]['manual'] === 1, $ob[0]['body'] ?? '');
    $STAFF = 16; $m->rescue_action($rs[0]['id'], 'chased', ['note' => 'هيبعت بالليل']);
    $m->rescue_action($rs[0]['id'], 'voice');
    ok($m->rescue($rs[0]['id'])['status'] === 'voice');
    ok(!q("SELECT id FROM tbldse_alerts WHERE dedupe_key LIKE ? AND handled_at IS NULL", ['rescue:' . $rs[0]['id'] . ':%']), 'تنبيهات الميعاد اتقفلت');
    // يوم التلات: مادونا بتنزّل الريل على الفويس ← بيتخصم ريل
    $m->fixed_time = strtotime('2029-01-09 18:00:00');
    $before = $m->balance($p)['reel']['used'];
    $STAFF = 15; $pid = $m->publish_post($c, 'reel', 'https://instagram.com/p/v1');
    ok($m->balance($p)['reel']['used'] == $before + 1, 'ريل الفويس اتخصم');
    ok(q('SELECT source FROM tbldse_posts WHERE id = ?', [$pid])[0]['source'] === 'voice');
    $x = $m->rescue($rs[0]['id']);
    ok($x['status'] === 'done' && $x['outcome'] === 'reel_voice' && (int) $x['post_id'] === $pid);
    // الخميس: محدش بعت ← يوم الأربع آخر يوم ← تنبيه · الخميس ← تصميم
    $m->fixed_time = strtotime('2029-01-10 09:00:00');
    $m->check_slot_rescue();
    ok((bool) q("SELECT id FROM tbldse_alerts WHERE dedupe_key = ?", ['rescue:' . $rs[1]['id'] . ':last']), 'تنبيه آخر يوم');
    $m->fixed_time = strtotime('2029-01-11 09:00:00');
    $m->check_slot_rescue();
    ok($m->rescue($rs[1]['id'])['status'] === 'design');
    ok((bool) q("SELECT id FROM tbldse_alerts WHERE dedupe_key = ? AND priority = 'urgent'", ['rescue:' . $rs[1]['id'] . ':design']));
    $dbefore = $m->balance($p)['design']['used'];
    $did = $m->publish_post($c, 'design', 'https://instagram.com/p/d1');
    ok($m->balance($p)['design']['used'] == $dbefore, 'التصميم البديل مااتخصمش');
    ok(q('SELECT source FROM tbldse_posts WHERE id = ?', [$did])[0]['source'] === 'sub');
    $due = array_values(array_filter($m->due_today(), function ($d) use ($c) { return (int) $d['clientid'] === $c; }));
    ok($due && $due[0]['done'], 'ميعاد الريل اتقفل بالتصميم');
    ok($m->rescue($rs[1]['id'])['outcome'] === 'design');
    // KPI مارينا: الأول فويس = 1 · التاني مبعتش بس هي كلّمته بعد ما الإنقاذ اتفتح (يوم 8) = نص ← 75%
    $k->fixed_time = strtotime('2029-01-12 10:00:00'); $m->fixed_time = $k->fixed_time;
    $r = $k->compute(16, '2029-01')['metrics']['rescue'] ?? null;
    ok($r && abs($r['score'] - 75) < 0.01, json_encode($r, JSON_UNESCAPED_UNICODE));
    $STAFF = 1;
    $html = render('publishing', ['clients' => [], 'recent' => [], 'selected' => 0, 'due' => [], 'rescues' => $m->rescues()]);
    ok(strpos($html, 'مواعيد ريل محتاجة إنقاذ') !== false && strpos($html, 'تصميم بدل الريل') !== false);
    $OPTIONS['dse_kpi_roles'] = $old_roles;
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
});

test('متابعة التحصيل: ملخص لمارينا (إيميل + جرس + واتساب لرقمها) · بيسيب يومين شغل ويفكّر · الجمعة والسبت وبرا 9-5 مفيش · المد بيسكّت لحد ميعاده ويفكّر يومها · رسالة بروفيشنال للعميل', function () use ($m, $db, &$sent) {
    global $OPTIONS;
    $keep = [$OPTIONS['dse_wa_enabled'] ?? null, $OPTIONS['dse_kpi_roles'] ?? null];
    update_option('dse_wa_enabled', '1');
    $OPTIONS['dse_kpi_roles'] = json_encode(['16' => 'account']);
    if (!$db->field_exists('duedate', 'tblinvoices')) { $db->pdo->exec('ALTER TABLE tblinvoices ADD COLUMN duedate TEXT'); }
    $db->insert('tblclients', ['company' => 'د. نادر']); $c = $db->insert_id();
    $m->save_client_wa($c, ['wa_group_jid' => '120363000000077@g.us']);
    $p = $m->create_package($c, 'Growth', 6000, '2029-02-01', 30, ['reel' => 4]);
    $db->insert('tblinvoices', ['clientid' => $c, 'total' => 6000, 'status' => 1, 'number' => 321, 'date' => '2029-02-01', 'duedate' => '2029-02-05']); $inv = $db->insert_id();
    $m->link_invoice($p, $inv);
    $at = function ($cairo) use ($m) { $m->fixed_time = (new DateTime($cairo, new DateTimeZone('Africa/Cairo')))->getTimestamp(); };
    $at('2029-02-01 12:00');
    ok(!$m->collections(true) || !in_array($inv, array_map('intval', array_column($m->collections(true), 'id')), true), 'باقة لسه مادفعتش ← مش في التحصيل (في "محتاج يجدد")');
    $m->record_payment($p, 3000, '2029-02-01'); // دفع النص ← الباقي محتاج يتحصل
    $mine = function () use ($m, $inv) { return array_values(array_filter($m->collections(true), function ($x) use ($inv) { return (int) $x['id'] === $inv; })); };
    $picked = function ($r) use ($inv) { return $r && in_array($inv, array_map('intval', array_column($r['items'], 'id')), true); };
    // اللي مايدخلش: عميل مالوش باقة · فاتورة قديمة مش على باقة لعميل شغال
    $db->insert('tblclients', ['company' => 'عميل قديم']); $old = $db->insert_id();
    $db->insert('tblinvoices', ['clientid' => $old, 'total' => 900, 'status' => 4, 'number' => 11, 'date' => '2028-12-20', 'duedate' => '2029-01-01']); $oi = $db->insert_id();
    $db->insert('tblinvoices', ['clientid' => $c, 'total' => 500, 'status' => 4, 'number' => 12, 'date' => '2028-06-01', 'duedate' => '2028-06-10']); $oi2 = $db->insert_id();
    $db->insert('tblinvoices', ['clientid' => $c, 'total' => 700, 'status' => 1, 'number' => 13, 'date' => '2029-01-20', 'duedate' => '2029-02-03']); $ni = $db->insert_id();
    $at('2029-02-04 08:30'); // الأحد قبل 9
    ok($m->run_collections() === null, 'قبل الساعة 9 مفيش');
    $at('2029-02-04 12:00');
    $n0 = count($sent);
    $r = $m->run_collections();
    ok($picked($r), 'قبل الاستحقاق بيوم ← بيفكّر');
    $ids = array_map('intval', array_column($r['items'], 'id'));
    ok(!in_array($oi, $ids, true) && !in_array($oi2, $ids, true) && !in_array($ni, $ids, true), 'الباقي على الباقات بس · الفواتير اللي مش على باقة مبتدخلش');
    ok(strpos($r['text'], 'فاتورة INV-000321') !== false && strpos($r['text'], '3,000 ج.م') !== false && strpos($r['text'], 'باقة Growth') !== false, $r['text']);
    ok(($r['wa']['201280738413'] ?? '') === 'sent' && count($sent) === $n0 + 1 && $sent[$n0]['number'] === '201280738413', 'واتساب لرقم مارينا');
    $a = q('SELECT * FROM tbldse_alerts WHERE id = ?', [$r['alert']])[0];
    ok($a['alert_key'] === 'collect_digest' && $a['handled_at'], 'الملخص في الجرس ومش بيستنى حد يقفله');
    ok($m->collect_staff_ids() === [16]);
    ok($m->run_collections() === null, 'مرة واحدة في اليوم');
    $at('2029-02-05 10:00'); ok(!$picked($m->run_collections()), 'الاتنين: لسه');
    $at('2029-02-06 10:00'); ok(!$picked($m->run_collections()), 'التلات: لسه (يومين)');
    $at('2029-02-07 10:00'); ok($picked($m->run_collections()), 'الأربع: يفكّر تاني');
    $at('2029-02-09 10:00'); ok($m->run_collections() === null, 'الجمعة أجازة');
    $at('2029-02-10 10:00'); ok($m->run_collections() === null, 'السبت أجازة');
    // مارينا بتدّيه مد لحد التلات
    $at('2029-02-08 11:00');
    throws(function () use ($m, $inv) { $m->collect_action($inv, 'snooze', ['until' => '2029-02-13']); }, 'اتفقتوا على إيه');
    throws(function () use ($m, $inv) { $m->collect_action($inv, 'snooze', ['until' => '2029-04-01', 'note' => 'x']); }, 'أقصى مد');
    $msg = $m->collect_action($inv, 'snooze', ['until' => '2029-02-13', 'note' => 'هيحوّل أول الأسبوع']);
    ok(strpos($msg, 'لحد') !== false);
    ok($mine()[0]['snoozed']);
    $at('2029-02-11 10:00'); ok(!$picked($m->run_collections()), 'المد لسه مجاش');
    $at('2029-02-12 10:00'); ok(!$picked($m->run_collections()));
    $at('2029-02-13 10:00'); $r = $m->run_collections();
    ok($picked($r) && strpos($r['text'], 'ميعاد المد اللي سجلتيه') !== false && strpos($r['text'], 'هيحوّل أول الأسبوع') !== false, 'يوم المد بيفكّرها');
    // الرسالة للعميل
    $m->collect_action($inv, 'send');
    $ob = q("SELECT body FROM tbldse_wa_outbox WHERE clientid = ? AND msg_key = 'invoice_reminder'", [$c]);
    ok($ob && strpos($ob[0]['body'], 'INV-000321') !== false && strpos($ob[0]['body'], 'كان ميعاد استحقاقها') !== false && strpos($ob[0]['body'], 'صورة التحويل') !== false, $ob[0]['body'] ?? '');
    $m->collect_action($inv, 'contacted', ['note' => 'هيدفع بكرة']);
    ok($mine()[0]['state']['last_contact_note'] === 'هيدفع بكرة');
    $html = render('collections', ['items' => $m->collections(true), 'today' => '2029-02-13']);
    ok(strpos($html, 'متأخرة') !== false && strpos($html, 'ابعتها لجروب العميل') !== false && strpos($html, 'السلام عليكم') !== false);
    // اتدفعت ← خرجت من المتابعة
    $db->insert('tblinvoicepaymentrecords', ['invoiceid' => $inv, 'amount' => 6000]);
    ok(!$mine(), 'اتدفعت');
    $OPTIONS['dse_wa_enabled'] = $keep[0]; $OPTIONS['dse_kpi_roles'] = $keep[1];
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
});

test('التجديد التلقائي: آخر يوم في الباقة ← باقة جديدة + فاتورة استحقاقها أول يوم فيها ← للعميل (واتساب) + التحصيل + تنبيه لمارينا · مرة واحدة · "مش هيجدد" ومفيش أثر رجعي · إلغاء الجديدة بيلغي فاتورتها', function () use ($m, $db) {
    global $OPTIONS;
    $keep = [$OPTIONS['dse_wa_enabled'] ?? null, $OPTIONS['dse_kpi_roles'] ?? null];
    update_option('dse_wa_enabled', '1');
    $OPTIONS['dse_kpi_roles'] = json_encode(['16' => 'account']);
    unset($OPTIONS['dse_autorenew_since'], $OPTIONS['dse_autorenew_last_run']);
    ok($m->auto_renew(true) === [], 'التجديد التلقائي مقفول من 2.10.2');
    $OPTIONS['dse_autorenew_enabled'] = '1';
    if (!$db->field_exists('duedate', 'tblinvoices')) { $db->pdo->exec('ALTER TABLE tblinvoices ADD COLUMN duedate TEXT'); }
    $at = function ($cairo) use ($m) { $m->fixed_time = (new DateTime($cairo, new DateTimeZone('Africa/Cairo')))->getTimestamp(); };
    $mk = function ($name, $start, $days) use ($m, $db, $at) {
        $db->insert('tblclients', ['company' => $name]); $c = $db->insert_id();
        $m->save_client_wa($c, ['wa_group_jid' => '1203630000' . $c . '@g.us']);
        $at($start . ' 10:00');
        $p = $m->create_package($c, 'Growth', 6000, $start, $days, ['reel' => 6, 'design' => 3]);
        $m->record_payment($p, 6000, $start);
        return [$c, $p];
    };
    [$c, $p]   = $mk('د. هاني', '2029-03-01', 29);   // بتخلص الخميس 29/03
    [$c2, $p2] = $mk('د. لمياء', '2029-03-01', 29);  // "مش هيجدد"
    $m->set_renewal_status($c2, 'lost');
    $at('2029-03-28 10:00');
    ok($m->auto_renew() === [], 'لسه فاضل يوم'); // أول تشغيل ← من النهارده وبس
    ok(get_option('dse_autorenew_since') === '2029-03-28');
    [$c3, $p3] = $mk('د. قديم', '2029-02-01', 20); // خلصت قبل ما الميزة تشتغل ← مفيش أثر رجعي
    $at('2029-03-29 08:00');
    ok($m->auto_renew() === [], 'قبل 9 الصبح');
    $at('2029-03-29 10:00');
    $r = $m->auto_renew();
    ok(count($r) === 1, json_encode($r));
    $np = $m->package($r[0]['package']);
    ok((int) $np['clientid'] === $c && $np['status'] === 'pending' && $np['start_date'] === '2029-03-30' && $np['end_date'] === '2029-04-27' && (float) $np['price'] === 6000.0, json_encode($np));
    $inv = q('SELECT * FROM tblinvoices WHERE id = ?', [$r[0]['invoice']])[0];
    ok((float) $inv['total'] === 6000.0 && (int) $inv['status'] === 1 && $inv['duedate'] === '2029-03-30' && (int) $inv['clientid'] === $c);
    ok(q('SELECT 1 FROM tbldse_package_invoices WHERE package_id = ? AND invoice_id = ?', [$np['id'], $inv['id']]), 'الفاتورة مربوطة بالباقة الجديدة');
    $ob = q("SELECT body FROM tbldse_wa_outbox WHERE clientid = ? AND msg_key = 'renewal_invoice'", [$c]);
    ok($ob && strpos($ob[0]['body'], 'Growth') !== false && strpos($ob[0]['body'], '6,000 ج.م') !== false && strpos($ob[0]['body'], '30/03') !== false && strpos($ob[0]['body'], '27/04') !== false, $ob[0]['body'] ?? '');
    $a = q('SELECT * FROM tbldse_alerts WHERE id = ?', [$r[0]['alert']])[0];
    ok($a['alert_key'] === 'renewal_invoice' && $a['handled_at'] && strpos($a['message'], 'اتجددت لوحدها') !== false && strpos($a['message'], 'واتساب الجروب') !== false, $a['message']);
    ok(!$m->client_collections($c), 'التجديد اللي مادفعش مش في التحصيل');
    $rw = array_values(array_filter($m->renew_watch(), function ($x) use ($c) { return $x['clientid'] === $c; }));
    ok(count($rw) === 1 && $rw[0]['kind'] === 'pending' && $rw[0]['left'] == 6000 && strpos($rw[0]['text'], 'مستني الدفع') !== false, json_encode($rw));
    ok(count($m->auto_renewed_pending()) === 1, 'ينفع ترجع فيه');
    ok(!$m->client_collections($c2) && !$m->client_collections($c3));
    ok(!q("SELECT 1 FROM tbldse_packages WHERE clientid IN (?, ?) AND status = 'pending'", [$c2, $c3]), '"مش هيجدد" والقديم مبيتجددوش');
    ok($m->auto_renew(true) === [], 'مرة واحدة بس');
    // الدفع ← الباقة الجديدة بتتفعل والفاتورة بتخرج من التحصيل
    $at('2029-03-30 11:00');
    $m->record_payment($np['id'], 6000, '2029-03-30');
    ok($m->package($np['id'])['status'] === 'active' && !$m->client_collections($c));
    // اللي بعدها: العميل مش هيكمل ← إلغاء الباقة الجديدة بيلغي فاتورتها (مش بيمسحها) ومبيتجددش تاني
    $at('2029-04-27 10:00');
    $r2 = $m->auto_renew(true);
    ok(count($r2) === 1 && $m->package($r2[0]['package'])['start_date'] === '2029-04-28');
    $m->cancel_package($r2[0]['package'], 'mistake');
    ok((int) q('SELECT status FROM tblinvoices WHERE id = ?', [$r2[0]['invoice']])[0]['status'] === 5 && !$m->client_collections($c), 'الفاتورة "ملغية" وخرجت من التحصيل');
    $at('2029-04-29 10:00');
    ok($m->auto_renew(true) === [], 'التجديد اتلغى ← مبيتعملش تاني');
    // فاتورة إيدوي مكررة لفاتورة مدفوعة ← تحذير
    $db->insert('tblinvoices', ['clientid' => $c, 'total' => 6000, 'status' => 1, 'number' => 9001, 'date' => '2029-03-30', 'duedate' => '2029-04-29']);
    ok(!$m->client_collections($c), 'الفاتورة اللي اتعملت بإيدها ومش على باقة مش في التحصيل');
    // الرجوع عن التجديد التلقائي: الباقة اللي مادفعتش بتبقى "ملغية" وفاتورتها "ملغية" (مفيش مسح)
    [$c4, $p4] = $mk('د. رجوع', '2029-04-01', 29);
    $at('2029-04-29 10:00');
    $r4 = $m->auto_renew(true);
    ok(count($r4) === 1, json_encode($r4));
    ok(in_array((int) $r4[0]['package'], array_map('intval', array_column($m->auto_renewed_pending(), 'id')), true));
    ok(strpos($m->undo_auto_renewals(), 'اتلغى') === 0);
    ok($m->package($r4[0]['package'])['status'] === 'cancelled' && (int) q('SELECT status FROM tblinvoices WHERE id = ?', [$r4[0]['invoice']])[0]['status'] === 5 && $m->package($p4)['status'] !== 'cancelled', 'الباقة القديمة زي ما هي');
    ok(!$m->auto_renewed_pending());
    $at('2029-05-02 10:00');
    $rw = array_values(array_filter($m->renew_watch(), function ($x) use ($c4) { return $x['clientid'] === $c4; }));
    ok(count($rw) === 1 && $rw[0]['kind'] === 'ended' && strpos($rw[0]['text'], 'ومجددش') !== false, json_encode($rw));
    $OPTIONS['dse_autorenew_enabled'] = '0';
    $OPTIONS['dse_wa_enabled'] = $keep[0]; $OPTIONS['dse_kpi_roles'] = $keep[1];
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
});

test('وقف العميل: مبيتحسبش على الفريق في الـ KPI · مفيش تنبيهات شغل ولا إنقاذ ولا تجديد تلقائي · الوقف الخالص = "مش هيجدد" · الرجوع بيتحسب من النهارده', function () use ($m, $db) {
    global $OPTIONS;
    $keep = $OPTIONS['dse_kpi_roles'] ?? null;
    $OPTIONS['dse_kpi_roles'] = json_encode(['16' => 'account']);
    $m->fixed_time = strtotime('2030-05-20 10:00:00');
    $db->insert('tblclients', ['company' => 'د. واقف']); $c = $db->insert_id();
    $m->create_package($c, 'شهري', 5000, '2030-05-01', 30, ['reel' => 4]);
    $kp = function () use ($db, $m) { $k = new Dse_kpi_model(); $k->db = $db; $k->studio = $m; $k->fixed_time = strtotime('2030-05-20 10:00:00'); return $k->compute(16, '2030-05')['metrics']['client_followup']; };
    $f = $kp();
    ok(strpos(implode(' ', $f['items']), 'د. واقف') !== false, 'قبل الوقف: محسوب على مارينا');
    throws(function () use ($m, $c) { $m->pause_client($c, ['from' => '2030-05-01', 'reason' => 'pause']); }, 'حصل إيه');
    throws(function () use ($m, $c) { $m->pause_client($c, ['from' => '2030-05-01', 'note' => 'x']); }, 'السبب');
    throws(function () use ($m, $c) { $m->pause_client($c, ['from' => '2030-05-10', 'until' => '2030-05-01', 'reason' => 'pause', 'note' => 'x']); }, 'التواريخ');
    $m->add_alert($c, 'no_content', 'nc:pause:' . $c, 'محتاج ييجي يصوّر');
    $msg = $m->pause_client($c, ['from' => '2030-05-01', 'reason' => 'business', 'note' => 'قفل العيادة']);
    ok(strpos($msg, 'وقف خالص') !== false, $msg);
    ok(q("SELECT handled_at FROM tbldse_alerts WHERE dedupe_key = ?", ['nc:pause:' . $c])[0]['handled_at'] !== null, 'التنبيه المفتوح اتقفل');
    ok($m->add_alert($c, 'rescue_chase', 'rc:pause:' . $c, 'x') === false, 'مفيش تنبيهات شغل جديدة');
    ok($m->add_alert($c, 'installment_due', 'inst:pause:' . $c, 'قسط') > 0, 'الفلوس شغالة');
    ok(q('SELECT renewal_status FROM tbldse_clients WHERE clientid = ?', [$c])[0]['renewal_status'] === 'lost', 'مش هيجدد');
    ok($m->is_paused($c) && count($m->paused_clients()) >= 1);
    throws(function () use ($m, $c) { $m->pause_client($c, ['from' => '2030-05-15', 'reason' => 'pause', 'note' => 'x']); }, 'واقف أصلًا');
    $b = $m->client_board();
    $row = array_values(array_filter($b['rows'], function ($r) use ($c) { return $r['clientid'] === $c; }))[0];
    ok($row['paused'] && $row['content']['level'] === 'paused' && $row['renewal']['text'] === '⏸ واقف خالص' && end($b['rows'])['paused'], 'في الصفحة الرئيسية: واقف وتحت خالص');
    $ix = render('index', ['runway' => [], 'clients' => [], 'packages' => [], 'today' => [], 'alerts' => 0, 'renewals' => 0, 'board' => $b]);
    ok(strpos($ix, 'resume_client/' . $c) !== false && strpos($ix, 'pause_client/') !== false, 'زرار وقّف / رجع');
    $f = $kp();
    ok(strpos(implode(' ', $f['items']), 'د. واقف') === false, 'بعد الوقف: مبيتحسبش على حد');
    $m->resume_client($c);
    ok(!$m->is_paused($c) && $m->is_paused($c, '2030-05-10') && (string) q('SELECT renewal_status FROM tbldse_clients WHERE clientid = ?', [$c])[0]['renewal_status'] === '', 'رجع من النهارده — والفترة اللي فاتت لسه واقفة');
    // وقف مؤقت لحد تاريخ في المستقبل ← بيرجع لوحده
    $m->pause_client($c, ['from' => '2030-05-22', 'until' => '2030-05-25', 'reason' => 'pause', 'note' => 'مسافر']);
    ok(!$m->is_paused($c) && $m->is_paused($c, '2030-05-23') && !$m->is_paused($c, '2030-05-26'));
    $OPTIONS['dse_kpi_roles'] = $keep;
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
});

test('🚨 بوست طوارئ: ريل قديم تاني ومبيتخصمش ومالوش تقييم · تصميم / صورة مبيتخصمش حتى من غير رصيد تصميمات · ريل على فويس بيتخصم ريل · كله بيتحسب نزل', function () use ($m, $db) {
    $m->fixed_time = strtotime('2031-03-02 12:00:00');
    $db->insert('tblclients', ['company' => 'د. طوارئ']); $c = $db->insert_id();
    $p = $m->create_package($c, 'ريلز بس', 4000, '2031-03-01', 30, ['reel' => 4]);
    $m->record_payment($p, 4000, '2031-03-01');
    throws(function () use ($m, $c) { $m->publish_post($c, 'design', 'https://instagram.com/p/em0'); }, 'رصيد التصميمات خلص');
    $a = $m->publish_post($c, 'em_repost', 'https://instagram.com/p/em1');
    $b = $m->publish_post($c, 'em_design', 'https://instagram.com/p/em2');
    ok($m->balance($p)['reel']['remaining'] == 4, 'الريل القديم والتصميم مش بيتخصموا');
    $v = $m->publish_post($c, 'em_voice', 'https://instagram.com/p/em3');
    ok($m->balance($p)['reel']['remaining'] == 3, 'ريل الفويس بيتخصم');
    $rows = q('SELECT id, type, source, shooter_id FROM tbldse_posts WHERE id IN (?, ?, ?) ORDER BY id', [$a, $b, $v]);
    ok($rows[0]['type'] === 'reel' && $rows[0]['source'] === 'repost' && $rows[0]['shooter_id'] === null && $rows[1]['type'] === 'design' && $rows[1]['source'] === 'sub' && $rows[2]['source'] === 'voice', json_encode($rows));
    $po = new ReflectionMethod($m, 'posted_on'); $po->setAccessible(true);
    ok($po->invoke($m, $c, 'reel', '2031-03-02'), 'ميعاد الريل اتقفل');
    $k = new Dse_kpi_model(); $k->db = $db; $k->studio = $m; $k->fixed_time = $m->fixed_time;
    $ids = array_map('intval', array_column($k->pending_ratings(), 'id'));
    ok(!in_array($a, $ids, true) && in_array($v, $ids, true), 'الريل القديم مالوش تقييم');
    $html = render('publishing', ['clients' => [], 'recent' => [], 'due' => [], 'rescues' => []]);
    ok(strpos($html, 'em_repost') !== false && strpos($html, 'em_voice') !== false);
    // الحد: 1 في الأسبوع · 4 في الشهر (الريل القديم + التصميم) — الفويس مالوش حد · الأدمن بيعدّي
    $GLOBALS['NOT_ADMIN'] = true;
    $u = $m->emergency_usage($c);
    ok($u['week'] === 2 && $u['month'] === 2 && $u['week_max'] === 1 && $u['month_max'] === 4, json_encode($u));
    throws(function () use ($m, $c) { $m->publish_post($c, 'em_repost', 'https://instagram.com/p/em4'); }, 'الأسبوع ده');
    $m->publish_post($c, 'em_voice', 'https://instagram.com/p/em5');
    $m->fixed_time = strtotime('2031-03-10 12:00:00');
    $m->publish_post($c, 'em_design', 'https://instagram.com/p/em6');
    $m->fixed_time = strtotime('2031-03-17 12:00:00');
    $m->publish_post($c, 'em_repost', 'https://instagram.com/p/em7');
    $m->fixed_time = strtotime('2031-03-24 12:00:00');
    throws(function () use ($m, $c) { $m->publish_post($c, 'em_repost', 'https://instagram.com/p/em8'); }, 'الشهر ده (4 من 4)');
    $GLOBALS['NOT_ADMIN'] = false;
    ok($m->publish_post($c, 'em_repost', 'https://instagram.com/p/em8') > 0, 'الأدمن بيعدّي');
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
});

test('KPI مارينا 1.9.2: اللي فاضل من قبل الفترة بيتحسب (تنبيه مفتوح · محتوى خلصان · باقة خلصت ومجددتش · فلوس متدفعتش) · النتيجة على مؤشرات قليلة = "لسه بدري"', function () use ($m, $db) {
    global $OPTIONS;
    $keep = $OPTIONS['dse_kpi_roles'] ?? null;
    $OPTIONS['dse_kpi_roles'] = json_encode(['16' => 'account']);
    $k = new Dse_kpi_model(); $k->db = $db; $k->studio = $m;
    $k->fixed_time = $m->fixed_time = strtotime('2032-04-01 10:00:00');
    $db->insert('tblclients', ['company' => 'د. مرحّل']); $c = $db->insert_id();
    $p = $m->create_package($c, 'Old', 5000, '2032-03-10', 30, ['reel' => 4]);   // خلصت 08/04 ومادفعش ومجددش
    $db->insert('tbldse_alerts', ['clientid' => $c, 'alert_key' => 'payment_due', 'dedupe_key' => 'cv:pd', 'message' => 'يدفع', 'priority' => 'normal', 'created_at' => '2032-04-25 09:00:00']);
    $db->insert('tblclients', ['company' => 'د. خلصان']); $c2 = $db->insert_id();
    $m->fixed_time = strtotime('2032-04-15 10:00:00');
    $p2 = $m->create_package($c2, 'Live', 4000, '2032-04-15', 30, ['reel' => 4]); $m->record_payment($p2, 4000, '2032-04-15');
    $db->insert('tbldse_alerts', ['clientid' => $c2, 'alert_key' => 'no_content', 'dedupe_key' => 'cv:nc', 'message' => 'محتاج يصوّر', 'priority' => 'normal', 'created_at' => '2032-04-20 09:00:00']);
    $k->fixed_time = $m->fixed_time = strtotime('2032-05-03 10:00:00');
    $call = function ($f) use ($k) { $r = new ReflectionMethod($k, $f); $r->setAccessible(true); return $r->invoke($k, '2032-05'); };
    $al = $call('m_alerts_24h'); $rw = $call('m_runway'); $rn = $call('m_renewal'); $co = $call('m_collection');
    ok($al['score'] !== null && strpos(implode(' ', $al['items']), 'لسه مفتوح') !== false, json_encode($al, JSON_UNESCAPED_UNICODE));
    ok(strpos(implode(' ', $rw['items']), 'د. خلصان') !== false, json_encode($rw, JSON_UNESCAPED_UNICODE));
    ok($rn['score'] !== null && strpos(implode(' ', $rn['items']), 'د. مرحّل') !== false, json_encode($rn, JSON_UNESCAPED_UNICODE));
    ok($co['score'] !== null && strpos(implode(' ', $co['items']), 'دفعة الباقة') !== false, json_encode($co, JSON_UNESCAPED_UNICODE));
    // 1.9.4: وعد الدفع ← من تاني يوم ومن غير سماح
    $db->insert('tblclients', ['company' => 'د. واعد']); $c5 = $db->insert_id();
    $m->fixed_time = strtotime('2032-04-25 10:00:00');
    $p5 = $m->create_package($c5, 'Promise', 3000, '2032-04-25', 30, ['reel' => 4]);
    $m->activate_on_promise($p5, '2032-05-02', 3000);
    $m->fixed_time = $k->fixed_time;
    $k5 = new Dse_kpi_model(); $k5->db = $db; $k5->studio = $m; $k5->fixed_time = strtotime('2032-05-02 10:00:00');
    $r5 = new ReflectionMethod($k5, 'm_collection'); $r5->setAccessible(true);
    ok(strpos(implode(' ', $r5->invoke($k5, '2032-05')['items'] ?? []), 'د. واعد') === false, 'يوم الوعد نفسه لسه');
    $k5 = new Dse_kpi_model(); $k5->db = $db; $k5->studio = $m; $k5->fixed_time = strtotime('2032-05-03 10:00:00');
    ok(strpos(implode(' ', $r5->invoke($k5, '2032-05')['items']), 'د. واعد: وعد دفع 02/05') !== false, json_encode($r5->invoke($k5, '2032-05'), JSON_UNESCAPED_UNICODE));
    // 1.9.5: الاستحقاق عدّى والعميل وعد يدفع يوم تاني ("مد") ← بيتحاسب على يوم الوعد
    global $OPTIONS;
    if (!$db->field_exists('duedate', 'tblinvoices')) { $db->pdo->exec('ALTER TABLE tblinvoices ADD COLUMN duedate TEXT'); }
    $db->insert('tblclients', ['company' => 'د. مأجّل']); $c6 = $db->insert_id();
    $m->fixed_time = strtotime('2032-04-20 10:00:00');
    $p6 = $m->create_package($c6, 'Snz', 2000, '2032-04-20', 30, ['reel' => 4]);
    $db->insert('tblinvoices', ['clientid' => $c6, 'total' => 2000, 'status' => 1, 'number' => 7766, 'date' => '2032-04-20', 'duedate' => '2032-04-20']); $i6 = $db->insert_id();
    $m->link_invoice($p6, $i6);
    $m->record_payment($p6, 1000, '2032-04-20'); // دفع النص ← الباقي في متابعة التحصيل
    $m->fixed_time = strtotime('2032-05-01 10:00:00');
    $m->collect_action($i6, 'snooze', ['until' => '2032-05-05', 'note' => 'هيحوّل الخميس']);
    $col = function ($when) use ($db, $m) { $kk = new Dse_kpi_model(); $kk->db = $db; $kk->studio = $m; $kk->fixed_time = strtotime($when); $rr = new ReflectionMethod($kk, 'm_collection'); $rr->setAccessible(true); return implode(' ', $rr->invoke($kk, '2032-05')['items'] ?? []); };
    ok(strpos($col('2032-05-05 10:00:00'), 'د. مأجّل') === false, 'لسه في ميعاد الوعد');
    ok(strpos($col('2032-05-06 10:00:00'), 'د. مأجّل: وعد يدفع 05/05 (الاستحقاق كان 20/04) ومدفعش — فاضل 1,000') !== false, $col('2032-05-06 10:00:00'));
    $m->fixed_time = $k->fixed_time;
    // 1.9.7: فيديو نزل قبل الفترة ولسه رأي العميل ماتسجلش ← بيتحسب
    $db->insert('tbldse_posts', ['clientid' => $c2, 'type' => 'reel', 'post_url' => 'https://x/cv-rate', 'published_at' => '2032-04-28 18:00:00']);
    $rl = $call('m_ratings_logged');
    ok($rl['score'] !== null && strpos(implode(' ', $rl['items']), 'د. خلصان') !== false && strpos(implode(' ', $rl['items']), 'لسه ماتسجلش') !== false, json_encode($rl, JSON_UNESCAPED_UNICODE));
    // 1.9.8: فيديو نزل امبارح واتسجل رأيه ← بيتحسب لها على طول (من غير ما يستنى يومين)
    $db->insert('tbldse_posts', ['clientid' => $c2, 'type' => 'reel', 'post_url' => 'https://x/cv-rate2', 'published_at' => '2032-05-02 18:00:00']); $pp = $db->insert_id();
    $db->insert('tbldse_kpi_ratings', ['post_id' => $pp, 'clientid' => $c2, 'aspect' => 'content', 'score' => 5, 'source' => 'call', 'created_at' => '2032-05-03 09:00:00']);
    $rl = $call('m_ratings_logged');
    ok(strpos($rl['value'], '1 من 2') === 0, json_encode($rl, JSON_UNESCAPED_UNICODE));
    // 1.9.3: اللي اتسجل عليه "مش هيجدد" أو واقف ← فلوسه مبتتحسبش عليها
    $m->set_renewal_status($c, 'lost');
    $k3 = new Dse_kpi_model(); $k3->db = $db; $k3->studio = $m; $k3->fixed_time = $k->fixed_time;
    $r3 = new ReflectionMethod($k3, 'm_collection'); $r3->setAccessible(true);
    $co3 = $r3->invoke($k3, '2032-05');
    ok(strpos(implode(' ', $co3['items'] ?? []), 'د. مرحّل') === false, json_encode($co3, JSON_UNESCAPED_UNICODE));
    $r = $k->compute(16, '2032-05');
    ok(isset($r['coverage']) && ($r['coverage'] >= 60 || $r['tier'][0] === 'early'), json_encode([$r['coverage'], $r['tier']], JSON_UNESCAPED_UNICODE));
    $OPTIONS['dse_kpi_min_coverage'] = 101;
    $k2 = new Dse_kpi_model(); $k2->db = $db; $k2->studio = $m; $k2->fixed_time = $k->fixed_time;
    ok($k2->compute(16, '2032-05')['tier'][0] === 'early', 'مؤشرات قليلة ← لسه بدري');
    unset($OPTIONS['dse_kpi_min_coverage']);
    $OPTIONS['dse_kpi_roles'] = $keep;
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
});

test('الخطة اتبعتت PDF (أيوه / لأ): من غير مواضيع ولا مراجعة · التاسك بتتقفل · الميعاد بيتحسب · مفيش واتساب', function () use ($m, $db) {
    $m->fixed_time = strtotime('2033-02-01 10:00:00');
    $db->insert('tblclients', ['company' => 'د/خطة PDF']); $c = $db->insert_id();
    $m->create_package($c, 'شهري', 5000, '2033-02-01', 30, ['reel' => 8]);
    $p = $m->content_plan($c, '2033-02');
    ok($p['review_status'] === 'requested', json_encode($p, JSON_UNESCAPED_UNICODE));
    $wa = count(q('SELECT id FROM tbldse_wa_outbox'));
    $m->mark_plan_sent_pdf($p['id'], 'اتبعت على الجروب');
    $p = $m->content_plan($c, '2033-02');
    ok($p['review_status'] === 'approved' && substr($p['submitted_at'], 0, 10) === '2033-02-01' && strpos($p['review_note'], 'اتوافق عليها') !== false, json_encode($p, JSON_UNESCAPED_UNICODE));
    ok(!$p['task_id'] || (int) q('SELECT status FROM tbltasks WHERE id = ?', [$p['task_id']])[0]['status'] === 5, 'التاسك اتقفلت');
    ok(count(q('SELECT id FROM tbldse_wa_outbox')) === $wa, 'مفيش واتساب');
    ok(($m->plan_state($p)[0] ?? '') === '✅ اتبعتت واتوافق عليها');
    throws(function () use ($m, $p) { $m->mark_plan_sent_pdf($p['id']); }, 'متعلّمة خلاص');
    $m->fixed_time = strtotime('2026-11-02 10:00:00');
});

test('بلاجين الـ KPI لوحدها (من غير الاستوديو): التاسكات شغالة والمؤشرات التانية من غير داتا', function () {
    $d = new FakeDb();
    foreach (dse_kpi_schema() as $t => $def) { foreach (dse_kpi_create_sql($t, $def, 'tbl', 'sqlite') as $sql) { $d->pdo->exec(str_replace('`', '"', $sql)); } }
    $d->pdo->exec('CREATE TABLE tblstaff (staffid INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, email TEXT, active INT, admin INT)');
    $d->pdo->exec('CREATE TABLE tblclients (userid INTEGER PRIMARY KEY, company TEXT)');
    $d->pdo->exec('CREATE TABLE tbltasks (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, description TEXT, priority INT, dateadded TEXT, startdate TEXT, duedate TEXT, datefinished TEXT, status INT, addedfrom INT, rel_id INT, rel_type TEXT, is_public INT, billable INT, visible_to_client INT)');
    $d->pdo->exec('CREATE TABLE tbltask_assigned (id INTEGER PRIMARY KEY AUTOINCREMENT, staffid INT, taskid INT, assigned_from INT)');
    $d->insert('tblstaff', ['staffid' => 16, 'firstname' => 'مارينا', 'lastname' => 'سامح', 'email' => 'm@x', 'active' => 1, 'admin' => 0]);
    $d->insert('tbltasks', ['name' => 'متابعة', 'dateadded' => '2028-03-01 09:00:00', 'duedate' => '2028-03-01', 'datefinished' => '2028-03-01 15:00:00', 'status' => 5, 'addedfrom' => 16]);
    $d->insert('tbltask_assigned', ['staffid' => 16, 'taskid' => 1]);
    update_option('dse_kpi_month_start_day', '1');
    $k = new Dse_kpi_model(); $k->db = $d; $k->fixed_time = strtotime('2028-03-02 10:00:00'); // قبل الضهر ← النهارده لسه مبيتحسبش
    Dse_kpi_model::reset_schema_check();
    $k->track_tasks();
    $r = $k->compute(16, '2028-03');
    ok($r['role'] === 'account' && $r['metrics']['plan_morning']['score'] == 100 && $r['metrics']['renewal']['score'] === null && $r['metrics']['rating_all']['score'] === null && $r['total'] == 100, json_encode($r['metrics'], JSON_UNESCAPED_UNICODE));
});

echo "\n$passed passed · $failed failed\n";
exit($failed ? 1 : 0);
