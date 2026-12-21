<?php

defined('BASEPATH') or exit('No direct script access allowed');

require_once __DIR__ . '/../helpers/dse_onboarding_setup.php';

/**
 * فتح ملف عميل: خطوات ثابتة على مراحل. كل مرحلة تاسكاتها بتنزل على Perfex للمسؤول بميعاد،
 * ولما كل خطوات المرحلة تتعلّم صح (يدوي — من الملف أو بقفل التاسك) المرحلة اللي بعدها تنزل.
 * بلاجين لوحدها: بتقرا من جداول الاستوديو لو موجودة (الجروب · خطة المحتوى) ومش بتغيّر فيها حاجة غير طابور الواتساب لرسالة الفورم.
 */
class Dse_onboarding_model extends App_Model
{
    /** للاختبارات: وقت ثابت بدل time() */
    public $fixed_time = null;

    private function t()
    {
        return $this->fixed_time ?? time();
    }

    private function now()
    {
        return date('Y-m-d H:i:s', $this->t());
    }

    private function today()
    {
        return date('Y-m-d', $this->t());
    }

    private function tbl($t)
    {
        return db_prefix() . $t;
    }

    private function rows($sql, $b = [])
    {
        return $this->db->query($sql, $b)->result_array();
    }

    private function row($sql, $b = [])
    {
        return $this->db->query($sql, $b)->row_array();
    }

    private function me()
    {
        return (int) get_staff_user_id();
    }

    private function has($t)
    {
        return $this->db->table_exists($this->tbl($t));
    }

    // ------------------------------------------------------------------ الإعدادات

    /** الخطوات بعد تعديلات الإعدادات: title / staff_id / days / off */
    public function steps_config()
    {
        $cfg  = json_decode((string) get_option('dse_onb_steps_cfg'), true) ?: [];
        $out  = [];
        foreach (dse_onb_default_steps() as $k => $s) {
            $c = $cfg[$k] ?? [];
            $s['key']      = $k;
            $s['title']    = trim((string) ($c['title'] ?? '')) !== '' ? trim((string) $c['title']) : $s['title'];
            $s['days']     = isset($c['days']) && $c['days'] !== '' ? max(0, (int) $c['days']) : $s['days'];
            $s['staff_id'] = !empty($c['staff_id']) ? (int) $c['staff_id'] : null;
            $s['off']      = !empty($c['off']);
            $out[$k] = $s;
        }
        return $out;
    }

    public function save_steps_config(array $in)
    {
        $cfg = [];
        foreach (dse_onb_default_steps() as $k => $s) {
            $c = $in[$k] ?? [];
            $cfg[$k] = [
                'title'    => trim((string) ($c['title'] ?? '')) === $s['title'] ? '' : trim((string) ($c['title'] ?? '')),
                'staff_id' => (int) ($c['staff_id'] ?? 0) ?: null,
                'days'     => isset($c['days']) && $c['days'] !== '' ? max(0, min(30, (int) $c['days'])) : '',
                'off'      => !empty($c['off']) ? 1 : 0,
            ];
        }
        update_option('dse_onb_steps_cfg', json_encode($cfg, JSON_UNESCAPED_UNICODE));
    }

    /** المسؤول الافتراضي: الموظف اللي عليه الدور ده في بلاجين الـ KPI */
    public function staff_for_role($role)
    {
        foreach ((json_decode((string) get_option('dse_kpi_roles'), true) ?: []) as $sid => $r) {
            if ($r === $role && $this->row('SELECT staffid FROM ' . $this->tbl('staff') . ' WHERE staffid = ? AND active = 1', [(int) $sid])) {
                return (int) $sid;
            }
        }
        return null;
    }

    public function staff_list()
    {
        return $this->rows('SELECT staffid, firstname, lastname FROM ' . $this->tbl('staff') . ' WHERE active = 1 ORDER BY firstname');
    }

