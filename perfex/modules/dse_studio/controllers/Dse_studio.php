<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Dse_studio extends AdminController
{
    public function __construct()
    {
        parent::__construct();
        dse_studio_ensure_schema();
        $this->load->model('dse_studio_model');
        $this->load->library(DSE_STUDIO_MODULE_NAME . '/dse_evolution');
        $this->dse_studio_model->evo = $this->dse_evolution;
    }

    private function need($cap)
    {
        if (!staff_can($cap, DSE_STUDIO_MODULE_NAME)) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
    }

    /** بينفّذ العملية ويعرض رسالة الموظف (الأخطاء عربي جاهزة) وبيرجع للصفحة */
    private function act($cap, callable $fn, $back, $ok = 'تم', $skip_check = false)
    {
        if (!$skip_check) {
            $this->need($cap);
        }
        $ok = $ok ?? 'تم';
        try {
            $msg = $fn();
            set_alert('success', is_string($msg) ? $msg : $ok);
        } catch (Exception $e) {
            set_alert('danger', $e->getMessage());
        }
        // تنبيهات اتعملت دلوقتي (دفع / مفيش جروب) → إشعار + إيميل على طول
        if ($this->dse_studio_model->new_alerts) {
            try {
                dse_studio_notify_staff($this->dse_studio_model->new_alerts);
            } catch (Exception $e) {
                log_message('error', 'dse_studio notify: ' . $e->getMessage());
            }
        }
        // ابعت الرسايل اللي اتحطت دلوقتي على طول (والباقي مع الـ cron)
        try {
            $this->dse_studio_model->process_outbox(3);
        } catch (Exception $e) {
            log_message('error', 'dse_studio outbox: ' . $e->getMessage());
        }
        redirect($back);
    }

    private function post($k, $default = null)
    {
        $v = $this->input->post($k);
        return ($v === null || $v === '') ? $default : $v;
    }

    private function clients_list()
    {
        return $this->dse_studio_model->clients_list();
    }

    private function staff_list()
    {
        return $this->db->query('SELECT staffid, firstname, lastname FROM ' . db_prefix() . 'staff WHERE active = 1 ORDER BY firstname')->result_array();
    }

    // =================================================================
    // الصفحات
    // =================================================================
    public function index()
    {
        $this->need('view');
        $data['title']    = _l('dse_studio');
        $data['clients']  = $this->clients_list();
        $data['packages'] = $this->dse_studio_model->clients_with_packages();
        $data['today']    = $this->dse_studio_model->sessions_between(date('Y-m-d 00:00:00'), date('Y-m-d 00:00:00', strtotime('+1 day')));
        $data['alerts']   = count($this->dse_studio_model->alerts(true));
        $data['renewals'] = count($this->dse_studio_model->renewals('open'));
        $data['runway']   = $this->dse_studio_model->content_runway();
        $data['board']    = $this->dse_studio_model->client_board($data['runway']);
        $this->load->view('index', $data);
    }

    public function client($id)
    {
        $this->need('view');
        try {
            $data = $this->dse_studio_model->client_summary($id);
        } catch (Exception $e) {
            set_alert('danger', $e->getMessage());
            redirect(admin_url('dse_studio'));
        }
        $data['title']    = $data['client']['company'];
        $data['studios']  = $this->dse_studio_model->studios();
        $data['staff']    = $this->staff_list();
        $data['sessions'] = $this->dse_studio_model->client_sessions($id);
        $data['scripts']  = $this->dse_studio_model->client_scripts($id);
        $data['posts']    = $this->dse_studio_model->client_posts($id);
        $data['outbox']   = $this->dse_studio_model->outbox(20, $id);
        $data['invoices'] = $this->db->query('SELECT id, prefix, number, total, status, date FROM ' . db_prefix() . 'invoices WHERE clientid = ? ORDER BY id DESC LIMIT 30', [(int) $id])->result_array();
        $data['balances'] = $data['pkg_invoices'] = $data['pkg_events'] = $data['pkg_paid'] = $data['pkg_busy'] = $data['pkg_payments'] = $data['pkg_services'] = $data['pkg_installments'] = [];
        $data['pay_modes'] = $this->dse_studio_model->payment_modes();
        $data['data_counts'] = $this->dse_studio_model->client_data_counts($id);
        $data['slots']  = $this->dse_studio_model->publish_slots($id);
        $data['runways'] = $this->dse_studio_model->content_runway($id);
        $data['collect'] = $this->dse_studio_model->client_collections($id);
        $data['paused']  = $this->dse_studio_model->is_paused($id) ?: null;
        $data['pauses']  = $this->dse_studio_model->client_pauses($id);
        $linked = [];
        foreach ($data['packages'] as $p) {
            $data['balances'][$p['id']]     = $this->dse_studio_model->balance($p['id']);
            $data['pkg_invoices'][$p['id']] = $this->dse_studio_model->package_invoices($p['id']);
            $data['pkg_events'][$p['id']]   = $this->dse_studio_model->package_events($p['id']);
            $data['pkg_paid'][$p['id']]     = $this->dse_studio_model->package_paid_amount($p);
            $data['pkg_busy'][$p['id']]     = $this->dse_studio_model->package_has_activity($p['id']);
            $data['pkg_payments'][$p['id']] = $this->dse_studio_model->package_payments($p['id']);
            $data['pkg_services'][$p['id']] = $this->dse_studio_model->package_services($p['id']);
            $data['pkg_installments'][$p['id']] = $this->dse_studio_model->package_installments($p['id']);
            $linked = array_merge($linked, array_column($data['pkg_invoices'][$p['id']], 'invoice_id'));
        }
        // الفواتير اللي لسه مش متربطة بباقة
        $all_linked = array_column($this->db->query('SELECT invoice_id FROM ' . db_prefix() . 'dse_package_invoices')->result_array(), 'invoice_id');
        $data['free_invoices'] = array_values(array_filter($data['invoices'], function ($i) use ($all_linked) { return !in_array($i['id'], $all_linked); }));
        $this->load->view('client', $data);
    }

    /** مستنيين تجديد: آخر باقة خلصت أو قربت ومفيش تجديد */
    public function renewals()
    {
        $this->need('view');
        $status = in_array($this->input->get('status'), ['', 'open', 'contacted', 'later', 'lost'], true) ? (string) $this->input->get('status') : 'open';
        $status = $this->input->get('status') === null ? 'open' : $status;
        if ($this->input->get('status') === 'churn') {
            $status = 'churn';
        }
        $this->load->view('renewals', ['title' => _l('dse_menu_renewals'), 'status' => $status, 'paused' => $this->dse_studio_model->paused_clients(),
            'rows' => $status === 'churn' ? [] : $this->dse_studio_model->renewals($status),
            'churn' => $status === 'churn' ? $this->dse_studio_model->churn_report() : null]);
    }

    public function renewal_status($clientid)
    {
        $m = $this->dse_studio_model;
        $this->act('view', function () use ($m, $clientid) {
            $m->set_renewal_status($clientid, (string) $this->post('status', ''), $this->post('note'), $this->post('reason'), true);
            return 'اتحفظ';
        }, admin_url('dse_studio/renewals' . ($this->input->get('back') ? '?status=' . urlencode($this->input->get('back')) : '')));
    }

    /** ابعت "طلب تجديد الاشتراك" من صفحة التجديد */
    public function renewal_message($clientid)
    {
        $m = $this->dse_studio_model;
        $this->act('create', function () use ($m, $clientid) {
            $m->send_manual($clientid, 'renewal_request');
            return 'طلب التجديد اتحط في الطابور وهيتبعت على جروب العميل';
        }, $this->input->get('back') === 'home' ? admin_url('dse_studio') : admin_url('dse_studio/renewals'));
    }

    public function calendar()
    {
        $this->need('view');
        $ts    = strtotime($this->input->get('week') ?: date('Y-m-d')) ?: time();
        $start = date('Y-m-d', strtotime('-' . ((date('w', $ts) + 1) % 7) . ' days', $ts)); // الأسبوع بيبدأ السبت
        $studio = (int) $this->input->get('studio');
        $data['title']    = _l('dse_menu_calendar');
        $data['start']    = $start;
        $data['studio']   = $studio;
        $data['studios']  = $this->dse_studio_model->studios();
        $data['cancelled'] = (bool) $this->input->get('cancelled');
        $data['sessions'] = $this->dse_studio_model->sessions_between($start . ' 00:00:00', date('Y-m-d 00:00:00', strtotime($start . ' +7 days')), null, $studio ?: null, $data['cancelled']);
        $this->load->view('calendar', $data);
    }

    public function alerts()
    {
        $this->need('view');
        $data['title']  = _l('dse_menu_alerts');
        $data['all']    = (bool) $this->input->get('all');
        $data['alerts'] = $this->dse_studio_model->alerts(!$data['all']);
        $this->load->view('alerts', $data);
    }

    public function outbox()
    {
        $this->need('view');
        $data['title']   = _l('dse_menu_outbox');
        $data['outbox']  = $this->dse_studio_model->outbox(200);
        foreach ($data['outbox'] as &$o) {
            $o['reason'] = $this->dse_studio_model->queue_reason($o);
        }
        unset($o);
        $data['enabled'] = get_option('dse_wa_enabled') === '1';
        $data['health']  = $this->dse_studio_model->wa_health();
        $this->load->view('outbox', $data);
    }

    /** الأدمن: شيك على الواتساب دلوقتي وابعت اللي مستني · أو رجّع الإرسال طبيعي */
    public function wa_now($what = 'send')
    {
        if (!is_admin()) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
        $m = $this->dse_studio_model;
        try {
            if ($what === 'reset') {
                $m->wa_reset_health();
            }
            $new = $m->wa_health_check(true);
            if ($new) {
                dse_studio_notify_staff($new);
            }
            $m->resolve_pending_groups(5);
            $r = $m->process_outbox(10);
            $h = $m->wa_health();
            set_alert($h && $h['down'] ? 'warning' : 'success', 'اتبعت ' . $r['sent'] . ' · فشل ' . $r['failed'] . ' · مستني ' . $r['waiting']
                . ($h && $h['down'] ? ' — الواتساب لسه واقف: ' . $h['error'] : ''));
        } catch (Exception $e) {
            set_alert('danger', $e->getMessage());
        }
        redirect(admin_url('dse_studio/outbox'));
    }

    public function settings()
    {
        if (!is_admin()) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
        if ($this->input->post()) {
            foreach (array_keys(dse_studio_default_options()) as $k) {
                if ($k === 'dse_last_daily_run' || $this->input->post($k) === null) {
                    continue;
                }
                if ($k === 'dse_evo_key' && $this->input->post($k) === '') {
                    continue; // الحقل الفاضي = سيب المفتاح القديم
                }
                update_option($k, trim($this->input->post($k, false)));
            }
            update_option('dse_wa_enabled', $this->input->post('dse_wa_enabled') === '1' ? '1' : '0');
            set_alert('success', 'الإعدادات اتحفظت');
            redirect(admin_url('dse_studio/settings'));
        }
        $data['title']   = _l('dse_menu_settings');
        $data['studios'] = $this->dse_studio_model->studios(false);
        $data['staff']   = $this->staff_list();
        $data['state']   = null;
        if ($this->dse_evolution->configured()) {
            try {
                $data['state'] = $this->dse_evolution->state();
            } catch (Exception $e) {
                $data['state'] = $e->getMessage();
            }
        }
        $this->load->view('settings', $data);
    }

    // =================================================================
    // العمليات
    // =================================================================
    public function create_package($clientid)
    {
        $m = $this->dse_studio_model;
        $this->act('edit', function () use ($m, $clientid) {
            $old = $this->post('historic') === '1';
            $svc = [];
            foreach ((array) $this->input->post('svc') as $key => $x) {
                $svc[] = ['service' => $key] + (array) $x;
            }
            $m->create_package($clientid, $this->post('name'), $this->post('price', ''), $this->post('start_date'),
                $this->post('validity_days', 30), (array) $this->input->post('items'), $old ? null : $this->post('invoice_id'), $this->post('notes'), $old, $old ? [] : $svc);
            return $old ? 'الباقة القديمة اتسجلت — العميل هيظهر في "مستنيين تجديد"' : 'الباقة اتعملت — بتتفعل لوحدها أول ما تسجّل الدفعة';
        }, admin_url('dse_studio/client/' . (int) $clientid));
    }

    public function link_invoice($package_id)
    {
        $m = $this->dse_studio_model;
        $p = $m->package($package_id);
        $this->act('edit', function () use ($m, $package_id) {
            $st = $m->link_invoice($package_id, $this->post('invoice_id'), $this->post('note'));
            return $st === 'active' ? 'الفاتورة اتربطت والباقة اتفعلت' : 'الفاتورة اتربطت — الباقة هتتفعل أول ما تتدفع';
        }, admin_url('dse_studio/client/' . $p['clientid']));
    }

    /** سجّل دفعة (قسط) على الباقة — من غير حد للعدد */
    public function record_payment($package_id)
    {
        $m = $this->dse_studio_model;
        $p = $m->package($package_id);
        $this->act('edit', function () use ($m, $package_id) {
            $r = $m->record_payment($package_id, $this->post('amount'), $this->post('date'), $this->post('paymentmode'), $this->post('note'));
            return 'الدفعة اتسجلت ✅' . ($r['left'] > 0.5 ? ' — الباقي ' . dse_money($r['left']) : ' — الباقة خالصة') . ($r['status'] === 'active' ? '' : ' · الباقة لسه مستنية توصل نسبة التفعيل');
        }, admin_url('dse_studio/client/' . $p['clientid']));
    }

    /** جدّد الاشتراك (الشهر الجاي) بنفس الخدمات — وتقدر تغيّر السعر والعدد والتاريخ */
    public function renew_package($package_id)
    {
        $m = $this->dse_studio_model;
        $p = $m->package($package_id);
        $this->act('edit', function () use ($m, $package_id) {
            $id = $m->renew_package($package_id, ['items' => (array) $this->input->post('items'), 'price' => $this->post('price'),
                'start_date' => $this->post('start_date'), 'validity_days' => $this->post('validity_days'), 'name' => $this->post('name')]);
            $n  = $m->package($id);
            return 'الاشتراك اتجدد ✅ ' . dse_day($n['start_date']) . ' ← ' . dse_day($n['end_date']) . ' — سجّل الدفعة عليه علشان يتفعل';
        }, admin_url('dse_studio/client/' . $p['clientid']));
    }

    /** مدّ فترة السماح لباقة واحدة */
    public function extend_grace($package_id)
    {
        $m = $this->dse_studio_model;
        $p = $m->package($package_id);
        $this->act('edit', function () use ($m, $package_id) {
            $end = $m->extend_grace($package_id, 7 * (int) $this->post('weeks'), $this->post('note'), (array) $this->input->post('left'));
            return 'فترة السماح اتمدّت لحد ' . dse_day($end) . ' — تقدر تحجز للعميل لحد اليوم ده';
        }, admin_url('dse_studio/client/' . $p['clientid']));
    }

    /** امسح العميل من الاستوديو (الأدمن بس) — Perfex نفسه مبيتلمسش */
    public function delete_client($clientid)
    {
        if (!is_admin()) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
        try {
            $n = $this->dse_studio_model->delete_client_data($clientid, $this->input->post('confirm'));
            set_alert('success', 'العميل اتمسح من الاستوديو: ' . $n['packages'] . ' باقة · ' . $n['sessions'] . ' جلسة · ' . $n['scripts'] . ' سكربت · ' . $n['posts'] . ' بوست · ' . $n['messages'] . ' رسالة — العميل وفواتيره في Perfex زي ما هم');
            redirect(admin_url('dse_studio'));
        } catch (Exception $e) {
            set_alert('danger', $e->getMessage());
            redirect(admin_url('dse_studio/client/' . (int) $clientid));
        }
    }

    /** ادمج عميل متكرر في العميل ده (الأدمن بس) */
    public function merge_client($into)
    {
        if (!is_admin()) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
        $m = $this->dse_studio_model;
        try {
            $from = $m->client_id_from_code($this->input->post('from'));
            $n    = $m->merge_clients($from, (int) $into, $this->input->post('confirm'));
            $msg  = '✅ ' . $n['from_code'] . ' (' . $n['from_name'] . ') اتدمج هنا: ' . $n['packages'] . ' باقة · ' . $n['sessions'] . ' جلسة · ' . $n['scripts'] . ' سكربت · ' . $n['posts'] . ' بوست · ' . $n['messages'] . ' رسالة';
            if ($this->input->post('perfex') === 'merge') {
                $r = $m->merge_perfex_records($from, (int) $into);
                $msg .= $r['moved'] ? ' · اتنقل في Perfex: ' . implode('، ', $r['moved']) : '';
                if ($r['blocking']) {
                    $msg .= ' · ⚠️ العميل المكرر في Perfex لسه عليه ' . implode('، ', $r['blocking']) . ' — مااتمسحش، انقلهم أو امسحه بإيدك من العملاء';
                } else {
                    $this->load->model('clients_model');
                    $del = $this->clients_model->delete($from);
                    $msg .= $del === true || $del === 1 || (is_array($del) && empty($del['referenced'])) ? ' · واتمسح من Perfex' : ' · ⚠️ Perfex رفض يمسحه (عليه بيانات تانية) — امسحه بإيدك من العملاء';
                }
            }
            set_alert('success', $msg);
        } catch (Exception $e) {
            set_alert('danger', $e->getMessage());
        }
        redirect(admin_url('dse_studio/client/' . (int) $into));
    }

    /** مواعيد التنزيل الأسبوعية للعميل */
    public function publish_slots($clientid)
    {
        $m = $this->dse_studio_model;
        $this->act('edit', function () use ($m, $clientid) {
            $n = $m->save_publish_slots($clientid, (array) $this->input->post('days'));
            return $n ? 'مواعيد التنزيل اتحفظت (' . $n . ' في الأسبوع)' : 'اتشالت مواعيد التنزيل';
        }, admin_url('dse_studio/client/' . (int) $clientid . '#publish-slots'));
    }

    /** ترقية بخدمة: إعلانات ممولة / ويب سايت / أبلكيشن / أوتوميشن */
    public function add_service($package_id)
    {
        $m = $this->dse_studio_model;
        $p = $m->package($package_id);
        $this->act('edit', function () use ($m, $package_id) {
            $m->add_package_service($package_id, [
                'service' => $this->post('service'), 'title' => $this->post('title'), 'amount' => $this->post('amount'),
                'ad_budget' => $this->post('ad_budget'), 'platforms' => (string) $this->post('platforms'), 'note' => $this->post('note'),
            ], $this->post('raise', '1') === '1');
            return 'الخدمة اتضافت للباقة ✅' . ($this->post('raise', '1') === '1' ? ' — وسعر الباقة زاد بيها (سجّل الدفعة)' : '');
        }, admin_url('dse_studio/client/' . $p['clientid']));
    }

    public function service($service_id, $action = 'status')
    {
        $m  = $this->dse_studio_model;
        $sv = $this->db->query('SELECT package_id FROM ' . db_prefix() . 'dse_package_services WHERE id = ?', [(int) $service_id])->row_array();
        $p  = $sv ? $m->package($sv['package_id']) : null;
        $this->act('edit', function () use ($m, $service_id, $action) {
            if ($action === 'remove') {
                $m->remove_service($service_id, $this->post('lower', '1') === '1');
                return 'الخدمة اتشالت';
            }
            $m->update_service($service_id, ['status' => $this->post('status'), 'note' => $this->post('note')]);
            return 'اتحفظ';
        }, admin_url('dse_studio/client/' . ($p ? $p['clientid'] : '')));
    }

    /** مواعيد الأقساط: add (تاريخ + مبلغ) · split (قسّم الباقي على N شهري) · delete */
    public function installments($package_id, $action = 'add')
    {
        $m = $this->dse_studio_model;
        $p = $m->package($package_id);
        $this->act('edit', function () use ($m, $package_id, $action) {
            if ($action === 'split') {
                $n = $m->split_installments($package_id, $this->post('count'), $this->post('first_date'));
                return 'الباقي اتقسّم على ' . $n . ' أقساط — هيجيلكم تنبيه يوم كل قسط';
            }
            if ($action === 'delete') {
                $m->delete_installment((int) $this->post('id'));
                return 'القسط اتشال';
            }
            $m->add_installment($package_id, $this->post('due_date'), $this->post('amount'), $this->post('note'));
            return 'ميعاد القسط اتحفظ — هيجيلكم تنبيه يومها';
        }, admin_url('dse_studio/client/' . $p['clientid']));
    }

    public function unlink_invoice($package_id, $invoice_id)
    {
        $m = $this->dse_studio_model;
        $p = $m->package($package_id);
        $this->act('edit', function () use ($m, $package_id, $invoice_id) { $m->unlink_invoice($package_id, $invoice_id); return 'الفاتورة اتشالت من الباقة'; },
            admin_url('dse_studio/client/' . $p['clientid']));
    }

    public function upgrade_package($package_id)
    {
        $m = $this->dse_studio_model;
        $p = $m->package($package_id);
        $this->act('edit', function () use ($m, $package_id) {
            $ev = $m->upgrade_package($package_id, (array) $this->input->post('items'), $this->post('price', 0),
                $this->post('extend_days', 0), $this->post('invoice_id'), $this->post('note'));
            return ['upgrade' => 'الباقة اترقّت ✅', 'downgrade' => 'الباقة اتعدّلت (أقل)', 'edit' => 'الباقة اتعدّلت'][$ev];
        }, admin_url('dse_studio/client/' . $p['clientid']));
    }

    /** فعّل على وعد دفع (أو مدّ الوعد — أدمن بس) */
    public function promise_package($package_id)
    {
        $m = $this->dse_studio_model;
        $p = $m->package($package_id);
        if (!empty($p['promise_date']) && !is_admin()) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
        $this->act('edit', function () use ($m, $package_id) {
            return $m->activate_on_promise($package_id, $this->input->post('pay_date'), $this->input->post('amount'), $this->input->post('note'));
        }, admin_url('dse_studio/client/' . $p['clientid'] . '#tab-pkg'));
    }

    public function activate_package($package_id)
    {
        $m = $this->dse_studio_model;
        $p = $m->package($package_id);
        if (!is_admin()) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
        $this->act('edit', function () use ($m, $package_id) { $m->activate_package($package_id); return 'الباقة اتفعلت'; },
            admin_url('dse_studio/client/' . $p['clientid']));
    }

    public function cancel_package($package_id)
    {
        $m = $this->dse_studio_model;
        $p = $m->package($package_id);
        $this->act('delete', function () use ($m, $package_id) {
            $m->cancel_package($package_id, $this->post('reason'), $this->post('reason_note'), true);
            return 'الباقة اتلغت — والسبب اتسجل في "ليه العملاء بيمشوا"';
        },
            $this->input->get('back') === 'home' ? admin_url('dse_studio') : admin_url('dse_studio/client/' . $p['clientid']));
    }

    public function restore_package($package_id)
    {
        $m = $this->dse_studio_model;
        $p = $m->package($package_id);
        $this->act('delete', function () use ($m, $package_id) { $m->restore_package($package_id); return 'الباقة رجعت'; },
            admin_url('dse_studio/client/' . $p['clientid']));
    }

    public function edit_package($package_id)
    {
        $m = $this->dse_studio_model;
        $p = $m->package($package_id);
        $this->act('edit', function () use ($m, $package_id) {
            $m->edit_package($package_id, $this->post('name'), $this->post('start_date'), $this->post('end_date'), $this->post('notes'));
            return 'بيانات الباقة اتعدّلت';
        }, admin_url('dse_studio/client/' . $p['clientid']));
    }

    /** تصحيح حر (أدمن بس): أي حاجة في الباقة من غير قيود */
    public function fix_package($package_id)
    {
        $m = $this->dse_studio_model;
        $p = $m->package($package_id);
        if (!is_admin()) {
            set_alert('danger', 'التصحيح الحر للأدمن بس');
            redirect(admin_url('dse_studio/client/' . $p['clientid']));
        }
        $this->act('edit', function () use ($m, $package_id) {
            $m->fix_package($package_id, [
                'name' => $this->post('name'), 'start_date' => $this->post('start_date'), 'end_date' => $this->post('end_date'),
                'price' => $this->post('price', ''), 'status' => $this->post('status'), 'grace_days' => $this->post('grace_days', ''),
                'notes' => $this->post('notes'), 'items' => (array) $this->input->post('items'), 'used' => (array) $this->input->post('used'), 'note' => $this->post('note'),
            ]);
            return 'الباقة اتصلّحت 🛠';
        }, admin_url('dse_studio/client/' . $p['clientid']));
    }

    public function delete_package($package_id)
    {
        $m = $this->dse_studio_model;
        $p = $m->package($package_id);
        $this->act('delete', function () use ($m, $package_id) { $m->delete_package($package_id); return 'الباقة اتمسحت'; },
            $this->input->get('back') === 'home' ? admin_url('dse_studio') : admin_url('dse_studio/client/' . $p['clientid']));
    }

    public function book($clientid)
    {
        $m = $this->dse_studio_model;
        $this->act('create', function () use ($m, $clientid) {
            $m->book_session($clientid, $this->post('studio_id'), $this->post('start_at'), $this->post('type', 'reel'),
                $this->post('qty'), $this->post('photographer_id'), $this->post('notes'));
            return 'الجلسة اتحجزت ✅ ورسالة "تم الحجز" راحت للعميل';
        }, admin_url('dse_studio/client/' . (int) $clientid));
    }

    private function session_action($id, $cap, callable $fn, $ok)
    {
        $s = $this->dse_studio_model->session($id);
        $this->act($cap, $fn, $this->input->get('back') === 'calendar' ? admin_url('dse_studio/calendar') : admin_url('dse_studio/client/' . $s['clientid']), $ok);
    }

    public function reschedule($id)
    {
        $m = $this->dse_studio_model;
        $this->session_action($id, 'create', function () use ($m, $id) {
            $r = $m->reschedule_session($id, $this->post('start_at'), $this->post('studio_id'), $this->post('photographer_id', 0),
                $this->post('qty'), $this->post('deduct', 0), $this->post('reason'));
            return 'الميعاد اتغيّر' . ($r['deducted'] > 0 ? ' واتخصم ' . dse_num($r['deducted']) . ' من رصيده' : ' من غير خصم') . ' · الجلسة ' . dse_num($r['qty']);
        }, '');
    }

    public function complete($id)
    {
        $m = $this->dse_studio_model;
        $this->session_action($id, 'create', function () use ($m, $id) { $m->complete_session($id, $this->post('actual_qty')); }, 'الجلسة اتقفلت والرصيد اتخصم');
    }

    public function correct_qty($id)
    {
        $m = $this->dse_studio_model;
        $this->session_action($id, 'create', function () use ($m, $id) {
            $old = $m->correct_session_qty($id, $this->post('actual_qty'), $this->post('reason'));
            return 'العدد اتصحح من ' . dse_num($old) . ' لـ ' . dse_num($this->post('actual_qty')) . ' والرصيد اتظبط';
        }, '');
    }

    public function no_show($id)
    {
        $m = $this->dse_studio_model;
        $this->session_action($id, 'create', function () use ($m, $id) {
            return 'اتسجل إنه مجاش واتخصم ' . dse_num($m->mark_no_show($id));
        }, '');
    }

    public function cancel_session($id)
    {
        $m = $this->dse_studio_model;
        $this->session_action($id, 'create', function () use ($m, $id) {
            $r = $m->cancel_session($id, $this->post('reason'));
            return $r['late'] ? 'اتلغت — إلغاء متأخر واتخصم ' . dse_num($r['penalty']) : 'اتلغت من غير خصم';
        }, '');
    }

    public function add_script($clientid)
    {
        $m = $this->dse_studio_model;
        $this->act('create', function () use ($m, $clientid) {
            $id = $m->add_script($clientid, $this->post('title'), $this->input->post('body', false));
            if ($this->post('send')) {
                $m->send_script($id);
                return 'السكربت اتبعت للعميل';
            }
            return 'السكربت اتحفظ';
        }, admin_url('dse_studio/client/' . (int) $clientid));
    }

    public function script_action($id, $action)
    {
        $m = $this->dse_studio_model;
        $s = $m->script($id);
        $this->act('create', function () use ($m, $id, $action) {
            if ($action === 'send') {
                $m->send_script($id);
                return 'السكربت اتبعت للعميل';
            }
            if ($action === 'update') {
                $m->update_script($id, $this->post('title'), $this->input->post('body', false));
                return 'السكربت اتعدّل';
            }
            $m->set_script_status($id, $action);
        }, admin_url('dse_studio/client/' . $s['clientid']));
    }

    private function can_publish()
    {
        return staff_can('publish', DSE_STUDIO_MODULE_NAME) || staff_can('create', DSE_STUDIO_MODULE_NAME);
    }

    // =================================================================
    // الميديا: كالندر المحتوى الشهري لكل عميل
    // =================================================================
    private function can_media()
    {
        return staff_can('view', DSE_STUDIO_MODULE_NAME) || $this->can_publish();
    }

    private function media_month()
    {
        $m = (string) $this->input->get('month');
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) ? $m : date('Y-m');
    }

    /** كل العملاء + حالة كالندر الشهر */
    public function media()
    {
        if (!$this->can_media()) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
        $month = $this->media_month();
        if ($this->input->post('backlog') && $this->dse_studio_model->can_review_plan()) {
            $n = $this->dse_studio_model->request_backlog_plans(2);
            set_alert($n ? 'success' : 'info', $n ? 'اتطلب ' . $n . ' خطة — تاسك لمادونا لكل عميل، 2 في اليوم من بكرة' : 'كل العملاء الشغالين ليهم خطة أو مطلوبة خلاص');
            redirect(admin_url('dse_studio/media'));
        }
        $this->load->view('media', ['title' => _l('dse_menu_media'), 'month' => $month, 'rows' => $this->dse_studio_model->content_overview($month),
            'can_review' => $this->dse_studio_model->can_review_plan()]);
    }

    /** كالندر عميل واحد: الهدف + المواضيع + السكربت + المانوال */
    public function media_plan($clientid)
    {
        if (!$this->can_media()) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
        $m     = $this->dse_studio_model;
        $month = $this->media_month();
        $back  = admin_url('dse_studio/media_plan/' . (int) $clientid . '?month=' . $month);
        $action = (string) $this->input->post('action');
        if ($action !== '') {
            try {
                $plan = $m->content_plan($clientid, $month, true);
                switch ($action) {
                    case 'plan':
                        $m->save_content_plan($clientid, $month, $this->input->post(null, false) ?: []);
                        set_alert('success', 'هدف الشهر اتحفظ');
                        break;
                    case 'fill':
                        $n = $m->fill_plan_from_schedule($plan['id']);
                        set_alert('success', $n ? 'اتضاف ' . $n . ' ميعاد من مواعيد التنزيل — اكتب المواضيع' : 'كل مواعيد التنزيل موجودة خلاص');
                        break;
                    case 'item':
                        $id   = (int) $this->input->post('id');
                        $date = (string) $this->input->post('publish_date');
                        // التاريخ تبع خطة أنهي فترة؟ (باقة 17/12 → 16/1: يوم 10/1 لسه تبع خطة ديسمبر)
                        $pm   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $m->plan_month_for_date($clientid, $date) : $month;
                        $tp   = $plan;
                        if ($pm !== $month) { // تاريخ بعد فترة الخطة دي ← الموضوع بيروح لخطة الفترة اللي بعدها
                            if ($pm < $month || $pm > date('Y-m', strtotime($month . '-01 +2 month'))) {
                                throw new Exception('التاريخ لازم يبقى جوه فترة الخطة دي أو لحد شهرين قدام');
                            }
                            $tp = $m->content_plan($clientid, $pm, true);
                            if ($id) {
                                $this->db->update(db_prefix() . 'dse_content_items', ['plan_id' => (int) $tp['id']], ['id' => $id, 'clientid' => (int) $clientid]);
                            }
                            $back = admin_url('dse_studio/media_plan/' . (int) $clientid . '?month=' . $pm);
                        }
                        $id = $m->save_content_item($tp['id'], $this->input->post(null, false) ?: [], $id ?: null);
                        set_alert('success', $pm !== $month ? 'الموضوع اتحفظ في خطة ' . $pm : 'الموضوع اتحفظ');
                        $back .= '#item-' . $id;
                        break;
                    case 'from_library':
                        $id = $m->copy_from_library((int) $this->input->post('item_id'), $plan['id'], (string) $this->input->post('publish_date'));
                        set_alert('success', 'الموضوع اتنسخ من المكتبة — راجع السكربت وظبّطه للعميل');
                        $back .= '#item-' . $id;
                        break;
                    case 'submit':
                        $n = $m->submit_plan($plan['id']);
                        set_alert('success', 'الخطة (' . $n . ' موضوع) اتبعتت للمراجعة ✅ — إبراهيم ومينا وأندرو وصلهم تنبيه');
                        break;
                    case 'sent_pdf':
                        $m->mark_plan_sent_pdf($plan['id'], (string) $this->input->post('note'));
                        set_alert('success', '✅ الخطة اتعلّمت "اتبعتت واتوافق عليها" — مفيش حاجة اتبعتت واتساب');
                        break;
                    case 'not_yet':
                        set_alert('warning', 'تمام — الخطة لسه مستنية' . (!empty($plan['due_date']) ? '، وميعادها ' . dse_day($plan['due_date']) : '') . '. أول ما الدكتور يوافق دوس "نعم".');
                        break;
                    case 'approve':
                        $m->review_plan($plan['id'], true, (string) $this->input->post('note'));
                        set_alert('success', 'الخطة اتوافق عليها ✅');
                        break;
                    case 'return':
                        $m->review_plan($plan['id'], false, (string) $this->input->post('note'));
                        set_alert('warning', 'الخطة رجعت لمادونا بالتعديل');
                        break;
                    case 'delete':
                        $m->delete_content_item((int) $this->input->post('id'));
                        set_alert('success', 'الموضوع اتمسح');
                        break;
                }
            } catch (Exception $e) {
                set_alert('danger', $e->getMessage());
            }
            if ($m->new_alerts) {
                try {
                    dse_studio_notify_staff($m->new_alerts);
                } catch (Exception $e) {
                    log_message('error', 'dse_studio notify: ' . $e->getMessage());
                }
            }
            redirect($back);
        }
        $client = $m->client($clientid);
        $plan   = $m->content_plan($clientid, $month);
        $items  = $plan ? $m->content_items($plan['id']) : [];
        $this->load->view('media_plan', [
            'title' => 'كالندر ' . $client['company'], 'client' => $client, 'month' => $month, 'plan' => $plan, 'items' => $items, 'range' => $m->plan_range($clientid, $month),
            'summary' => $plan ? $m->content_summary($plan, $items) : null, 'slots' => $m->publish_slots($clientid),
            'clients' => $m->content_overview($month), 'open' => (int) $this->input->get('item'), 'can_review' => $m->can_review_plan(), 'plan_state' => $m->plan_state($plan),
            'library' => $client['specialty'] ? array_values(array_filter($m->content_library($client['specialty'], '', '', 30), function ($r) use ($clientid) { return (int) $r['clientid'] !== (int) $clientid; })) : [],
        ]);
    }

    /** اللوحة المالية — للأدمن بس (الموظفين لأ) */
    public function finance()
    {
        if (!is_admin()) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
        $month = $this->media_month();
        if ($this->input->post('fx') !== null) {
            $saved = $this->dse_studio_model->save_fx_settings((array) $this->input->post('fx'));
            set_alert('success', 'أسعار الصرف اتحفظت: ' . implode(' · ', array_map(function ($k, $v) { return '1 ' . $k . ' = ' . $v . ' ج.م'; }, array_keys($saved), $saved)));
            redirect(admin_url('dse_studio/finance?month=' . $month));
        }
        $this->load->view('finance', ['title' => _l('dse_menu_finance'), 'f' => $this->dse_studio_model->finance_dashboard($month)]);
    }

    /** تفاصيل شهر: المصروفات بالتصنيف وأكبرها · الإيراد حسب المصدر (من بنود الفواتير) — للأدمن بس */
    public function finance_month()
    {
        if (!is_admin()) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
        $month = $this->media_month();
        if ($this->input->post('streams') !== null) {
            try {
                $n = $this->dse_studio_model->save_revenue_streams((array) $this->input->post('streams', false));
                set_alert('success', 'تصنيف الإيرادات اتحفظ (' . $n . ' مصدر)');
            } catch (Exception $e) {
                set_alert('danger', $e->getMessage());
            }
            redirect(admin_url('dse_studio/finance_month?month=' . $month . '#streams'));
        }
        $this->load->view('finance_month', ['title' => 'تفاصيل ' . $month, 'f' => $this->dse_studio_model->finance_month($month)]);
    }

    /** صفحة المودريشن: يختار العميل ويحط لينك البوست ← يتبعت لجروب العميل */
    public function publishing()
    {
        if (!$this->can_publish()) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
        $data['title']   = _l('dse_menu_publish');
        $data['clients'] = $this->dse_studio_model->clients_for_publishing();
        $data['recent']  = $this->dse_studio_model->recent_posts(40);
        $data['selected'] = (int) $this->input->get('client');
        $data['due']      = $this->dse_studio_model->due_today();
        $data['rescues']  = $this->dse_studio_model->rescues();
        $this->load->view('publishing', $data);
    }

    /** متابعة التحصيل: الفواتير اللي عليها فلوس · رسالة جاهزة للعميل · كلّمته · مد */
    public function collections()
    {
        $this->need('view');
        $m = $this->dse_studio_model;
        if ($this->input->post('run_now') && is_admin()) {
            $this->act('view', function () use ($m) {
                $r = $m->run_collections(true);
                if ($r && $r['alert']) {
                    $m->new_alerts[] = $r['alert'];
                }
                return $r && $r['items'] ? 'الملخص اتبعت (' . count($r['items']) . ' فاتورة) — إيميل وجرس' . ($r['wa'] ? ' وواتساب: ' . implode(' · ', array_map(function ($k, $v) { return $k . ' ' . ($v === 'sent' ? '✅' : '❌'); }, array_keys($r['wa']), $r['wa'])) : '') : 'مفيش فواتير ميعاد تذكيرها جه النهارده';
            }, admin_url('dse_studio/collections'));
            return;
        }
        $data['title'] = _l('dse_menu_collect');
        $data['items'] = $m->collections(true);
        $data['renew'] = $m->renew_watch();
        $data['auto']  = is_admin() ? $m->auto_renewed_pending() : [];
        $data['today'] = $m->cairo('Y-m-d');
        $this->load->view('collections', $data);
    }

    public function undo_auto_renewals()
    {
        if (!is_admin()) {
            access_denied('dse_studio');
        }
        $m = $this->dse_studio_model;
        $this->act('edit', function () use ($m) {
            return $m->undo_auto_renewals();
        }, admin_url('dse_studio/collections'), null, true);
    }

    public function collect($invoice_id, $action)
    {
        $m = $this->dse_studio_model;
        $this->act('view', function () use ($m, $invoice_id, $action) {
            return $m->collect_action($invoice_id, $action, ['note' => $this->post('note'), 'until' => $this->post('until')]);
        }, admin_url('dse_studio/collections'));
    }

    /** إنقاذ ميعاد ريل: send_script · chased · voice · filmed · design · cancel */
    public function rescue($id, $action)
    {
        if (!$this->can_publish() && !staff_can('view', DSE_STUDIO_MODULE_NAME)) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
        $m = $this->dse_studio_model;
        $this->act('view', function () use ($m, $id, $action) {
            return $m->rescue_action($id, $action, ['body' => $this->post('body'), 'title' => $this->post('title'), 'note' => $this->post('note')]);
        }, $this->post('back') === 'client' ? admin_url('dse_studio/client/' . (int) $m->rescue($id)['clientid']) : admin_url('dse_studio/publishing#rescue'), null, true);
    }

    public function publish($clientid = null)
    {
        if (!$this->can_publish()) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
        $clientid = $clientid ?: (int) $this->input->post('clientid');
        $back     = $this->input->post('back') === 'publishing' ? admin_url('dse_studio/publishing') : admin_url('dse_studio/client/' . (int) $clientid);
        $m        = $this->dse_studio_model;
        $this->act('view', function () use ($m, $clientid) {
            if (!$clientid) {
                throw new Exception('اختار العميل');
            }
            $at = $this->post('publish_at');
            $m->publish_post($clientid, $this->post('type', 'reel'), $this->post('post_url'), $this->post('title'), $at);
            return $at && strtotime(str_replace('T', ' ', $at)) > time() + 60
                ? 'اتسجل إنه متجدول ' . dse_day(str_replace('T', ' ', $at)) . ' الساعة ' . dse_time(str_replace('T', ' ', $at)) . ' — والعميل اتبعتله الميعاد واللينك'
                : 'اتسجل إنه نزل ورسالة اللينك والتقييم راحت لجروب العميل';
        }, $back, null, true);
    }

    /** تخصص العميل (دكتور أسنان / نسا وتوليد / … / أخرى) */
    /** وقف / رجوع العميل — الأدمن بس (علشان محدش يوقف عميل يهرب بيه من الـ KPI) */
    public function pause_client($clientid)
    {
        $m = $this->dse_studio_model;
        if (!is_admin()) {
            access_denied('dse_studio');
        }
        $msg = null;
        $this->act('edit', function () use ($m, $clientid, &$msg) {
            $msg = $m->pause_client($clientid, ['from' => $this->post('from'), 'until' => $this->post('until'), 'reason' => $this->post('reason'), 'note' => $this->post('note')]);
            return $msg;
        }, $this->input->get('back') === 'home' ? admin_url('dse_studio') : admin_url('dse_studio/client/' . (int) $clientid), null, true);
    }

    public function resume_client($clientid)
    {
        $m = $this->dse_studio_model;
        if (!is_admin()) {
            access_denied('dse_studio');
        }
        $this->act('edit', function () use ($m, $clientid) {
            return $m->resume_client($clientid);
        }, $this->input->get('back') === 'home' ? admin_url('dse_studio') : admin_url('dse_studio/client/' . (int) $clientid), null, true);
    }

    public function specialty($clientid)
    {
        $m = $this->dse_studio_model;
        $this->act('create', function () use ($m, $clientid) {
            $m->set_specialty($clientid, $this->post('specialty', ''), $this->post('specialty_other', ''));
        }, admin_url('dse_studio/client/' . (int) $clientid), 'التخصص اتحفظ');
    }

    /** مكتبة المواضيع والسكربتات اللي عملت viral — بالتخصص */
    public function library()
    {
        if (!$this->can_media()) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
        $sp   = (string) $this->input->get('specialty');
        $sp   = $sp === 'none' || isset(dse_specialties()[$sp]) ? $sp : '';
        $type = (string) $this->input->get('type');
        $type = isset(dse_post_types()[$type]) ? $type : '';
        $q    = mb_substr((string) $this->input->get('q'), 0, 100);
        $this->load->view('library', [
            'title' => _l('dse_menu_library'), 'specialty' => $sp, 'type' => $type, 'q' => $q,
            'rows' => $this->dse_studio_model->content_library($sp, $type, $q), 'counts' => $this->dse_studio_model->library_counts(),
        ]);
    }

    public function wa($clientid, $action)
    {
        $m = $this->dse_studio_model;
        $this->act('create', function () use ($m, $clientid, $action) {
            switch ($action) {
                case 'phone':
                    $m->set_wa_phone($clientid, $this->post('wa_phone'));
                    return 'رقم الواتساب اتحفظ';
                case 'create_group':
                    $g = $m->create_group($clientid);
                    return 'الجروب اتعمل ✅ ' . ($g['link'] ?: '');
                case 'link_group':
                    return $m->link_group($clientid, $this->post('link')) ? 'الجروب اتربط ✅' : 'لينك الجروب اتحفظ ✅ — هيتربط لوحده أول ما رقم السيستم يدخل الجروب';
                case 'add_team':
                    $m->add_team_to_group($clientid);
                    return 'الفريق اتضاف للجروب';
                case 'manual':
                    $m->send_manual($clientid, $this->post('key'));
                    return 'الرسالة اتحطت في الطابور وهتتبعت';
            }
            throw new Exception('عملية غير معروفة');
        }, admin_url('dse_studio/client/' . (int) $clientid));
    }

    /** اختار جروب العميل من جروبات رقم السيستم (لما اللينك مش راضي يربط) */
    public function pick_group($clientid)
    {
        $this->need('create');
        $m = $this->dse_studio_model;
        try {
            $client = $m->client($clientid);
            $groups = $m->system_groups();
        } catch (Exception $e) {
            set_alert('danger', $e->getMessage());
            redirect(admin_url('dse_studio/client/' . (int) $clientid));
        }
        $this->load->view('pick_group', ['title' => 'اختار جروب ' . $client['company'], 'client' => $client, 'groups' => $groups]);
    }

    public function retry($id)
    {
        $m = $this->dse_studio_model;
        $this->act('create', function () use ($m, $id) { $m->retry_message($id); return 'هتتبعت تاني'; }, admin_url('dse_studio/outbox'));
    }

    public function resolve_alert($id)
    {
        $m = $this->dse_studio_model;
        $this->act('view', function () use ($m, $id) { $m->resolve_alert($id, $this->post('resolution')); return 'التنبيه اتقفل'; }, admin_url('dse_studio/alerts'));
    }

    /** رسايل الواتساب للعميل: تعديل النص + معاينة + رجوع للأصلي */
    public function messages()
    {
        if (!is_admin()) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
        $key = (string) $this->input->post('key');
        if ($key !== '') {
            try {
                dse_wa_validate($key, 'x'); // الرسالة نفسها معروفة
                if ($this->input->post('reset')) {
                    update_option('dse_wa_tpl_' . $key, '');
                    set_alert('success', 'رجعت للنص الأصلي: ' . dse_wa_labels()[$key]);
                } else {
                    $body = trim(str_replace("\r\n", "\n", (string) $this->input->post('body', false)));
                    dse_wa_validate($key, $body);
                    update_option('dse_wa_tpl_' . $key, $body === dse_wa_defaults()[$key] ? '' : $body);
                    set_alert('success', 'اتحفظت: ' . dse_wa_labels()[$key] . ' — الرسايل الجاية هتطلع بالنص الجديد');
                }
            } catch (Exception $e) {
                set_alert('danger', $e->getMessage());
            }
            redirect(admin_url('dse_studio/messages#m-' . $key));
        }
        $list = [];
        foreach (dse_wa_defaults() as $k => $def) {
            $list[$k] = [
                'label' => dse_wa_labels()[$k] ?? $k, 'auto' => !isset(dse_manual_keys()[$k]), 'body' => dse_wa_template($k), 'default' => $def,
                'edited' => trim((string) get_option('dse_wa_tpl_' . $k)) !== '', 'vars' => dse_wa_vars($k), 'preview' => dse_wa_text($k, dse_wa_sample($k)),
            ];
        }
        $this->load->view('messages', ['title' => _l('dse_menu_messages'), 'list' => $list]);
    }

    public function test_wa()
    {
        if (!is_admin()) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
        try {
            $to = dse_normalize_phone($this->input->post('to'));
            if (!$to) {
                throw new Exception('اكتب رقم مصري صح: 01xxxxxxxxx');
            }
            if (!$this->dse_evolution->configured()) {
                throw new Exception('حط الـ URL والـ API key واسم الـ instance الأول واحفظ');
            }
            $this->dse_evolution->send_text($to, 'رسالة تجربة من Perfex ✅');
            set_alert('success', 'الرسالة اتبعتت لـ ' . $to . ' — شوف الواتساب');
        } catch (Exception $e) {
            set_alert('danger', $e->getMessage());
        }
        redirect(admin_url('dse_studio/settings'));
    }

    public function studio($action, $id = null)
    {
        if (!is_admin()) {
            access_denied(DSE_STUDIO_MODULE_NAME);
        }
        $m = $this->dse_studio_model;
        $this->act('view', function () use ($m, $action, $id) {
            if ($action === 'add') {
                $m->add_studio($this->post('name'));
                return 'الاستوديو اتضاف';
            }
            $m->toggle_studio($id);
        }, admin_url('dse_studio/settings'));
    }
}
