<?php

defined('BASEPATH') or exit('No direct script access allowed');

require_once __DIR__ . '/../helpers/dse_kpi_setup.php';
require_once __DIR__ . '/../helpers/dse_kpi_helper.php';

/**
 * KPI الموظفين — كله بيتحسب من الداتا: تاسكات Perfex (بالميعاد الأصلي) · تقييم العملاء · الـ CRM · الاستوديو.
 * بلاجين لوحدها: بتقرا من جداول بلاجين الاستوديو لو موجودة (البوستات · التقييمات · الباقات · التنبيهات · الكالندر)، ولو مش موجودة المؤشرات دي بتبقى من غير داتا.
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

    /** الجداول لو Perfex ماشغّلش الـ migration */
    public function ensure_schema()
    {
        if (self::$schema_checked) {
            return;
        }
        self::$schema_checked = true;
        foreach (dse_kpi_schema() as $t => $def) {
            if (!$this->has($t)) {
                foreach (dse_kpi_create_sql($t, $def, db_prefix(), ($this->db->dbdriver ?? 'mysqli') === 'sqlite' ? 'sqlite' : 'mysql', 'utf8mb4') as $sql) {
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
        if ($this->is_custom($month)) {
            [$a, $b] = explode('~', $month);
            if (strtotime($a) === false || date('Y-m-d', strtotime($a)) !== $a || date('Y-m-d', strtotime($b)) !== $b) {
                throw new Exception('التاريخ غلط');
            }
            if ($a > $b) {
                throw new Exception('تاريخ البداية بعد تاريخ النهاية');
            }
            if ($this->days_between($a, $b) > 100) {
                throw new Exception('الفترة أطول من 100 يوم — اختار شهر');
            }
            return $month;
        }
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $month)) {
            throw new Exception('الشهر غلط');
        }
        return $month;
    }

    /** فترة مخصوصة (أسبوع / من لـ): "2026-12-14~2026-12-20" بدل الشهر */
    public function is_custom($p)
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}~\d{4}-\d{2}-\d{2}$/', (string) $p);
    }

    public static function custom_key($from, $to)
    {
        return $from . '~' . $to;
    }

    /** الأسبوع (بيبدأ الأحد) اللي فيه تاريخ — كفترة مخصوصة */
    public function week_of($date = null)
    {
        $t = strtotime($date ?: $this->today());
        $a = strtotime('-' . (int) date('w', $t) . ' days', $t);
        return date('Y-m-d', $a) . '~' . date('Y-m-d', strtotime('+6 days', $a));
    }

    /** شهر المرتب اللي الفترة بتخلص فيه (لتقييم المدير) */
    public function month_key($p)
    {
        return $this->is_custom($p) ? $this->period_of(substr($p, 11, 10)) : $p;
    }

    /** الشهر بيبدأ يوم كام (شهر المرتبات: من 26 لـ 25) */
    private function start_day()
    {
        $d = (int) $this->opt('dse_kpi_month_start_day', 26);
        return $d >= 2 && $d <= 28 ? $d : 1;
    }

    /**
     * [أول الشهر, آخره, لحد فين نحسب (النهارده لو الشهر ده)]
     * الشهر بيتسمّى بشهر المرتب: "2026-12" = من 26/11 لـ 25/12 (لو البداية 26)
     */
    public function range($month)
    {
        if ($this->is_custom($month)) {
            [$a, $b] = explode('~', $month);
            return [$a, $b, min($b, $this->today())];
        }
        $sd = $this->start_day();
        if ($sd === 1) {
            $start = $month . '-01';
            $end   = date('Y-m-t', strtotime($start));
        } else {
            $start = date('Y-m', strtotime($month . '-01 -1 month')) . '-' . sprintf('%02d', $sd);
            $end   = $month . '-' . sprintf('%02d', $sd - 1);
        }
        return [$start, $end, min($end, $this->today())];
    }

    /** الشهر اللي فيه تاريخ معيّن (بعد يوم البداية ← الشهر الجاي) */
    public function period_of($date = null)
    {
        $ts = $date ? strtotime($date) : $this->t();
        $sd = $this->start_day();
        return $sd > 1 && (int) date('j', $ts) >= $sd ? date('Y-m', strtotime(date('Y-m-01', $ts) . ' +1 month')) : date('Y-m', $ts);
    }

    public function period_text($month)
    {
        [$a, $b] = $this->range($month);
        if ($this->is_custom($month)) {
            return 'من ' . date('d/m', strtotime($a)) . ' لـ ' . date('d/m/Y', strtotime($b));
        }
        return date('d/m', strtotime($a)) . ' – ' . date('d/m/Y', strtotime($b));
    }

    private function workdays($from, $to)
    {
        $off  = array_map('intval', array_filter(explode(',', (string) $this->opt('dse_kpi_weekend', '5,6')), 'strlen'));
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
            if ($is_rev && substr($t['dateadded'], 0, 10) >= $start && substr($t['dateadded'], 0, 10) <= $end) {
                $rev++;
                $items[] = '"' . $t['name'] . '" ' . dse_kpi_day($t['dateadded']);
            } elseif (!$is_rev && $this->finished($t) && substr($t['datefinished'], 0, 10) >= $start && substr($t['datefinished'], 0, 10) <= $end) {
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
        $hour = (int) $this->opt('dse_kpi_morning_hour', 11);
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
        if (!$this->has('dse_kpi_ratings') || !$this->has('dse_posts')) {
            return $this->result(null, 'بلاجين الاستوديو مش متسطبة');
        }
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
        foreach (array_reverse($rows) as $r) { // الأحدث الأول · الموظف بيشوف النجوم وكلام العميل (من غير مين سجّل)
            $items[] = str_repeat('★', (int) $r['score']) . str_repeat('☆', 5 - (int) $r['score']) . ' ' . (dse_kpi_aspects()[$r['aspect']] ?? $r['aspect']) . ' — ' . $this->company($r['clientid'])
                . ' ' . dse_kpi_day($r['created_at']) . ($r['note'] ? ': "' . $r['note'] . '"' : '');
        }
        return $this->result(100 * $avg / 5, round($avg, 1) . ' من 5 (' . count($rows) . ' تقييم)', $items);
    }

    // =================================================================
    // مؤشرات المحتوى ومتابعة العملاء (على مستوى الشركة)
    // =================================================================
    private $pz = null;
    private $lc = null;

    /** وقفات العملاء (الاستوديو 2.9.0): العميل الواقف مبيتحسبش على حد */
    private function pauses()
    {
        if ($this->pz === null) {
            $this->pz = [];
            if ($this->has('dse_client_pauses')) {
                foreach ($this->rows('SELECT clientid, start_date, end_date FROM ' . $this->tbl('dse_client_pauses')) as $r) {
                    $this->pz[(int) $r['clientid']][] = $r;
                }
            }
        }
        return $this->pz;
    }

    /** العميل كان واقف في أي يوم من الفترة ($all = الفترة كلها)؟ */
    private function paused($cid, $a, $b = null, $all = false)
    {
        $a = substr((string) $a, 0, 10);
        $b = substr((string) ($b ?: $a), 0, 10);
        foreach ($this->pauses()[(int) $cid] ?? [] as $r) {
            $open = $r['end_date'] === null || $r['end_date'] === '';
            if ($all ? ($r['start_date'] <= $a && ($open || $r['end_date'] >= $b)) : ($r['start_date'] <= $b && ($open || $r['end_date'] >= $a))) {
                return true;
            }
        }
        return false;
    }

    /** العملاء اللي اتسجل عليهم "مش هيجدد / وقف" */
    private function lost_clients()
    {
        if ($this->lc === null) {
            $this->lc = [];
            if ($this->has('dse_clients') && $this->db->field_exists('renewal_status', $this->tbl('dse_clients'))) {
                foreach ($this->rows('SELECT clientid FROM ' . $this->tbl('dse_clients') . " WHERE renewal_status = 'lost'") as $c) {
                    $this->lc[(int) $c['clientid']] = true;
                }
            }
        }
        return $this->lc;
    }

    private function active_clients($month)
    {
        [$start, $end, $until] = $this->range($month);
        if (!$this->has('dse_packages')) {
            return [];
        }
        return array_values(array_filter($this->active_clients_raw($start, $end), function ($c) use ($start, $until) { return !$this->paused($c['clientid'], $start, $until, true); }));
    }

    private function active_clients_raw($start, $end)
    {
        return $this->rows('SELECT DISTINCT p.clientid FROM ' . $this->tbl('dse_packages') . " p WHERE p.status IN ('active','pending','expired') AND (p.historic IS NULL OR p.historic = 0)
            AND p.start_date <= ? AND p.end_date >= ?", [$end, $start]);
    }

    private function m_posts_on_time($month)
    {
        [$start, , $until] = $this->range($month);
        if (!$this->studio || !$this->has('dse_publish_slots') || !$this->has('dse_posts')) {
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
                if (isset($slots[(int) date('w', $d)]) && !$this->paused($c['clientid'], date('Y-m-d', $d))) {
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
        $cm    = $this->is_custom($month) ? substr($month, 11, 7) : $month; // الخطط بالشهر العادي
        $clients = array_values(array_filter($clients, function ($c) use ($cm) { return !$this->paused($c['clientid'], $cm . '-01'); }));
        if (!$clients) {
            return $this->result(null, 'مفيش عملاء شغالين');
        }
        foreach ($clients as $c) {
            $p = $this->row('SELECT p.created_at, (SELECT COUNT(*) FROM ' . $this->tbl('dse_content_items') . ' i WHERE i.plan_id = p.id) AS n FROM ' . $this->tbl('dse_content_plans') . ' p WHERE p.clientid = ? AND p.month = ?', [$c['clientid'], $cm]);
            if ($p && (int) $p['n'] > 0 && $p['created_at'] < $cm . '-01 00:00:00') {
                $ok++;
            } else {
                $items[] = $this->company($c['clientid']) . ($p ? ($p['n'] ? ': الخطة اتعملت ' . dse_kpi_day($p['created_at']) . ' (بعد أول الشهر)' : ': الخطة من غير مواضيع') : ': مفيش خطة');
            }
        }
        return $this->result(100 * $ok / count($clients), $ok . ' من ' . count($clients) . ' عميل', $items);
    }

    /** الخطط اللي اتطلبت (ميعادها في الشهر): اتبعتت للمراجعة في ميعادها؟ (التعديل مش بيتخصم — أول إرسال بس) */
    private function m_plans_on_time($month)
    {
        [$start, $end] = $this->range($month);
        if (!$this->has('dse_content_plans') || !$this->db->field_exists('due_date', $this->tbl('dse_content_plans'))) {
            return $this->result(null, '');
        }
        $today = $this->today();
        $rows  = $this->rows('SELECT clientid, month, due_date, submitted_at, request_reason FROM ' . $this->tbl('dse_content_plans') . ' WHERE due_date BETWEEN ? AND ? ORDER BY due_date', [$start, $end]);
        $sum   = 0;
        $n     = 0;
        $items = [];
        foreach ($rows as $r) {
            if ($r['submitted_at']) {
                $late = max(0, $this->days_between($r['due_date'], $r['submitted_at']));
            } elseif ($r['due_date'] < $today) {
                $late = $this->days_between($r['due_date'], $today);
            } else {
                continue; // ميعادها لسه
            }
            $sum += max(0, 100 - 20 * $late);
            $n++;
            if ($late > 0) {
                $items[] = 'خطة ' . $r['month'] . ' — ' . $this->company($r['clientid']) . ': ميعادها ' . dse_kpi_day($r['due_date'])
                    . ($r['submitted_at'] ? ' واتبعتت ' . dse_kpi_day($r['submitted_at']) : ' ولسه ماتبعتتش') . ' (' . $late . ' يوم) −' . min(100, 20 * $late);
            }
        }
        if (!$n) {
            return $this->result(null, 'مفيش خطط مطلوبة ميعادها جه');
        }
        return $this->result($sum / $n, ($n - count($items)) . ' من ' . $n . ' خطة في ميعادها', $items);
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
                if ($this->paused($c['clientid'], $a, $b)) {
                    continue; // كان واقف في الأسبوع ده
                }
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
            ['dse_collect', 'SELECT id FROM {t} WHERE clientid = ? AND last_contact_by = ? AND last_contact_at BETWEEN ? AND ? LIMIT 1'], // متابعة تحصيل
            ['dse_slot_rescue', 'SELECT id FROM {t} WHERE clientid = ? AND chased_by = ? AND chased_at BETWEEN ? AND ? LIMIT 1'],     // زنّت على التصوير / الفويس
        ];
        foreach ($checks as [$t, $sql]) {
            if ($this->has($t) && $this->row(str_replace('{t}', $this->tbl($t), $sql), [(int) $cid, (int) $sid, $a, $b])) {
                return true;
            }
        }
        return false;
    }

    /** الريل نزل ريل: لكل ميعاد احتاج إنقاذ — العميل صوّر أو بعت فويس = 1 · اتكلّم ومبعتش = نص · محدش كلّمه = 0 */
    private function m_rescue($sid, $month)
    {
        [$start, , $until] = $this->range($month);
        if (!$this->has('dse_slot_rescue')) {
            return $this->result(null, '');
        }
        $rows = $this->rows('SELECT * FROM ' . $this->tbl('dse_slot_rescue') . " WHERE status <> 'cancelled' AND slot_day BETWEEN ? AND ? ORDER BY slot_day", [$start, $until]);
        $sum  = 0;
        $n    = 0;
        $items = [];
        foreach ($rows as $r) {
            $got = in_array($r['status'], ['voice', 'filmed'], true) || in_array($r['outcome'], ['reel_voice', 'reel_film'], true);
            if ((!$got && $r['slot_day'] >= $this->today()) || $this->paused($r['clientid'], $r['slot_day'])) {
                continue; // لسه فيه وقت
            }
            $n++;
            if ($got) {
                $sum++;
                continue;
            }
            $chased = ((int) $r['chased_by'] === (int) $sid) || $this->touched($sid, $r['clientid'], $r['created_at'], $r['slot_day'] . ' 23:59:59');
            $sum   += $chased ? 0.5 : 0;
            $items[] = $this->company($r['clientid']) . ' ' . dse_kpi_day($r['slot_day']) . ': ' . ($chased ? 'اتكلّم ومبعتش ← تصميم (نص النقطة)' : 'محدش كلّمه ← تصميم');
        }
        if (!$n) {
            return $this->result(null, 'مفيش مواعيد احتاجت إنقاذ');
        }
        return $this->result(100 * $sum / $n, ($n - count($items)) . ' من ' . $n . ' ميعاد نزل ريل', $items);
    }

    private function m_runway($month)
    {
        [$start, $end] = $this->range($month);
        if (!$this->has('dse_alerts')) {
            return $this->result(null, '');
        }
        $clients = $this->active_clients($month);
        if (!$clients) {
            return $this->result(null, 'مفيش عملاء شغالين');
        }
        // 1.9.2: التنبيه اللي اتفتح قبل الفترة ولسه مفتوح (أو اتقفل جوّاها) بيتحسب برضه — المحتوى كان خلصان في الفترة دي
        $flag = $this->rows('SELECT DISTINCT clientid FROM ' . $this->tbl('dse_alerts') . " WHERE alert_key = 'no_content' AND created_at <= ? AND created_at >= ? AND (created_at >= ? OR handled_at IS NULL OR handled_at >= ?)", [$end . ' 23:59:59', date('Y-m-d', strtotime($start . ' -30 days')), $start, $start]);
        $act  = array_map('intval', array_column($clients, 'clientid'));
        $why  = [];
        foreach (array_intersect(array_map('intval', array_column($flag, 'clientid')), $act) as $cid) {
            $why[$cid] = $this->company($cid) . ': جاله تنبيه "محتاج ييجي يصوّر"';
        }
        // 1.9.6: الشهر الحالي ← كمان اللي محتواه خلصان دلوقتي فعلًا ومفيش تصوير محجوز (حتى لو التنبيه اتقفل أو ماتعملش)
        [, , $until] = $this->range($month);
        if ($this->studio && $until === $this->today() && method_exists($this->studio, 'content_runway')) {
            foreach ($this->studio->content_runway() as $x) {
                $cid = (int) $x['clientid'];
                if (isset($why[$cid]) || !in_array($cid, $act, true) || $x['next_session'] || $x['reels_left'] <= 0 || $x['ready'] > 0 || $this->paused($cid, $this->today())) {
                    continue;
                }
                $why[$cid] = $this->company($cid) . ': المحتوى خلصان دلوقتي (' . $x['type_name'] . ') ومفيش تصوير محجوز';
            }
        }
        return $this->result(100 * (1 - count($why) / count($clients)), (count($clients) - count($why)) . ' من ' . count($clients) . ' عميل محتواهم مخلصش', array_values($why));
    }

    private function m_alerts_24h($month)
    {
        [$start, $end] = $this->range($month);
        if (!$this->has('dse_alerts')) {
            return $this->result(null, '');
        }
        $cut  = date('Y-m-d H:i:s', $this->t() - 86400);
        $rows = $this->rows('SELECT id, clientid, alert_key, message, created_at, handled_at FROM ' . $this->tbl('dse_alerts') . " WHERE alert_key NOT IN ('wa_down','wa_up','rating_missing','rating_ask','plan_review','plan_returned','rescue_script','rescue_design','collect_digest')
            AND created_at <= ? AND created_at <= ? AND created_at >= ? AND (created_at >= ? OR handled_at IS NULL OR handled_at >= ?)", [$end . ' 23:59:59', $cut, date('Y-m-d', strtotime($start . ' -30 days')), $start, $start]); // 1.9.2: المفتوح من قبل الفترة (لحد 30 يوم) بيتحسب
        if (!$rows) {
            return $this->result(null, 'مفيش تنبيهات');
        }
        $rows = array_values(array_filter($rows, function ($r) use ($start) {
            return !$r['clientid'] || (!$this->paused($r['clientid'], $r['created_at']) && !($r['created_at'] < $start && isset($this->lost_clients()[(int) $r['clientid']])));
        }));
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
        if (!$this->has('dse_packages')) {
            return $this->result(null, '');
        }
        $ended = $this->rows('SELECT id, clientid, end_date FROM ' . $this->tbl('dse_packages') . " WHERE (historic IS NULL OR historic = 0) AND status <> 'cancelled' AND end_date BETWEEN ? AND ?", [$start, $until]);
        // 1.9.2: باقة خلصت قبل الفترة (لحد 30 يوم) ولسه مجددتش ومحدش قال "مش هيجدد" ← بتتحسب برضه
        $lost = $this->lost_clients();
        foreach ($this->rows('SELECT id, clientid, end_date FROM ' . $this->tbl('dse_packages') . " WHERE (historic IS NULL OR historic = 0) AND status <> 'cancelled' AND end_date >= ? AND end_date < ?", [date('Y-m-d', strtotime($start . ' -30 days')), $start]) as $p) {
            if (isset($lost[(int) $p['clientid']]) || $this->row('SELECT id FROM ' . $this->tbl('dse_packages') . " WHERE clientid = ? AND id <> ? AND status <> 'cancelled' AND start_date >= ? LIMIT 1", [$p['clientid'], $p['id'], date('Y-m-d', strtotime($p['end_date']) - 15 * 86400)])) {
                continue;
            }
            $ended[] = $p;
        }
        if (!$ended) {
            return $this->result(null, 'مفيش باقات خلصت لسه');
        }
        $ended = array_values(array_filter($ended, function ($p) use ($until) { return !$this->paused($p['clientid'], date('Y-m-d', strtotime($p['end_date']) - 7 * 86400), max($until, $p['end_date'])); }));
        if (!$ended) {
            return $this->result(null, 'مفيش باقات خلصت (غير العملاء الواقفين)');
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
        // 1.9.2: الأقساط اللي ميعادها في الفترة + اللي ميعادها عدّى قبلها ولسه مادفعتش + الباقات من غير أقساط (ميعادها أول يوم في الباقة)
        $old = date('Y-m-d', strtotime($start . ' -60 days'));
        $pk  = $this->rows('SELECT p.id, p.clientid, p.price, p.start_date, (SELECT COUNT(*) FROM ' . $this->tbl('dse_package_installments') . ' i WHERE i.package_id = p.id) AS n FROM ' . $this->tbl('dse_packages') . " p
            WHERE (p.historic IS NULL OR p.historic = 0) AND p.status <> 'cancelled' AND p.price > 0 AND p.start_date BETWEEN ? AND ?", [$old, $end]);
        foreach ($pk as $p) {
            if (isset($this->lost_clients()[(int) $p['clientid']]) || $this->paused($p['clientid'], $p['start_date'], $this->today())) {
                continue; // 1.9.3: العميل اللي وقف أو "مش هيجدد" مبيتحسبش عليها
            }
            // 1.9.5: العميل وعد يدفع بعد ميعاد الاستحقاق ("مد" في متابعة التحصيل) ← الميعاد الجديد هو اللي بيتحاسب عليه
            $snz = $this->has('dse_collect') ? (string) ($this->row('SELECT MAX(c.snooze_until) AS d FROM ' . $this->tbl('dse_collect') . ' c JOIN ' . $this->tbl('dse_package_invoices') . ' x ON x.invoice_id = c.invoice_id WHERE x.package_id = ? AND (c.ignored IS NULL OR c.ignored = 0)', [(int) $p['id']])['d'] ?? '') : '';
            $list = (int) $p['n'] ? $this->studio->package_installments($p['id'])
                : [['due_date' => $p['start_date'], 'clientid' => $p['clientid'], 'amount' => $p['price'], 'unpaid' => max(0, (float) $p['price'] - $this->studio->package_paid_amount($this->studio->package($p['id'])))]];
            foreach ($list as $x) {
                $x['clientid'] = $p['clientid'];
                if (!(int) $p['n']) {
                    $x['state'] = $x['unpaid'] <= 0.5 ? 'paid' : 'open';
                }
                if ($x['due_date'] > $end || ($x['due_date'] < $start && $x['state'] === 'paid')) {
                    continue; // اتدفع قبل الفترة ← مالوش دعوة بيها
                }
                if ($x['state'] === 'paid') {
                    $total++;
                    $ok++;
                } elseif ($snz !== '' && $snz > $x['due_date']) {
                    if ($snz < $this->today()) { // الوعد فات ومدفعش ← متأخر من تاني يوم (من غير سماح)
                        $total++;
                        $items[] = $this->company($x['clientid']) . ': وعد يدفع ' . dse_kpi_day($snz) . ' (الاستحقاق كان ' . dse_kpi_day($x['due_date']) . ') ومدفعش — فاضل ' . number_format((float) ($x['unpaid'] ?? $x['amount'])) . ' ج.م';
                    }
                } elseif ($x['due_date'] <= $grace || (mb_strpos((string) ($x['note'] ?? ''), 'وعد دفع') === 0 && $x['due_date'] < $this->today())) { // 1.9.4: وعد الدفع مالوش سماح — من تاني يوم
                    $total++;
                    $items[] = $this->company($x['clientid']) . ': ' . ((int) $p['n'] ? (mb_strpos((string) ($x['note'] ?? ''), 'وعد دفع') === 0 ? 'وعد دفع ' : 'قسط ') : 'دفعة الباقة ') . dse_kpi_day($x['due_date']) . ' — فاضل ' . number_format((float) ($x['unpaid'] ?? $x['amount'])) . ' ج.م';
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
        $r = $this->row('SELECT m.*, s.firstname FROM ' . $this->tbl('dse_kpi_manual') . ' m LEFT JOIN ' . $this->tbl('staff') . ' s ON s.staffid = m.created_by WHERE m.staff_id = ? AND m.month = ? AND m.item = ?', [(int) $sid, $this->month_key($month), $item]);
        if (!$r) {
            return $this->result(null, 'لسه متقيّمش');
        }
        return $this->result((float) $r['score'], (int) $r['score'] . '%' . ($r['firstname'] ? ' (' . $r['firstname'] . ')' : ''), ['💬 ' . $r['comment']]);
    }

    public function save_manual($sid, $month, $item, $score, $comment)
    {
        $this->ensure_schema();
        $this->month_ok($month);
        $month = $this->month_key($month); // من فلتر أسبوع ← بيتسجل على الشهر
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
            case 'plans_on_time':
                return $this->m_plans_on_time($month);
            case 'client_followup':
                return $this->m_client_followup($sid, $month);
            case 'runway':
                return $this->m_runway($month);
            case 'rescue':
                return $this->m_rescue($sid, $month);
            case 'alerts_24h':
                return $this->m_alerts_24h($month);
            case 'renewal':
                return $this->m_renewal($month);
            case 'collection':
                return $this->m_collection($month);
            case 'finance_entry':
                return $this->m_finance_entry($sid, $month);
            case 'ratings_logged':
                return $this->m_ratings_logged($month);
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
        $hour = (int) $this->opt('dse_kpi_morning_hour', 11);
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
        $min = (int) $this->opt('dse_kpi_min_coverage', 60);
        if ($out['total'] !== null && $w < $min) { // 1.9.2: النتيجة على مؤشرات قليلة ← متتحسبش بونص لسه
            $out['tier'] = ['early', 'لسه بدري — محسوبة على ' . $w . '% بس', 'default'];
        }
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

    /** الشهر اتقفل (فيه لقطة)؟ */
    public function is_frozen($month)
    {
        $this->ensure_schema();
        return (bool) $this->row('SELECT id FROM ' . $this->tbl('dse_kpi_snapshots') . ' WHERE month = ? LIMIT 1', [$month]);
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
        if ($this->is_custom($month)) { // نفس طول الفترة اللي قبلها
            [$a, $b] = explode('~', $month);
            $len = $this->days_between($a, $b) + 1;
            for ($i = $n; $i >= 1; $i--) {
                $k       = date('Y-m-d', strtotime($a . ' -' . ($len * $i) . ' days')) . '~' . date('Y-m-d', strtotime($b . ' -' . ($len * $i) . ' days'));
                $out[$this->period_text($k)] = $this->compute($sid, $k)['total'];
            }
            return $out;
        }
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
        if ($this->is_custom($month)) {
            throw new Exception('القفل بالشهر بس');
        }
        if ($month >= $this->period_of()) {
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

    /** الفيديوهات اللي نزلت (من يومين أو أكتر) واتسجل رأي العميل فيها خلال يومين */
    private function m_ratings_logged($month)
    {
        [$start, $end] = $this->range($month);
        if (!$this->has('dse_posts') || !$this->has('dse_kpi_ratings')) {
            return $this->result(null, '');
        }
        $cut   = min($end . ' 23:59:59', date('Y-m-d H:i:s', $this->t() - 2 * 86400));
        // 1.9.7: الفيديو اللي نزل قبل الفترة (لحد 30 يوم) ولسه رأي العميل ماتسجلش ← بيتحسب برضه
        $from  = max(date('Y-m-d', strtotime($start . ' -30 days')), $this->ratings_since()); // اللي نزل قبل بداية التقييمات مش محسوب
        $posts = $this->rows('SELECT p.id, p.clientid, p.published_at, (SELECT MIN(r.created_at) FROM ' . $this->tbl('dse_kpi_ratings') . ' r WHERE r.post_id = p.id) AS rated_at
            FROM ' . $this->tbl('dse_posts') . ' p WHERE p.published_at BETWEEN ? AND ?' . $this->not_repost() . ' ORDER BY p.published_at', [$from, $end . ' 23:59:59']);
        $posts = array_values(array_filter($posts, function ($p) use ($start, $cut) {
            if ($p['published_at'] < $start) {
                return !$p['rated_at'] && $p['published_at'] <= $cut; // اللي قبل الفترة واتسجل ← اتحسب عليها الشهر اللي فات
            }
            // 1.9.8: اللي اتسجل رأيه في ميعاده بيتحسب لها على طول — اللي لسه ماتسجلش بيستنى يومين
            return $p['published_at'] <= $cut || ($p['rated_at'] && strtotime($p['rated_at']) - strtotime($p['published_at']) <= 2 * 86400);
        }));
        if (!$posts) {
            return $this->result(null, 'مفيش فيديوهات نزلت من يومين أو أكتر');
        }
        $late = [];
        foreach ($posts as $p) {
            if (!$p['rated_at'] || strtotime($p['rated_at']) - strtotime($p['published_at']) > 2 * 86400) {
                $late[] = $this->company($p['clientid']) . ' ' . dse_kpi_day($p['published_at']) . ': ' . ($p['rated_at'] ? 'اتسجل ' . dse_kpi_day($p['rated_at']) : 'لسه ماتسجلش');
            }
        }
        return $this->result(100 * (count($posts) - count($late)) / count($posts), (count($posts) - count($late)) . ' من ' . count($posts) . ' فيديو', $late);
    }

    // =================================================================
    // تقييمات العملاء (مارينا والمديرين بيسجّلوها)
    // =================================================================
    /** الموظف اللي بيتحسب له تقييم السكربت (دور المحتوى) */
    private function content_staff($fallback = null)
    {
        foreach ($this->staff_roles() as $sid => $role) {
            if ($role === 'content') {
                return $sid;
            }
        }
        return $fallback ? (int) $fallback : null;
    }

    /** اقتراح المونتير: اللي اتسجل على البوست ← آخر مونتير للعميل ← تاسك مونتاج فيها اسم العميل (آخر 10 أيام) */
    private function suggest_editor($p)
    {
        if ((int) $p['editor_id']) {
            return (int) $p['editor_id'];
        }
        $e = $this->row('SELECT editor_id FROM ' . $this->tbl('dse_posts') . ' WHERE clientid = ? AND editor_id IS NOT NULL ORDER BY id DESC LIMIT 1', [(int) $p['clientid']]);
        if ($e) {
            return (int) $e['editor_id'];
        }
        if (!$this->has('tasks') || !$this->has('task_assigned')) {
            return null;
        }
        $words = array_filter(preg_split('/[\s\/\-\.]+/u', str_replace(['دكتور', 'دكتورة', 'د/', 'عيادة', 'عيادات'], ' ', (string) $p['company'])), function ($w) { return mb_strlen($w) >= 3; });
        $kinds = $p['type'] === 'design' ? ['تصميم'] : ['مونتاج', 'تقطيع'];
        foreach ($words as $w) {
            foreach ($kinds as $kd) {
                $t = $this->row('SELECT a.staffid FROM ' . $this->tbl('tasks') . ' t JOIN ' . $this->tbl('task_assigned') . ' a ON a.taskid = t.id WHERE t.name LIKE ? AND t.name LIKE ? AND t.dateadded >= ? ORDER BY t.id DESC LIMIT 1',
                    ['%' . $kd . '%', '%' . $w . '%', date('Y-m-d', strtotime($p['published_at']) - 10 * 86400)]);
                if ($t) {
                    return (int) $t['staffid'];
                }
            }
        }
        return null;
    }

    /** التقييمات بتبدأ من التاريخ ده (اللي نزل قبله مبيتسألش عنه) */
    public function ratings_since()
    {
        return (string) $this->opt('dse_kpi_ratings_since', '');
    }

    /** الفيديوهات اللي نزلت آخر 30 يوم (ومن بداية التقييمات) ولسه محدش سجّل رأي العميل فيها (الأقدم فوق) */
    /** الريل القديم اللي اتنزل تاني (بوست طوارئ) مالوش تقييم */
    private function not_repost()
    {
        return $this->db->field_exists('source', $this->tbl('dse_posts')) ? " AND (p.source IS NULL OR p.source <> 'repost')" : '';
    }

    public function pending_ratings($days = 30)
    {
        $this->ensure_schema();
        if (!$this->has('dse_posts') || !$this->has('dse_kpi_ratings')) {
            return [];
        }
        $from = max(date('Y-m-d', $this->t() - $days * 86400), $this->ratings_since());
        $rows = $this->rows('SELECT p.*, c.company FROM ' . $this->tbl('dse_posts') . ' p JOIN ' . $this->tbl('clients') . ' c ON c.userid = p.clientid
            WHERE p.published_at BETWEEN ? AND ?' . $this->not_repost() . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->tbl('dse_kpi_ratings') . ' r WHERE r.post_id = p.id) ORDER BY p.published_at, p.id',
            [$from, $this->now()]);
        foreach ($rows as &$r) {
            if (!(int) $r['shooter_id'] && $r['type'] !== 'design' && $this->has('dse_sessions')) {
                $ls = $this->row('SELECT photographer_id FROM ' . $this->tbl('dse_sessions') . " WHERE clientid = ? AND status = 'done' AND photographer_id IS NOT NULL AND start_at <= ? ORDER BY start_at DESC LIMIT 1", [(int) $r['clientid'], $r['published_at']]);
                $r['shooter_id'] = $ls ? (int) $ls['photographer_id'] : null;
            }
            $r['editor_suggest'] = $this->suggest_editor($r);
            $r['days']           = $this->days_between(substr($r['published_at'], 0, 10), $this->today()); // أيام تقويم (امبارح = 1)
        }
        return $rows;
    }

    /** آخر التقييمات اللي اتسجلت (للمراجعة) */
    public function recent_ratings($limit = 40)
    {
        $this->ensure_schema();
        if (!$this->has('dse_posts') || !$this->has('dse_kpi_ratings')) {
            return [];
        }
        $out = [];
        foreach ($this->rows('SELECT r.*, p.type, p.post_url, p.published_at, c.company, s.firstname, s.lastname, b.firstname AS by_name FROM ' . $this->tbl('dse_kpi_ratings') . ' r
            JOIN ' . $this->tbl('dse_posts') . ' p ON p.id = r.post_id JOIN ' . $this->tbl('clients') . ' c ON c.userid = r.clientid
            LEFT JOIN ' . $this->tbl('staff') . ' s ON s.staffid = r.staff_id LEFT JOIN ' . $this->tbl('staff') . ' b ON b.staffid = r.created_by
            ORDER BY r.id DESC LIMIT ' . (int) ($limit * 3)) as $r) {
            $k = (int) $r['post_id'];
            if (!isset($out[$k])) {
                if (count($out) >= $limit) {
                    break;
                }
                $out[$k] = ['post_id' => $k, 'company' => $r['company'], 'type' => $r['type'], 'post_url' => $r['post_url'], 'published_at' => $r['published_at'],
                    'source' => $r['source'], 'by' => $r['by_name'], 'note' => $r['note'], 'created_at' => $r['created_at'], 'aspects' => []];
            }
            $out[$k]['aspects'][$r['aspect']] = ['score' => (int) $r['score'], 'staff' => trim($r['firstname'] . ' ' . $r['lastname'])];
        }
        return array_values($out);
    }

    /**
     * مارينا (أو مدير) بتسجّل رأي العميل: مين صوّر · مين منتج · النجوم (التصوير / المونتاج / السكربت)
     * التصوير ← المصوّر · المونتاج ← المونتير · السكربت ← موظف المحتوى (مادونا)
     */
    public function save_client_rating($post_id, $shooter_id, $editor_id, array $scores, $note = '')
    {
        $this->ensure_schema();
        $p = $this->row('SELECT * FROM ' . $this->tbl('dse_posts') . ' WHERE id = ?', [(int) $post_id]);
        if (!$p) {
            throw new Exception('الفيديو مش موجود');
        }
        if ($this->ratings_since() !== '' && $p['published_at'] < $this->ratings_since()) {
            throw new Exception('الفيديو ده نزل قبل ما نبدأ التقييمات');
        }
        if ($this->row('SELECT id FROM ' . $this->tbl('dse_kpi_ratings') . " WHERE post_id = ? AND source = 'client' LIMIT 1", [(int) $post_id])) {
            throw new Exception('العميل قيّم الفيديو ده بنفسه من اللينك');
        }
        $aspects = dse_kpi_aspects($p['type']);
        $clean   = [];
        foreach ($aspects as $k => $label) {
            $v = isset($scores[$k]) ? (int) $scores[$k] : 0;
            if ($v < 1 || $v > 5) {
                throw new Exception('اختار نجوم ' . $label . ' (من 1 لـ 5)');
            }
            $clean[$k] = $v;
        }
        $note = trim((string) $note);
        if (min($clean) <= 3 && mb_strlen($note) < 3) {
            throw new Exception('اكتب العميل قال إيه — التقييم 3 أو أقل لازم يبقى معاه السبب');
        }
        $shooter_id = isset($aspects['shoot']) ? (int) $shooter_id : 0;
        $editor_id  = (int) $editor_id;
        if (isset($aspects['shoot']) && !$shooter_id) {
            throw new Exception('اختار مين صوّر');
        }
        if (!$editor_id) {
            throw new Exception('اختار مين ' . ($p['type'] === 'design' ? 'صمّم' : 'منتج'));
        }
        $this->db->update($this->tbl('dse_posts'), ['shooter_id' => $shooter_id ?: null, 'editor_id' => $editor_id], ['id' => (int) $p['id']]);
        $this->db->query('DELETE FROM ' . $this->tbl('dse_kpi_ratings') . ' WHERE post_id = ?', [(int) $p['id']]);
        $staff = ['shoot' => $shooter_id ?: null, 'edit' => $editor_id, 'content' => $this->content_staff($p['published_by'])];
        foreach ($clean as $k => $v) {
            $this->db->insert($this->tbl('dse_kpi_ratings'), [
                'post_id' => (int) $p['id'], 'clientid' => (int) $p['clientid'], 'staff_id' => $staff[$k], 'aspect' => $k, 'score' => $v, 'source' => 'call',
                'note' => $note !== '' ? mb_substr($note, 0, 500) : null, 'created_by' => get_staff_user_id() ?: null, 'created_at' => $this->now(),
            ]);
        }
        if ($this->has('dse_alerts')) {
            $this->db->query('UPDATE ' . $this->tbl('dse_alerts') . " SET handled_at = ?, handled_by = ?, resolution = ? WHERE dedupe_key IN (?, ?) AND handled_at IS NULL",
                [$this->now(), get_staff_user_id() ?: null, 'رأي العميل اتسجل', 'rating_ask:' . (int) $p['id'], 'rating_missing:' . (int) $p['id']]);
        }
        $this->cache = [];
        return count($clean);
    }

    /**
     * إيميل الصبح لمارينا: الفيديوهات اللي نزلت قبل النهارده ولسه رأي العميل فيها ماتسجلش.
     * بيرجع null لو مفيش حاجة · وإلا ['subject' => …, 'html' => …, 'count' => …]
     */
    public function morning_digest($escalate_days = null)
    {
        $today = $this->today();
        $rows  = array_values(array_filter($this->pending_ratings(), function ($p) use ($today) { return substr($p['published_at'], 0, 10) < $today; }));
        if ($escalate_days !== null) { // للمدير: اللي عدّى عليه أكتر من X يوم بس
            $rows = array_values(array_filter($rows, function ($p) use ($escalate_days) { return $p['days'] >= $escalate_days; }));
        }
        if (!$rows) {
            return null;
        }
        $labels = ['reel' => 'ريل', 'design' => 'تصميم', 'youtube' => 'فيديو يوتيوب', 'podcast' => 'حلقة بودكاست'];
        // عميل واحد = رسالة واحدة (مش 5 رسايل لنفس الدكتور)
        $by = [];
        foreach ($rows as $p) {
            $by[(int) $p['clientid']]['company'] = $p['company'];
            $by[(int) $p['clientid']]['posts'][] = $p;
        }
        uasort($by, function ($a, $b) { return max(array_column($b['posts'], 'days')) <=> max(array_column($a['posts'], 'days')); });
        $oldest = max(array_column($rows, 'days'));
        $h = '<div dir="rtl" style="font-family:Tahoma,Arial;line-height:1.8;max-width:680px">'
            . ($escalate_days !== null
                ? '<h3 style="margin:0 0 6px;color:#b91c1c">⚠️ ' . count($rows) . ' فيديو عدّى عليهم ' . $escalate_days . ' أيام أو أكتر من غير رأي العميل</h3><p style="margin:0 0 10px;color:#475569">ده بيقلّل مؤشر "تقييمات العملاء اتسجلت" عند متابعة العملاء، والتيم مالوش تقييم على شغله.</p>'
                : '<h3 style="margin:0 0 6px">⭐ زنّي على العملاء دول عشان يقيّموا</h3>'
                  . '<p style="margin:0 0 10px;color:#475569">كل فيديو من غير رأي العميل = التصوير والمونتاج والسكربت <b>مش متقيّمين</b>، ومؤشرك "تقييمات العملاء اتسجلت خلال يومين" <b>بينقص</b>. ابعتي الرسالة اللي تحت كل عميل على جروبه، ولما يرد سجّلي رأيه.</p>');
        foreach ($by as $cid => $c) {
            $max   = max(array_column($c['posts'], 'days'));
            $color = $max >= 3 ? '#b91c1c' : ($max >= 2 ? '#b45309' : '#334155');
            $dates = array_map(function ($p) use ($labels) { return ($labels[$p['type']] ?? 'بوست') . ' ' . dse_kpi_day($p['published_at']); }, $c['posts']);
            $links = array_map(function ($p) { return '<a href="' . html_escape($p['post_url']) . '">' . dse_kpi_day($p['published_at']) . '</a>'; }, $c['posts']);
            $wa    = 'مساء الخير 🙏 رأيك يهمنا جدًا في ' . (count($c['posts']) > 1 ? 'الفيديوهات اللي نزلت (' . implode('، ', array_map(function ($p) { return dse_kpi_day($p['published_at']); }, $c['posts'])) . ')' : 'الفيديو اللي نزل ' . dse_kpi_day($c['posts'][0]['published_at']))
                . '. ممكن تقيّم من 5: التصوير · المونتاج · الفكرة؟ وأي ملاحظة تحب نعدّلها 🌟';
            $h .= '<div style="border:1px solid #e5e7eb;border-radius:10px;padding:10px;margin:8px 0">'
                . '<b style="color:' . $color . '">' . html_escape($c['company']) . '</b> — ' . count($c['posts']) . ' ' . (count($c['posts']) > 1 ? 'فيديوهات' : 'فيديو')
                . ' · <span style="color:' . $color . '">' . ($max >= 1 ? 'من ' . $max . ' يوم' : 'امبارح') . '</span><br>'
                . '<span style="font-size:13px;color:#475569">' . html_escape(implode(' · ', $dates)) . ' — ' . implode(' · ', $links) . '</span>'
                . ($escalate_days === null ? '<div style="background:#f0fdf4;border-radius:8px;padding:8px;margin-top:6px;font-size:13px">📋 ابعتي على الجروب:<br>' . html_escape($wa) . '</div>' : '')
                . '</div>';
        }
        $h .= '<p style="margin-top:12px"><a href="' . (function_exists('admin_url') ? admin_url('dse_kpi/ratings') : '') . '"><b>⭐ افتحي تقييمات العملاء وسجّلي الردود</b></a></p></div>';
        $subject = $escalate_days !== null
            ? '⚠️ ' . count($rows) . ' فيديو من غير رأي العميل من ' . $escalate_days . '+ أيام'
            : '⭐ ' . count($rows) . ' فيديو لسه من غير تقييم (' . count($by) . ' عميل) — أقدمهم من ' . $oldest . ' يوم';
        return ['subject' => $subject, 'html' => $h, 'count' => count($rows), 'clients' => count($by), 'oldest' => $oldest];
    }

    // =================================================================
    // مهام النهارده: اللي متأخر على كل موظف وهينقّص الـ KPI بتاعه
    // =================================================================
    /**
     * [['title' => ..., 'impact' => 'المؤشر — بينقص كام', 'items' => [html…], 'level' => red|yellow]]
     * فاضي = مفيش حاجة متأخرة عليه.
     */
    public function todo($sid)
    {
        $this->ensure_schema();
        $role  = $this->staff_roles()[(int) $sid] ?? null;
        if (!$role) {
            return [];
        }
        $today = $this->today();
        $out   = [];
        $w     = $this->weights($role);
        $pct   = function ($k) use ($w) { return isset($w[$k]) ? ' (' . (float) $w[$k] . '% من الـ KPI)' : ''; };
        // 1) التاسكات المتأخرة والنهارده
        $late = $now = [];
        foreach ($this->staff_tasks($sid, date('Y-m-d', strtotime($today) - 60 * 86400), $today) as $t) {
            if ($this->finished($t) || $this->instant($t)) {
                continue;
            }
            $orig = substr((string) ($t['original_due'] ?: $t['duedate']), 0, 10);
            if ($orig < $today) {
                $d      = $this->days_between($orig, $today);
                $late[] = html_escape($t['name']) . ' — كان ميعادها ' . dse_kpi_day($orig) . ' <b style="color:#b91c1c">(متأخرة ' . $d . ' يوم · −' . min(100, 25 * $d) . ')</b>';
            } elseif ($orig === $today) {
                $now[] = html_escape($t['name']);
            }
        }
        if ($late) {
            $out[] = ['title' => '⛔ تاسكات متأخرة (' . count($late) . ')', 'impact' => 'الالتزام بالديدلاين' . $pct('deadline') . ' — كل يوم تأخير −25', 'items' => $late, 'level' => 'red'];
        }
        if ($now) {
            $out[] = ['title' => '⏰ تاسكات ميعادها النهارده (' . count($now) . ')', 'impact' => 'خلّصها وعلّمها Complete النهارده', 'items' => $now, 'level' => 'yellow'];
        }
        // 2) خطة اليوم: امبارح اتعملت قبل الساعة؟
        if (isset($w['plan_morning']) && $this->has('tasks')) {
            $hour = (int) $this->opt('dse_kpi_morning_hour', 11);
            $off  = array_map('intval', array_filter(explode(',', (string) $this->opt('dse_kpi_weekend', '5,6')), 'strlen'));
            $y    = strtotime($today);
            do { $y -= 86400; } while (in_array((int) date('w', $y), $off, true));
            $yd   = date('Y-m-d', $y);
            $had  = $this->row('SELECT t.id FROM ' . $this->tbl('tasks') . ' t JOIN ' . $this->tbl('task_assigned') . ' a ON a.taskid = t.id WHERE a.staffid = ? AND t.dateadded BETWEEN ? AND ? LIMIT 1',
                [(int) $sid, $yd . ' 00:00:00', $yd . ' ' . sprintf('%02d', $hour - 1) . ':59:59']);
            $items = [];
            if (!$had) {
                $items[] = 'امبارح (' . dse_kpi_day($yd) . ') ماتعملتش تاسكات قبل الساعة ' . $hour . ' — اليوم ده اتحسب عليك';
            }
            $items[] = 'اعمل تاسكات النهارده على Perfex <b>قبل الساعة ' . $hour . '</b> (بميعاد ومتعيّنة عليك)';
            $out[] = ['title' => '🗓 خطة اليوم', 'impact' => 'خطة اليوم اتكتبت الصبح' . $pct('plan_morning'), 'items' => $items, 'level' => $had ? 'yellow' : 'red'];
        }
        // 3) المحتوى (مادونا): الخطط · السكربتات · اللي لازم ينزل النهارده
        if (isset($w['plans_on_time']) && $this->has('dse_content_plans') && $this->db->field_exists('due_date', $this->tbl('dse_content_plans'))) {
            $items = [];
            foreach ($this->rows('SELECT p.clientid, p.month, p.due_date, p.review_status, p.review_note FROM ' . $this->tbl('dse_content_plans') . " p WHERE p.review_status IN ('requested','returned') AND p.due_date IS NOT NULL AND p.month >= ?
                AND EXISTS (SELECT 1 FROM " . $this->tbl('dse_packages') . " k WHERE k.clientid = p.clientid AND k.status IN ('active','pending')) ORDER BY p.due_date", [date('Y-m', $this->t())]) as $r) {
                if ($r['review_status'] === 'returned') {
                    $items[] = $this->company($r['clientid']) . ' — خطة ' . $r['month'] . ' رجعت بتعديل' . ($r['review_note'] ? ': ' . html_escape($r['review_note']) : '');
                } elseif ($r['due_date'] < $today) {
                    $d       = $this->days_between($r['due_date'], $today);
                    $items[] = $this->company($r['clientid']) . ' — خطة ' . $r['month'] . ' <b style="color:#b91c1c">متأخرة ' . $d . ' يوم (−' . min(100, 20 * $d) . ')</b>';
                } elseif ($r['due_date'] <= date('Y-m-d', strtotime($today) + 86400)) {
                    $items[] = $this->company($r['clientid']) . ' — خطة ' . $r['month'] . ' ميعادها ' . ($r['due_date'] === $today ? 'النهارده' : 'بكرة');
                }
            }
            if ($items) {
                $out[] = ['title' => '📝 خطط العملاء الشهرية (' . count($items) . ')', 'impact' => 'خطط العملاء في ميعادها' . $pct('plans_on_time') . ' — كل يوم تأخير −20', 'items' => $items, 'level' => 'red'];
            }
        }
        if (isset($w['scripts_ready']) && $this->has('dse_content_items')) {
            $items = [];
            foreach ($this->rows('SELECT clientid, publish_date, topic FROM ' . $this->tbl('dse_content_items') . " WHERE publish_date BETWEEN ? AND ? AND (script IS NULL OR script = '') ORDER BY publish_date",
                [$today, date('Y-m-d', strtotime($today) + 2 * 86400)]) as $r) {
                $items[] = $this->company($r['clientid']) . ' ' . dse_kpi_day($r['publish_date']) . ($r['topic'] ? ' — ' . html_escape($r['topic']) : '') . ': من غير سكربت';
            }
            if ($items) {
                $out[] = ['title' => '✍️ مواضيع من غير سكربت (خلال يومين)', 'impact' => 'السكربتات جاهزة' . $pct('scripts_ready'), 'items' => $items, 'level' => 'yellow'];
            }
        }
        if (isset($w['posts_on_time']) && $this->studio && method_exists($this->studio, 'due_today')) {
            $items = [];
            foreach ($this->studio->due_today() as $d) {
                if (!$d['done']) {
                    $items[] = html_escape($d['company']) . ' — ' . (function_exists('dse_post_types') ? (dse_post_types()[$d['type']]['label'] ?? $d['type']) : $d['type']);
                }
            }
            if ($items) {
                $out[] = ['title' => '🎬 لازم ينزل النهارده (' . count($items) . ')', 'impact' => 'البوستات نزلت في مواعيدها' . $pct('posts_on_time') . ' — سجّله في "نزل على السوشيال"', 'items' => $items, 'level' => 'yellow'];
            }
        }
        if ($this->has('dse_slot_rescue') && (isset($w['posts_on_time']) || isset($w['rescue']))) {
            $items = [];
            foreach ($this->rows('SELECT * FROM ' . $this->tbl('dse_slot_rescue') . " WHERE status IN ('open','voice','design') AND slot_day >= ? ORDER BY slot_day", [date('Y-m-d', strtotime($today) - 2 * 86400)]) as $r) {
                if ($this->paused($r['clientid'], $r['slot_day'])) {
                    continue;
                }
                $co = html_escape($this->company($r['clientid'])) . ' (ريل ' . dse_kpi_day($r['slot_day']) . ')';
                if (isset($w['rescue']) && $r['status'] === 'open') {
                    $items[] = $co . ': زنّي يصوّر أو يبعت الفويس لحد ' . dse_kpi_day($r['deadline']) . ($r['chased_at'] ? ' — كلّمتيه ✓' : ' — <b>لسه محدش كلّمه</b>');
                } elseif (isset($w['posts_on_time'])) {
                    $items[] = $co . ': ' . ['open' => $r['script_sent_at'] ? 'مستني الفويس' : '<b>ابعتي السكربت للفويس</b>', 'voice' => '🎙 الفويس وصل — اعملي الريل', 'design' => '🎨 نزّلي تصميم بدل الريل'][$r['status']];
                }
            }
            if ($items) {
                $out[] = ['title' => '🆘 مواعيد ريل من غير تصوير (' . count($items) . ')', 'impact' => isset($w['rescue']) ? 'الريل نزل ريل' . $pct('rescue') . ' — دوسي "📞 كلّمته" في "نزل على السوشيال"' : 'البوستات نزلت في مواعيدها' . $pct('posts_on_time') . ' — سكربت ← فويس ← وإلا تصميم', 'items' => $items, 'level' => 'red'];
            }
        }
        // 4) متابعة العملاء (مارينا): التقييمات · التنبيهات · المتابعة الأسبوعية
        if (isset($w['ratings_logged'])) {
            $d = $this->morning_digest();
            if ($d) {
                $out[] = ['title' => '⭐ فيديوهات من غير رأي العميل (' . $d['count'] . ' · ' . $d['clients'] . ' عميل)', 'impact' => 'تقييمات العملاء اتسجلت خلال يومين' . $pct('ratings_logged') . ' — زنّي عليهم، الرسالة الجاهزة لكل عميل تحت', 'items' => [], 'html' => $d['html'], 'level' => $d['oldest'] >= 2 ? 'red' : 'yellow'];
            }
        }
        if (isset($w['alerts_24h']) && $this->has('dse_alerts')) {
            $items = [];
            foreach ($this->rows('SELECT clientid, message, created_at FROM ' . $this->tbl('dse_alerts') . " WHERE handled_at IS NULL AND created_at <= ?
                AND alert_key NOT IN ('wa_down','wa_up','rating_missing','rating_ask','plan_review','plan_returned','rescue_script','rescue_design','collect_digest') ORDER BY created_at LIMIT 30", [date('Y-m-d H:i:s', $this->t() - 86400)]) as $r) {
                if ($r['clientid'] && $this->paused($r['clientid'], $today)) {
                    continue;
                }
                $items[] = ($r['clientid'] ? '<b>' . html_escape($this->company($r['clientid'])) . '</b>: ' : '') . html_escape(mb_substr($r['message'], 0, 90)) . ' <span style="color:#b91c1c">(من ' . $this->days_between($r['created_at'], $today) . ' يوم)</span>';
            }
            if ($items) {
                $out[] = ['title' => '🔔 تنبيهات عدّى عليها 24 ساعة ومتقفلتش (' . count($items) . ')', 'impact' => 'التنبيهات اتقفلت خلال 24 ساعة' . $pct('alerts_24h') . ' — اقفلها واكتب حصل إيه', 'items' => $items, 'level' => 'red'];
            }
        }
        if (isset($w['client_followup']) && $this->has('dse_packages')) {
            $ws    = strtotime($today);
            while ((int) date('w', $ws) !== 0) { $ws -= 86400; } // من الأحد
            $items = [];
            foreach ($this->active_clients($this->period_of()) as $c) {
                if ($this->paused($c['clientid'], date('Y-m-d', $ws), $today)) {
                    continue;
                }
                if (!$this->touched($sid, $c['clientid'], date('Y-m-d', $ws), $today . ' 23:59:59')) {
                    $items[] = $this->company($c['clientid']);
                }
            }
            if ($items && (int) date('w', strtotime($today)) >= 2) { // من التلات: لسه فيه وقت في الأسبوع
                $out[] = ['title' => '📞 عملاء لسه ماتابعتهمش الأسبوع ده (' . count($items) . ')', 'impact' => 'متابعة كل عميل أسبوعيًا' . $pct('client_followup') . ' — ملاحظة · مكالمة · رسالة · حجز · تنبيه اتقفل', 'items' => [implode(' · ', array_map('html_escape', $items))], 'level' => 'yellow'];
            }
        }
        // 5) التيم ليدر / HR: مين متأخر في التيم
        if (isset($w['team_deadline']) || isset($w['company_deadline'])) {
            $items = [];
            foreach ($this->staff_roles() as $m => $r) {
                if ($m === (int) $sid || (isset($w['team_deadline']) && !isset($w['company_deadline']) && $r !== 'production')) {
                    continue;
                }
                $n = 0;
                foreach ($this->staff_tasks($m, date('Y-m-d', strtotime($today) - 60 * 86400), date('Y-m-d', strtotime($today) - 86400)) as $t) {
                    $n += !$this->finished($t) && !$this->instant($t) ? 1 : 0;
                }
                if ($n) {
                    $items[] = $this->name($m) . ': ' . $n . ' تاسك متأخرة';
                }
            }
            if ($items) {
                $out[] = ['title' => '👥 متأخرات التيم', 'impact' => (isset($w['team_deadline']) ? 'ديدلاين التيم' . $pct('team_deadline') : 'متابعة تاسكات الشركة' . $pct('company_deadline')) . ' — تابع معاهم', 'items' => $items, 'level' => 'yellow'];
            }
        }
        return $out;
    }

    public function todo_html($sid, array $sections)
    {
        $h = '<div dir="rtl" style="font-family:Tahoma,Arial;line-height:1.8;max-width:700px"><h3 style="margin:0">📋 صباح الخير يا ' . html_escape($this->name($sid)) . '</h3>'
            . '<p style="margin:2px 0 10px;color:#475569">الحاجات دي <b>بتنقّص الـ KPI بتاعك</b> لو متعملتش — السيستم بيفكّرك عشان متشيلش هم. خلّصها النهارده.</p>';
        foreach ($sections as $s) {
            $c  = $s['level'] === 'red' ? '#b91c1c' : '#b45309';
            $h .= '<div style="border-inline-start:4px solid ' . $c . ';background:#f8fafc;border-radius:8px;padding:8px 12px;margin:10px 0">'
                . '<b style="color:' . $c . '">' . $s['title'] . '</b><div style="font-size:12px;color:#64748b">📉 ' . $s['impact'] . '</div>'
                . ($s['items'] ? '<ul style="margin:6px 0 0;padding-inline-start:18px">' . implode('', array_map(function ($i) { return '<li>' . $i . '</li>'; }, $s['items'])) . '</ul>' : '')
                . (!empty($s['html']) ? '<div style="margin-top:6px">' . $s['html'] . '</div>' : '') . '</div>';
        }
        return $h . '<p><a href="' . (function_exists('admin_url') ? admin_url('dse_kpi/staff/' . (int) $sid) : '') . '">📊 شوف الـ KPI بتاعك</a></p></div>';
    }

    /** ابدأ التقييمات من دلوقتي (الأدمن) — اللي نزل قبل كده بيختفي وتنبيهاته بتتقفل */
    public function restart_ratings()
    {
        update_option('dse_kpi_ratings_since', $this->now());
        dse_kpi_close_old_rating_alerts();
    }

    /** التقييمات اليدوية الناقصة في الشهر: [['staff_id','name','role','items' => [اسم البند…]]] */
    public function missing_manual($month)
    {
        $out = [];
        foreach ($this->staff_roles() as $sid => $role) {
            $miss = [];
            foreach ($this->weights($role) as $key => $w) {
                $def = dse_kpi_metrics()[$key] ?? null;
                if ($def && $def[2] && !$this->row('SELECT id FROM ' . $this->tbl('dse_kpi_manual') . ' WHERE staff_id = ? AND month = ? AND item = ?', [$sid, $month, $key])) {
                    $miss[] = $def[0] . ' (' . (float) $w . '%)';
                }
            }
            if ($miss) {
                $out[] = ['staff_id' => $sid, 'name' => $this->name($sid), 'role' => dse_kpi_roles()[$role]['label'], 'items' => $miss];
            }
        }
        return $out;
    }

    /** إيميل التذكير: مين لسه متقيّمش يدوي قبل ما الشهر يتقفل · null لو كله اتقيّم */
    public function manual_reminder_html($month)
    {
        $miss = $this->missing_manual($month);
        if (!$miss) {
            return null;
        }
        [, $end] = $this->range($month);
        $days = (int) round((strtotime($end) - strtotime($this->today())) / 86400);
        $when = $days <= 0 ? 'النهارده آخر يوم' : 'فاضل ' . $days . ' يوم';
        $base = function_exists('admin_url') ? admin_url('dse_kpi/staff/') : '';
        $h    = '<div dir="rtl" style="font-family:Tahoma,Arial;line-height:1.8"><h3 style="margin:0 0 6px">✍️ محتاجين التقييم اليدوي — ' . $when . '</h3>'
            . '<p style="margin:0 0 10px;color:#475569">شهر ' . html_escape($this->period_text($month)) . ' بيتقفل يوم ' . date('d/m', strtotime($end) + 86400)
            . ' الصبح، وبعدها النتيجة بتتبعت لكل موظف ومبتتعدّلش. التقييم من 0 لـ 100 ومعاه السبب.</p><ul style="margin:0">';
        foreach ($miss as $m) {
            $h .= '<li style="margin-bottom:6px"><a href="' . $base . (int) $m['staff_id'] . '?month=' . $month . '"><b>' . html_escape($m['name']) . '</b></a> · ' . html_escape($m['role']) . ' — ' . html_escape(implode('، ', $m['items'])) . '</li>';
        }
        return ['count' => count($miss), 'subject' => '✍️ ' . count($miss) . ' موظف محتاجين تقييمك اليدوي — ' . $when, 'html' => $h . '</ul></div>'];
    }

    /** إيميل الأحد لكل موظف: كارت الـ KPI بتاعه بس */
    public function staff_card_html($sid, $month, $final = false)
    {
        $r = $final ? $this->result_for($sid, $month) : $this->compute($sid, $month);
        [$a, $b] = $this->range($month);
        $h = '<div dir="rtl" style="font-family:Tahoma,Arial;max-width:640px"><h3 style="margin:0">' . ($final ? '🏁 نتيجة الـ KPI النهائية يا ' : '📊 الـ KPI بتاعك يا ') . html_escape($r['name']) . '</h3>'
            . '<p style="color:#64748b;margin:4px 0 12px">' . html_escape($this->period_text($month)) . ($final ? ' — الشهر اتقفل' : ' — لحد النهارده') . '</p>'
            . '<p style="font-size:28px;margin:0;color:' . dse_kpi_color($r['total']) . '"><b>' . ($r['total'] === null ? '—' : $r['total'] . '%') . '</b> <span style="font-size:14px">' . html_escape($r['tier'][1]) . '</span></p>'
            . '<table cellpadding="6" style="border-collapse:collapse;margin-top:12px;width:100%" border="1"><tr style="background:#f1f5f9"><th>المؤشر</th><th>الوزن</th><th>الدرجة</th><th>التفاصيل</th></tr>';
        foreach ($r['metrics'] as $m) {
            $h .= '<tr><td>' . html_escape($m['label']) . '</td><td>' . (float) $m['weight'] . '%</td><td style="color:' . dse_kpi_color($m['score']) . '"><b>' . ($m['score'] === null ? '—' : $m['score'] . '%') . '</b></td><td style="font-size:12px">'
                . html_escape($m['value']) . ($m['items'] ? '<br>' . implode('<br>', array_map('html_escape', array_slice($m['items'], 0, 5))) . (count($m['items']) > 5 ? '<br>…' : '') : '') . '</td></tr>';
        }
        return $h . '</table><p><a href="' . (function_exists('admin_url') ? admin_url('dse_kpi/staff/' . (int) $sid) : '') . '">افتح الـ KPI بتاعك</a></p></div>';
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
        return $h . '</table><p><a href="' . (function_exists('admin_url') ? admin_url('dse_kpi') : '') . '">افتح الـ KPI</a></p></div>';
    }
}

if (!function_exists('dse_kpi_day')) {
    function dse_kpi_day($d)
    {
        return date('d/m', strtotime(substr((string) $d, 0, 10)));
    }
}
