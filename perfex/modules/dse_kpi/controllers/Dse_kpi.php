<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Dse_kpi extends AdminController
{
    /** @var Dse_kpi_model */
    private $k;

    public function __construct()
    {
        parent::__construct();
        $this->k = dse_kpi_model();
    }

    private function month()
    {
        $from = (string) $this->input->get('from');
        $to   = (string) $this->input->get('to');
        $m    = $from !== '' && $to !== '' ? $from . '~' . $to : (string) $this->input->get('month');
        try {
            return $this->k->month_ok($m);
        } catch (Exception $e) {
            if ($m !== '') {
                set_alert('warning', $e->getMessage());
            }
            return $this->k->period_of();
        }
    }

    /** أزرار الفترة: الأسبوع ده · الأسبوع اللي فات · الشهر ده · من لـ */
    private function nav($month)
    {
        $tw = $this->k->week_of();
        $lw = $this->k->week_of(date('Y-m-d', strtotime(substr($tw, 0, 10) . ' -1 day')));
        $custom = $this->k->is_custom($month);
        [$a, $b] = $this->k->range($month);
        if ($custom) { // الفترة اللي قبلها واللي بعدها بنفس الطول
            $len  = (int) round((strtotime($b) - strtotime($a)) / 86400) + 1;
            $prev = date('Y-m-d', strtotime($a . ' -' . $len . ' days')) . '~' . date('Y-m-d', strtotime($b . ' -' . $len . ' days'));
            $next = date('Y-m-d', strtotime($a . ' +' . $len . ' days')) . '~' . date('Y-m-d', strtotime($b . ' +' . $len . ' days'));
        } else {
            $prev = date('Y-m', strtotime($month . '-01 -1 month'));
            $next = date('Y-m', strtotime($month . '-01 +1 month'));
        }
        return ['custom' => $custom, 'mkey' => $this->k->month_key($month), 'from' => $a, 'to' => $b, 'this_week' => $tw, 'last_week' => $lw, 'prev' => $prev, 'next' => $next,
            'prev_text' => $custom ? $this->k->period_text($prev) : $prev, 'next_text' => $custom ? $this->k->period_text($next) : $next];
    }

    /** لوحة كل الموظفين — للمديرين (إبراهيم · مينا · ميلاد · مارينا) */
    public function index()
    {
        if (!dse_kpi_is_manager()) {
            if (get_option('dse_kpi_staff_view') === '1') {
                redirect(admin_url('dse_kpi/staff/' . get_staff_user_id()));
            }
            access_denied(DSE_KPI_MODULE_NAME);
        }
        $month = $this->month();
        $this->load->view('index', ['title' => _l('dse_kpi'), 'month' => $month, 'rows' => $this->k->overview($month), 'roles' => $this->k->staff_roles(),
            'current' => $this->k->period_of(), 'period' => $this->k->period_text($month), 'nav' => $this->nav($month)]);
    }

    /** كارت موظف: كل مؤشر ودرجته وليه اتخصم — الموظف يشوف بتاعه بس */
    public function staff($sid)
    {
        $sid = (int) $sid;
        if (!dse_kpi_is_manager() && ($sid !== (int) get_staff_user_id() || get_option('dse_kpi_staff_view') !== '1')) {
            access_denied(DSE_KPI_MODULE_NAME);
        }
        $month = $this->month();
        $r     = $this->k->result_for($sid, $month);
        if (!$r['role']) {
            set_alert('warning', 'الموظف ده مالوش دور في الـ KPI — حدده من الإعدادات');
            redirect(admin_url(is_admin() ? 'dse_kpi/settings' : (dse_kpi_is_manager() ? 'dse_kpi' : 'dashboard')));
        }
        $this->load->view('staff', ['title' => 'KPI — ' . $r['name'], 'month' => $month, 'r' => $r, 'history' => $this->k->history($sid, $month),
            'current' => $this->k->period_of(), 'period' => $this->k->period_text($month), 'nav' => $this->nav($month)]);
    }

    /** تقييم المدير / checklist الـ HR (بتعليق إجباري) */
    public function manual($sid)
    {
        if (!is_admin()) {
            access_denied(DSE_KPI_MODULE_NAME);
        }
        $month = (string) $this->input->post('month');
        try {
            $this->k->save_manual((int) $sid, $month, (string) $this->input->post('item'), $this->input->post('score'), $this->input->post('comment'));
            set_alert('success', 'التقييم اتسجل');
        } catch (Exception $e) {
            set_alert('danger', $e->getMessage());
        }
        redirect(admin_url('dse_kpi/staff/' . (int) $sid . '?month=' . rawurlencode($month)));
    }

    public function settings()
    {
        if (!is_admin()) {
            access_denied(DSE_KPI_MODULE_NAME);
        }
        if ($this->input->post()) {
            try {
                $this->k->save_roles((array) $this->input->post('role'));
                $this->k->save_weights((array) $this->input->post('w'));
                foreach (['dse_kpi_tiers', 'dse_kpi_weekend', 'dse_kpi_morning_hour', 'dse_kpi_report_ids', 'dse_kpi_month_start_day', 'dse_kpi_managers', 'dse_kpi_rating_ask_ids', 'dse_kpi_manual_reminder_ids', 'dse_kpi_manual_reminder_days', 'dse_kpi_rating_ask_hours', 'dse_kpi_rating_escalate_ids', 'dse_kpi_rating_escalate_days', 'dse_kpi_todo_hour', 'dse_kpi_todo_manager_ids'] as $o) {
                    if ($this->input->post($o) !== null) {
                        update_option($o, trim((string) $this->input->post($o)));
                    }
                }
                update_option('dse_kpi_staff_view', $this->input->post('dse_kpi_staff_view') === '1' ? '1' : '0');
                set_alert('success', 'إعدادات الـ KPI اتحفظت');
            } catch (Exception $e) {
                set_alert('danger', $e->getMessage());
            }
            redirect(admin_url('dse_kpi/settings'));
        }
        $roles = array_keys(dse_kpi_roles());
        $this->load->view('settings', [
            'title'   => 'إعدادات الـ KPI',
            'staff'   => $this->db->query('SELECT staffid, firstname, lastname FROM ' . db_prefix() . 'staff WHERE active = 1 ORDER BY firstname')->result_array(),
            'roles'   => json_decode((string) get_option('dse_kpi_roles'), true) ?: [],
            'weights' => array_combine($roles, array_map(function ($r) { return $this->k->weights($r); }, $roles)),
        ]);
    }

    /** ⭐ تقييمات العملاء: مارينا (أو مدير) بتسجّل رأي العميل في كل فيديو نزل — الموظفين ميشوفوش الصفحة دي */
    public function ratings()
    {
        if (!dse_kpi_is_manager()) {
            access_denied(DSE_KPI_MODULE_NAME);
        }
        if ($this->input->post('remind')) {
            $log = dse_kpi_send_digest($this->k, false);
            set_alert($log['failed'] ? 'warning' : 'success', $log['count'] ? 'التذكير اتبعت (' . $log['count'] . ' فيديو) لـ: ' . (implode('، ', $log['sent']) ?: '—') . ($log['failed'] ? ' · فشل: ' . implode('، ', array_keys($log['failed'])) : '') : 'مفيش فيديوهات مستنية من قبل النهارده');
            redirect(admin_url('dse_kpi/ratings'));
        }
        if ($this->input->post('restart') && is_admin()) {
            $this->k->restart_ratings();
            set_alert('success', 'التقييمات هتبدأ من دلوقتي — اللي نزل قبل كده اتشال');
            redirect(admin_url('dse_kpi/ratings'));
        }
        if ($this->input->post('post_id')) {
            $pid = (int) $this->input->post('post_id');
            try {
                $this->k->save_client_rating($pid, $this->input->post('shooter_id'), $this->input->post('editor_id'), (array) $this->input->post('score'), (string) $this->input->post('note'));
                set_alert('success', 'رأي العميل اتسجل ✅');
            } catch (Exception $e) {
                set_alert('danger', $e->getMessage());
                redirect(admin_url('dse_kpi/ratings#p' . $pid));
            }
            redirect(admin_url('dse_kpi/ratings'));
        }
        $this->load->view('ratings', [
            'title'   => '⭐ تقييمات العملاء',
            'pending' => $this->k->pending_ratings(),
            'recent'  => $this->k->recent_ratings(),
            'staff'   => $this->db->query('SELECT staffid, firstname, lastname FROM ' . db_prefix() . 'staff WHERE active = 1 ORDER BY firstname')->result_array(),
            'since'   => $this->k->ratings_since(),
        ]);
    }

    /** ابعت "مهام النهارده" دلوقتي (للكل أو تجربة لإيميلي) */
    public function todo_now()
    {
        if (!is_admin()) {
            access_denied(DSE_KPI_MODULE_NAME);
        }
        $me  = $this->db->query('SELECT email FROM ' . db_prefix() . 'staff WHERE staffid = ?', [get_staff_user_id()])->row_array();
        $log = dse_kpi_send_todo($this->k, $this->input->post('test') ? ($me['email'] ?? '') : null);
        set_alert($log['failed'] ? 'warning' : 'success', 'مهام النهارده: اتبعت لـ ' . (implode('، ', $log['sent']) ?: 'محدش') . ($log['clear'] ? ' · مفيش حاجة متأخرة على: ' . implode('، ', $log['clear']) : '') . ($log['failed'] ? ' · فشل: ' . implode('، ', array_keys($log['failed'])) : ''));
        redirect(admin_url('dse_kpi/settings#emails'));
    }

    /** ابعت كروت الـ KPI دلوقتي (للكل أو تجربة لإيميلي بس) */
    public function send_now()
    {
        if (!is_admin()) {
            access_denied(DSE_KPI_MODULE_NAME);
        }
        $me  = $this->db->query('SELECT email FROM ' . db_prefix() . 'staff WHERE staffid = ?', [get_staff_user_id()])->row_array();
        $log = dse_kpi_send_report($this->k, $this->input->post('test') ? ($me['email'] ?? '') : null);
        $msg = 'اتبعت ' . count($log['sent']) . ' إيميل' . ($log['failed'] ? ' · فشل ' . count($log['failed']) : '') . ($log['skipped'] ? ' · اتخطى ' . count($log['skipped']) : '') . ' — التفاصيل تحت في "📧 الإيميلات"';
        set_alert($log['failed'] || !empty($log['error']) ? 'warning' : 'success', $msg);
        redirect(admin_url('dse_kpi/settings#emails'));
    }

    /** اقفل شهر فات بإيدك (الكرون بيقفله لوحده أول الشهر) */
    public function snapshot()
    {
        if (!is_admin()) {
            access_denied(DSE_KPI_MODULE_NAME);
        }
        $month = (string) $this->input->post('month');
        try {
            $n = $this->k->snapshot_month($month);
            set_alert('success', $n ? 'شهر ' . $month . ' اتقفل لـ ' . $n . ' موظف' : 'الشهر ده مقفول خلاص');
        } catch (Exception $e) {
            set_alert('danger', $e->getMessage());
        }
        redirect(admin_url('dse_kpi?month=' . rawurlencode($month)));
    }
}