    public function staff_name($sid)
    {
        $s = $sid ? $this->row('SELECT firstname, lastname FROM ' . $this->tbl('staff') . ' WHERE staffid = ?', [(int) $sid]) : null;
        return $s ? trim($s['firstname'] . ' ' . $s['lastname']) : '—';
    }

    /** يضيف أيام شغل (بيعدّي الإجازة من إعداد الـ KPI) — 0 = النهارده (أو أول يوم شغل) */
    public function add_workdays($date, $days)
    {
        $off = array_map('intval', array_filter(explode(',', (string) (get_option('dse_kpi_weekend') ?: '5,6')), 'strlen'));
        $t   = strtotime($date);
        while (in_array((int) date('w', $t), $off, true)) {
            $t = strtotime('+1 day', $t);
        }
        for ($i = 0; $i < (int) $days;) {
            $t = strtotime('+1 day', $t);
            if (!in_array((int) date('w', $t), $off, true)) {
                $i++;
            }
        }
        return date('Y-m-d', $t);
    }

    // ------------------------------------------------------------------ القراية

    public function client($clientid)
    {
        $c = $this->row('SELECT userid, company FROM ' . $this->tbl('clients') . ' WHERE userid = ?', [(int) $clientid]);
        if (!$c) {
            throw new Exception('العميل ده مش موجود في Perfex');
        }
        return $c;
    }

    public function file($id)
    {
        $f = $this->row('SELECT f.*, c.company FROM ' . $this->tbl('dse_onb_files') . ' f LEFT JOIN ' . $this->tbl('clients') . ' c ON c.userid = f.clientid WHERE f.id = ?', [(int) $id]);
        if (!$f) {
            throw new Exception('الملف ده مش موجود');
        }
        return $f;
    }

    public function steps($file_id)
    {
        return $this->rows('SELECT * FROM ' . $this->tbl('dse_onb_steps') . ' WHERE file_id = ? ORDER BY phase, sort, id', [(int) $file_id]);
    }

    public function step($id)
    {
        $s = $this->row('SELECT * FROM ' . $this->tbl('dse_onb_steps') . ' WHERE id = ?', [(int) $id]);
        if (!$s) {
            throw new Exception('الخطوة دي مش موجودة');
        }
        return $s;
    }

    /** آخر ملف للعميل (مفتوح الأول) */
    public function client_file($clientid)
    {
        return $this->row('SELECT * FROM ' . $this->tbl('dse_onb_files') . " WHERE clientid = ? AND status <> 'cancelled' ORDER BY (status = 'open') DESC, id DESC LIMIT 1", [(int) $clientid]);
    }

    /** الملفات مع التقدم: done / total / المتأخر / الخطوات المفتوحة */
    public function files($status = 'open')
    {
        $where = $status === 'all' ? '1=1' : 'f.status = ?';
        $b     = $status === 'all' ? [] : [$status];
        $files = $this->rows('SELECT f.*, c.company FROM ' . $this->tbl('dse_onb_files') . ' f LEFT JOIN ' . $this->tbl('clients') . ' c ON c.userid = f.clientid WHERE ' . $where . ' ORDER BY f.id DESC', $b);
        foreach ($files as &$f) {
            $f = array_merge($f, $this->progress($f['id']));
        }
        return $files;
    }

    public function progress($file_id)
    {
        $steps = $this->steps($file_id);
        $p = ['total' => count($steps), 'done' => 0, 'late' => 0, 'open_steps' => []];
        foreach ($steps as $s) {
            if (in_array($s['status'], ['done', 'skipped'], true)) {
                $p['done']++;
            } elseif ($s['status'] === 'open') {
                $s['late'] = $s['due_date'] && $s['due_date'] < $this->today();
                $p['late'] += $s['late'] ? 1 : 0;
                $p['open_steps'][] = $s;
            }
        }
        $p['pct'] = $p['total'] ? (int) round($p['done'] * 100 / $p['total']) : 0;
        return $p;
    }

