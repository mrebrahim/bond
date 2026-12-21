<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Dse_onboarding extends AdminController
{
    /** @var Dse_onboarding_model */
    private $m;

    public function __construct()
    {
        parent::__construct();
        $this->m = dse_onb_model();
    }

    private function can($cap)
    {
        return is_admin() || staff_can($cap, DSE_ONB_MODULE_NAME);
    }

    /** بينفّذ الحركة ويرجع برسالة (نجاح / الخطأ بالعربي زي ما هو) */
    private function act(callable $fn, $back)
    {
        try {
            $msg = $fn();
            set_alert('success', is_string($msg) ? $msg : 'تمام ✅');
        } catch (Exception $e) {
            set_alert('danger', $e->getMessage());
        }
        redirect($back);
    }

    private function back($default)
    {
        $b = (string) $this->input->post('back');
        return $b !== '' && strpos($b, admin_url()) === 0 ? $b : $default;
    }

    /** خطواتي + كل الملفات المفتوحة (للي معاه صلاحية) */
    public function index()
    {
        $this->m->sync_tasks();
        $status = in_array($this->input->get('status'), ['open', 'done', 'cancelled', 'all'], true) ? $this->input->get('status') : 'open';
        $clients = $this->can('create') ? $this->db->query('SELECT userid, company FROM ' . db_prefix() . 'clients WHERE active = 1 ORDER BY company')->result_array() : [];
        $this->load->view('index', [
            'title' => 'فتح ملف عميل', 'mine' => $this->m->my_steps(get_staff_user_id()),
            'files' => $this->can('view') ? $this->m->files($status) : [], 'status' => $status,
            'can_view' => $this->can('view'), 'can_create' => $this->can('create'), 'clients' => $clients,
        ]);
    }

    public function file($id)
    {
        $this->m->sync_tasks();
        try {
            $f = $this->m->file($id);
        } catch (Exception $e) {
            show_404();
        }
        $steps = $this->m->steps($id);
        $mine  = array_filter($steps, function ($s) { return (int) $s['staff_id'] === (int) get_staff_user_id(); });
        if (!$this->can('view') && !$mine) {
            access_denied(DSE_ONB_MODULE_NAME);
        }
        $this->load->view('file', [
            'title' => 'ملف ' . $f['company'], 'f' => $f, 'steps' => $steps, 'cfg' => $this->m->steps_config(), 'progress' => $this->m->progress($id),
            'staff' => $this->m->staff_list(), 'can_edit' => $this->can('edit'), 'm' => $this->m,
        ]);
    }

    public function open()
    {
        if (!$this->can('create')) {
            access_denied(DSE_ONB_MODULE_NAME);
        }
        $cid = (int) $this->input->post('clientid');
        try {
            $id = $this->m->open_file($cid, 'manual', $this->input->post('note'));
            set_alert('success', '📂 الملف اتفتح — تاسكات أول مرحلة نزلت على التيم');
            redirect(admin_url('dse_onboarding/file/' . $id));
        } catch (Exception $e) {
            set_alert('danger', $e->getMessage());
            $f = $cid ? $this->m->client_file($cid) : null;
            redirect($f ? admin_url('dse_onboarding/file/' . $f['id']) : $this->back(admin_url('dse_onboarding')));
        }
    }

    public function tick($step_id)
    {
        $s = $this->m->step($step_id);
        $this->act(function () use ($step_id) {
            return $this->m->tick($step_id, $this->input->post('note'), $this->input->post('skip') === '1', $this->can('edit'));
        }, $this->back(admin_url('dse_onboarding/file/' . (int) $s['file_id'])));
    }

    public function reopen($step_id)
    {
        if (!is_admin()) {
            access_denied(DSE_ONB_MODULE_NAME);
        }
        $s = $this->m->step($step_id);
        $this->act(function () use ($step_id) { return $this->m->reopen($step_id); }, admin_url('dse_onboarding/file/' . (int) $s['file_id']));
    }

    public function reassign($step_id)
    {
        if (!$this->can('edit')) {
            access_denied(DSE_ONB_MODULE_NAME);
        }
        $s = $this->m->step($step_id);
        $this->act(function () use ($step_id) { return $this->m->reassign($step_id, $this->input->post('staff_id')); }, admin_url('dse_onboarding/file/' . (int) $s['file_id']));
    }

    public function send_form($step_id)
    {
        $s = $this->m->step($step_id);
        if (!$this->m->can_tick($s, $this->can('edit'))) {
            access_denied(DSE_ONB_MODULE_NAME);
        }
        $this->act(function () use ($step_id) { return $this->m->send_form($step_id); }, admin_url('dse_onboarding/file/' . (int) $s['file_id']));
    }

    public function cancel($id)
    {
        if (!$this->can('edit')) {
            access_denied(DSE_ONB_MODULE_NAME);
        }
        $this->act(function () use ($id) { return $this->m->cancel($id, $this->input->post('note')); }, admin_url('dse_onboarding/file/' . (int) $id));
    }

    public function settings()
    {
        if (!is_admin()) {
            access_denied(DSE_ONB_MODULE_NAME);
        }
        if ($this->input->post()) {
            update_option('dse_onb_form_url', trim((string) $this->input->post('dse_onb_form_url')));
            update_option('dse_onb_form_msg', trim((string) $this->input->post('dse_onb_form_msg', false)));
            update_option('dse_onb_auto_open', $this->input->post('dse_onb_auto_open') === '1' ? '1' : '0');
            update_option('dse_onb_done_notify_ids', trim((string) $this->input->post('dse_onb_done_notify_ids')));
            $this->m->save_steps_config((array) $this->input->post('steps'));
            set_alert('success', 'الإعدادات اتحفظت — الملفات الجديدة بس هي اللي بتاخد التعديل');
            redirect(admin_url('dse_onboarding/settings'));
        }
        $roles = [];
        foreach (['account', 'content', 'team_lead', 'production'] as $r) {
            $roles[$r] = $this->m->staff_for_role($r);
        }
        $this->load->view('settings', ['title' => 'إعدادات فتح الملف', 'cfg' => $this->m->steps_config(), 'staff' => $this->m->staff_list(), 'roles' => $roles, 'm' => $this->m]);
    }
}
