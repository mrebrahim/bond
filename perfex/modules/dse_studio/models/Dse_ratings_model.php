<?php

defined('BASEPATH') or exit('No direct script access allowed');

require_once __DIR__ . '/../helpers/dse_studio_setup.php';

/**
 * تقييم العميل للبوست (لينك في رسالة "البوست نزل" أو مكالمة) — بيتسجل على المصوّر والمونتير وكاتب المحتوى.
 * بلاجين الـ KPI (لو متسطبة) بتقرا الجدول ده وتحسبه في الـ KPI.
 */
class Dse_ratings_model extends App_Model
{
    public $fixed_time = null;
    private static $schema_checked = false;

    private function t()
    {
        return $this->fixed_time ?? time();
    }

    private function now()
    {
        return date('Y-m-d H:i:s', $this->t());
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

    private function company($cid)
    {
        $c = $this->row('SELECT company FROM ' . $this->tbl('clients') . ' WHERE userid = ?', [(int) $cid]);
        return $c ? (string) $c['company'] : '#' . (int) $cid;
    }

    public function ensure_schema()
    {
        if (self::$schema_checked) {
            return;
        }
        self::$schema_checked = true;
        if (function_exists('dse_studio_add_missing_columns')) {
            dse_studio_add_missing_columns(['dse_posts' => ['shooter_id', 'editor_id', 'rate_token']]);
        }
        if (!$this->db->table_exists($this->tbl('dse_kpi_ratings'))) {
            foreach (dse_studio_create_sql('dse_kpi_ratings', dse_studio_schema()['dse_kpi_ratings'], db_prefix(), ($this->db->dbdriver ?? 'mysqli') === 'sqlite' ? 'sqlite' : 'mysql', 'utf8mb4') as $sql) {
                $this->db->query($sql);
            }
        }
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
        $aspects = dse_rating_aspects($p['type']);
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
        $content = $p['published_by']; // السكربت ← موظف المحتوى (دور "content" في بلاجين الـ KPI) لو متحدد
        foreach ((json_decode((string) get_option('dse_kpi_roles'), true) ?: []) as $sid => $role) {
            if ($role === 'content') {
                $content = (int) $sid;
                break;
            }
        }
        $staff = ['shoot' => $p['shooter_id'], 'edit' => $p['editor_id'], 'content' => $content];
        foreach ($clean as $k => $v) {
            $this->db->insert($this->tbl('dse_kpi_ratings'), [
                'post_id' => (int) $p['id'], 'clientid' => (int) $p['clientid'], 'staff_id' => $staff[$k] ? (int) $staff[$k] : null, 'aspect' => $k, 'score' => $v,
                'source' => $source === 'call' ? 'call' : 'client', 'note' => trim((string) $note) !== '' ? mb_substr(trim((string) $note), 0, 500) : null,
                'created_by' => $source === 'call' ? (get_staff_user_id() ?: null) : null, 'created_at' => $this->now(),
            ]);
        }
        // التنبيه "العميل ماقيّمش" يتقفل
        $this->db->query('UPDATE ' . $this->tbl('dse_alerts') . " SET handled_at = ?, resolution = ? WHERE dedupe_key IN (?, ?) AND handled_at IS NULL", [$this->now(), 'اتقيّم', 'rating_missing:' . (int) $p['id'], 'rating_ask:' . (int) $p['id']]);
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
        $from = max(date('Y-m-d H:i:s', $this->t() - 14 * 86400), (string) get_option('dse_kpi_ratings_since')); // اللي نزل قبل بداية التقييمات مبيتسألش عنه
        $rows = $this->rows('SELECT p.id, p.clientid, p.type, p.published_at FROM ' . $this->tbl('dse_posts') . ' p WHERE p.rate_token IS NOT NULL AND p.published_at BETWEEN ? AND ?
            AND NOT EXISTS (SELECT 1 FROM ' . $this->tbl('dse_kpi_ratings') . ' r WHERE r.post_id = p.id)', [$from, date('Y-m-d H:i:s', $this->t() - 3 * 86400)]);
        foreach ($rows as $p) {
            $id = $studio->add_alert($p['clientid'], 'rating_missing', 'rating_missing:' . (int) $p['id'],
                $this->company($p['clientid']) . ' ماقيّمش ' . (dse_post_types()[$p['type']]['label'] ?? 'البوست') . ' اللي نزل ' . dse_day($p['published_at']) . ' — كلّمه وسجّل رأيه في ⭐ تقييمات العملاء.');
            if ($id) {
                $new[] = $id;
            }
        }
        return $new;
    }

}