    /** خطواتي المفتوحة (للصفحة الرئيسية) */
    public function my_steps($sid)
    {
        return $this->rows('SELECT s.*, f.clientid, c.company FROM ' . $this->tbl('dse_onb_steps') . ' s JOIN ' . $this->tbl('dse_onb_files') . ' f ON f.id = s.file_id LEFT JOIN '
            . $this->tbl('clients') . " c ON c.userid = f.clientid WHERE s.status = 'open' AND f.status = 'open' AND s.staff_id = ? ORDER BY s.due_date, s.id", [(int) $sid]);
    }

    // ------------------------------------------------------------------ فتح الملف

    /**
     * يفتح ملف للعميل ويحط كل الخطوات وينزّل المرحلة الأولى.
     * من الزرار: لو فيه ملف مفتوح ← خطأ. من الدفع: لو العميل له أي ملف قبل كده ← مفيش حاجة (null).
     */
    public function open_file($clientid, $source = 'manual', $note = null)
    {
        $c = $this->client($clientid);
        if ($source === 'payment') {
            if ($this->row('SELECT id FROM ' . $this->tbl('dse_onb_files') . ' WHERE clientid = ?', [(int) $clientid])) {
                return null;
            }
        } elseif ($x = $this->row('SELECT id FROM ' . $this->tbl('dse_onb_files') . " WHERE clientid = ? AND status = 'open'", [(int) $clientid])) {
            throw new Exception($c['company'] . ' ليه ملف مفتوح بالفعل — كمّل فيه');
        }
        $cfg = array_filter($this->steps_config(), function ($s) { return !$s['off']; });
        if (!$cfg) {
            throw new Exception('كل الخطوات متقفلة من الإعدادات');
        }
        $this->db->insert($this->tbl('dse_onb_files'), [
            'clientid' => (int) $clientid, 'status' => 'open', 'phase' => (int) min(array_column($cfg, 'phase')), 'source' => $source === 'payment' ? 'payment' : 'manual',
            'note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null,
            'opened_by' => $this->me() ?: null, 'opened_at' => $this->now(),
        ]);
        $fid  = (int) $this->db->insert_id();
        $sort = 0;
        foreach ($cfg as $s) {
            $this->db->insert($this->tbl('dse_onb_steps'), [
                'file_id' => $fid, 'step_key' => $s['key'], 'phase' => (int) $s['phase'], 'sort' => ++$sort, 'title' => $s['title'], 'status' => 'waiting',
            ]);
        }
        $this->release($fid);
        return $fid;
    }

    /**
     * ينزّل أول مرحلة فيها خطوات لسه مستنية — بس لو كل اللي قبلها خلص.
     * لو مفيش حاجة فاضلة ← الملف خلص.
     */
    public function release($file_id)
    {
        $f     = $this->file($file_id);
        $steps = $this->steps($file_id);
        $open  = array_filter($steps, function ($s) { return $s['status'] === 'open'; });
        if ($open) {
            return 0; // لسه فيه شغل في المرحلة الحالية
        }
        $waiting = array_values(array_filter($steps, function ($s) { return $s['status'] === 'waiting'; }));
        if (!$waiting) {
            if ($f['status'] === 'open') {
                $this->db->update($this->tbl('dse_onb_files'), ['status' => 'done', 'closed_at' => $this->now()], ['id' => (int) $file_id]);
                $this->notify(array_merge($this->ids_option('dse_onb_done_notify_ids'), $f['opened_by'] ? [(int) $f['opened_by']] : []),
                    '✅ ملف ' . $f['company'] . ' خلص — كل الخطوات اتعملت', 'dse_onboarding/file/' . (int) $file_id);
            }
            return 0;
        }
        $phase = (int) min(array_column($waiting, 'phase'));
        $cfg   = $this->steps_config();
        $n     = 0;
        $who   = [];
        foreach ($waiting as $s) {
            if ((int) $s['phase'] !== $phase) {
                continue;
            }
            $c   = $cfg[$s['step_key']] ?? ['days' => 1, 'role' => '', 'how' => '', 'link' => ''];
            $sid = $s['staff_id'] ?: ($c['staff_id'] ?? null) ?: $this->staff_for_role($c['role'] ?? '') ?: ($f['opened_by'] ?: null);
            $due = $this->add_workdays($this->today(), (int) $c['days']);
            $task = $this->task_for($f, $s, $c, $sid, $due);
            $this->db->update($this->tbl('dse_onb_steps'), [
                'status' => 'open', 'staff_id' => $sid, 'due_date' => $due, 'task_id' => $task, 'released_at' => $this->now(),
            ], ['id' => (int) $s['id']]);
            if ($sid) {
                $who[$sid][] = $s['title'];
            }
            $n++;
        }
        $this->db->update($this->tbl('dse_onb_files'), ['phase' => $phase], ['id' => (int) $file_id]);
        foreach ($who as $sid => $titles) {
            $this->notify([(int) $sid], '📂 ملف ' . $f['company'] . ': ' . implode(' · ', $titles), 'dse_onboarding/file/' . (int) $file_id);
        }
        return $n;
    }

