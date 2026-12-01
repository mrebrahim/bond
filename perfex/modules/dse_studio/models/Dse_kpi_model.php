<?php

defined('BASEPATH') or exit('No direct script access allowed');

require_once __DIR__ . '/../helpers/dse_studio_setup.php';
require_once __DIR__ . '/../helpers/dse_kpi_helper.php';

/**
 * KPI الموظفين — كله بيتحسب من الداتا: تاسكات Perfex (بالميعاد الأصلي) · تقييم العملاء · الـ CRM · الاستوديو.
 * أي مؤشر مالوش داتا في الشهر (null) مبيدخلش في الحساب والأوزان بتتوزع على الباقي — مفيش "أسبوع فاضي = صفر".
 */
class Dse_kpi_model extends App_Model
{
    /** للاختبارات: وقت ثابت بدل time() */
    public $fixed_time = null;

    /** @var Dse_studio_model|null — للأقساط ومواعيد التنزيل */
    public $studio = null;

    private $cache = [];
    private static $schema_checked = false;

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

    private function opt($k, $d = null)
    {
        $v = get_option($k);
        return ($v === '' || $v === null || $v === false) ? $d : $v;
    }

    private function has($t)
    {
        return $this->db->table_exists($this->tbl($t));
    }

    /** الجداول/الأعمدة الجديدة لو Perfex ماشغّلش الـ migration */
    public function ensure_schema()
    {
        if (self::$schema_checked) {
            return;
        }
        self::$schema_checked = true;
        if (function_exists('dse_studio_add_missing_columns')) {
            dse_studio_add_missing_columns(['dse_posts' => ['shooter_id', 'editor_id', 'rate_token']]);
        }
        foreach (['dse_kpi_tasks', 'dse_kpi_ratings', 'dse_kpi_manual', 'dse_kpi_snapshots'] as $t) {
            if (!$this->has($t)) {
                foreach (dse_studio_create_sql($t, dse_studio_schema()[$t], db_prefix(), ($this->db->dbdriver ?? 'mysqli') === 'sqlite' ? 'sqlite' : 'mysql', 'utf8mb4') as $sql) {
                    $this->db->query($sql);
                }
            }
        }
    }

    public static function reset_schema_check()
    {
        self::$schema_checked = false;
    }

    // =================================================================
    // الأدوار
    // =================================================================
    /** [staffid => role] للموظفين الشغالين بس */
    public function staff_roles()
    {
        $map = json_decode((string) $this->opt('dse_kpi_roles', '{}'), true) ?: [];
        $out = [];
        if (!$map) {
            return $out;
        }
        $ids = array_map('intval', array_keys($map));
        foreach ($this->rows('SELECT staffid FROM ' . $this->tbl('staff') . ' WHERE active = 1 AND staffid IN (' . implode(',', $ids) . ')') as $s) {
            $r = $map[(string) $s['staffid']] ?? ($map[(int) $s['staffid']] ?? '');
            if (isset(dse_kpi_roles()[$r])) {
                $out[(int) $s['staffid']] = $r;
            }
        }
        return $out;
    }

    public function save_roles(array $roles)
    {
        $clean = [];
        foreach ($roles as $sid => $r) {
            if ((int) $sid > 0 && isset(dse_kpi_roles()[$r])) {
                $clean[(string) (int) $sid] = $r;
            }
        }
        update_option('dse_kpi_roles', json_encode($clean));
        $this->cache = [];
    }

    /** أوزان الدور (الافتراضي + تعديلات الإعدادات) */
    public function weights($role)
    {
        $def = dse_kpi_roles()[$role]['weights'] ?? [];
        $ov  = json_decode((string) $this->opt('dse_kpi_weights', ''), true) ?: [];
        if (!empty($ov[$role]) && is_array($ov[$role])) {
            $w = [];
            foreach ($ov[$role] as $k => $v) {
                if (isset(dse_kpi_metrics()[$k]) && (float) $v > 0) {
                    $w[$k] = (float) $v;
                }
            }
            if ($w) {
                return $w;
            }
        }
        return $def;
    }

    public function save_weights(array $in)
    {
        $out = [];
        foreach (dse_kpi_roles() as $role => $def) {
            if (empty($in[$role]) || !is_array($in[$role])) {
                continue;
            }
            $w   = [];
            $sum = 0;
            foreach ($in[$role] as $k => $v) {
                if (isset(dse_kpi_metrics()[$k]) && (float) $v > 0) {
                    $w[$k] = round((float) $v, 1);
                    $sum += $w[$k];
                }
            }
            if ($w && abs($sum - 100) > 0.5) {
                throw new Exception('أوزان "' . $def['label'] . '" مجموعها ' . $sum . '% — لازم 100%');
            }
            if ($w && $w != $def['weights']) {
                $out[$role] = $w;
            }
        }
        update_option('dse_kpi_weights', $out ? json_encode($out) : '');
        $this->cache = [];
    }