    /** تاسك على Perfex للخطوة. خطوة البلان: لو الاستوديو طلب الخطة خلاص بتاسك ← نستخدمه بدل ما نعمل تاني */
    private function task_for(array $f, array $s, array $c, $sid, $due)
    {
        if (!$sid || !$this->has('tasks') || !$this->has('task_assigned')) {
            return null;
        }
        if ($s['step_key'] === 'plan' && $this->has('dse_content_plans')) {
            $p = $this->row('SELECT p.task_id FROM ' . $this->tbl('dse_content_plans') . ' p JOIN ' . $this->tbl('tasks') . ' t ON t.id = p.task_id WHERE p.clientid = ? AND p.task_id IS NOT NULL AND t.status <> 5 ORDER BY p.id DESC LIMIT 1', [(int) $f['clientid']]);
            if ($p) {
                return (int) $p['task_id'];
            }
        }
        $link = !empty($c['link']) ? admin_url(str_replace('{id}', (int) $f['clientid'], $c['link'])) : '';
        $desc = ($c['how'] ?? '') . "\n\n📂 ملف العميل: " . admin_url('dse_onboarding/file/' . (int) $f['id'])
            . ($link ? "\n🔗 تعملها من هنا: " . $link : '')
            . "\n\nلما تخلص: علّم ✔ في ملف العميل أو اقفل التاسك دي (Complete) — المرحلة اللي بعدها بتنزل لوحدها.";
        $this->db->insert($this->tbl('tasks'), [
            'name' => '📂 ' . $f['company'] . ': ' . $s['title'], 'description' => nl2br(htmlspecialchars($desc, ENT_QUOTES, 'UTF-8')),
            'priority' => 3, 'dateadded' => $this->now(), 'startdate' => $this->today(), 'duedate' => $due, 'addedfrom' => $this->me() ?: (int) $sid,
            'status' => 1, 'rel_id' => (int) $f['clientid'], 'rel_type' => 'customer', 'is_public' => 0, 'billable' => 0, 'visible_to_client' => 0,
        ]);
        $task = (int) $this->db->insert_id();
        $this->db->insert($this->tbl('task_assigned'), ['staffid' => (int) $sid, 'taskid' => $task, 'assigned_from' => $this->me() ?: (int) $sid]);
        return $task;
    }

    // ------------------------------------------------------------------ تعليم الخطوات

    /** مين يقدر يعلّم الخطوة: المسؤول عنها أو اللي معاه صلاحية تعديل (الكنترولر بيبعتها) */
    public function can_tick(array $s, $can_edit)
    {
        return $can_edit || ((int) $s['staff_id'] && (int) $s['staff_id'] === $this->me());
    }

    /**
     * ✔ الخطوة خلصت (أو "مش محتاجة" بسبب). بتقفل التاسك بتاعتها، ولو المرحلة خلصت ← اللي بعدها تنزل.
     * بيرجع رسالة للمستخدم.
     */
    public function tick($step_id, $note = null, $skip = false, $can_edit = false, $from_task = false)
    {
        $s = $this->step($step_id);
        $f = $this->file($s['file_id']);
        if ($f['status'] !== 'open') {
            throw new Exception('الملف ده مقفول');
        }
        if ($s['status'] !== 'open') {
            throw new Exception($s['status'] === 'waiting' ? 'الخطوة دي لسه مرحلتها مانزلتش — خلّص اللي قبلها الأول' : 'الخطوة دي متعلّمة خلاص');
        }
        if (!$from_task && !$this->can_tick($s, $can_edit)) {
            throw new Exception('الخطوة دي على ' . $this->staff_name($s['staff_id']) . ' — هو اللي يعلّمها');
        }
        $note = $note !== null ? trim((string) $note) : '';
        if ($skip && $note === '') {
            throw new Exception('اكتب ليه الخطوة دي مش محتاجة');
        }
        $this->db->update($this->tbl('dse_onb_steps'), [
            'status' => $skip ? 'skipped' : 'done', 'done_by' => $this->me() ?: ($from_task ? (int) $s['staff_id'] : null), 'done_at' => $this->now(),
            'note' => $note !== '' ? mb_substr($note, 0, 500) : $s['note'],
        ], ['id' => (int) $s['id']]);
        if ($s['task_id'] && !$from_task && $this->has('tasks')) {
            $this->db->query('UPDATE ' . $this->tbl('tasks') . ' SET status = 5, datefinished = ? WHERE id = ? AND status <> 5', [$this->now(), (int) $s['task_id']]);
        }
        $before = (int) $f['phase'];
        $this->release($f['id']);
        $f2 = $this->file($f['id']);
        if ($f2['status'] === 'done') {
            return '✅ الخطوة اتعلّمت — والملف كله خلص 🎉';
        }
        if ((int) $f2['phase'] !== $before) {
            return '✅ المرحلة خلصت — تاسكات "' . (dse_onb_phases()[(int) $f2['phase']] ?? '') . '" نزلت على التيم';
        }
        return '✅ الخطوة اتعلّمت';
    }

    /** الأدمن: يرجّع خطوة اتعلّمت غلط (والتاسك بتاعتها تتفتح تاني). المراحل اللي نزلت بتفضل زي ما هي */
    public function reopen($step_id)
    {
        $s = $this->step($step_id);
        if (!in_array($s['status'], ['done', 'skipped'], true)) {
            throw new Exception('الخطوة دي مش متعلّمة');
        }
        $this->db->update($this->tbl('dse_onb_steps'), ['status' => 'open', 'done_by' => null, 'done_at' => null], ['id' => (int) $s['id']]);
        if ($s['task_id'] && $this->has('tasks')) {
            $this->db->query('UPDATE ' . $this->tbl('tasks') . ' SET status = 1, datefinished = NULL WHERE id = ?', [(int) $s['task_id']]);
        }
        $f = $this->file($s['file_id']);
        if ($f['status'] === 'done') {
            $this->db->update($this->tbl('dse_onb_files'), ['status' => 'open', 'closed_at' => null], ['id' => (int) $f['id']]);
        }
        return 'الخطوة رجعت مفتوحة';
    }