    // =================================================================
    // تتبّع ميعاد التاسكات (الأصلي والترحيل)
    // =================================================================
    /** بيتنادى من الكرون: أول مرة نشوف التاسك بنحفظ ميعادها الأصلي · أي تغيير بعد كده = ترحيل */
    public function track_tasks()
    {
        $this->ensure_schema();
        if (!$this->has('tasks')) {
            return 0;
        }
        $since = date('Y-m-d', $this->t() - 90 * 86400);
        $n     = 0;
        $rows  = $this->rows('SELECT t.id, t.duedate, k.task_id AS known, k.current_due FROM ' . $this->tbl('tasks') . ' t LEFT JOIN ' . $this->tbl('dse_kpi_tasks') . ' k ON k.task_id = t.id
            WHERE t.duedate IS NOT NULL AND (t.status <> 5 OR t.datefinished >= ? OR k.task_id IS NULL) AND t.dateadded >= ?', [date('Y-m-d H:i:s', $this->t() - 3 * 86400), $since]);
        foreach ($rows as $r) {
            $due = substr((string) $r['duedate'], 0, 10);
            if (!$r['known']) {
                $this->db->insert($this->tbl('dse_kpi_tasks'), ['task_id' => (int) $r['id'], 'original_due' => $due, 'current_due' => $due, 'changes' => 0, 'first_seen' => $this->now()]);
                $n++;
            } elseif ($due !== (string) $r['current_due']) {
                $this->db->query('UPDATE ' . $this->tbl('dse_kpi_tasks') . ' SET current_due = ?, changes = changes + 1, last_change = ? WHERE task_id = ?', [$due, $this->now(), (int) $r['id']]);
                $n++;
            }
        }
        return $n;
    }

    // =================================================================
    // الشهر
    // =================================================================
    public function month_ok($month)
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $month)) {
            throw new Exception('الشهر غلط');
        }
        return $month;
    }

    /** [أول الشهر, آخره, لحد فين نحسب (النهارده لو الشهر ده)] */
    private function range($month)
    {
        $start = $month . '-01';
        $end   = date('Y-m-t', strtotime($start));
        $until = min($end, $this->today());
        return [$start, $end, $until];
    }

    private function workdays($from, $to)
    {
        $off  = array_map('intval', array_filter(explode(',', (string) $this->opt('dse_kpi_weekend', '5')), 'strlen'));
        $days = [];
        for ($d = strtotime($from); $d <= strtotime($to); $d += 86400) {
            if (!in_array((int) date('w', $d), $off, true)) {
                $days[] = date('Y-m-d', $d);
            }
        }
        return $days;
    }

    private function days_between($a, $b)
    {
        return (int) round((strtotime(substr($b, 0, 10)) - strtotime(substr($a, 0, 10))) / 86400);
    }

    private function name($sid)
    {
        $s = $this->row('SELECT firstname, lastname FROM ' . $this->tbl('staff') . ' WHERE staffid = ?', [(int) $sid]);
        return $s ? trim($s['firstname'] . ' ' . $s['lastname']) : '#' . (int) $sid;
    }

    private function company($cid)
    {
        $c = $this->row('SELECT company FROM ' . $this->tbl('clients') . ' WHERE userid = ?', [(int) $cid]);
        return $c ? (string) $c['company'] : '#' . (int) $cid;
    }

    private function result($score, $value, $items = [])
    {
        return ['score' => $score === null ? null : round(max(0, min(100, $score)), 1), 'value' => $value, 'items' => $items];
    }

    // =================================================================
    // مؤشرات التاسكات
    // =================================================================
    /** تاسكات الموظف اللي ميعادها (الأصلي) في الشهر */
    private function staff_tasks($sid, $start, $end)
    {
        if (!$this->has('tasks') || !$this->has('task_assigned')) {
            return [];
        }
        return $this->rows('SELECT t.id, t.name, t.dateadded, t.duedate, t.datefinished, t.status, k.original_due, k.changes FROM ' . $this->tbl('tasks') . ' t
            JOIN ' . $this->tbl('task_assigned') . ' a ON a.taskid = t.id LEFT JOIN ' . $this->tbl('dse_kpi_tasks') . ' k ON k.task_id = t.id
            WHERE a.staffid = ? AND t.duedate IS NOT NULL AND COALESCE(k.original_due, t.duedate) BETWEEN ? AND ? ORDER BY t.duedate, t.id', [(int) $sid, $start, $end . ' 23:59:59']);
    }

    /** تاسك اتعملت واتقفلت في أقل من 5 دقايق = سجل شغل، مش بتدخل في الديدلاين */
    private function instant($t)
    {
        return $t['datefinished'] && strtotime($t['datefinished']) - strtotime($t['dateadded']) < 300;
    }

    private function finished($t)
    {
        return (int) $t['status'] === 5 && $t['datefinished'];
    }

    /** درجة تاسك واحدة: في ميعادها الأصلي 100 · كل يوم تأخير −25 */
    private function task_score($t, &$late_days)
    {
        $orig  = substr((string) ($t['original_due'] ?: $t['duedate']), 0, 10);
        $today = $this->today();
        if ($this->finished($t)) {
            $late_days = max(0, $this->days_between($orig, $t['datefinished']));
        } elseif ($orig < $today) {
            $late_days = $this->days_between($orig, $today);
        } else {
            return null; // ميعادها لسه (أو النهارده) ومتقفلتش
        }
        return max(0, 100 - 25 * $late_days);
    }

    private function m_deadline($sid, $month)
    {
        [$start, , $until] = $this->range($month);
        $sum = 0;
        $n   = 0;
        $items = [];
        foreach ($this->staff_tasks($sid, $start, $until) as $t) {
            if ($this->instant($t)) {
                continue;
            }
            $late = 0;
            $s    = $this->task_score($t, $late);
            if ($s === null) {
                continue;
            }
            $sum += $s;
            $n++;
            $orig = substr((string) ($t['original_due'] ?: $t['duedate']), 0, 10);
            if ($late > 0) {
                $items[] = '"' . $t['name'] . '" — ميعادها ' . dse_kpi_day($orig) . ($this->finished($t) ? ' واتقفلت ' . dse_kpi_day($t['datefinished']) : ' ولسه متقفلتش')
                    . ' (' . $late . ' يوم تأخير' . ((int) $t['changes'] ? ' · اترحّلت ' . (int) $t['changes'] . ' مرة' : '') . ') −' . min(100, 25 * $late);
            }
        }
        if (!$n) {
            return $this->result(null, 'مفيش تاسكات بميعاد الشهر ده');
        }
        return $this->result($sum / $n, $n . ' تاسك · ' . ($n - count($items)) . ' في ميعادها', $items);
    }

    private function m_completion($sid, $month)
    {
        [$start, , $until] = $this->range($month);
        $total = 0;
        $done  = 0;
        $items = [];
        foreach ($this->staff_tasks($sid, $start, $until) as $t) {
            $orig = substr((string) ($t['original_due'] ?: $t['duedate']), 0, 10);
            if (!$this->finished($t) && $orig >= $this->today()) {
                continue;
            }
            $total++;
            if ($this->finished($t)) {
                $done++;
            } else {
                $items[] = '"' . $t['name'] . '" — ميعادها ' . dse_kpi_day($orig) . ' ومتسلمتش';
            }
        }
        if (!$total) {
            return $this->result(null, 'مفيش تاسكات ميعادها جه');
        }
        return $this->result(100 * $done / $total, $done . ' من ' . $total, $items);
    }

    private function is_revision($t)
    {
        return mb_strpos(trim((string) $t['name']), 'تعديل') === 0;
    }

    private function m_returns($sid, $month)
    {
        [$start, $end] = $this->range($month);
        if (!$this->has('tasks') || !$this->has('task_assigned')) {
            return $this->result(null, '');
        }
        $tasks = $this->rows('SELECT t.id, t.name, t.dateadded, t.datefinished, t.status FROM ' . $this->tbl('tasks') . ' t JOIN ' . $this->tbl('task_assigned') . ' a ON a.taskid = t.id
            WHERE a.staffid = ? AND ((t.dateadded BETWEEN ? AND ?) OR (t.datefinished BETWEEN ? AND ?))', [(int) $sid, $start, $end . ' 23:59:59', $start, $end . ' 23:59:59']);
        $tagged = [];
        if ($this->has('taggables') && $this->has('tags') && $tasks) {
            foreach ($this->rows('SELECT g.rel_id FROM ' . $this->tbl('taggables') . ' g JOIN ' . $this->tbl('tags') . " t ON t.id = g.tag_id WHERE g.rel_type = 'task' AND t.name = 'تعديل' AND g.rel_id IN (" . implode(',', array_map('intval', array_column($tasks, 'id'))) . ')') as $g) {
                $tagged[(int) $g['rel_id']] = 1;
            }
        }
        $rev   = 0;
        $base  = 0;
        $items = [];
        foreach ($tasks as $t) {
            $is_rev = isset($tagged[(int) $t['id']]) || $this->is_revision($t);
            if ($is_rev && substr($t['dateadded'], 0, 7) === $month) {
                $rev++;
                $items[] = '"' . $t['name'] . '" ' . dse_kpi_day($t['dateadded']);
            } elseif (!$is_rev && $this->finished($t) && substr($t['datefinished'], 0, 7) === $month) {
                $base++;
            }
        }
        if (!$base && !$rev) {
            return $this->result(null, 'مفيش شغل اتسلّم');
        }
        $ratio = $rev / max(1, $base);
        $score = $ratio <= 0.1 ? 100 : ($ratio >= 0.5 ? 0 : 100 * (0.5 - $ratio) / 0.4);
        return $this->result($score, $rev . ' تعديل على ' . $base . ' شغلانة (' . round(100 * $ratio) . '%)', $items);
    }

    private function m_plan_morning($sid, $month)
    {
        [$start, , $until] = $this->range($month);
        if (!$this->has('tasks') || !$this->has('task_assigned')) {
            return $this->result(null, '');
        }
        $hour = (int) $this->opt('dse_kpi_morning_hour', 12);
        $last = $until;
        if ($until === $this->today() && (int) date('G', $this->t()) < $hour) {
            $last = date('Y-m-d', strtotime($until) - 86400); // النهارده لسه الصبح
        }
        $days = $last >= $start ? $this->workdays($start, $last) : [];
        if (!$days) {
            return $this->result(null, 'لسه مفيش أيام شغل');
        }
        $hit = [];
        foreach ($this->rows('SELECT t.dateadded FROM ' . $this->tbl('tasks') . ' t JOIN ' . $this->tbl('task_assigned') . ' a ON a.taskid = t.id WHERE a.staffid = ? AND t.dateadded BETWEEN ? AND ?',
            [(int) $sid, $start, $last . ' 23:59:59']) as $r) {
            if ((int) date('G', strtotime($r['dateadded'])) < $hour) {
                $hit[substr($r['dateadded'], 0, 10)] = 1;
            }
        }
        $miss = array_values(array_filter($days, function ($d) use ($hit) { return !isset($hit[$d]); }));
        return $this->result(100 * (count($days) - count($miss)) / count($days), (count($days) - count($miss)) . ' من ' . count($days) . ' يوم شغل',
            $miss ? ['أيام من غير خطة قبل الساعة ' . $hour . ': ' . implode(' · ', array_map('dse_kpi_day', array_slice($miss, 0, 15))) . (count($miss) > 15 ? ' …' : '')] : []);
    }

    // =================================================================
    // تقييم العميل
    // =================================================================
    private function m_rating($month, array $aspects, $sid = null)
    {
        [$start, $end] = $this->range($month);
        $sql = 'SELECT r.*, p.post_url FROM ' . $this->tbl('dse_kpi_ratings') . ' r LEFT JOIN ' . $this->tbl('dse_posts') . ' p ON p.id = r.post_id
            WHERE r.created_at BETWEEN ? AND ? AND r.aspect IN (' . implode(',', array_fill(0, count($aspects), '?')) . ')';
        $b = array_merge([$start, $end . ' 23:59:59'], $aspects);
        if ($sid !== null) {
            $sql .= ' AND r.staff_id = ?';
            $b[]  = (int) $sid;
        }
        $rows = $this->rows($sql . ' ORDER BY r.id', $b);
        if (!$rows) {
            return $this->result(null, 'لسه مفيش تقييمات');
        }
        $avg   = array_sum(array_column($rows, 'score')) / count($rows);
        $items = [];
        foreach ($rows as $r) {
            if ((int) $r['score'] <= 3) {
                $items[] = str_repeat('⭐', (int) $r['score']) . ' ' . (dse_kpi_aspects()[$r['aspect']] ?? $r['aspect']) . ' — ' . $this->company($r['clientid'])
                    . ($r['note'] ? ': "' . $r['note'] . '"' : '') . ($r['source'] === 'call' ? ' (من مكالمة)' : '');
            }
        }
        return $this->result(100 * $avg / 5, round($avg, 1) . ' من 5 (' . count($rows) . ' تقييم)', $items);
    }

    // =================================================================
    // مؤشرات المحتوى ومتابعة العملاء (على مستوى الشركة)
    // =================================================================
    private function active_clients($month)
    {
        [$start, $end] = $this->range($month);
        return $this->rows('SELECT DISTINCT p.clientid FROM ' . $this->tbl('dse_packages') . " p WHERE p.status IN ('active','pending','expired') AND (p.historic IS NULL OR p.historic = 0)
            AND p.start_date <= ? AND p.end_date >= ?", [$end, $start]);
    }

    private function m_posts_on_time($month)
    {
        [$start, , $until] = $this->range($month);
        if (!$this->studio || !$this->has('dse_publish_slots')) {
            return $this->result(null, '');
        }
        $scores = [];
        $items  = [];
        foreach ($this->active_clients($month) as $c) {
            $slots = $this->studio->publish_slots($c['clientid']);
            if (!$slots) {
                continue;
            }
            $expected = 0;
            for ($d = strtotime($start); $d <= strtotime($until); $d += 86400) {
                if (isset($slots[(int) date('w', $d)])) {
                    $expected++;
                }
            }
            if (!$expected) {
                continue;
            }
            $got = (int) $this->row('SELECT COUNT(*) AS n FROM ' . $this->tbl('dse_posts') . ' WHERE clientid = ? AND published_at BETWEEN ? AND ?', [$c['clientid'], $start, $until . ' 23:59:59'])['n'];
            $scores[] = min(1, $got / $expected);
            if ($got < $expected) {
                $items[] = $this->company($c['clientid']) . ': نزل ' . $got . ' من ' . $expected;
            }
        }
        if (!$scores) {
            return $this->result(null, 'مفيش عملاء ليهم مواعيد تنزيل');
        }
        return $this->result(100 * array_sum($scores) / count($scores), count($scores) - count($items) . ' من ' . count($scores) . ' عميل نزلوا في مواعيدهم', $items);
    }

    private function m_scripts_ready($month)
    {
        [$start, $end] = $this->range($month);
        if (!$this->has('dse_content_items')) {
            return $this->result(null, '');
        }
        $to   = min($end, date('Y-m-d', $this->t() + 2 * 86400));
        $rows = $this->rows('SELECT clientid, publish_date, topic, script FROM ' . $this->tbl('dse_content_items') . ' WHERE publish_date BETWEEN ? AND ? ORDER BY publish_date', [$start, $to]);
        if (!$rows) {
            return $this->result(null, 'مفيش مواضيع في الكالندر');
        }
        $miss = array_values(array_filter($rows, function ($r) { return trim((string) $r['script']) === ''; }));
        return $this->result(100 * (count($rows) - count($miss)) / count($rows), (count($rows) - count($miss)) . ' من ' . count($rows) . ' موضوع ليه سكربت',
            array_map(function ($r) { return $this->company($r['clientid']) . ' ' . dse_kpi_day($r['publish_date']) . ($r['topic'] ? ' — ' . $r['topic'] : '') . ': من غير سكربت'; }, array_slice($miss, 0, 20)));
    }

    private function m_plan_ready($month)
    {
        if (!$this->has('dse_content_plans')) {
            return $this->result(null, '');
        }
        $clients = $this->active_clients($month);
        if (!$clients) {
            return $this->result(null, 'مفيش عملاء شغالين');
        }
        $ok    = 0;
        $items = [];
        foreach ($clients as $c) {
            $p = $this->row('SELECT p.created_at, (SELECT COUNT(*) FROM ' . $this->tbl('dse_content_items') . ' i WHERE i.plan_id = p.id) AS n FROM ' . $this->tbl('dse_content_plans') . ' p WHERE p.clientid = ? AND p.month = ?', [$c['clientid'], $month]);
            if ($p && (int) $p['n'] > 0 && $p['created_at'] < $month . '-01 00:00:00') {
                $ok++;
            } else {
                $items[] = $this->company($c['clientid']) . ($p ? ($p['n'] ? ': الخطة اتعملت ' . dse_kpi_day($p['created_at']) . ' (بعد أول الشهر)' : ': الخطة من غير مواضيع') : ': مفيش خطة');
            }
        }
        return $this->result(100 * $ok / count($clients), $ok . ' من ' . count($clients) . ' عميل', $items);
    }

    /** متابعة كل عميل أسبوعيًا: أسبوع فيه حاجة اتسجلت من الموظف ده على العميل */
    private function m_client_followup($sid, $month)
    {
        [$start, , $until] = $this->range($month);
        $clients = $this->active_clients($month);
        if (!$clients) {
            return $this->result(null, 'مفيش عملاء شغالين');
        }
        $total = 0;
        $hit   = 0;
        $miss  = [];
        for ($w = strtotime($start); $w <= strtotime($until); $w += 7 * 86400) {
            $a       = date('Y-m-d', $w);
            $b       = date('Y-m-d', min($w + 6 * 86400, strtotime($until)));
            $partial = $w + 6 * 86400 > strtotime($until); // الأسبوع لسه مخلصش ← مبيتحسبش عليه لو مااتابعش
            foreach ($clients as $c) {
                $t = $this->touched($sid, $c['clientid'], $a, $b . ' 23:59:59');
                if ($t) {
                    $hit++;
                    $total++;
                } elseif (!$partial) {
                    $total++;
                    $miss[$c['clientid']][] = dse_kpi_day($a);
                }
            }
        }
        if (!$total) {
            return $this->result(null, 'لسه أول أسبوع');
        }
        $items = [];
        foreach ($miss as $cid => $weeks) {
            $items[] = $this->company($cid) . ': مفيش متابعة أسبوع ' . implode(' · ', $weeks);
        }
        return $this->result(100 * $hit / $total, $hit . ' من ' . $total . ' (عميل × أسبوع)', $items);
    }

    private function touched($sid, $cid, $a, $b)
    {
        $checks = [
            ['notes', "SELECT id FROM {t} WHERE rel_type = 'customer' AND rel_id = ? AND addedfrom = ? AND dateadded BETWEEN ? AND ? LIMIT 1"],
            ['dse_alerts', 'SELECT id FROM {t} WHERE clientid = ? AND handled_by = ? AND handled_at BETWEEN ? AND ? LIMIT 1'],
            ['dse_wa_outbox', 'SELECT id FROM {t} WHERE clientid = ? AND manual = 1 AND created_by = ? AND created_at BETWEEN ? AND ? LIMIT 1'],
            ['dse_kpi_ratings', "SELECT id FROM {t} WHERE clientid = ? AND source = 'call' AND created_by = ? AND created_at BETWEEN ? AND ? LIMIT 1"],
            ['dse_sessions', 'SELECT id FROM {t} WHERE clientid = ? AND created_by = ? AND created_at BETWEEN ? AND ? LIMIT 1'],
        ];
        foreach ($checks as [$t, $sql]) {
            if ($this->has($t) && $this->row(str_replace('{t}', $this->tbl($t), $sql), [(int) $cid, (int) $sid, $a, $b])) {
                return true;
            }
        }
        return false;
    }

    private function m_runway($month)
    {
        [$start, $end] = $this->range($month);
        $clients = $this->active_clients($month);
        if (!$clients) {
            return $this->result(null, 'مفيش عملاء شغالين');
        }
        $flag = $this->rows('SELECT DISTINCT clientid FROM ' . $this->tbl('dse_alerts') . " WHERE alert_key = 'no_content' AND created_at BETWEEN ? AND ?", [$start, $end . ' 23:59:59']);
        $ids  = array_intersect(array_map('intval', array_column($flag, 'clientid')), array_map('intval', array_column($clients, 'clientid')));
        return $this->result(100 * (1 - count($ids) / count($clients)), (count($clients) - count($ids)) . ' من ' . count($clients) . ' عميل محتواهم مخلصش',
            array_map(function ($cid) { return $this->company($cid) . ': جاله تنبيه "محتاج ييجي يصوّر"'; }, array_values($ids)));
    }

    private function m_alerts_24h($month)
    {
        [$start, $end] = $this->range($month);
        $cut  = date('Y-m-d H:i:s', $this->t() - 86400);
        $rows = $this->rows('SELECT id, clientid, alert_key, message, created_at, handled_at FROM ' . $this->tbl('dse_alerts') . " WHERE alert_key NOT IN ('wa_down','wa_up','rating_missing')
            AND created_at BETWEEN ? AND ? AND created_at <= ?", [$start, $end . ' 23:59:59', $cut]);
        if (!$rows) {
            return $this->result(null, 'مفيش تنبيهات');
        }
        $late = [];
        foreach ($rows as $r) {
            if (!$r['handled_at'] || strtotime($r['handled_at']) - strtotime($r['created_at']) > 86400) {
                $late[] = ($r['clientid'] ? $this->company($r['clientid']) . ': ' : '') . mb_substr($r['message'], 0, 70) . ' — ' . ($r['handled_at'] ? 'اتقفل بعد ' . round((strtotime($r['handled_at']) - strtotime($r['created_at'])) / 3600) . ' ساعة' : 'لسه مفتوح');
            }
        }
        return $this->result(100 * (count($rows) - count($late)) / count($rows), (count($rows) - count($late)) . ' من ' . count($rows) . ' تنبيه', array_slice($late, 0, 25));
    }

    private function m_renewal($month)
    {
        [$start, , $until] = $this->range($month);
        $ended = $this->rows('SELECT id, clientid, end_date FROM ' . $this->tbl('dse_packages') . " WHERE (historic IS NULL OR historic = 0) AND status <> 'cancelled' AND end_date BETWEEN ? AND ?", [$start, $until]);
        if (!$ended) {
            return $this->result(null, 'مفيش باقات خلصت لسه');
        }
        $ok    = 0;
        $items = [];
        foreach ($ended as $p) {
            $n = $this->row('SELECT id FROM ' . $this->tbl('dse_packages') . " WHERE clientid = ? AND id <> ? AND status <> 'cancelled' AND start_date >= ? LIMIT 1",
                [$p['clientid'], $p['id'], date('Y-m-d', strtotime($p['end_date']) - 15 * 86400)]);
            if ($n) {
                $ok++;
            } else {
                $items[] = $this->company($p['clientid']) . ': الباقة خلصت ' . dse_kpi_day($p['end_date']) . ' ومجددش';
            }
        }
        return $this->result(100 * $ok / count($ended), $ok . ' من ' . count($ended), $items);
    }

    private function m_collection($month)
    {
        [$start, $end] = $this->range($month);
        if (!$this->studio || !$this->has('dse_package_installments')) {
            return $this->result(null, '');
        }
        $grace = date('Y-m-d', $this->t() - 7 * 86400); // أسبوع سماح قبل ما يتحسب متأخر
        $total = 0;
        $ok    = 0;
        $items = [];
        foreach ($this->rows('SELECT DISTINCT package_id FROM ' . $this->tbl('dse_package_installments') . ' WHERE due_date BETWEEN ? AND ?', [$start, $end]) as $p) {
            foreach ($this->studio->package_installments($p['package_id']) as $x) {
                if ($x['due_date'] < $start || $x['due_date'] > $end) {
                    continue;
                }
                if ($x['state'] === 'paid') {
                    $total++;
                    $ok++;
                } elseif ($x['due_date'] <= $grace) {
                    $total++;
                    $items[] = $this->company($x['clientid']) . ': قسط ' . dse_kpi_day($x['due_date']) . ' — فاضل ' . number_format((float) ($x['unpaid'] ?? $x['amount'])) . ' ج.م';
                }
            }
        }
        if (!$total) {
            return $this->result(null, 'مفيش أقساط ميعادها عدّى');
        }
        return $this->result(100 * $ok / $total, $ok . ' من ' . $total . ' قسط', $items);
    }

    private function m_finance_entry($sid, $month)
    {
        [$start, $end] = $this->range($month);
        if (!$this->has('expenses') || !$this->db->field_exists('addedfrom', $this->tbl('expenses'))) {
            return $this->result(null, '');
        }
        $rows = $this->rows('SELECT expense_name, amount, date, dateadded FROM ' . $this->tbl('expenses') . ' WHERE addedfrom = ? AND date BETWEEN ? AND ?', [(int) $sid, $start, $end]);
        if (!$rows) {
            return $this->result(null, 'مسجلتش مصروفات الشهر ده');
        }
        $late = [];
        foreach ($rows as $r) {
            $d = $this->days_between($r['date'], $r['dateadded']);
            if ($d > 3) {
                $late[] = ($r['expense_name'] ?: 'مصروف') . ' ' . number_format((float) $r['amount']) . ' ج.م — تاريخه ' . dse_kpi_day($r['date']) . ' واتسجل بعد ' . $d . ' يوم';
            }
        }
        return $this->result(100 * (count($rows) - count($late)) / count($rows), (count($rows) - count($late)) . ' من ' . count($rows) . ' مصروف اتسجل في ميعاده', $late);
    }

    // =================================================================
    // اليدوي (تقييم المدير / HR)
    // =================================================================
    private function m_manual($sid, $month, $item)
    {
        $r = $this->row('SELECT m.*, s.firstname FROM ' . $this->tbl('dse_kpi_manual') . ' m LEFT JOIN ' . $this->tbl('staff') . ' s ON s.staffid = m.created_by WHERE m.staff_id = ? AND m.month = ? AND m.item = ?', [(int) $sid, $month, $item]);
        if (!$r) {
            return $this->result(null, 'لسه متقيّمش');
        }
        return $this->result((float) $r['score'], (int) $r['score'] . '%' . ($r['firstname'] ? ' (' . $r['firstname'] . ')' : ''), ['💬 ' . $r['comment']]);
    }

    public function save_manual($sid, $month, $item, $score, $comment)
    {
        $this->ensure_schema();
        $this->month_ok($month);
        $role = $this->staff_roles()[(int) $sid] ?? null;
        if (!$role) {
            throw new Exception('الموظف ده مالوش دور في الـ KPI — حدده من الإعدادات');
        }
        $m = dse_kpi_metrics()[$item] ?? null;
        if (!$m || !$m[2] || !isset($this->weights($role)[$item])) {
            throw new Exception('البند ده مش يدوي للدور ده');
        }
        if (!is_numeric($score) || $score < 0 || $score > 100) {
            throw new Exception('الدرجة من 0 لـ 100');
        }
        $comment = trim((string) $comment);
        if (mb_strlen($comment) < 5) {
            throw new Exception('اكتب السبب (تعليق) — مفيش تقييم من غير سبب');
        }
        $snap = $this->row('SELECT id FROM ' . $this->tbl('dse_kpi_snapshots') . ' WHERE staff_id = ? AND month = ?', [(int) $sid, $month]);
        if ($snap) {
            throw new Exception('الشهر ده اتقفل — مينفعش يتعدّل');
        }
        $this->db->query('DELETE FROM ' . $this->tbl('dse_kpi_manual') . ' WHERE staff_id = ? AND month = ? AND item = ?', [(int) $sid, $month, $item]);
        $this->db->insert($this->tbl('dse_kpi_manual'), ['staff_id' => (int) $sid, 'month' => $month, 'item' => $item, 'score' => (int) round($score),
            'comment' => mb_substr($comment, 0, 500), 'created_by' => get_staff_user_id() ?: null, 'created_at' => $this->now()]);
        $this->cache = [];
    }

    // =================================================================
    // الحساب
    // =================================================================
    private function metric($key, $sid, $month)
    {
        switch ($key) {
            case 'plan_morning':
                return $this->m_plan_morning($sid, $month);
            case 'deadline':
                return $this->m_deadline($sid, $month);
            case 'completion':
                return $this->m_completion($sid, $month);
            case 'returns':
                return $this->m_returns($sid, $month);
            case 'client_rating':
                return $this->m_rating($month, ['shoot', 'edit'], $sid);
            case 'content_rating':
                return $this->m_rating($month, ['content'], $sid);
            case 'rating_all':
                return $this->m_rating($month, ['shoot', 'edit', 'content']);
            case 'team_avg':
            case 'team_deadline':
                return $this->m_team($key, $sid, $month);
            case 'posts_on_time':
                return $this->m_posts_on_time($month);
            case 'scripts_ready':
                return $this->m_scripts_ready($month);
            case 'plan_ready':
                return $this->m_plan_ready($month);
            case 'client_followup':
                return $this->m_client_followup($sid, $month);
            case 'runway':
                return $this->m_runway($month);
            case 'alerts_24h':
                return $this->m_alerts_24h($month);
            case 'renewal':
                return $this->m_renewal($month);
            case 'collection':
                return $this->m_collection($month);
            case 'finance_entry':
                return $this->m_finance_entry($sid, $month);
            case 'company_deadline':
                return $this->m_company_deadline($sid, $month);
        }
        if (!empty(dse_kpi_metrics()[$key][2])) {
            return $this->m_manual($sid, $month, $key);
        }
        return $this->result(null, '');
    }

    private function m_team($key, $sid, $month)
    {
        $members = array_keys(array_filter($this->staff_roles(), function ($r) { return $r === 'production'; }));
        $members = array_values(array_diff($members, [(int) $sid]));
        $vals    = [];
        $items   = [];
        foreach ($members as $m) {
            $k = $this->compute($m, $month);
            $v = $key === 'team_avg' ? $k['total'] : ($k['metrics']['deadline']['score'] ?? null);
            if ($v !== null) {
                $vals[]  = $v;
                $items[] = $k['name'] . ': ' . $v . '%';
            }
        }
        if (!$vals) {
            return $this->result(null, 'مفيش داتا للتيم');
        }
        return $this->result(array_sum($vals) / count($vals), count($vals) . ' موظف', $items);
    }

    private function m_company_deadline($sid, $month)
    {
        $vals  = [];
        $items = [];
        foreach ($this->staff_roles() as $m => $role) {
            if ($m === (int) $sid) {
                continue;
            }
            $d = $this->m_deadline($m, $month);
            if ($d['score'] !== null) {
                $vals[]  = $d['score'];
                $items[] = $this->name($m) . ': ' . $d['score'] . '%';
            }
        }
        if (!$vals) {
            return $this->result(null, 'مفيش تاسكات بمواعيد');
        }
        return $this->result(array_sum($vals) / count($vals), count($vals) . ' موظف', $items);
    }

    /** KPI موظف في شهر: ['staff_id','name','role','role_label','metrics' => [key => [...]],'total','tier'] */
    public function compute($sid, $month)
    {
        $this->ensure_schema();
        $this->month_ok($month);
        $ck = $sid . '|' . $month;
        if (isset($this->cache[$ck])) {
            return $this->cache[$ck];
        }
        $role = $this->staff_roles()[(int) $sid] ?? null;
        $out  = ['staff_id' => (int) $sid, 'name' => $this->name($sid), 'role' => $role, 'role_label' => $role ? dse_kpi_roles()[$role]['label'] : '', 'metrics' => [], 'total' => null, 'tier' => dse_kpi_tier(null), 'frozen' => false];
        if (!$role) {
            return $this->cache[$ck] = $out;
        }
        $this->cache[$ck] = $out; // يمنع اللفة (التيم ليدر ← التيم)
        $sum = 0;
        $w   = 0;
        $hour = (int) $this->opt('dse_kpi_morning_hour', 12);
        foreach ($this->weights($role) as $key => $weight) {
            $def = dse_kpi_metrics()[$key];
            $r   = $this->metric($key, $sid, $month);
            $out['metrics'][$key] = $r + ['label' => $def[0], 'desc' => str_replace('{hour}', (string) $hour, $def[1]), 'manual' => $def[2], 'weight' => $weight];
            if ($r['score'] !== null) {
                $sum += $r['score'] * $weight;
                $w   += $weight;
            }
        }
        $out['total']    = $w ? round($sum / $w, 1) : null;
        $out['coverage'] = $w; // مجموع أوزان المؤشرات اللي ليها داتا
        $out['tier']     = dse_kpi_tier($out['total']);
        return $this->cache[$ck] = $out;
    }

    /** نتيجة الشهر: من اللقطة لو الشهر اتقفل، وإلا لايف */
    public function result_for($sid, $month)
    {
        $this->ensure_schema();
        $s = $this->row('SELECT * FROM ' . $this->tbl('dse_kpi_snapshots') . ' WHERE staff_id = ? AND month = ?', [(int) $sid, $month]);
        if ($s && ($d = json_decode((string) $s['details'], true))) {
            $d['frozen'] = true;
            return $d;
        }
        return $this->compute($sid, $month);
    }

    public function overview($month)
    {
        $out = [];
        foreach ($this->staff_roles() as $sid => $role) {
            $out[] = $this->result_for($sid, $month);
        }
        usort($out, function ($a, $b) { return ($b['total'] ?? -1) <=> ($a['total'] ?? -1); });
        return $out;
    }

    /** آخر 3 شهور للموظف (للمقارنة) */
    public function history($sid, $month, $n = 3)
    {
        $out = [];
        for ($i = $n; $i >= 1; $i--) {
            $m       = date('Y-m', strtotime($month . '-01 -' . $i . ' month'));
            $r       = $this->result_for($sid, $m);
            $out[$m] = $r['total'];
        }
        return $out;
    }

    /** قفل الشهر اللي فات (من الكرون أول الشهر) — النتيجة بتتحفظ ومبتتغيرش */
    public function snapshot_month($month)
    {
        $this->ensure_schema();
        $this->month_ok($month);
        if ($month >= date('Y-m', $this->t())) {
            throw new Exception('الشهر لسه مخلصش');
        }
        $n = 0;
        foreach ($this->staff_roles() as $sid => $role) {
            if ($this->row('SELECT id FROM ' . $this->tbl('dse_kpi_snapshots') . ' WHERE staff_id = ? AND month = ?', [$sid, $month])) {
                continue;
            }
            $r = $this->compute($sid, $month);
            $this->db->insert($this->tbl('dse_kpi_snapshots'), ['staff_id' => $sid, 'month' => $month, 'role' => $role, 'total' => $r['total'],
                'tier' => $r['tier'][0], 'details' => json_encode($r, JSON_UNESCAPED_UNICODE), 'created_at' => $this->now()]);
            $n++;
        }
        return $n;
    }

    // =================================================================
    // تقييم العميل: اللينك والمكالمة
    // =================================================================
    public function new_token()
    {
        return bin2hex(random_bytes(10));
    }

    /** المصوّر الافتراضي = مصوّر آخر جلسة اتقفلت · المونتير = آخر مونتير اشتغل للعميل */
    public function default_crew($cid)
    {
        $this->ensure_schema();
        $s = $this->row('SELECT photographer_id FROM ' . $this->tbl('dse_sessions') . " WHERE clientid = ? AND status = 'done' AND photographer_id IS NOT NULL ORDER BY start_at DESC LIMIT 1", [(int) $cid]);
        $e = $this->row('SELECT editor_id FROM ' . $this->tbl('dse_posts') . ' WHERE clientid = ? AND editor_id IS NOT NULL ORDER BY id DESC LIMIT 1', [(int) $cid]);
        return ['shooter_id' => $s ? (int) $s['photographer_id'] : null, 'editor_id' => $e ? (int) $e['editor_id'] : null];
    }

    public function post_by_token($token)
    {
        $this->ensure_schema();
        if (!preg_match('/^[a-f0-9]{20}$/', (string) $token)) {
            return null;
        }
        $p = $this->row('SELECT p.*, c.company FROM ' . $this->tbl('dse_posts') . ' p JOIN ' . $this->tbl('clients') . ' c ON c.userid = p.clientid WHERE p.rate_token = ?', [$token]);
        if (!$p) {
            return null;
        }
        $p['ratings'] = $this->rows('SELECT aspect, score, note, source FROM ' . $this->tbl('dse_kpi_ratings') . ' WHERE post_id = ?', [(int) $p['id']]);
        return $p;
    }

    /**
     * يسجّل التقييم: $scores = ['shoot' => 5, 'edit' => 4, 'content' => 5]
     * من العميل (اللينك — يقدر يعدّل خلال 7 أيام) أو من مكالمة (مارينا — لو العميل ماقيّمش)
     */
    public function save_rating($post_id, array $scores, $note = '', $source = 'client')
    {
        $this->ensure_schema();
        $p = $this->row('SELECT * FROM ' . $this->tbl('dse_posts') . ' WHERE id = ?', [(int) $post_id]);
        if (!$p) {
            throw new Exception('البوست مش موجود');
        }
        $aspects = dse_kpi_aspects($p['type']);
        $clean   = [];
        foreach ($aspects as $k => $label) {
            $v = isset($scores[$k]) ? (int) $scores[$k] : 0;
            if ($v < 1 || $v > 5) {
                throw new Exception('اختار تقييم ' . $label . ' (من 1 لـ 5 نجوم)');
            }
            $clean[$k] = $v;
        }
        $prev = $this->rows('SELECT source, created_at FROM ' . $this->tbl('dse_kpi_ratings') . ' WHERE post_id = ?', [(int) $post_id]);
        if ($prev) {
            if ($source === 'call' && in_array('client', array_column($prev, 'source'), true)) {
                throw new Exception('العميل قيّم البوست ده بنفسه');
            }
            if ($source === 'client' && strtotime($prev[0]['created_at']) < $this->t() - 7 * 86400) {
                throw new Exception('التقييم اتسجل من أكتر من أسبوع — شكرًا ليك 🙏');
            }
            $this->db->query('DELETE FROM ' . $this->tbl('dse_kpi_ratings') . ' WHERE post_id = ?', [(int) $post_id]);
        }
        $staff = ['shoot' => $p['shooter_id'], 'edit' => $p['editor_id'], 'content' => $p['published_by']];
        foreach ($clean as $k => $v) {
            $this->db->insert($this->tbl('dse_kpi_ratings'), [
                'post_id' => (int) $p['id'], 'clientid' => (int) $p['clientid'], 'staff_id' => $staff[$k] ? (int) $staff[$k] : null, 'aspect' => $k, 'score' => $v,
                'source' => $source === 'call' ? 'call' : 'client', 'note' => trim((string) $note) !== '' ? mb_substr(trim((string) $note), 0, 500) : null,
                'created_by' => $source === 'call' ? (get_staff_user_id() ?: null) : null, 'created_at' => $this->now(),
            ]);
        }
        // التنبيه "العميل ماقيّمش" يتقفل
        $this->db->query('UPDATE ' . $this->tbl('dse_alerts') . " SET handled_at = ?, resolution = ? WHERE dedupe_key = ? AND handled_at IS NULL", [$this->now(), 'اتقيّم', 'rating_missing:' . (int) $p['id']]);
        return count($clean);
    }

    /** بوستات العميل الأخيرة وتقييمها (لصفحة العميل) */
    public function client_ratings($cid, $days = 45)
    {
        $this->ensure_schema();
        $posts = $this->rows('SELECT p.id, p.type, p.post_url, p.published_at, p.shooter_id, p.editor_id, p.rate_token FROM ' . $this->tbl('dse_posts') . ' p
            WHERE p.clientid = ? AND p.published_at >= ? AND p.published_at <= ? ORDER BY p.published_at DESC', [(int) $cid, date('Y-m-d', $this->t() - $days * 86400), $this->now()]);
        foreach ($posts as &$p) {
            $p['ratings'] = [];
            foreach ($this->rows('SELECT aspect, score, source, note FROM ' . $this->tbl('dse_kpi_ratings') . ' WHERE post_id = ?', [(int) $p['id']]) as $r) {
                $p['ratings'][$r['aspect']] = $r;
            }
        }
        return $posts;
    }

    /** بوستات نزلت من 3 أيام لـ 14 يوم ومحدش قيّمها ← تنبيه لمتابعة العملاء (مرة لكل بوست) */
    public function check_missing_ratings($studio)
    {
        $this->ensure_schema();
        $new  = [];
        $rows = $this->rows('SELECT p.id, p.clientid, p.type, p.published_at FROM ' . $this->tbl('dse_posts') . ' p WHERE p.rate_token IS NOT NULL AND p.published_at BETWEEN ? AND ?
            AND NOT EXISTS (SELECT 1 FROM ' . $this->tbl('dse_kpi_ratings') . ' r WHERE r.post_id = p.id)', [date('Y-m-d H:i:s', $this->t() - 14 * 86400), date('Y-m-d H:i:s', $this->t() - 3 * 86400)]);
        foreach ($rows as $p) {
            $id = $studio->add_alert($p['clientid'], 'rating_missing', 'rating_missing:' . (int) $p['id'],
                $this->company($p['clientid']) . ' ماقيّمش ' . (dse_post_types()[$p['type']]['label'] ?? 'البوست') . ' اللي نزل ' . dse_kpi_day($p['published_at']) . ' — كلّمه وسجّل تقييمه من صفحة العميل (⭐ تقييمات العميل).');
            if ($id) {
                $new[] = $id;
            }
        }
        return $new;
    }

    // =================================================================
    // التقرير الأسبوعي
    // =================================================================
    public function weekly_report_html($month)
    {
        $rows = $this->overview($month);
        $h    = '<div dir="rtl" style="font-family:Tahoma,Arial"><h3>📊 KPI الموظفين — ' . html_escape($month) . ' (لحد النهارده)</h3><table cellpadding="6" style="border-collapse:collapse" border="1">'
            . '<tr style="background:#f1f5f9"><th>الموظف</th><th>الدور</th><th>السكور</th><th>الشريحة</th><th>أضعف نقطة</th></tr>';
        foreach ($rows as $r) {
            $weak = null;
            foreach ($r['metrics'] as $m) {
                if ($m['score'] !== null && ($weak === null || $m['score'] < $weak['score'])) {
                    $weak = $m;
                }
            }
            $h .= '<tr><td>' . html_escape($r['name']) . '</td><td>' . html_escape($r['role_label']) . '</td><td style="color:' . dse_kpi_color($r['total']) . '"><b>' . ($r['total'] === null ? '—' : $r['total'] . '%') . '</b></td><td>'
                . html_escape($r['tier'][1]) . '</td><td>' . ($weak ? html_escape($weak['label']) . ' (' . $weak['score'] . '%)' : '') . '</td></tr>';
        }
        return $h . '</table><p><a href="' . (function_exists('admin_url') ? admin_url('dse_studio/kpi') : '') . '">افتح الـ KPI</a></p></div>';
    }
}

if (!function_exists('dse_kpi_day')) {
    function dse_kpi_day($d)
    {
        return date('d/m', strtotime(substr((string) $d, 0, 10)));
    }
}