    /** تغيير المسؤول عن خطوة (والتاسك بتتنقل له) */
    public function reassign($step_id, $staff_id)
    {
        $s   = $this->step($step_id);
        $sid = (int) $staff_id;
        if (!$sid || !$this->row('SELECT staffid FROM ' . $this->tbl('staff') . ' WHERE staffid = ? AND active = 1', [$sid])) {
            throw new Exception('اختار موظف');
        }
        $this->db->update($this->tbl('dse_onb_steps'), ['staff_id' => $sid], ['id' => (int) $s['id']]);
        if ($s['task_id'] && $this->has('task_assigned')) {
            $this->db->query('DELETE FROM ' . $this->tbl('task_assigned') . ' WHERE taskid = ?', [(int) $s['task_id']]);
            $this->db->insert($this->tbl('task_assigned'), ['staffid' => $sid, 'taskid' => (int) $s['task_id'], 'assigned_from' => $this->me() ?: $sid]);
        }
        if ($s['status'] === 'open') {
            $f = $this->file($s['file_id']);
            $this->notify([$sid], '📂 ملف ' . $f['company'] . ': ' . $s['title'], 'dse_onboarding/file/' . (int) $f['id']);
        }
        return 'الخطوة اتنقلت لـ ' . $this->staff_name($sid);
    }

    /** إلغاء الملف (مثلًا العميل رجع في كلامه) — التاسكات المفتوحة بتتقفل */
    public function cancel($file_id, $note)
    {
        $f = $this->file($file_id);
        if (trim((string) $note) === '') {
            throw new Exception('اكتب سبب إلغاء الملف');
        }
        if ($f['status'] !== 'open') {
            throw new Exception('الملف ده مش مفتوح');
        }
        foreach ($this->steps($file_id) as $s) {
            if ($s['status'] === 'open' && $s['task_id'] && $this->has('tasks')) {
                $this->db->query('UPDATE ' . $this->tbl('tasks') . ' SET status = 5, datefinished = ? WHERE id = ? AND status <> 5', [$this->now(), (int) $s['task_id']]);
            }
        }
        $this->db->update($this->tbl('dse_onb_files'), ['status' => 'cancelled', 'closed_at' => $this->now(), 'note' => mb_substr('اتلغى: ' . trim($note), 0, 500)], ['id' => (int) $f['id']]);
        return 'الملف اتلغى';
    }

    /** اللي قفل التاسك من Perfex نفسه (Complete) ← الخطوة تتعلّم صح لوحدها */
    public function sync_tasks()
    {
        if (!$this->has('tasks')) {
            return 0;
        }
        $n = 0;
        $rows = $this->rows('SELECT s.id FROM ' . $this->tbl('dse_onb_steps') . ' s JOIN ' . $this->tbl('dse_onb_files') . ' f ON f.id = s.file_id JOIN ' . $this->tbl('tasks')
            . " t ON t.id = s.task_id WHERE s.status = 'open' AND f.status = 'open' AND t.status = 5");
        foreach ($rows as $r) {
            try {
                $this->tick($r['id'], 'اتقفلت من التاسك في Perfex', false, true, true);
                $n++;
            } catch (Exception $e) {
                // اتعلّمت في نفس اللحظة من مكان تاني
            }
        }
        return $n;
    }

    // ------------------------------------------------------------------ الفتح الأوتوماتيك

    /**
     * عميل جديد (اتسجل بعد تسطيب البلاجين) اتسجلتله دفعة ومالوش أي ملف ← يتفتحله ملف لوحده.
     * العملاء القدام مبيتفتحلهمش ملفات (حتى لو جددوا).
     */
    public function auto_open($clientid = null)
    {
        if (get_option('dse_onb_auto_open') !== '1' || !$this->has('invoicepaymentrecords') || !$this->has('invoices')) {
            return [];
        }
        $since = (string) get_option('dse_onb_auto_since');
        if ($since === '') {
            return [];
        }
        $sql = 'SELECT DISTINCT i.clientid FROM ' . $this->tbl('invoicepaymentrecords') . ' r JOIN ' . $this->tbl('invoices') . ' i ON i.id = r.invoiceid JOIN '
            . $this->tbl('clients') . ' c ON c.userid = i.clientid WHERE c.datecreated >= ? AND i.clientid NOT IN (SELECT clientid FROM ' . $this->tbl('dse_onb_files') . ')';
        $b = [$since];
        if ($clientid) {
            $sql .= ' AND i.clientid = ?';
            $b[]  = (int) $clientid;
        }
        $opened = [];
        foreach ($this->rows($sql . ' LIMIT 20', $b) as $r) {
            $id = $this->open_file($r['clientid'], 'payment', 'اتفتح لوحده مع أول دفعة');
            if ($id) {
                $opened[] = $id;
            }
        }
        return $opened;
    }

    /** دفعة اتسجلت في Perfex (hook) ← العميل بتاعها */
    public function client_of_payment($payment_id)
    {
        $r = $this->row('SELECT i.clientid FROM ' . $this->tbl('invoicepaymentrecords') . ' r JOIN ' . $this->tbl('invoices') . ' i ON i.id = r.invoiceid WHERE r.id = ?', [(int) $payment_id]);
        return $r ? (int) $r['clientid'] : null;
    }

    // ------------------------------------------------------------------ فورم الدكاترة على الجروب

    /** بيحط رسالة الفورم في طابور واتساب الاستوديو (بتروح جروب العميل) */
    public function send_form($step_id)
    {
        $s = $this->step($step_id);
        $f = $this->file($s['file_id']);
        $url = trim((string) get_option('dse_onb_form_url'));
        if ($url === '') {
            throw new Exception('حط لينك فورم الدكاترة في إعدادات فتح الملف الأول');
        }
        if (!$this->has('dse_wa_outbox') || !$this->has('dse_clients')) {
            throw new Exception('بلاجين الاستوديو والباقات مش متسطبة — ابعت اللينك بإيدك');
        }
        $c    = $this->row('SELECT wa_group_jid, wa_group_link FROM ' . $this->tbl('dse_clients') . ' WHERE clientid = ?', [(int) $f['clientid']]);
        $dest = $c['wa_group_jid'] ?? null ?: (!empty($c['wa_group_link']) ? 'pending' : null);
        if (!$dest) {
            throw new Exception('العميل مالوش جروب واتساب — خلّص خطوة الجروب الأول');
        }
        $name = preg_replace('/^(د\.|دكتور|دكتورة|dr\.?)\s*/iu', '', trim((string) $f['company']));
        $body = strtr((string) (get_option('dse_onb_form_msg') ?: dse_onb_default_options()['dse_onb_form_msg']), ['{name}' => $name, '{link}' => $url]);
        $this->db->insert($this->tbl('dse_wa_outbox'), [
            'clientid' => (int) $f['clientid'], 'msg_key' => 'onb_form', 'dedupe_key' => 'onb_form:' . (int) $s['id'] . ':' . $this->t() . ':' . mt_rand(100, 999),
            'destination' => $dest, 'body' => $body, 'manual' => 1, 'status' => 'queued', 'created_by' => $this->me() ?: null, 'created_at' => $this->now(),
        ]);
        $this->db->update($this->tbl('dse_onb_steps'), ['last_action' => 'الفورم اتبعت على الجروب ' . date('d/m H:i', $this->t())], ['id' => (int) $s['id']]);
        return '📨 الفورم في طابور الواتساب — هيتبعت على جروب العميل. علّم صح لما الدكتور يملاه.';
    }

    // ------------------------------------------------------------------ تنبيهات

    private function ids_option($k)
    {
        return array_values(array_filter(array_map('intval', preg_split('/[\s,;]+/', (string) get_option($k)))));
    }

    private function notify(array $ids, $text, $link)
    {
        if (!function_exists('add_notification')) {
            return;
        }
        $sent = [];
        foreach (array_unique(array_filter(array_map('intval', $ids))) as $sid) {
            if ($sid === $this->me()) {
                continue; // اللي عمل الحركة مش محتاج تنبيه
            }
            if (add_notification(['description' => 'dse_onb_notification', 'touserid' => $sid, 'link' => $link, 'additional_data' => serialize([$text])])) {
                $sent[] = $sid;
            }
        }
        if ($sent && function_exists('pusher_trigger_notification')) {
            pusher_trigger_notification($sent);
        }
    }
}
