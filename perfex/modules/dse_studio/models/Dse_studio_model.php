<?php

defined('BASEPATH') or exit('No direct script access allowed');

require_once __DIR__ . '/../helpers/dse_studio_setup.php'; // dse_studio_add_missing_columns()

/**
 * كل قواعد الشغل هنا: الرصيد، الحجز، الخصم، الرسايل، التنبيهات.
 * الكنترولر بينادي الدوال دي بس — ومفيش حسابات في الـ views.
 * الأخطاء بترجع Exception برسالة عربي جاهزة تتعرض للموظف زي ما هي.
 */
class Dse_studio_model extends App_Model
{
    /** @var int|null وقت ثابت للاختبارات */
    public $fixed_time = null;

    /** @var Dse_evolution|null */
    public $evo = null;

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

    private function tbl($name)
    {
        return db_prefix() . $name;
    }

    private function rows($sql, $binds = [])
    {
        return $this->db->query($sql, $binds)->result_array();
    }

    private function row($sql, $binds = [])
    {
        $r = $this->db->query($sql, $binds)->row_array();
        return $r ?: null;
    }

    private function opt($k, $default = null)
    {
        $v = get_option($k);
        return ($v === '' || $v === null || $v === false) ? $default : $v;
    }

    private function staff_id()
    {
        return function_exists('get_staff_user_id') ? (get_staff_user_id() ?: null) : null;
    }

    // =================================================================
    // العملاء
    // =================================================================
    /**
     * اسم العميل: الشركة، ولو فاضية اسم جهة الاتصال الأساسية، ولو مفيش الرقم
     * (عملاء الأفراد في Perfex اسمهم بيبقى في جهة الاتصال مش في company)
     */
    public function name_sql($a = 'c')
    {
        // لو الاسم متكتب كامل في الخانتين ("د/ميشيل كرم" + "د/ميشيل كرم") ميتكررش
        $full = "CASE WHEN TRIM(COALESCE(ct.lastname, '')) = '' OR INSTR(ct.firstname, TRIM(ct.lastname)) > 0 THEN ct.firstname"
            . " WHEN INSTR(ct.lastname, TRIM(ct.firstname)) > 0 THEN ct.lastname ELSE CONCAT(ct.firstname, ' ', ct.lastname) END";
        return "COALESCE(NULLIF(TRIM($a.company), ''), (SELECT NULLIF(TRIM($full), '') FROM " . $this->tbl('contacts')
            . " ct WHERE ct.userid = $a.userid ORDER BY ct.is_primary DESC, ct.id LIMIT 1), NULLIF(TRIM($a.phonenumber), ''), CONCAT('عميل #', $a.userid))";
    }

    /** للقايمة: كل العملاء الشغالين بأسمائهم */
    public function clients_list()
    {
        return $this->rows('SELECT c.userid, ' . $this->name_sql('c') . ' AS company FROM ' . $this->tbl('clients') . ' c WHERE c.active = 1 ORDER BY company');
    }

    public function client($clientid)
    {
        $c = $this->row('SELECT c.userid, ' . $this->name_sql('c') . ' AS company, c.phonenumber FROM ' . $this->tbl('clients') . ' c WHERE c.userid = ?', [(int) $clientid]);
        if (!$c) {
            throw new Exception('العميل مش موجود');
        }
        $x = $this->row('SELECT * FROM ' . $this->tbl('dse_clients') . ' WHERE clientid = ?', [(int) $clientid]) ?: [];
        $c['code']          = dse_client_code($c['userid']);
        $c['wa_phone']      = $x['wa_phone'] ?? null ?: dse_normalize_phone($c['phonenumber']);
        $c['wa_group_jid']  = $x['wa_group_jid'] ?? null;
        $c['wa_group_link'] = $x['wa_group_link'] ?? null;
        $c['wa_link_error'] = $x['wa_link_error'] ?? null;
        $c['specialty']       = $x['specialty'] ?? null;
        $c['specialty_other'] = $x['specialty_other'] ?? null;
        $c['specialty_label'] = dse_specialty_label($c['specialty'], $c['specialty_other']);
        return $c;
    }

    public function save_client_wa($clientid, array $data)
    {
        $exists = $this->row('SELECT clientid FROM ' . $this->tbl('dse_clients') . ' WHERE clientid = ?', [(int) $clientid]);
        $data['updated_at'] = $this->now();
        if ($exists) {
            $this->db->update($this->tbl('dse_clients'), $data, ['clientid' => (int) $clientid]);
        } else {
            $this->db->insert($this->tbl('dse_clients'), array_merge(['clientid' => (int) $clientid], $data));
        }
    }

    /** تخصص العميل: من القايمة، أو "أخرى" + التخصص مكتوب */
    public function set_specialty($clientid, $key, $other = null)
    {
        $this->ensure_renewal_columns();
        $this->client($clientid);
        $key   = trim((string) $key);
        $other = mb_substr(trim((string) $other), 0, 80);
        if ($key !== '' && !isset(dse_specialties()[$key])) {
            throw new Exception('اختار التخصص من القايمة');
        }
        if ($key === 'other' && $other === '') {
            throw new Exception('اكتب التخصص (اخترت "أخرى")');
        }
        $this->save_client_wa($clientid, ['specialty' => $key ?: null, 'specialty_other' => $key === 'other' ? $other : null]);
    }

    public function set_wa_phone($clientid, $phone)
    {
        $p = dse_normalize_phone($phone);
        if (!$p) {
            throw new Exception('رقم الواتساب لازم يبقى مصري: 01xxxxxxxxx أو 201xxxxxxxxx');
        }
        $this->save_client_wa($clientid, ['wa_phone' => $p]);
    }

    // =================================================================
    // الباقات والرصيد
    // =================================================================
    /**
     * @param array $items ['reel' => 10, 'design' => 8]
     */
    public function create_package($clientid, $name, $price, $start_date, $validity_days, array $items, $invoice_id = null, $notes = null, $historic = false, array $services = [])
    {
        $this->client($clientid);
        $items = array_filter(array_map('floatval', $items), function ($q) { return $q > 0; });
        $items = array_intersect_key($items, dse_types());
        $services = array_values(array_filter($services, function ($sv) {
            return isset(dse_services()[$sv['service'] ?? '']) && ((float) ($sv['amount'] ?? 0) > 0 || (float) ($sv['ad_budget'] ?? 0) > 0 || trim((string) ($sv['title'] ?? '')) !== '');
        }));
        if (!$items && !$services && !$historic) {
            throw new Exception('ضيف خدمة واحدة على الأقل في الباقة (ريلز / تصميمات / إعلانات / ويب سايت …)');
        }
        if ($services && ($price === '' || $price === null || (float) $price <= 0)) {
            $price = array_sum(array_map(function ($sv) { return (float) ($sv['amount'] ?? 0) + (float) ($sv['ad_budget'] ?? 0); }, $services));
        }
        $validity_days = (int) $validity_days;
        if ($validity_days < 1) {
            throw new Exception('مدة الباقة لازم تبقى يوم واحد على الأقل');
        }
        $start = $start_date ?: $this->today();
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) {
            throw new Exception('تاريخ البداية غلط');
        }
        $end = date('Y-m-d', strtotime($start . ' +' . ($validity_days - 1) . ' days'));
        if ($historic) {
            $this->ensure_renewal_columns();
        }
        if ($historic && $end >= $this->today()) {
            throw new Exception('الباقة القديمة لازم تكون خلصت قبل النهارده — لو لسه شغالة اعملها عادي وسجّل الدفعة عليها');
        }

        $this->db->insert($this->tbl('dse_packages'), [
            'clientid'   => (int) $clientid,
            'name'       => trim($name) ?: 'باقة',
            'price'      => (float) $price,
            'start_date' => $start,
            'end_date'   => $end,
            'status'     => 'pending',
            'notes'      => $notes,
            'created_by' => $this->staff_id(),
            'created_at' => $this->now(),
        ]);
        $id = (int) $this->db->insert_id();
        foreach ($items as $type => $qty) {
            $this->db->insert($this->tbl('dse_package_items'), ['package_id' => $id, 'type' => $type, 'qty' => $qty]);
        }
        foreach ($services as $sv) {
            $this->add_package_service($id, $sv, false);
        }
        if ($historic) { // اتدفعت واتصرفت قبل السيستم ← خلصت ومفيهاش رصيد (علشان متتفتحش تاني بفترة السماح)
            $this->db->update($this->tbl('dse_packages'), ['status' => 'expired', 'historic' => 1, 'activated_at' => $start . ' 00:00:00'], ['id' => $id]);
            foreach ($items as $type => $qty) {
                $this->db->insert($this->tbl('dse_usage'), ['package_id' => $id, 'type' => $type, 'qty' => $qty, 'reason' => 'manual',
                    'note' => 'باقة قديمة قبل السيستم', 'staff_id' => $this->staff_id(), 'created_at' => $this->now()]);
            }
            return $id;
        }
        if ($invoice_id) {
            $this->link_invoice($id, $invoice_id, 'الفاتورة الأولى');
        }
        $this->sync_package_status($id);
        // اشتراك جديد / تجديد ← مادونا تعمل خطة الشهر (3 أيام شغل)
        try {
            $this->request_plan($clientid, max(date('Y-m', strtotime($start)), date('Y-m', $this->t())), $this->add_workdays($this->today(), (int) $this->opt('dse_plan_days', 3)), 'new');
        } catch (Exception $e) {
            log_message('error', 'dse_studio plan request: ' . $e->getMessage());
        }
        return $id;
    }

    public function package($id)
    {
        $p = $this->row('SELECT * FROM ' . $this->tbl('dse_packages') . ' WHERE id = ?', [(int) $id]);
        if (!$p) {
            throw new Exception('الباقة مش موجودة');
        }
        return $p;
    }

    public function client_packages($clientid)
    {
        return $this->rows('SELECT * FROM ' . $this->tbl('dse_packages') . ' WHERE clientid = ? ORDER BY start_date DESC, id DESC', [(int) $clientid]);
    }

    /** الباقة الشغالة النهارده (لو فيه أكتر من واحدة: اللي بتخلص الأول) */
    public function active_package($clientid)
    {
        $this->sync_client_packages($clientid);
        // شغالة = active ولسه جوه مدتها أو فترة السماح (sync بيقفل اللي خلصت) — القديمة الأول علشان رصيدها يخلص الأول
        return $this->row(
            'SELECT * FROM ' . $this->tbl('dse_packages') . " WHERE clientid = ? AND status = 'active' AND start_date <= ? ORDER BY end_date, id LIMIT 1",
            [(int) $clientid, $this->today()]
        );
    }

    /**
     * الباقة اللي الحجز/النشر يتخصم منها: أول باقة شغالة (الأقدم) فيها رصيد مكفي من النوع ده وبتغطي اليوم ده.
     * لو مفيش: Exception بتقول كل باقة فاضل فيها كام — بدل "الرصيد مش مكفي" من باقة واحدة والعميل عنده باقة تانية.
     */
    public function package_for($clientid, $type, $qty, $date = null, $booking = false)
    {
        $this->sync_client_packages($clientid);
        $date = $date ?: $this->today();
        $cands = $this->rows('SELECT * FROM ' . $this->tbl('dse_packages') . " WHERE clientid = ? AND status = 'active' AND start_date <= ? ORDER BY end_date, id", [(int) $clientid, max($date, $this->today())]);
        if (!$cands) {
            throw new Exception('العميل مفيش عنده باقة شغالة — الباقة بتتفعل بعد ما الفاتورة تتدفع'
                . ($this->row('SELECT id FROM ' . $this->tbl('dse_packages') . " WHERE clientid = ? AND status = 'pending' LIMIT 1", [(int) $clientid]) ? '، أو فعّلها "على وعد دفع" من تاب الباقات لو هيدفع كمان كام يوم' : ''));
        }
        $why = [];
        $one = count($cands) === 1; // باقة واحدة ← نفس الرسايل القديمة الواضحة
        foreach ($cands as $pk) {
            if ($booking && $this->promise_state($pk) === 'broken') { // وعد الدفع فات ← مفيش حجز جديد عليها
                $msg = 'العميل كان واعد يدفع ' . dse_money(max(0, (float) $pk['promise_target'] - $this->package_paid_amount($pk))) . ' يوم ' . dse_day($pk['promise_date']) . ' ومدفعش — مفيش حجز جديد على "' . $pk['name'] . '" لحد ما يدفع (أو الأدمن يمدّ الوعد)';
                if ($one) {
                    throw new Exception($msg);
                }
                $why[] = $pk['name'] . ': وعد الدفع فات ميعاده';
                continue;
            }
            $eend = $this->effective_end($pk);
            $bal  = $this->balance($pk['id']);
            if ($date > $eend) {
                if ($one) {
                    throw new Exception('الباقة بتخلص ' . dse_day($eend) . ($eend > $pk['end_date'] ? ' (بفترة السماح)' : '') . ' — الميعاد بعدها');
                }
                $why[] = $pk['name'] . ': بتخلص ' . dse_day($eend) . ($eend > $pk['end_date'] ? ' (بالسماح)' : '') . ' والميعاد بعدها';
                continue;
            }
            if (!isset($bal[$type])) {
                if ($one) {
                    throw new Exception('الباقة مفيهاش ' . dse_type_name($type));
                }
                $why[] = $pk['name'] . ': مفيهاش ' . dse_type_name($type);
                continue;
            }
            if ((float) $qty <= $bal[$type]['remaining']) {
                return $pk;
            }
            if ($one) {
                throw new Exception('الرصيد مش مكفي: فاضل ' . dse_num($bal[$type]['remaining']) . ' ' . dse_unit($type) . ' (بعد الحجوزات التانية)');
            }
            $why[] = $pk['name'] . ' (' . dse_day($pk['start_date']) . '→' . dse_day($pk['end_date']) . '): فاضل ' . dse_num($bal[$type]['remaining']) . ' ' . dse_unit($type) . ($bal[$type]['reserved'] > 0 ? ' ومحجوز ' . dse_num($bal[$type]['reserved']) : '');
        }
        throw new Exception('مفيش باقة فيها ' . dse_num($qty) . ' ' . dse_unit($type) . ' — ' . implode(' · ', $why));
    }

    /** أيام السماح بعد نهاية الباقة لو فيها رصيد (ريلز / تصميمات لسه ماتعملتش) */
    /** أيام السماح: الخاصة بالباقة لو اتمدّت، وإلا الإعداد العام */
    public function grace_days(array $p = null)
    {
        if ($p && isset($p['grace_days']) && $p['grace_days'] !== null && $p['grace_days'] !== '') {
            return max(0, (int) $p['grace_days']);
        }
        return max(0, (int) $this->opt('dse_grace_days', 15));
    }

    /** آخر يوم في فترة السماح (لو فيها رصيد) */
    public function grace_end(array $p)
    {
        return date('Y-m-d', strtotime($p['end_date'] . ' +' . $this->grace_days($p) . ' days'));
    }

    /** آخر يوم الباقة تفضل شغالة فيه: تاريخ النهاية، أو + فترة السماح لو لسه فيها رصيد */
    public function effective_end(array $p)
    {
        $left = array_sum(array_map(function ($b) { return $b['total'] - $b['used']; }, $this->balance($p['id'])));
        return $left > 0.001 && $this->grace_days($p) ? $this->grace_end($p) : $p['end_date'];
    }

    /**
     * مدّ فترة السماح لباقة واحدة (عميل محتاج وقت أكتر يخلص رصيده) — بيرجّعها شغالة لو كانت اتقفلت.
     * المدّ بيبدأ من آخر يوم سماح لو لسه مجاش، أو من النهارده لو عدّى. مفيش رسايل واتساب للعميل.
     * الباقة القديمة (قبل السيستم) رصيدها صفر ← $left = [type => فاضل كام] بيرجّع الرصيد ده الأول.
     */
    public function extend_grace($package_id, $days, $note = null, array $left = [])
    {
        $this->ensure_renewal_columns();
        $p    = $this->package($package_id);
        $days = (int) $days;
        if ($days < 1 || $days > 180) {
            throw new Exception('اختار المدة (أسبوع لـ 4 أسابيع)');
        }
        if ($p['status'] === 'cancelled' || $p['status'] === 'pending') {
            throw new Exception('فترة السماح بتتمد على باقة اتفعلت بس');
        }
        $restored = [];
        if (!empty($p['historic'])) {
            $left = array_intersect_key(array_filter(array_map('floatval', $left), function ($q) { return $q > 0; }), dse_types());
            foreach ($left as $type => $q) {
                $item = $this->row('SELECT id, qty FROM ' . $this->tbl('dse_package_items') . ' WHERE package_id = ? AND type = ?', [$p['id'], $type]);
                if (!$item) {
                    $this->db->insert($this->tbl('dse_package_items'), ['package_id' => $p['id'], 'type' => $type, 'qty' => $q]);
                    $restored[] = dse_num($q) . ' ' . dse_unit($type);
                    continue;
                }
                if ($q > (float) $item['qty']) {
                    $this->db->update($this->tbl('dse_package_items'), ['qty' => $q], ['id' => (int) $item['id']]);
                    $item['qty'] = $q;
                }
                // الاستهلاك الوهمي بتاع "باقة قديمة" بيقل بالرصيد اللي لسه فاضل
                $this->db->query('DELETE FROM ' . $this->tbl('dse_usage') . " WHERE package_id = ? AND type = ? AND reason = 'manual' AND note = ?", [$p['id'], $type, 'باقة قديمة قبل السيستم']);
                $used = (float) ($this->row('SELECT SUM(qty) s FROM ' . $this->tbl('dse_usage') . ' WHERE package_id = ? AND type = ?', [$p['id'], $type])['s'] ?? 0);
                $fake = (float) $item['qty'] - $q - $used;
                if ($fake > 0.001) {
                    $this->db->insert($this->tbl('dse_usage'), ['package_id' => $p['id'], 'type' => $type, 'qty' => $fake, 'reason' => 'manual',
                        'note' => 'باقة قديمة قبل السيستم', 'staff_id' => $this->staff_id(), 'created_at' => $this->now()]);
                }
                $restored[] = dse_num($q) . ' ' . dse_unit($type);
            }
        }
        $rem = array_sum(array_map(function ($b) { return $b['total'] - $b['used']; }, $this->balance($p['id'])));
        if ($rem <= 0.001) {
            throw new Exception(!empty($p['historic']) ? 'اكتب العميل فاضله كام ريل أو تصميم علشان المدّ يبقى ليه لازمة' : 'الباقة مفيهاش رصيد — مفيش حاجة تتمد ليها');
        }
        $before = $this->grace_end($p);
        $after  = date('Y-m-d', strtotime(max($before, $this->today()) . ' +' . $days . ' days'));
        $grace  = (int) round((strtotime($after) - strtotime($p['end_date'])) / 86400);
        $this->db->update($this->tbl('dse_packages'), ['grace_days' => $grace] + (empty($p['activated_at']) ? ['activated_at' => $p['start_date'] . ' 00:00:00'] : []), ['id' => $p['id']]);
        $this->db->insert($this->tbl('dse_package_events'), [
            'package_id' => $p['id'], 'event' => 'grace', 'old_price' => $p['price'], 'new_price' => $p['price'],
            'old_end_date' => $before, 'new_end_date' => $after,
            'note' => trim((string) $note . ($restored ? ' · الرصيد الباقي: ' . implode(' · ', $restored) : ''), ' ·') ?: ('مدّ فترة السماح ' . $days . ' يوم'),
            'staff_id' => $this->staff_id(), 'created_at' => $this->now(),
        ]);
        $this->sync_package_status($p['id']);
        return $after;
    }

    /**
     * الرصيد لكل نوع: الإجمالي − المستخدم − المحجوز
     * @return array type => [total, used, reserved, remaining]
     */
    public function balance($package_id)
    {
        $out = [];
        foreach ($this->rows('SELECT type, qty FROM ' . $this->tbl('dse_package_items') . ' WHERE package_id = ? ORDER BY id', [(int) $package_id]) as $i) {
            $out[$i['type']] = ['total' => (float) $i['qty'], 'used' => 0.0, 'reserved' => 0.0, 'remaining' => 0.0];
        }
        foreach ($this->rows('SELECT type, SUM(qty) AS q FROM ' . $this->tbl('dse_usage') . ' WHERE package_id = ? GROUP BY type', [(int) $package_id]) as $u) {
            if (isset($out[$u['type']])) {
                $out[$u['type']]['used'] = (float) $u['q'];
            }
        }
        foreach ($this->rows('SELECT type, SUM(qty) AS q FROM ' . $this->tbl('dse_sessions') . " WHERE package_id = ? AND status = 'booked' GROUP BY type", [(int) $package_id]) as $s) {
            if (isset($out[$s['type']])) {
                $out[$s['type']]['reserved'] = (float) $s['q'];
            }
        }
        foreach ($out as $k => $b) {
            $out[$k]['remaining'] = max(0, $b['total'] - $b['used'] - $b['reserved']);
        }
        return $out;
    }

    public function balance_text($package_id, $only_remaining = true)
    {
        $parts = [];
        foreach ($this->balance($package_id) as $type => $b) {
            if (!$only_remaining || $b['remaining'] > 0) {
                $parts[] = dse_num($b['remaining']) . ' ' . dse_unit($type);
            }
        }
        return implode(' · ', $parts);
    }

    /**
     * المدفوع من فاتورة واحدة (من مدفوعات Perfex)
     * حالات الفاتورة: 1 مش مدفوعة · 2 مدفوعة · 3 جزئي · 4 متأخرة · 5 ملغية · 6 درافت
     */
    public function invoice_paid_amount($invoice_id)
    {
        $inv = $this->row('SELECT total, status FROM ' . $this->tbl('invoices') . ' WHERE id = ?', [(int) $invoice_id]);
        if (!$inv || (int) $inv['status'] === 5) {
            return 0.0;
        }
        if ((int) $inv['status'] === 2) {
            return (float) $inv['total'];
        }
        $paid = $this->row('SELECT SUM(amount) AS s FROM ' . $this->tbl('invoicepaymentrecords') . ' WHERE invoiceid = ?', [(int) $invoice_id]);
        return min((float) $inv['total'], (float) ($paid['s'] ?? 0));
    }

    /** فواتير الباقة (الأولى + الأقساط + فرق الترقية) ومدفوع من كل واحدة كام */
    public function package_invoices($package_id)
    {
        $rows = $this->rows('SELECT pi.invoice_id, pi.note, i.prefix, i.number, i.total, i.status, i.date FROM ' . $this->tbl('dse_package_invoices') . ' pi
             JOIN ' . $this->tbl('invoices') . ' i ON i.id = pi.invoice_id WHERE pi.package_id = ? ORDER BY pi.id', [(int) $package_id]);
        foreach ($rows as &$r) {
            $r['paid'] = $this->invoice_paid_amount($r['invoice_id']);
        }
        return $rows;
    }

    /** الباقة مدفوع منها كام جنيه (مجموع كل فواتيرها) */
    public function package_paid_amount(array $p)
    {
        $sum = 0.0;
        foreach ($this->rows('SELECT invoice_id FROM ' . $this->tbl('dse_package_invoices') . ' WHERE package_id = ?', [(int) $p['id']]) as $r) {
            $sum += $this->invoice_paid_amount($r['invoice_id']);
        }
        return $sum;
    }

    /**
     * نسبة اللي اتدفع من سعر الباقة (0 → 1).
     * الباقة اللي اتفعلت يدوي ومن غير فواتير = متدفعة كلها.
     */
    public function package_paid_ratio(array $p)
    {
        $has = $this->row('SELECT id FROM ' . $this->tbl('dse_package_invoices') . ' WHERE package_id = ? LIMIT 1', [(int) $p['id']]);
        if (!$has) {
            return $p['status'] === 'pending' || !empty($p['promise_date']) ? 0.0 : 1.0; // على وعد دفع = لسه مدفعش
        }
        if ((float) $p['price'] <= 0) {
            return 1.0;
        }
        return min(1.0, $this->package_paid_amount($p) / (float) $p['price']);
    }

    /** بيفعّل الباقة لما المدفوع يوصل لنسبة التفعيل (50% افتراضي)، وبيقفلها لما مدتها تخلص */
    public function sync_package_status($package_id)
    {
        $p = $this->package($package_id);
        if ($p['status'] === 'pending'
            && $this->package_paid_ratio($p) * 100 >= (float) $this->opt('dse_activation_paid_pct', 50) - 0.001
            && $this->row('SELECT id FROM ' . $this->tbl('dse_package_invoices') . ' WHERE package_id = ? LIMIT 1', [(int) $p['id']])) {
            $this->db->update($this->tbl('dse_packages'), ['status' => 'active', 'activated_at' => $this->now()], ['id' => $p['id']]);
            $p['status'] = 'active';
        }
        if (!empty($p['promise_date']) && $this->promise_state($p) === 'kept') { // دفع اللي وعد بيه ← الوعد يتقفل
            // قسط الوعد اتغطى بالدفعة؛ لو الباقة لسه عليها باقي غيره، الحسبة كانت هتفضل شايفاه متدفعش ← نشيله (الدفعة نفسها متسجلة)
            foreach ($p['promise_inst_id'] ? $this->package_installments($p['id']) : [] as $x) {
                if ((int) $x['id'] === (int) $p['promise_inst_id'] && $x['state'] !== 'paid') {
                    $this->db->query('DELETE FROM ' . $this->tbl('dse_package_installments') . ' WHERE id = ?', [(int) $x['id']]);
                }
            }
            $this->db->update($this->tbl('dse_packages'), ['promise_date' => null, 'promise_target' => null, 'promise_note' => null, 'promise_inst_id' => null], ['id' => $p['id']]);
            $this->db->insert($this->tbl('dse_package_events'), ['package_id' => $p['id'], 'event' => 'promise_kept', 'note' => 'دفع اللي كان واعد بيه (' . dse_day($p['promise_date']) . ')',
                'staff_id' => $this->staff_id(), 'created_at' => $this->now()]);
            $p['promise_date'] = null;
        }
        if ($p['status'] === 'active' && $p['end_date'] < $this->today() && $this->effective_end($p) < $this->today()) {
            $this->db->update($this->tbl('dse_packages'), ['status' => 'expired'], ['id' => $p['id']]);
            $p['status'] = 'expired';
        }
        // اتقفلت قبل فترة السماح (نسخة قديمة) ولسه فيها رصيد ← ترجع شغالة لحد آخر يوم سماح
        if ($p['status'] === 'expired' && !empty($p['activated_at']) && $this->effective_end($p) >= $this->today()) {
            $this->db->update($this->tbl('dse_packages'), ['status' => 'active'], ['id' => $p['id']]);
            $p['status'] = 'active';
        }
        return $p['status'];
    }

    public function sync_client_packages($clientid)
    {
        foreach ($this->rows('SELECT id FROM ' . $this->tbl('dse_packages') . " WHERE clientid = ? AND (status IN ('pending','active') OR (status = 'expired' AND end_date >= ?))", [(int) $clientid, date('Y-m-d', strtotime($this->today() . ' -' . ($this->grace_days() + 180) . ' days'))]) as $p) {
            $this->sync_package_status($p['id']);
        }
    }

    /** يربط فاتورة (قسط / فرق ترقية) بالباقة — الفاتورة الواحدة لباقة واحدة بس */
    public function link_invoice($package_id, $invoice_id, $note = null)
    {
        $p   = $this->package($package_id);
        $inv = $this->row('SELECT id, clientid FROM ' . $this->tbl('invoices') . ' WHERE id = ?', [(int) $invoice_id]);
        if (!$inv || (int) $inv['clientid'] !== (int) $p['clientid']) {
            throw new Exception('الفاتورة دي مش بتاعة العميل ده');
        }
        $used = $this->row('SELECT package_id FROM ' . $this->tbl('dse_package_invoices') . ' WHERE invoice_id = ?', [(int) $invoice_id]);
        if ($used) {
            throw new Exception((int) $used['package_id'] === (int) $p['id'] ? 'الفاتورة دي متربطة بالباقة دي خلاص' : 'الفاتورة دي متربطة بباقة تانية');
        }
        $this->db->insert($this->tbl('dse_package_invoices'), [
            'package_id' => $p['id'], 'invoice_id' => (int) $invoice_id, 'note' => $note,
            'created_by' => $this->staff_id(), 'created_at' => $this->now(),
        ]);
        $st = $this->sync_package_status($p['id']);
        $this->check_payment_due($p['id']);
        return $st;
    }

    public function unlink_invoice($package_id, $invoice_id)
    {
        $this->db->query('DELETE FROM ' . $this->tbl('dse_package_invoices') . ' WHERE package_id = ? AND invoice_id = ?', [(int) $package_id, (int) $invoice_id]);
    }

    /**
     * ترقية / تعديل الباقة: العدد الجديد لكل خدمة + السعر الجديد (+ تمديد اختياري + فاتورة الفرق).
     * اللي اتصوّر واتنشر قبل كده بيفضل محسوب من نفس الباقة.
     * مينفعش تنزّل خدمة أقل من اللي اتستخدم + المحجوز.
     */
    public function upgrade_package($package_id, array $items, $new_price, $extend_days = 0, $invoice_id = null, $note = null)
    {
        $p = $this->package($package_id);
        if (!in_array($p['status'], ['pending', 'active'], true)) {
            throw new Exception('الباقة دي خلصت أو اتلغت — اعمل باقة جديدة');
        }
        $bal   = $this->balance($p['id']);
        $items = array_intersect_key(array_map('floatval', $items), dse_types());
        $new   = [];
        foreach (dse_types() as $type => $_) {
            $q = isset($items[$type]) ? max(0, $items[$type]) : ($bal[$type]['total'] ?? 0);
            if (isset($bal[$type]) && $q < $bal[$type]['used'] + $bal[$type]['reserved']) {
                throw new Exception(dse_type_name($type) . ': مينفعش أقل من ' . dse_num($bal[$type]['used'] + $bal[$type]['reserved']) . ' (اتستخدم ' . dse_num($bal[$type]['used']) . ' ومحجوز ' . dse_num($bal[$type]['reserved']) . ')');
            }
            if ($q > 0 || isset($bal[$type])) {
                $new[$type] = $q;
            }
        }
        if (!array_filter($new)) {
            throw new Exception('الباقة لازم يبقى فيها خدمة واحدة على الأقل');
        }
        $new_price = (float) $new_price;
        if ($new_price < 0) {
            throw new Exception('السعر غلط');
        }
        $old_items = array_map(function ($b) { return $b['total']; }, $bal);
        $old_value = array_sum($old_items);
        $new_value = array_sum($new);
        $event     = $new_value > $old_value || $new_price > (float) $p['price'] ? 'upgrade' : ($new_value < $old_value ? 'downgrade' : 'edit');
        $new_end   = (int) $extend_days > 0 ? date('Y-m-d', strtotime($p['end_date'] . ' +' . (int) $extend_days . ' days')) : $p['end_date'];

        foreach ($new as $type => $q) {
            if (isset($bal[$type])) {
                $this->db->update($this->tbl('dse_package_items'), ['qty' => $q], ['package_id' => $p['id'], 'type' => $type]);
            } elseif ($q > 0) {
                $this->db->insert($this->tbl('dse_package_items'), ['package_id' => $p['id'], 'type' => $type, 'qty' => $q]);
            }
        }
        $this->db->update($this->tbl('dse_packages'), ['price' => $new_price, 'end_date' => $new_end], ['id' => $p['id']]);
        $this->db->insert($this->tbl('dse_package_events'), [
            'package_id' => $p['id'], 'event' => $event,
            'old_price' => (float) $p['price'], 'new_price' => $new_price,
            'old_items' => json_encode($old_items), 'new_items' => json_encode($new),
            'old_end_date' => $p['end_date'], 'new_end_date' => $new_end,
            'note' => $note, 'staff_id' => $this->staff_id(), 'created_at' => $this->now(),
        ]);
        if ($invoice_id) {
            $this->link_invoice($p['id'], $invoice_id, $event === 'upgrade' ? 'فرق الترقية' : 'تعديل الباقة');
        }
        $this->sync_package_status($p['id']);
        $this->check_payment_due($p['id']);
        return $event;
    }

    public function package_events($package_id)
    {
        return $this->rows('SELECT * FROM ' . $this->tbl('dse_package_events') . ' WHERE package_id = ? ORDER BY id', [(int) $package_id]);
    }

    /** تفعيل يدوي (أدمن) — مثلًا لو الدفع كاش ومفيش فاتورة */
    public function activate_package($package_id)
    {
        $p = $this->package($package_id);
        if ($p['status'] !== 'pending') {
            throw new Exception('الباقة دي مش مستنية تفعيل');
        }
        $this->db->update($this->tbl('dse_packages'), ['status' => 'active', 'activated_at' => $this->now()], ['id' => $p['id']]);
        return $this->sync_package_status($p['id']);
    }

    /**
     * فعّل على وعد دفع: العميل هيدفع يوم كذا، بس نقدر نحجزله ونصوّر من دلوقتي.
     * بيتعمل قسط بالمبلغ في ميعاد الوعد (تذكير "ميعاد قسط" بيوصل لوحده)، ولو الميعاد عدّى ومدفعش ← مفيش حجز جديد على الباقة لحد ما يدفع.
     * على باقة شغالة فيها وعد: نفس الحركة = مدّ الوعد (أدمن بس — الكنترولر بيتأكد).
     */
    public function activate_on_promise($package_id, $pay_date, $amount, $note = null)
    {
        $this->ensure_renewal_columns();
        $p = $this->package($package_id);
        $extend = $p['status'] === 'active' && !empty($p['promise_date']);
        if (!$extend && $p['status'] !== 'pending') {
            throw new Exception($p['status'] === 'active' ? 'الباقة شغالة خلاص — مش محتاجة وعد' : 'الباقة دي خلصت أو اتلغت');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $pay_date) || strtotime($pay_date) === false) {
            throw new Exception('اختار هيدفع يوم كام');
        }
        if ($pay_date < $this->today()) {
            throw new Exception('ميعاد الدفع لازم يبقى النهارده أو بعد كده');
        }
        $max = max(1, (int) $this->opt('dse_promise_max_days', 14));
        if ($pay_date > date('Y-m-d', strtotime($this->today() . ' +' . $max . ' days'))) {
            throw new Exception('أقصى وعد ' . $max . ' يوم — لو أبعد من كده قسّط الباقة');
        }
        $paid   = $this->package_paid_amount($p);
        $left   = round((float) $p['price'] - $paid, 2);
        $amount = $extend && ($amount === null || $amount === '') ? round((float) $p['promise_target'] - $paid, 2) : round((float) $amount, 2);
        if ($amount <= 0) {
            throw new Exception('اكتب المبلغ اللي هيدفعه');
        }
        if ($amount > $left + 0.5) {
            throw new Exception('المبلغ أكبر من الباقي على الباقة (' . dse_money(max(0, $left)) . ')');
        }
        $note = trim((string) $note);
        if (!$extend) {
            foreach ($this->rows('SELECT * FROM ' . $this->tbl('dse_packages') . " WHERE clientid = ? AND status = 'active' AND promise_date IS NOT NULL AND id <> ?", [(int) $p['clientid'], (int) $p['id']]) as $o) {
                if ($this->promise_state($o) === 'broken') {
                    throw new Exception('العميل عنده وعد دفع فات ميعاده على "' . $o['name'] . '" (' . dse_day($o['promise_date']) . ') — لازم يدفع الأول');
                }
            }
        }
        if ($extend && $p['promise_inst_id']) {
            $this->db->update($this->tbl('dse_package_installments'), ['due_date' => $pay_date, 'amount' => $amount], ['id' => (int) $p['promise_inst_id']]);
            $inst = (int) $p['promise_inst_id'];
        } else {
            $inst = $this->add_installment($p['id'], $pay_date, $amount, 'وعد دفع' . ($note !== '' ? ': ' . $note : ''));
        }
        $upd = ['promise_date' => $pay_date, 'promise_target' => round($paid + $amount, 2), 'promise_note' => $note !== '' ? mb_substr($note, 0, 255) : null, 'promise_inst_id' => $inst];
        if (!$extend) {
            $upd += ['status' => 'active', 'activated_at' => $this->now()];
        }
        $this->db->update($this->tbl('dse_packages'), $upd, ['id' => $p['id']]);
        $this->db->insert($this->tbl('dse_package_events'), [
            'package_id' => $p['id'], 'event' => $extend ? 'promise_extend' : 'promise',
            'note' => ($extend ? 'الوعد اتمدّ من ' . dse_day($p['promise_date']) . ' لـ ' : 'اتفعلت على وعد دفع ') . dse_money($amount) . ' يوم ' . dse_day($pay_date) . ($note !== '' ? ' — ' . $note : ''),
            'staff_id' => $this->staff_id(), 'created_at' => $this->now(),
        ]);
        return $extend ? 'الوعد اتمدّ لـ ' . dse_day($pay_date) : '🤝 الباقة اتفعلت على وعد دفع ' . dse_money($amount) . ' يوم ' . dse_day($pay_date) . ' — تقدر تحجز دلوقتي';
    }

    /** وعد الدفع: null (مفيش) · waiting (لسه ميعاده) · kept (دفع) · broken (الميعاد عدّى ومدفعش) */
    public function promise_state(array $p)
    {
        if (empty($p['promise_date'])) {
            return null;
        }
        if ($this->package_paid_amount($p) >= (float) $p['promise_target'] - 0.5) {
            return 'kept';
        }
        return $p['promise_date'] < $this->today() ? 'broken' : 'waiting';
    }

    /** الغي الباقة — $require_reason من الشاشة: لازم سبب (علشان نعرف ليه العملاء بيمشوا) */
    public function cancel_package($package_id, $reason = null, $note = null, $require_reason = false)
    {
        $p = $this->package($package_id);
        if ($require_reason && !isset(dse_churn_reasons()[(string) $reason])) {
            throw new Exception('اختار سبب الإلغاء — علشان نعرف ليه العملاء بيمشوا ونصلّحه');
        }
        if ((string) $reason === 'other' && trim((string) $note) === '') {
            throw new Exception('اكتب السبب في الملاحظة');
        }
        if ($this->row('SELECT id FROM ' . $this->tbl('dse_sessions') . " WHERE package_id = ? AND status = 'booked' LIMIT 1", [$p['id']])) {
            throw new Exception('فيه جلسات محجوزة على الباقة — الغيها الأول');
        }
        $this->db->update($this->tbl('dse_packages'), ['status' => 'cancelled'], ['id' => $p['id']]);
        // فواتير الباقة اللي اتعملت من الاستوديو ومفيش عليها ولا جنيه ← "ملغية" في Perfex (مش بتتمسح) علشان متفضلش في التحصيل
        foreach ($this->package_invoices($p['id']) as $i) {
            if ((int) $i['status'] !== 5 && (float) $i['paid'] < 0.01 && !$this->row('SELECT id FROM ' . $this->tbl('dse_package_invoices') . ' WHERE invoice_id = ? AND package_id <> ?', [(int) $i['invoice_id'], $p['id']])) {
                $this->db->update($this->tbl('invoices'), ['status' => 5], ['id' => (int) $i['invoice_id']]);
            }
        }
        if ($reason && $reason !== 'mistake' && isset(dse_churn_reasons()[$reason])) {
            $this->log_churn($p['clientid'], 'cancel', $reason, $note, $p['id'], (float) $p['price']);
        }
    }

    /** سجّل خسارة عميل (من الإلغاء أو "مش هيجدد") */
    private function log_churn($clientid, $kind, $reason, $note, $package_id = null, $value = 0.0)
    {
        $this->ensure_renewal_columns();
        $this->db->insert($this->tbl('dse_churn'), [
            'clientid' => (int) $clientid, 'package_id' => $package_id ? (int) $package_id : null, 'kind' => $kind, 'reason' => $reason,
            'note' => trim((string) $note) !== '' ? mb_substr(trim($note), 0, 255) : null, 'lost_value' => round((float) $value, 2),
            'staff_id' => $this->staff_id(), 'created_at' => $this->now(),
        ]);
        return (int) $this->db->insert_id();
    }

    /**
     * ليه العملاء بيمشوا: بالسبب (العدد · الفلوس اللي خسرناها · هنعمل إيه) + آخر الحالات.
     * $from/$to فاضيين = آخر 12 شهر
     */
    public function churn_report($from = null, $to = null)
    {
        $this->ensure_renewal_columns();
        $to   = $to ?: $this->today();
        $from = $from ?: date('Y-m-d', strtotime($to . ' -12 months'));
        $rows = $this->db->table_exists($this->tbl('dse_churn'))
            ? $this->rows('SELECT * FROM ' . $this->tbl('dse_churn') . ' WHERE created_at >= ? AND created_at <= ? ORDER BY created_at DESC', [$from . ' 00:00:00', $to . ' 23:59:59'])
            : [];
        $by = [];
        foreach ($rows as $r) {
            $k = $r['reason'];
            $by[$k] = $by[$k] ?? ['reason' => $k, 'label' => dse_churn_reasons()[$k][0] ?? $k, 'fix' => dse_churn_reasons()[$k][1] ?? '', 'count' => 0, 'value' => 0.0, 'clients' => []];
            $by[$k]['count']++;
            $by[$k]['value'] += (float) $r['lost_value'];
            $by[$k]['clients'][(int) $r['clientid']] = 1;
        }
        usort($by, function ($a, $b) { return [$b['count'], $b['value']] <=> [$a['count'], $a['value']]; });
        $total = count($rows);
        foreach ($by as &$x) {
            $x['share']   = $total ? (int) round(100 * $x['count'] / $total) : 0;
            $x['clients'] = count($x['clients']);
        }
        unset($x);
        $recent = array_map(function ($r) {
            return $r + ['company' => $this->client($r['clientid'])['company'], 'label' => dse_churn_reasons()[$r['reason']][0] ?? $r['reason'], 'staff' => $this->staff_name_safe($r['staff_id'])];
        }, array_slice($rows, 0, 30));
        return ['from' => $from, 'to' => $to, 'total' => $total, 'value' => array_sum(array_column($rows, 'lost_value')), 'by' => $by, 'recent' => $recent];
    }

    private function staff_name_safe($id)
    {
        if (!$id) {
            return '';
        }
        $s = $this->row('SELECT firstname, lastname FROM ' . $this->tbl('staff') . ' WHERE staffid = ?', [(int) $id]);
        return $s ? trim($s['firstname'] . ' ' . $s['lastname']) : '';
    }

    /** اتلغت بالغلط ← ترجع (مستنية الدفع لحد ما الفواتير تفعّلها تاني) */
    public function restore_package($package_id)
    {
        $p = $this->package($package_id);
        if ($p['status'] !== 'cancelled') {
            throw new Exception('الباقة دي مش ملغية');
        }
        $this->db->update($this->tbl('dse_packages'), ['status' => $p['activated_at'] ? 'active' : 'pending'], ['id' => $p['id']]);
        if ($this->db->table_exists($this->tbl('dse_churn'))) { // اتلغت بالغلط ← مش خسارة
            $this->db->query('DELETE FROM ' . $this->tbl('dse_churn') . " WHERE package_id = ? AND kind = 'cancel'", [$p['id']]);
        }
        return $this->sync_package_status($p['id']);
    }

    /** تعديل بيانات الباقة لو اتكتبت غلط: الاسم والتواريخ والملاحظات (العدد والسعر من "ترقية / تعديل") */
    public function edit_package($package_id, $name, $start_date, $end_date, $notes = null)
    {
        $p = $this->package($package_id);
        $name = trim((string) $name);
        if ($name === '') {
            throw new Exception('اكتب اسم الباقة');
        }
        foreach ([$start_date, $end_date] as $d) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d)) {
                throw new Exception('التاريخ غلط');
            }
        }
        if ($end_date < $start_date) {
            throw new Exception('تاريخ النهاية لازم يبقى بعد البداية');
        }
        $out = $this->row('SELECT start_at FROM ' . $this->tbl('dse_sessions') . " WHERE package_id = ? AND status <> 'cancelled' AND (start_at < ? OR start_at >= ?) ORDER BY start_at LIMIT 1",
            [$p['id'], $start_date . ' 00:00:00', date('Y-m-d', strtotime($end_date . ' +1 day')) . ' 00:00:00']);
        if ($out) {
            throw new Exception('فيه جلسة على الباقة يوم ' . dse_day($out['start_at']) . ' — خارج التواريخ الجديدة');
        }
        $this->db->update($this->tbl('dse_packages'), [
            'name' => $name, 'start_date' => $start_date, 'end_date' => $end_date, 'notes' => $notes,
        ], ['id' => $p['id']]);
        if ($p['status'] === 'expired' && $end_date >= $this->today()) {
            $this->db->update($this->tbl('dse_packages'), ['status' => 'active'], ['id' => $p['id']]);
        }
        $this->db->insert($this->tbl('dse_package_events'), [
            'package_id' => $p['id'], 'event' => 'edit', 'old_price' => $p['price'], 'new_price' => $p['price'],
            'old_end_date' => $p['end_date'], 'new_end_date' => $end_date,
            'note' => 'تعديل البيانات' . ($p['name'] !== $name ? ' (الاسم: ' . $p['name'] . ' ← ' . $name . ')' : '') . ($p['start_date'] !== $start_date ? ' (البداية: ' . $start_date . ')' : ''),
            'staff_id' => $this->staff_id(), 'created_at' => $this->now(),
        ]);
        return $this->sync_package_status($p['id']);
    }

    /**
     * تصحيح حر (أدمن): يعدّل أي حاجة في الباقة من غير قيود — الاسم والتواريخ والسعر والحالة وإجمالي كل خدمة
     * (حتى لو أقل من المستخدم) و"اتستخدم" نفسه (بيتظبط بسطر تعديل يدوي بالفرق). للغلطات ولما السيستم يهنج.
     * $data: name, start_date, end_date, price, status, grace_days, items[type]=total, used[type]=used, note (إجباري)
     */
    public function fix_package($package_id, array $data)
    {
        $p    = $this->package($package_id);
        $note = trim((string) ($data['note'] ?? ''));
        if ($note === '') {
            throw new Exception('اكتب سبب التصحيح — علشان نعرف بعدين إيه اللي اتغير وليه');
        }
        $upd = [];
        if (isset($data['name']) && trim((string) $data['name']) !== '') {
            $upd['name'] = trim((string) $data['name']);
        }
        foreach (['start_date', 'end_date'] as $k) {
            if (!empty($data[$k])) {
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $data[$k])) {
                    throw new Exception('التاريخ غلط');
                }
                $upd[$k] = $data[$k];
            }
        }
        $sd = $upd['start_date'] ?? $p['start_date'];
        $ed = $upd['end_date'] ?? $p['end_date'];
        if ($ed < $sd) {
            throw new Exception('تاريخ النهاية لازم يبقى بعد البداية');
        }
        if (isset($data['price']) && $data['price'] !== '') {
            if ((float) $data['price'] < 0) {
                throw new Exception('السعر غلط');
            }
            $upd['price'] = round((float) $data['price'], 2);
        }
        if (!empty($data['status'])) {
            if (!isset(dse_package_statuses()[$data['status']])) {
                throw new Exception('الحالة غلط');
            }
            $upd['status'] = $data['status'];
            if ($data['status'] === 'active' && empty($p['activated_at'])) {
                $upd['activated_at'] = $this->now();
            }
        }
        if (array_key_exists('grace_days', $data)) {
            $upd['grace_days'] = $data['grace_days'] === '' || $data['grace_days'] === null ? null : max(0, (int) $data['grace_days']);
        }
        $upd['notes'] = isset($data['notes']) ? (string) $data['notes'] : $p['notes'];

        $bal   = $this->balance($p['id']);
        $items = array_intersect_key(array_map('floatval', (array) ($data['items'] ?? [])), dse_types());
        $used  = array_intersect_key(array_map('floatval', (array) ($data['used'] ?? [])), dse_types());
        $old_items = array_map(function ($b) { return $b['total']; }, $bal);
        $new_items = $old_items;
        $changes   = [];
        foreach ($items as $type => $q) {
            $q = max(0, $q);
            if (isset($bal[$type])) {
                if ($q != $bal[$type]['total']) {
                    $this->db->update($this->tbl('dse_package_items'), ['qty' => $q], ['package_id' => $p['id'], 'type' => $type]);
                    $new_items[$type] = $q;
                }
            } elseif ($q > 0) {
                $this->db->insert($this->tbl('dse_package_items'), ['package_id' => $p['id'], 'type' => $type, 'qty' => $q]);
                $new_items[$type] = $q;
            }
        }
        foreach ($used as $type => $u) {
            $u   = max(0, $u);
            $cur = $bal[$type]['used'] ?? (float) ($this->row('SELECT COALESCE(SUM(qty),0) q FROM ' . $this->tbl('dse_usage') . ' WHERE package_id = ? AND type = ?', [$p['id'], $type])['q'] ?? 0);
            if (abs($u - $cur) > 0.001) {
                $this->db->insert($this->tbl('dse_usage'), ['package_id' => $p['id'], 'type' => $type, 'qty' => round($u - $cur, 2), 'reason' => 'adjust',
                    'note' => mb_substr('تصحيح: ' . $note, 0, 255), 'staff_id' => $this->staff_id(), 'created_at' => $this->now()]);
                $changes[] = dse_type_name($type) . ' اتستخدم ' . dse_num($cur) . '←' . dse_num($u);
            }
        }
        if (!array_filter($new_items)) {
            throw new Exception('الباقة لازم يبقى فيها خدمة واحدة على الأقل');
        }
        foreach (['name' => 'الاسم', 'start_date' => 'البداية', 'status' => 'الحالة', 'grace_days' => 'السماح'] as $k => $l) {
            if (array_key_exists($k, $upd) && (string) $upd[$k] !== (string) $p[$k]) {
                $changes[] = $l . ': ' . ($k === 'status' ? dse_package_statuses()[$p[$k]] . ' ← ' . dse_package_statuses()[$upd[$k]] : (string) $p[$k] . ' ← ' . (string) $upd[$k]);
            }
        }
        $this->db->update($this->tbl('dse_packages'), $upd, ['id' => $p['id']]);
        $this->db->insert($this->tbl('dse_package_events'), [
            'package_id' => $p['id'], 'event' => 'fix',
            'old_price' => (float) $p['price'], 'new_price' => (float) ($upd['price'] ?? $p['price']),
            'old_items' => json_encode($old_items), 'new_items' => json_encode($new_items),
            'old_end_date' => $p['end_date'], 'new_end_date' => $ed,
            'note' => $note . ($changes ? ' — ' . implode(' · ', $changes) : ''),
            'staff_id' => $this->staff_id(), 'created_at' => $this->now(),
        ]);
        // لو الأدمن حدد الحالة بإيده مبنلمسهاش؛ غير كده بنسيب السيستم يظبطها
        return !empty($data['status']) ? $data['status'] : $this->sync_package_status($p['id']);
    }

    /** الباقة اتسجل عليها حاجة؟ (جلسات / خصم / نشر) — لو آه مينفعش تتمسح، تتلغي بس */
    public function package_has_activity($package_id)
    {
        // الخصم الوهمي بتاع "باقة قديمة" مش شغل حقيقي ← ميمنعش المسح
        foreach (['dse_usage' => " AND reason <> 'adjust' AND NOT (reason = 'manual' AND note = 'باقة قديمة قبل السيستم')", 'dse_posts' => '', 'dse_sessions' => " AND status <> 'cancelled'"] as $t => $extra) {
            if ($this->row('SELECT id FROM ' . $this->tbl($t) . ' WHERE package_id = ?' . $extra . ' LIMIT 1', [(int) $package_id])) {
                return true;
            }
        }
        return false;
    }

    /** ملخص الشغل اللي على الباقة — علشان يبان ليه مينفعش تتمسح */
    public function package_activity_text($package_id)
    {
        $parts = [];
        $done  = $this->row('SELECT COUNT(*) n, SUM(actual_qty) q FROM ' . $this->tbl('dse_sessions') . " WHERE package_id = ? AND status = 'done'", [(int) $package_id]);
        if ((int) $done['n']) {
            $parts[] = (int) $done['n'] . ' جلسة اتصورت (' . dse_num($done['q']) . ')';
        }
        $ns = $this->row('SELECT COUNT(*) n FROM ' . $this->tbl('dse_sessions') . " WHERE package_id = ? AND status = 'no_show'", [(int) $package_id]);
        if ((int) $ns['n']) {
            $parts[] = (int) $ns['n'] . ' مجاش';
        }
        $bk = $this->row('SELECT COUNT(*) n FROM ' . $this->tbl('dse_sessions') . " WHERE package_id = ? AND status = 'booked'", [(int) $package_id]);
        if ((int) $bk['n']) {
            $parts[] = (int) $bk['n'] . ' جلسة محجوزة';
        }
        $po = $this->row('SELECT COUNT(*) n FROM ' . $this->tbl('dse_posts') . ' WHERE package_id = ?', [(int) $package_id]);
        if ((int) $po['n']) {
            $parts[] = (int) $po['n'] . ' بوست نزل';
        }
        $lc = $this->row('SELECT COUNT(*) n FROM ' . $this->tbl('dse_usage') . " WHERE package_id = ? AND reason = 'late_cancel'", [(int) $package_id]);
        if ((int) $lc['n']) {
            $parts[] = (int) $lc['n'] . ' إلغاء متأخر';
        }
        return implode(' · ', $parts);
    }

    /** مسح باقة اتعملت بالغلط — بس لو مفيش عليها أي شغل. الفواتير بتتفك وتفضل في Perfex زي ما هي */
    public function delete_package($package_id)
    {
        $p = $this->package($package_id);
        if ($this->package_has_activity($p['id'])) {
            throw new Exception('الباقة دي اتسجل عليها شغل (تصوير / نشر / خصم) — مينفعش تتمسح، الغيها بدل كده');
        }
        foreach (['dse_package_items', 'dse_package_invoices', 'dse_package_events', 'dse_sessions', 'dse_usage'] as $t) {
            $this->db->query('DELETE FROM ' . $this->tbl($t) . ' WHERE package_id = ?', [$p['id']]);
        }
        foreach (['dse_package_services', 'dse_package_installments'] as $t) {
            if ($this->db->table_exists($this->tbl($t))) {
                $this->db->query('DELETE FROM ' . $this->tbl($t) . ' WHERE package_id = ?', [$p['id']]);
            }
        }
        $this->db->query('DELETE FROM ' . $this->tbl('dse_packages') . ' WHERE id = ?', [$p['id']]);
        return $p['clientid'];
    }

    /** اللي هيتمسح لو العميل اتمسح من الاستوديو (للتأكيد قبل المسح) */
    public function client_data_counts($clientid)
    {
        $pk  = array_column($this->rows('SELECT id FROM ' . $this->tbl('dse_packages') . ' WHERE clientid = ?', [(int) $clientid]), 'id');
        $cnt = function ($t, $where, $b) { return (int) ($this->row('SELECT COUNT(*) n FROM ' . $this->tbl($t) . ' WHERE ' . $where, $b)['n'] ?? 0); };
        return [
            'packages' => count($pk), 'sessions' => $cnt('dse_sessions', 'clientid = ?', [(int) $clientid]),
            'scripts' => $cnt('dse_scripts', 'clientid = ?', [(int) $clientid]), 'posts' => $cnt('dse_posts', 'clientid = ?', [(int) $clientid]),
            'messages' => $cnt('dse_wa_outbox', 'clientid = ?', [(int) $clientid]),
        ];
    }

    /**
     * امسح العميل من الاستوديو (اتضاف أو اتسجل بالغلط): الباقات والجلسات والسكربتات والنشر والرسايل والتنبيهات.
     * العميل نفسه وفواتيره ودفعاته في Perfex مبيتلمسوش. لازم يكتب كود العميل (C017) للتأكيد.
     */
    public function delete_client_data($clientid, $confirm)
    {
        $c = $this->client($clientid);
        if (strtoupper(trim((string) $confirm)) !== $c['code']) {
            throw new Exception('للتأكيد اكتب كود العميل ' . $c['code'] . ' بالظبط');
        }
        $counts = $this->client_data_counts($clientid);
        $pk     = array_column($this->rows('SELECT id FROM ' . $this->tbl('dse_packages') . ' WHERE clientid = ?', [(int) $clientid]), 'id');
        foreach ($pk as $id) {
            foreach (['dse_package_items', 'dse_package_invoices', 'dse_package_events', 'dse_usage'] as $t) {
                $this->db->query('DELETE FROM ' . $this->tbl($t) . ' WHERE package_id = ?', [(int) $id]);
            }
        }
        foreach (['dse_package_services', 'dse_package_installments', 'dse_content_items', 'dse_content_plans', 'dse_publish_slots', 'dse_churn'] as $t) {
            if ($this->db->table_exists($this->tbl($t))) {
                $this->db->query('DELETE FROM ' . $this->tbl($t) . ' WHERE clientid = ?', [(int) $clientid]);
            }
        }
        foreach (['dse_packages', 'dse_sessions', 'dse_scripts', 'dse_posts', 'dse_wa_outbox', 'dse_alerts', 'dse_clients'] as $t) {
            $this->db->query('DELETE FROM ' . $this->tbl($t) . ' WHERE clientid = ?', [(int) $clientid]);
        }
        return $counts;
    }

    /** "C024" / "C24" / "24" ← رقم العميل */
    public function client_id_from_code($code)
    {
        $n = (int) preg_replace('/\D/', '', (string) $code);
        if ($n <= 0) {
            throw new Exception('اكتب كود العميل المكرر (زي C024)');
        }
        return $n;
    }

    /**
     * ادمج عميل متكرر ($from) في العميل ده ($into): كل حاجته في الاستوديو بتتنقل (الباقات والرصيد والجلسات والبوستات
     * والسكربتات والرسايل والتنبيهات والخطط والكالندر والتقييمات وجروب الواتساب)، والمكرر بيتشال من الاستوديو.
     * للتأكيد لازم يكتب كود المكرر. بيرجع اللي اتنقل.
     */
    public function merge_clients($from, $into, $confirm)
    {
        $this->ensure_renewal_columns();
        $from = (int) $from;
        $into = (int) $into;
        if ($from === $into) {
            throw new Exception('ده نفس العميل — اكتب كود العميل التاني المكرر');
        }
        $a = $this->client($from); // بيرمي لو مش موجود
        $this->client($into);
        if (strtoupper(trim((string) $confirm)) !== $a['code']) {
            throw new Exception('للتأكيد اكتب كود العميل المكرر ' . $a['code'] . ' بالظبط');
        }
        $moved = $this->client_data_counts($from);
        // 1) بيانات العميل في الاستوديو (الجروب · الرقم · التخصص · التجديد): الناقص في الأساسي بيتاخد من المكرر
        $x = $this->row('SELECT * FROM ' . $this->tbl('dse_clients') . ' WHERE clientid = ?', [$from]);
        $y = $this->row('SELECT * FROM ' . $this->tbl('dse_clients') . ' WHERE clientid = ?', [$into]);
        if ($x && !$y) {
            $this->db->update($this->tbl('dse_clients'), ['clientid' => $into], ['clientid' => $from]);
        } elseif ($x) {
            $fill = [];
            foreach ($x as $k => $v) {
                if ($k !== 'clientid' && (string) $v !== '' && (string) ($y[$k] ?? '') === '') {
                    $fill[$k] = $v; // الأساسي فاضي في الخانة دي ← ياخد من المكرر
                }
            }
            if ($fill) {
                $this->db->update($this->tbl('dse_clients'), $fill, ['clientid' => $into]);
            }
            $this->db->query('DELETE FROM ' . $this->tbl('dse_clients') . ' WHERE clientid = ?', [$from]);
        }
        // 2) خطط المحتوى: نفس الشهر عند الاتنين ← المواضيع بتتجمع في خطة الأساسي
        if ($this->db->table_exists($this->tbl('dse_content_plans'))) {
            foreach ($this->rows('SELECT * FROM ' . $this->tbl('dse_content_plans') . ' WHERE clientid = ?', [$from]) as $p) {
                $t = $this->row('SELECT id FROM ' . $this->tbl('dse_content_plans') . ' WHERE clientid = ? AND month = ?', [$into, $p['month']]);
                if ($t) {
                    $this->db->query('UPDATE ' . $this->tbl('dse_content_items') . ' SET plan_id = ?, clientid = ? WHERE plan_id = ?', [(int) $t['id'], $into, (int) $p['id']]);
                    $this->db->query('DELETE FROM ' . $this->tbl('dse_content_plans') . ' WHERE id = ?', [(int) $p['id']]);
                } else {
                    $this->db->update($this->tbl('dse_content_plans'), ['clientid' => $into], ['id' => (int) $p['id']]);
                }
            }
        }
        // 3) مواعيد التنزيل: لو الأساسي ليه مواعيد بتفضل زي ما هي
        if ($this->db->table_exists($this->tbl('dse_publish_slots'))) {
            $has = $this->row('SELECT clientid FROM ' . $this->tbl('dse_publish_slots') . ' WHERE clientid = ? LIMIT 1', [$into]);
            $this->db->query(($has ? 'DELETE FROM ' . $this->tbl('dse_publish_slots') : 'UPDATE ' . $this->tbl('dse_publish_slots') . ' SET clientid = ' . $into) . ' WHERE clientid = ?', [$from]);
        }
        // 4) كل الباقي: أي جدول في الاستوديو فيه clientid
        foreach (dse_studio_schema() as $t => $def) {
            if (in_array($t, ['dse_clients', 'dse_content_plans', 'dse_publish_slots'], true) || !$this->db->table_exists($this->tbl($t))) {
                continue;
            }
            foreach ($def['cols'] as $c) {
                if (strpos($c, '`clientid`') === 0) {
                    $this->db->query('UPDATE ' . $this->tbl($t) . ' SET clientid = ? WHERE clientid = ?', [$into, $from]);
                    break;
                }
            }
        }
        $this->sync_client_packages($into);
        return $moved + ['from_code' => $a['code'], 'from_name' => $a['company']];
    }

    /** بعد الدمج: نقل فواتير Perfex للعميل الأساسي، ولو المكرر مبقاش عليه حاجة ← يتمسح من Perfex */
    public function merge_perfex_records($from, $into)
    {
        $out = ['moved' => [], 'blocking' => []];
        foreach (['invoices' => 'فاتورة', 'estimates' => 'عرض سعر', 'creditnotes' => 'إشعار دائن'] as $t => $label) {
            if ($this->db->table_exists($this->tbl($t)) && $this->db->field_exists('clientid', $this->tbl($t))) {
                $n = (int) $this->row('SELECT COUNT(*) AS n FROM ' . $this->tbl($t) . ' WHERE clientid = ?', [(int) $from])['n'];
                if ($n) {
                    $this->db->query('UPDATE ' . $this->tbl($t) . ' SET clientid = ? WHERE clientid = ?', [(int) $into, (int) $from]);
                    $out['moved'][] = $n . ' ' . $label;
                }
            }
        }
        foreach ([['projects', 'clientid', 'مشروع'], ['contracts', 'client', 'عقد'], ['tickets', 'userid', 'تذكرة']] as [$t, $col, $label]) {
            if ($this->db->table_exists($this->tbl($t)) && $this->db->field_exists($col, $this->tbl($t))) {
                $n = (int) $this->row('SELECT COUNT(*) AS n FROM ' . $this->tbl($t) . ' WHERE ' . $col . ' = ?', [(int) $from])['n'];
                if ($n) {
                    $out['blocking'][] = $n . ' ' . $label;
                }
            }
        }
        return $out;
    }

    // =================================================================
    // الحجز
    // =================================================================
    public function session_minutes($type, $qty)
    {
        if ($type === 'trainer_hours') {
            return (int) round($qty * 60);
        }
        if ($type === 'podcast') { // الحلقة أقصاها ساعتين
            return (int) round($qty * min(120, max(15, (float) $this->opt('dse_minutes_per_podcast', 120))));
        }
        return (int) max(30, round($qty * (float) $this->opt('dse_minutes_per_reel', 20)));
    }

    public function session_outfits($type, $qty)
    {
        if ($type !== 'reel') {
            return null;
        }
        return (int) ceil($qty / max(1, (float) $this->opt('dse_reels_per_outfit', 3)));
    }

    /** معاينة قبل الحجز: المدة واللبسات والرصيد */
    public function preview_booking($clientid, $type, $qty)
    {
        try {
            $pkg = $this->package_for($clientid, $type, $qty, null, true);
        } catch (Exception $e) {
            $pkg = $this->active_package($clientid);
        }
        $bal = $pkg ? $this->balance($pkg['id']) : [];
        return [
            'package'   => $pkg,
            'minutes'   => $this->session_minutes($type, (float) $qty),
            'outfits'   => $this->session_outfits($type, (float) $qty),
            'remaining' => isset($bal[$type]) ? $bal[$type]['remaining'] : 0,
        ];
    }

    private function assert_free($studio_id, $photographer_id, $start, $end, $ignore_id = 0)
    {
        $clash = $this->row(
            'SELECT s.id, s.start_at, st.name AS studio FROM ' . $this->tbl('dse_sessions') . ' s JOIN ' . $this->tbl('dse_studios') . " st ON st.id = s.studio_id
              WHERE s.studio_id = ? AND s.status = 'booked' AND s.id <> ? AND s.start_at < ? AND s.end_at > ? LIMIT 1",
            [(int) $studio_id, (int) $ignore_id, $end, $start]
        );
        if ($clash) {
            throw new Exception('الاستوديو (' . $clash['studio'] . ') محجوز في الوقت ده — فيه جلسة ' . dse_time($clash['start_at']));
        }
        if ($photographer_id) {
            $clash = $this->row(
                'SELECT id, start_at FROM ' . $this->tbl('dse_sessions') . " WHERE photographer_id = ? AND status = 'booked' AND id <> ? AND start_at < ? AND end_at > ? LIMIT 1",
                [(int) $photographer_id, (int) $ignore_id, $end, $start]
            );
            if ($clash) {
                throw new Exception('المصور عنده جلسة تانية في الوقت ده (' . dse_time($clash['start_at']) . ')');
            }
        }
    }

    public function book_session($clientid, $studio_id, $start_at, $type, $qty, $photographer_id = null, $notes = null)
    {
        $types = dse_types();
        if (!isset($types[$type]) || !$types[$type]['session']) {
            throw new Exception('نوع الجلسة غلط');
        }
        $qty = (float) $qty;
        if ($qty <= 0) {
            throw new Exception('الكمية لازم تبقى أكبر من صفر');
        }
        $ts = strtotime((string) $start_at);
        if (!$ts) {
            throw new Exception('اختار ميعاد الجلسة');
        }
        if ($ts < $this->t() - 3600) {
            throw new Exception('الميعاد ده فات');
        }
        $studio = $this->row('SELECT * FROM ' . $this->tbl('dse_studios') . ' WHERE id = ? AND active = 1', [(int) $studio_id]);
        if (!$studio) {
            throw new Exception('اختار الاستوديو');
        }
        $this->client($clientid);
        // أي باقة شغالة فيها رصيد مكفي من النوع ده في اليوم ده (مش الباقة اللي بتخلص الأول بس)
        $pkg = $this->package_for($clientid, $type, $qty, date('Y-m-d', $ts), true);
        $start = date('Y-m-d H:i:s', $ts);
        $end   = date('Y-m-d H:i:s', $ts + 60 * $this->session_minutes($type, $qty));
        $this->assert_free($studio_id, $photographer_id, $start, $end);

        $this->db->insert($this->tbl('dse_sessions'), [
            'clientid'        => (int) $clientid,
            'package_id'      => (int) $pkg['id'],
            'studio_id'       => (int) $studio_id,
            'photographer_id' => $photographer_id ? (int) $photographer_id : null,
            'type'            => $type,
            'qty'             => $qty,
            'start_at'        => $start,
            'end_at'          => $end,
            'outfits'         => $this->session_outfits($type, $qty),
            'status'          => 'booked',
            'notes'           => $notes,
            'created_by'      => $this->staff_id(),
            'created_at'      => $this->now(),
        ]);
        $id = (int) $this->db->insert_id();
        $this->queue_session_message($id, false);
        return $id;
    }

    public function session($id)
    {
        $s = $this->row(
            'SELECT s.*, st.name AS studio, ' . $this->name_sql('c') . ' AS company FROM ' . $this->tbl('dse_sessions') . ' s
               JOIN ' . $this->tbl('dse_studios') . ' st ON st.id = s.studio_id
               JOIN ' . $this->tbl('clients') . ' c ON c.userid = s.clientid WHERE s.id = ?',
            [(int) $id]
        );
        if (!$s) {
            throw new Exception('الجلسة مش موجودة');
        }
        return $s;
    }

    private function queue_session_message($id, $rescheduled)
    {
        $s = $this->session($id);
        $this->queue_wa($s['clientid'], 'session_booked', 'session_booked:' . $s['id'] . ':' . strtotime($s['start_at']), [
            'start' => $s['start_at'], 'qty' => $s['qty'], 'type' => $s['type'], 'studio' => $s['studio'],
            'outfits' => $s['outfits'], 'rescheduled' => $rescheduled ? '1' : '',
        ]);
    }

    /**
     * تغيير ميعاد جلسة (العميل اعتذر وهييجي يوم تاني).
     *  $qty    = عدد الريلز/الوحدات في الميعاد الجديد (null = زي ما هو) — المدة واللبسات بتتحسب تاني والرصيد بيتشيك
     *  $deduct = يتخصم كام من رصيده كعقوبة الاعتذار (0 = مفيش). لو الاعتذار متأخر ومتكتبش، مبيتخصمش لوحده — الموظف بيقرر
     *  $reason = السبب (بيتكتب في ملاحظات الجلسة)
     * بيرجع ['late' => bool, 'deducted' => float, 'qty' => float]
     */
    public function reschedule_session($id, $start_at, $studio_id = null, $photographer_id = null, $qty = null, $deduct = 0, $reason = null)
    {
        $s = $this->session($id);
        if ($s['status'] !== 'booked') {
            throw new Exception('الجلسة دي مش محجوزة');
        }
        $ts = strtotime((string) $start_at);
        if (!$ts || $ts < $this->t() - 3600) {
            throw new Exception('اختار ميعاد جديد صح');
        }
        $pkg = $this->package($s['package_id']);
        if (date('Y-m-d', $ts) > $this->effective_end($pkg)) {
            throw new Exception('الباقة بتخلص ' . dse_day($this->effective_end($pkg)) . ($this->effective_end($pkg) > $pkg['end_date'] ? ' (بفترة السماح)' : '') . ' — الميعاد بعدها');
        }
        $old_qty = (float) $s['qty'];
        $qty     = ($qty === null || $qty === '') ? $old_qty : (float) $qty;
        $deduct  = max(0, (float) $deduct);
        if ($qty <= 0) {
            throw new Exception('عدد ' . dse_unit($s['type']) . ' في الجلسة لازم يبقى أكبر من صفر');
        }
        $bal   = $this->balance($s['package_id']);
        $avail = ($bal[$s['type']]['remaining'] ?? 0) + $old_qty; // الجلسة نفسها محجوزة من الرصيد
        if ($qty + $deduct > $avail + 0.0001) {
            throw new Exception('الرصيد مش مكفي: فاضل ' . dse_num($avail) . ' ' . dse_unit($s['type']) . ' (مع الجلسة دي)'
                . ($deduct > 0 ? ' — والجلسة ' . dse_num($qty) . ' + الخصم ' . dse_num($deduct) : '') . '. قلّل العدد');
        }
        $studio_id       = $studio_id ?: $s['studio_id'];
        $photographer_id = $photographer_id === null ? $s['photographer_id'] : ($photographer_id ?: null);
        $start           = date('Y-m-d H:i:s', $ts);
        $minutes         = $qty == $old_qty ? (strtotime($s['end_at']) - strtotime($s['start_at'])) / 60 : $this->session_minutes($s['type'], $qty);
        $end             = date('Y-m-d H:i:s', $ts + 60 * (int) $minutes);
        $this->assert_free($studio_id, $photographer_id, $start, $end, $s['id']);
        $late  = strtotime($s['start_at']) - $this->t() < 3600 * (float) $this->opt('dse_late_cancel_hours', 24);
        $moved = $start !== $s['start_at'];
        $note  = [];
        if ($moved) {
            $note[] = 'اتأجلت من ' . dse_day($s['start_at']) . ' ' . dse_time($s['start_at']) . ($late ? ' (اعتذار متأخر)' : '') . ($reason ? ' — ' . trim($reason) : '');
        } elseif ($reason) {
            $note[] = trim($reason);
        }
        if ($qty != $old_qty) {
            $note[] = 'العدد اتغيّر ' . dse_num($old_qty) . ' ← ' . dse_num($qty);
        }
        if ($deduct > 0) {
            $note[] = 'اتخصم ' . dse_num($deduct) . ' ' . dse_unit($s['type']) . ' عشان الاعتذار';
        }
        $this->db->update($this->tbl('dse_sessions'), [
            'start_at' => $start, 'end_at' => $end, 'studio_id' => (int) $studio_id, 'qty' => $qty, 'outfits' => $this->session_outfits($s['type'], $qty),
            'photographer_id' => $photographer_id ? (int) $photographer_id : null, 'updated_at' => $this->now(),
            'notes' => $note ? trim(($s['notes'] ? $s['notes'] . "\n" : '') . implode(' · ', $note)) : $s['notes'],
        ], ['id' => $s['id']]);
        $this->add_usage($s['package_id'], $s['type'], $deduct, 'late_cancel', $s['id'], null, 'اعتذار وتأجيل' . ($reason ? ': ' . mb_substr(trim($reason), 0, 200) : ''));
        if ($moved || $qty != $old_qty) {
            $this->queue_session_message($s['id'], true);
        }
        return ['late' => $late, 'deducted' => $deduct, 'qty' => $qty];
    }

    /** للفورم: الاعتذار متأخر؟ والخصم المقترح كام؟ والمتاح كام (مع الجلسة دي) */
    public function reschedule_info($s)
    {
        $bal  = $this->balance($s['package_id']);
        $late = strtotime($s['start_at']) - $this->t() < 3600 * (float) $this->opt('dse_late_cancel_hours', 24);
        return ['late' => $late, 'suggest' => $late ? $this->penalty($s, (float) $s['qty']) : 0,
            'avail' => ($bal[$s['type']]['remaining'] ?? 0) + (float) $s['qty'], 'hours' => (float) $this->opt('dse_late_cancel_hours', 24)];
    }

    private function add_usage($package_id, $type, $qty, $reason, $session_id = null, $post_id = null, $note = null)
    {
        if ($qty <= 0) {
            return;
        }
        $this->db->insert($this->tbl('dse_usage'), [
            'package_id' => (int) $package_id, 'type' => $type, 'qty' => $qty, 'reason' => $reason,
            'session_id' => $session_id, 'post_id' => $post_id, 'note' => $note,
            'staff_id' => $this->staff_id(), 'created_at' => $this->now(),
        ]);
    }

    /** الجلسة خلصت: بيخصم اللي اتصور فعلًا */
    public function complete_session($id, $actual_qty)
    {
        $s = $this->session($id);
        if ($s['status'] !== 'booked') {
            throw new Exception('الجلسة دي مش محجوزة');
        }
        $actual_qty = (float) $actual_qty;
        if ($actual_qty <= 0) {
            throw new Exception('اكتب اتصور كام');
        }
        $bal   = $this->balance($s['package_id']);
        $avail = $bal[$s['type']]['remaining'] + (float) $s['qty']; // المحجوز للجلسة دي نفسها
        if ($actual_qty > $avail) {
            throw new Exception('اللي اتصور أكتر من رصيد الباقة (المتاح ' . dse_num($avail) . ')');
        }
        $this->db->update($this->tbl('dse_sessions'), ['status' => 'done', 'actual_qty' => $actual_qty, 'updated_at' => $this->now()], ['id' => $s['id']]);
        $this->add_usage($s['package_id'], $s['type'], $actual_qty, 'session', $s['id']);
        $this->check_payment_due($s['package_id']);
    }

    /**
     * الشغل اللي اتسلّم لكل نوع: الريلز = الأكبر بين اللي اتصور واللي نزل، التصميمات = اللي نزل، الساعات = اللي اتستخدم
     * @return array type => [done, total, ratio]
     */
    public function delivered($package_id)
    {
        $out    = [];
        $posts  = [];
        foreach ($this->rows('SELECT type, COUNT(*) AS n FROM ' . $this->tbl('dse_posts') . ' WHERE package_id = ? GROUP BY type', [(int) $package_id]) as $r) {
            $posts[$r['type']] = (float) $r['n'];
        }
        $filmed = [];
        foreach ($this->rows('SELECT type, SUM(qty) AS q FROM ' . $this->tbl('dse_usage') . " WHERE package_id = ? AND reason = 'session' GROUP BY type", [(int) $package_id]) as $r) {
            $filmed[$r['type']] = (float) $r['q'];
        }
        foreach ($this->balance($package_id) as $type => $b) {
            $done = $type === 'design' ? ($posts['design'] ?? 0) : max($filmed[$type] ?? 0, $posts[$type] ?? 0);
            $out[$type] = ['done' => $done, 'total' => $b['total'], 'ratio' => $b['total'] > 0 ? min(1, $done / $b['total']) : 0];
        }
        return $out;
    }

    /**
     * العميل دافع جزء بس (50% مثلًا) والشغل اللي اتسلّم وصل لنفس النسبة → تنبيه + إيميل لإنجي ومريم
     * (مرة واحدة لكل نسبة دفع — لو دفع زيادة والشغل وصلها تاني بيطلع تنبيه جديد)
     */
    public function check_payment_due($package_id)
    {
        $p = $this->package($package_id);
        if ($p['status'] !== 'active' || $this->promise_state($p) === 'waiting') { // على وعد دفع لسه ميعاده ← التذكير بييجي يوم الوعد
            return false;
        }
        $paid = $this->package_paid_ratio($p);
        if ($paid >= 0.999) {
            return false;
        }
        $del  = $this->delivered($p['id']);
        $hit  = array_filter($del, function ($d) use ($paid) { return $d['total'] > 0 && $d['ratio'] >= $paid - 0.001; });
        if (!$hit) {
            return false;
        }
        $c     = $this->client($p['clientid']);
        $parts = [];
        foreach ($hit as $type => $d) {
            $parts[] = dse_num($d['done']) . ' من ' . dse_num($d['total']) . ' ' . dse_unit($type);
        }
        $pct    = (int) round($paid * 100);
        $amount = $this->package_paid_amount($p);
        $msg    = $c['company'] . ' دافع ' . $pct . '% بس من باقة "' . $p['name'] . '" (' . dse_money($amount) . ' من ' . dse_money($p['price'])
            . ' — الباقي ' . dse_money(max(0, $p['price'] - $amount)) . ') والشغل وصل لـ ' . implode(' · ', $parts) . ' — لازم يدفع الباقي قبل ما نكمل.';
        $units  = array_sum(array_column($del, 'total'));
        $id     = $this->add_alert($p['clientid'], 'payment_due', 'payment_due:' . $p['id'] . ':' . $pct . ':' . dse_num($units) . ':' . dse_num($p['price']), $msg, 'urgent');
        if ($id) {
            $this->new_alerts[] = $id;
        }
        return $id;
    }

    /** @var int[] تنبيهات اتعملت في الطلب ده (الكنترولر بيبعت عنها إشعار وإيميل) */
    public $new_alerts = [];

    /**
     * صحّح العدد: جلسة اتقفلت بعدد غلط ← بيعدّل اللي اتصور واللي اتخصم من الرصيد، ويسجّل مين صحّح وليه
     */
    public function correct_session_qty($id, $new_qty, $reason)
    {
        $s = $this->session($id);
        if ($s['status'] !== 'done') {
            throw new Exception('التصحيح للجلسات اللي اتقفلت بس ("اتصورت")');
        }
        $new_qty = (float) $new_qty;
        $old     = (float) $s['actual_qty'];
        if ($new_qty <= 0) {
            throw new Exception('العدد لازم يبقى أكبر من صفر — لو العميل مجاش اكتب ده في السبب وكلّم الأدمن');
        }
        if (trim((string) $reason) === '') {
            throw new Exception('اكتب سبب التصحيح');
        }
        if (abs($new_qty - $old) < 0.001) {
            throw new Exception('ده نفس العدد المتسجل');
        }
        $bal   = $this->balance($s['package_id']);
        $avail = ($bal[$s['type']]['remaining'] ?? 0) + $old;
        if ($new_qty > $avail) {
            throw new Exception('العدد أكبر من رصيد الباقة (المتاح ' . dse_num($avail) . ')');
        }
        $who  = function_exists('get_staff_full_name') ? get_staff_full_name() : '';
        $line = 'تصحيح العدد ' . dse_num($old) . ' ← ' . dse_num($new_qty) . ': ' . trim($reason) . ($who ? ' (' . $who . ')' : '') . ' — ' . date('d/m H:i', $this->t());
        $this->db->update($this->tbl('dse_sessions'), [
            'actual_qty' => $new_qty, 'updated_at' => $this->now(),
            'notes' => trim(($s['notes'] ? $s['notes'] . "\n" : '') . $line),
        ], ['id' => $s['id']]);
        $this->db->update($this->tbl('dse_usage'), ['qty' => $new_qty, 'note' => mb_substr($line, 0, 255)], ['session_id' => $s['id'], 'reason' => 'session']);
        $this->check_payment_due($s['package_id']);
        return $old;
    }

    private function penalty($s, $avail_extra = 0)
    {
        $bal   = $this->balance($s['package_id']);
        $avail = $bal[$s['type']]['remaining'] + $avail_extra;
        return min((float) $this->opt('dse_penalty_units', 1), (float) $s['qty'], $avail);
    }

    public function mark_no_show($id)
    {
        $s = $this->session($id);
        if ($s['status'] !== 'booked') {
            throw new Exception('الجلسة دي مش محجوزة');
        }
        $pen = $this->penalty($s, (float) $s['qty']);
        $this->db->update($this->tbl('dse_sessions'), ['status' => 'no_show', 'updated_at' => $this->now()], ['id' => $s['id']]);
        $this->add_usage($s['package_id'], $s['type'], $pen, 'no_show', $s['id'], null, 'خصم الغياب');
        return $pen;
    }

    /** الإلغاء قبل الميعاد بأقل من dse_late_cancel_hours بيتخصم */
    public function cancel_session($id, $reason = null)
    {
        $s = $this->session($id);
        if ($s['status'] !== 'booked') {
            throw new Exception('الجلسة دي مش محجوزة');
        }
        $late = strtotime($s['start_at']) - $this->t() < 3600 * (float) $this->opt('dse_late_cancel_hours', 24);
        $pen  = $late ? $this->penalty($s, (float) $s['qty']) : 0;
        $this->db->update($this->tbl('dse_sessions'), [
            'status' => 'cancelled', 'late_cancel' => $late ? 1 : 0, 'updated_at' => $this->now(),
            'notes' => trim(($s['notes'] ? $s['notes'] . "\n" : '') . ($reason ? 'سبب الإلغاء: ' . $reason : '')) ?: null,
        ], ['id' => $s['id']]);
        $this->add_usage($s['package_id'], $s['type'], $pen, 'late_cancel', $s['id'], null, 'إلغاء متأخر');
        return ['late' => $late, 'penalty' => $pen];
    }

    public function sessions_between($from, $to, $clientid = null, $studio_id = null, $with_cancelled = true)
    {
        $sql   = 'SELECT s.*, st.name AS studio, ' . $this->name_sql('c') . ' AS company,
                         (SELECT CONCAT(sf.firstname, \' \', sf.lastname) FROM ' . $this->tbl('staff') . ' sf WHERE sf.staffid = s.photographer_id) AS photographer
                    FROM ' . $this->tbl('dse_sessions') . ' s
                    JOIN ' . $this->tbl('dse_studios') . ' st ON st.id = s.studio_id
                    JOIN ' . $this->tbl('clients') . ' c ON c.userid = s.clientid
                   WHERE s.start_at >= ? AND s.start_at < ?';
        $binds = [$from, $to];
        if ($clientid) {
            $sql .= ' AND s.clientid = ?';
            $binds[] = (int) $clientid;
        }
        if ($studio_id) {
            $sql .= ' AND s.studio_id = ?';
            $binds[] = (int) $studio_id;
        }
        if (!$with_cancelled) {
            $sql .= " AND s.status <> 'cancelled'";
        }
        return $this->rows($sql . ' ORDER BY s.start_at', $binds);
    }

    public function client_sessions($clientid, $limit = 30)
    {
        $rows = $this->rows(
            'SELECT s.*, st.name AS studio FROM ' . $this->tbl('dse_sessions') . ' s JOIN ' . $this->tbl('dse_studios') . ' st ON st.id = s.studio_id
              WHERE s.clientid = ? ORDER BY s.start_at DESC LIMIT ' . (int) $limit,
            [(int) $clientid]
        );
        foreach ($rows as &$r) {
            if ($r['status'] === 'booked') {
                $r['resched'] = $this->reschedule_info($r); // لفورم الاعتذار / تغيير الميعاد
            }
        }
        return $rows;
    }

    // =================================================================
    // الاستوديوهات
    // =================================================================
    public function studios($active_only = true)
    {
        return $this->rows('SELECT * FROM ' . $this->tbl('dse_studios') . ($active_only ? ' WHERE active = 1' : '') . ' ORDER BY id');
    }

    public function add_studio($name)
    {
        $name = trim((string) $name);
        if ($name === '') {
            throw new Exception('اكتب اسم الاستوديو');
        }
        $this->db->insert($this->tbl('dse_studios'), ['name' => $name, 'active' => 1]);
        return (int) $this->db->insert_id();
    }

    public function toggle_studio($id)
    {
        $s = $this->row('SELECT * FROM ' . $this->tbl('dse_studios') . ' WHERE id = ?', [(int) $id]);
        if ($s) {
            $this->db->update($this->tbl('dse_studios'), ['active' => $s['active'] ? 0 : 1], ['id' => $s['id']]);
        }
    }

    // =================================================================
    // السكربتات والنشر
    // =================================================================
    public function add_script($clientid, $title, $body)
    {
        $this->client($clientid);
        if (trim((string) $title) === '' || trim((string) $body) === '') {
            throw new Exception('اكتب عنوان السكربت والنص');
        }
        $this->db->insert($this->tbl('dse_scripts'), [
            'clientid' => (int) $clientid, 'title' => trim($title), 'body' => trim($body), 'status' => 'draft',
            'created_by' => $this->staff_id(), 'created_at' => $this->now(),
        ]);
        return (int) $this->db->insert_id();
    }

    public function script($id)
    {
        $s = $this->row('SELECT * FROM ' . $this->tbl('dse_scripts') . ' WHERE id = ?', [(int) $id]);
        if (!$s) {
            throw new Exception('السكربت مش موجود');
        }
        return $s;
    }

    public function update_script($id, $title, $body)
    {
        $s = $this->script($id);
        if (trim((string) $title) === '' || trim((string) $body) === '') {
            throw new Exception('اكتب عنوان السكربت والنص');
        }
        $this->db->update($this->tbl('dse_scripts'), ['title' => trim($title), 'body' => trim($body)], ['id' => $s['id']]);
    }

    /** ابعت للعميل — رسالة واحدة لكل نسخة من السكربت */
    public function send_script($id)
    {
        $s = $this->script($id);
        if ($s['status'] === 'approved') {
            throw new Exception('السكربت ده العميل وافق عليه خلاص');
        }
        $rev = (int) $s['revision'] + ($s['status'] === 'draft' ? 0 : 1);
        $this->db->update($this->tbl('dse_scripts'), ['status' => 'sent', 'revision' => $rev, 'sent_at' => $this->now()], ['id' => $s['id']]);
        return $this->queue_wa($s['clientid'], 'script_sent', 'script_sent:' . $s['id'] . ':' . $rev, ['title' => $s['title'], 'body' => $s['body']]);
    }

    public function set_script_status($id, $status)
    {
        if (!in_array($status, ['approved', 'changes'], true)) {
            throw new Exception('حالة غلط');
        }
        $s = $this->script($id);
        $this->db->update($this->tbl('dse_scripts'), ['status' => $status], ['id' => $s['id']]);
    }

    public function client_scripts($clientid)
    {
        return $this->rows('SELECT * FROM ' . $this->tbl('dse_scripts') . ' WHERE clientid = ? ORDER BY id DESC', [(int) $clientid]);
    }

    /** البوست نزل: رسالة للعميل فيها اللينك ولينك التقييم والرصيد — والتصميم بيتخصم */
    /**
     * سجّل بوست نزل — أو اتجدول (Schedule) لميعاد: $publish_at فاضي = نزل دلوقتي.
     * الرسالة بتروح للعميل دلوقتي وفيها الميعاد ("🗓 هينزل الخميس 05/11 الساعة 8:00 م")، والبوست بيتحسب على يوم نزوله.
     */
    public function publish_post($clientid, $type, $post_url, $title = null, $publish_at = null, $shooter_id = null, $editor_id = null)
    {
        $this->client($clientid);
        $this->ensure_renewal_columns();
        $when = $this->now();
        $sched = false;
        if (trim((string) $publish_at) !== '') {
            $ts = strtotime(str_replace('T', ' ', (string) $publish_at));
            if (!$ts) {
                throw new Exception('ميعاد النزول غلط');
            }
            if ($ts > $this->t() + 60) {
                if ($ts > $this->t() + 60 * 86400) {
                    throw new Exception('ميعاد النزول بعيد قوي (أكتر من شهرين)');
                }
                $when  = date('Y-m-d H:i:00', $ts);
                $sched = true;
            }
        }
        $post_url = trim((string) $post_url);
        if (!preg_match('~^https?://~i', $post_url)) {
            throw new Exception('حط لينك البوست (https://...)');
        }
        // 🚨 بوست طوارئ (العميل مصوّرش): ريل قديم اتنزل تاني / تصميم أو صورة ← مش بيتخصموا · ريل على فويس العميل ← بيتخصم ريل
        $em = ['em_repost' => ['reel', 'repost'], 'em_design' => ['design', 'sub'], 'em_voice' => ['reel', 'voice']][$type] ?? null;
        if ($em) {
            $type = $em[0];
        }
        if (!isset(dse_post_types()[$type])) {
            throw new Exception('نوع البوست غلط');
        }
        $pkg    = $this->active_package($clientid);
        $rescue = in_array($type, ['reel', 'design'], true) ? $this->rescue_for_post($clientid, substr($when, 0, 10)) : null;
        $source = $em ? $em[1] : ($rescue && $type === 'design' ? 'sub' : ($rescue && $type === 'reel' && $rescue['status'] === 'voice' ? 'voice' : null));
        if ($type === 'design' && $source !== 'sub') {
            try {
                $pkg = $this->package_for($clientid, 'design', 1); // أي باقة شغالة فيها تصميم فاضل
            } catch (Exception $e) {
                throw new Exception('رصيد التصميمات خلص — ' . $e->getMessage());
            }
        }
        if (in_array($source, ['repost', 'sub'], true)) {
            $this->check_emergency_limit($clientid, substr($when, 0, 10));
        }
        $token = bin2hex(random_bytes(10));
        if (!(int) $shooter_id && $type !== 'design') { // المصوّر = مصوّر آخر جلسة اتقفلت للعميل (من الحجز)
            $ls = $this->row('SELECT photographer_id FROM ' . $this->tbl('dse_sessions') . " WHERE clientid = ? AND status = 'done' AND photographer_id IS NOT NULL ORDER BY start_at DESC LIMIT 1", [(int) $clientid]);
            $shooter_id = $ls ? (int) $ls['photographer_id'] : null;
        }
        $this->db->insert($this->tbl('dse_posts'), [
            'clientid' => (int) $clientid, 'package_id' => $pkg ? (int) $pkg['id'] : null, 'type' => $type,
            'title' => $title, 'post_url' => $post_url, 'published_by' => $this->staff_id(), 'published_at' => $when, 'scheduled' => $sched ? 1 : 0,
            'shooter_id' => $type === 'design' || in_array($source, ['voice', 'repost'], true) || !(int) $shooter_id ? null : (int) $shooter_id, 'editor_id' => (int) $editor_id ?: null, 'rate_token' => $token,
            'source' => $source,
        ]);
        $id = (int) $this->db->insert_id();
        if ($type === 'design' && $source !== 'sub') {
            $this->add_usage($pkg['id'], 'design', 1, 'post', null, $id);
        }
        if ($source === 'voice') { // ريل على فويس العميل ← بيتخصم ريل (مفيش جلسة تصوير خصمته)
            try {
                $rp = $this->package_for($clientid, 'reel', 1);
                $this->db->update($this->tbl('dse_posts'), ['package_id' => (int) $rp['id']], ['id' => $id]);
                $this->add_usage($rp['id'], 'reel', 1, 'post', null, $id, 'ريل على فويس العميل' . ($rescue ? ' (إنقاذ ميعاد ' . dse_day($rescue['slot_day']) . ')' : ' (بوست طوارئ)'));
            } catch (Exception $e) {
                // مفيش رصيد ريلز ← البوست بيتسجل عادي من غير خصم
            }
        }
        if ($rescue) {
            $this->finish_rescue($rescue, $type === 'design' ? 'design' : ($source === 'voice' ? 'reel_voice' : ($source === 'repost' ? 'repost' : 'reel_film')), $id);
        }
        $feedback = $this->opt('dse_kpi_internal_rating', '1') === '1' && function_exists('site_url')
            ? site_url('dse_studio/rate/p/' . $token) // تقييم من السيستم ← بيتحسب في الـ KPI للمصوّر والمونتير
            : strtr((string) $this->opt('dse_feedback_url', ''), ['{client_code}' => dse_client_code($clientid), '{post_id}' => (string) $id]);
        $this->queue_wa($clientid, 'published', 'published:' . $id, [
            'type' => $type, 'post_url' => $post_url, 'feedback_url' => $feedback,
            'balance' => $pkg ? $this->balance_text($pkg['id']) : '', 'end_date' => $pkg ? $pkg['end_date'] : '',
            'scheduled_at' => $sched ? $when : '',
        ]);
        // سؤال العميل عن رأيه: بلاجين الـ KPI بتبعت لمارينا إيميل الصبح بالفيديوهات اللي نزلت امبارح (مش وقت النشر)
        if ($pkg) {
            $this->check_payment_due($pkg['id']);
        }
        return $id;
    }

    /**
     * حد بوستات الطوارئ اللي مبتتخصمش (ريل قديم / تصميم بدل الريل): dse_emergency_month_max في الشهر و dse_emergency_week_max في الأسبوع (من الأحد)
     * علشان متبقاش عادة بدل ما العميل ييجي يصوّر. الريل على فويس العميل مالوش حد (العميل شارك وبيتخصم). الأدمن يقدر يعدّي الحد.
     */
    public function emergency_usage($clientid, $day = null)
    {
        $day = $day ?: $this->today();
        $ws  = strtotime($day);
        while ((int) date('w', $ws) !== 0) {
            $ws -= 86400;
        }
        $n = function ($a, $b) use ($clientid) {
            return (int) ($this->row('SELECT COUNT(*) n FROM ' . $this->tbl('dse_posts') . " WHERE clientid = ? AND source IN ('repost','sub') AND published_at >= ? AND published_at < ?", [(int) $clientid, $a, $b])['n'] ?? 0);
        };
        return [
            'month' => $n(date('Y-m-01', strtotime($day)), date('Y-m-01', strtotime(date('Y-m-01', strtotime($day)) . ' +1 month'))),
            'week' => $n(date('Y-m-d', $ws), date('Y-m-d', $ws + 7 * 86400)),
            'month_max' => max(0, (int) $this->opt('dse_emergency_month_max', 4)), 'week_max' => max(0, (int) $this->opt('dse_emergency_week_max', 1)),
        ];
    }

    private function check_emergency_limit($clientid, $day)
    {
        if (function_exists('is_admin') && is_admin()) {
            return; // الأدمن بيعدّي الحد
        }
        $u   = $this->emergency_usage($clientid, $day);
        $why = $u['week'] >= $u['week_max'] ? 'الأسبوع ده (' . $u['week'] . ' من ' . $u['week_max'] . ')' : ($u['month'] >= $u['month_max'] ? 'الشهر ده (' . $u['month'] . ' من ' . $u['month_max'] . ')' : null);
        if ($why) {
            throw new Exception('🚨 العميل خلّص بوستات الطوارئ ' . $why . ' — لازم يصوّر أو يبعت فويس (الريل على الفويس مالوش حد). كلّموا مارينا تزن عليه، أو الأدمن يعدّيها.');
        }
    }

    // =================================================================
    // إنقاذ ميعاد الريل: العميل معندوش تصوير ← سكربت يسجّل عليه فويس ← وإلا تصميم بداله
    // (علشان الميعاد ينزل دايمًا: مادونا ماتتحاسبش على عميل مصوّرش، ومارينا تزن عليه)
    // =================================================================
    public static function rescue_statuses()
    {
        return ['open' => '⏳ مستني فويس أو تصوير', 'voice' => '🎙 الفويس وصل — اعمل الريل', 'filmed' => '🎬 صوّر / هيصوّر', 'design' => '🎨 نزّل تصميم بدل الريل',
            'done' => '✅ نزل', 'cancelled' => 'اتلغى'];
    }

    public function rescue($id)
    {
        $this->ensure_renewal_columns();
        $r = $this->row('SELECT * FROM ' . $this->tbl('dse_slot_rescue') . ' WHERE id = ?', [(int) $id]);
        if (!$r) {
            throw new Exception('الميعاد ده مش موجود');
        }
        return $r;
    }

    /** المواعيد اللي محتاجة إنقاذ (المفتوحة + آخر أسبوع) */
    public function rescues($clientid = null, $open_only = false)
    {
        $this->ensure_renewal_columns();
        if (!$this->db->table_exists($this->tbl('dse_slot_rescue'))) {
            return [];
        }
        $w = $open_only ? "r.status IN ('open','voice','filmed','design')" : "(r.status IN ('open','voice','filmed','design') OR r.slot_day >= ?)";
        $a = $open_only ? [] : [date('Y-m-d', $this->t() - 7 * 86400)];
        if ($clientid) {
            $w .= ' AND r.clientid = ?';
            $a[] = (int) $clientid;
        }
        $rows = $this->rows('SELECT r.*, ' . $this->name_sql('c') . ' AS company FROM ' . $this->tbl('dse_slot_rescue') . ' r JOIN ' . $this->tbl('clients') . ' c ON c.userid = r.clientid WHERE ' . $w . ' ORDER BY r.slot_day, company', $a);
        foreach ($rows as &$r) {
            // سكربت من كالندر المحتوى قريب من يوم الريل (لو موجود) ← بيتملى في فورم "ابعت السكربت"
            $r['script'] = null;
            if ($this->has_table('dse_content_items')) {
                $best = null;
                foreach ($this->rows('SELECT topic, script, publish_date FROM ' . $this->tbl('dse_content_items') . " WHERE clientid = ? AND publish_date BETWEEN ? AND ? AND script IS NOT NULL AND script <> ''",
                    [$r['clientid'], date('Y-m-d', strtotime($r['slot_day'] . ' -7 days')), date('Y-m-d', strtotime($r['slot_day'] . ' +7 days'))]) as $ci) {
                    $gap = abs(strtotime($ci['publish_date']) - strtotime($r['slot_day']));
                    if (!$best || $gap < $best[0]) {
                        $best = [$gap, $ci];
                    }
                }
                $r['script'] = $best ? $best[1] : null;
            }
        }
        unset($r);
        return $rows;
    }

    private function has_table($t)
    {
        return $this->db->table_exists($this->tbl($t));
    }

    /** مين بيزن على العميل (مارينا): الإعداد · وإلا دور "متابعة العملاء" في الـ KPI · وإلا تنبيهات المحتوى */
    public function rescue_chase_ids()
    {
        $ids = array_filter(array_map('intval', preg_split('/[\s,;]+/', (string) $this->opt('dse_rescue_chase_ids', ''))));
        if (!$ids) {
            $roles = json_decode((string) $this->opt('dse_kpi_roles', ''), true) ?: [];
            $ids   = array_map('intval', array_keys(array_filter($roles, function ($r) { return $r === 'account'; })));
        }
        return $ids;
    }

    /** الـ cron (يومي): يفتح إنقاذ لمواعيد الريل الجاية اللي مفيش ليها تصوير جاهز، ويحرّك المفتوح (آخر يوم للفويس ← تصميم) */
    public function check_slot_rescue()
    {
        $this->ensure_renewal_columns();
        if (!$this->has_table('dse_slot_rescue')) {
            return [];
        }
        $new  = [];
        $days = max(1, (int) $this->opt('dse_rescue_days', 3));
        $add  = function ($id) use (&$new) { if ($id) { $new[] = $id; } };
        // 1) مواعيد جديدة محتاجة إنقاذ
        foreach ($this->content_runway() as $r) {
            if ($r['type'] !== 'reel' || !$r['from_schedule'] || $r['reels_left'] <= 0) {
                continue;
            }
            $stock = $r['ready'];
            for ($d = 0; $d <= $days; $d++) {
                $day = date('Y-m-d', strtotime($this->today() . ' +' . $d . ' days'));
                if (($r['slots'][(int) date('w', strtotime($day))] ?? null) !== 'reel' || $this->posted_on($r['clientid'], 'reel', $day) || $this->is_paused($r['clientid'], $day)) {
                    continue;
                }
                if ($stock > 0) {
                    $stock--;
                    continue;
                }
                if ($r['next_session'] && substr($r['next_session'], 0, 10) < $day) {
                    continue; // جاي يصوّر قبل الميعاد
                }
                if ($this->row('SELECT id FROM ' . $this->tbl('dse_slot_rescue') . ' WHERE clientid = ? AND slot_day = ?', [$r['clientid'], $day])) {
                    continue;
                }
                $deadline = max($this->today(), date('Y-m-d', strtotime($day . ' -1 day')));
                $this->db->insert($this->tbl('dse_slot_rescue'), ['clientid' => $r['clientid'], 'slot_day' => $day, 'deadline' => $deadline, 'status' => 'open', 'created_at' => $this->now()]);
                $rid = (int) $this->db->insert_id();
                $add($this->add_alert($r['clientid'], 'rescue_script', 'rescue:' . $rid . ':script',
                    $r['company'] . ' — ميعاد ريل ' . dse_day($day) . ' ومفيش تصوير جاهز 🎙' . "\n"
                    . 'ابعتله سكربت يسجّل عليه فويس (من "نزل على السوشيال" ← مواعيد محتاجة إنقاذ) — آخر ميعاد للفويس ' . dse_day($deadline) . '.' . "\n"
                    . 'لو الفويس مجاش: نزّل تصميم بدل الريل (مش بيتخصم من رصيده) والميعاد بيتحسبلك.'));
                $add($this->add_alert($r['clientid'], 'rescue_chase', 'rescue:' . $rid . ':chase',
                    $r['company'] . ' — زنّي عليه 📞 ميعاد الريل ' . dse_day($day) . ' ومعندوش تصوير.' . "\n"
                    . 'يا يحجز ييجي يصوّر قبلها، يا يسجّل الفويس على السكربت اللي هيوصله لحد ' . dse_day($deadline) . '.' . "\n"
                    . 'لو مبعتش هينزل تصميم بدل الريل — ومؤشر "الريل نزل ريل" بيتحسب على كده (دوسي "📞 كلّمته" بعد ما تكلميه).'));
            }
        }
        // 2) المفتوح: صوّر؟ · آخر يوم للفويس · يوم الريل ومفيش فويس ← تصميم
        foreach ($this->rows('SELECT * FROM ' . $this->tbl('dse_slot_rescue') . " WHERE status = 'open'") as $x) {
            $c = $this->client($x['clientid']);
            if ($this->row('SELECT id FROM ' . $this->tbl('dse_sessions') . " WHERE clientid = ? AND ((status = 'done' AND start_at >= ?) OR (status = 'booked' AND start_at < ?)) LIMIT 1", [$x['clientid'], $x['created_at'], $x['slot_day'] . ' 00:00:00'])) {
                $this->set_rescue($x, 'filmed', 'العميل صوّر / حجز قبل الميعاد');
                continue;
            }
            if ($this->today() >= $x['slot_day']) {
                $this->set_rescue($x, 'design', 'الفويس مجاش لحد يوم الريل');
                $add($this->add_alert($x['clientid'], 'rescue_design', 'rescue:' . $x['id'] . ':design',
                    $c['company'] . ' — مفيش فويس ولا تصوير 🎨 نزّلي تصميم بدل ريل ' . dse_day($x['slot_day']) . '.' . "\n" . 'سجّليه عادي كتصميم في "نزل على السوشيال" — مش هيتخصم من رصيد تصميماته والميعاد بيتحسبلك.', 'urgent'));
            } elseif ($this->today() >= $x['deadline']) {
                $add($this->add_alert($x['clientid'], 'rescue_chase', 'rescue:' . $x['id'] . ':last',
                    $c['company'] . ' — النهارده آخر يوم للفويس 🎙 (ريل ' . dse_day($x['slot_day']) . ')' . ($x['voice_at'] ? '' : ' ولسه مبعتش') . ' — كلّميه دلوقتي.', 'urgent'));
            }
        }
        return $new;
    }

    /** حركة على الميعاد: send_script · chased · voice · filmed · design · cancel */
    public function rescue_action($id, $action, array $in = [])
    {
        $x = $this->rescue($id);
        if (in_array($x['status'], ['done', 'cancelled'], true)) {
            throw new Exception('الميعاد ده اتقفل خلاص');
        }
        $note = trim((string) ($in['note'] ?? ''));
        switch ($action) {
            case 'send_script':
                $body = trim((string) ($in['body'] ?? ''));
                if ($body === '') {
                    throw new Exception('اكتب السكربت اللي هيسجّل عليه');
                }
                $c = $this->client($x['clientid']);
                $this->queue_wa($x['clientid'], 'voice_request', 'voice_request:' . $x['id'] . ':' . $this->t(), [
                    'client_name' => $c['company'], 'slot_day' => $x['slot_day'], 'deadline' => $x['deadline'], 'title' => trim((string) ($in['title'] ?? '')), 'body' => $body,
                ], true);
                $this->db->update($this->tbl('dse_slot_rescue'), ['script_sent_at' => $this->now(), 'script_sent_by' => $this->staff_id()], ['id' => $x['id']]);
                $this->close_rescue_alerts($x['id'], 'script', 'السكربت اتبعت للجروب');
                return '📨 السكربت اتبعت لجروب العميل — آخر ميعاد للفويس ' . dse_day($x['deadline']);
            case 'chased':
                $this->db->update($this->tbl('dse_slot_rescue'), ['chased_at' => $this->now(), 'chased_by' => $this->staff_id(), 'note' => $note !== '' ? mb_substr($note, 0, 255) : $x['note']], ['id' => $x['id']]);
                $this->close_rescue_alerts($x['id'], 'chase', 'كلّمته' . ($note !== '' ? ': ' . $note : ''));
                $this->close_rescue_alerts($x['id'], 'last', 'كلّمته' . ($note !== '' ? ': ' . $note : ''));
                return '📞 اتسجل إنك كلّمته';
            case 'voice':
                $this->db->update($this->tbl('dse_slot_rescue'), ['voice_at' => $this->now()], ['id' => $x['id']]);
                $this->set_rescue($x, 'voice', 'الفويس وصل');
                return '🎙 الفويس وصل — اعمل عليه الريل ونزّله كريل عادي (بيتخصم ريل من رصيده)';
            case 'filmed':
                $this->set_rescue($x, 'filmed', 'هيصوّر / صوّر' . ($note !== '' ? ': ' . $note : ''));
                return '🎬 اتسجل إنه هيصوّر';
            case 'design':
                $this->set_rescue($x, 'design', 'تصميم بدل الريل' . ($note !== '' ? ': ' . $note : ''));
                return '🎨 تمام — نزّل تصميم يوم ' . dse_day($x['slot_day']) . ' (مش هيتخصم من رصيد التصميمات)';
            case 'cancel':
                if ($note === '') {
                    throw new Exception('اكتب ليه بتلغيه');
                }
                $this->db->update($this->tbl('dse_slot_rescue'), ['status' => 'cancelled', 'note' => mb_substr($note, 0, 255), 'resolved_at' => $this->now()], ['id' => $x['id']]);
                $this->close_rescue_alerts($x['id'], null, 'اتلغى: ' . $note);
                return 'الميعاد اتشال من الإنقاذ';
        }
        throw new Exception('حركة غلط');
    }

    private function set_rescue(array $x, $status, $why)
    {
        $this->db->update($this->tbl('dse_slot_rescue'), ['status' => $status], ['id' => $x['id']]);
        if (in_array($status, ['voice', 'filmed'], true)) {
            $this->close_rescue_alerts($x['id'], null, $why);
        } elseif ($status === 'design') {
            foreach (['script', 'chase', 'last'] as $k) {
                $this->close_rescue_alerts($x['id'], $k, $why);
            }
        }
    }

    /** إنقاذ مفتوح للعميل في اليوم ده (أو قبله بيومين لو اتأخر) */
    private function rescue_for_post($clientid, $day)
    {
        if (!$this->has_table('dse_slot_rescue')) {
            return null;
        }
        return $this->row('SELECT * FROM ' . $this->tbl('dse_slot_rescue') . " WHERE clientid = ? AND status IN ('open','voice','filmed','design') AND slot_day BETWEEN ? AND ? ORDER BY slot_day LIMIT 1",
            [(int) $clientid, date('Y-m-d', strtotime($day . ' -2 days')), $day]) ?: null;
    }

    private function finish_rescue(array $x, $outcome, $post_id)
    {
        $this->db->update($this->tbl('dse_slot_rescue'), ['status' => 'done', 'outcome' => $outcome, 'post_id' => (int) $post_id, 'resolved_at' => $this->now()], ['id' => $x['id']]);
        $this->close_rescue_alerts($x['id'], null, ['design' => 'نزل تصميم بدل الريل', 'reel_voice' => 'نزل ريل على الفويس', 'reel_film' => 'نزل ريل', 'repost' => 'نزل ريل قديم (طوارئ)'][$outcome]);
    }

    private function close_rescue_alerts($rid, $kind, $why)
    {
        $this->db->query('UPDATE ' . $this->tbl('dse_alerts') . ' SET handled_at = ?, handled_by = ?, resolution = ? WHERE handled_at IS NULL AND dedupe_key ' . ($kind ? '= ?' : 'LIKE ?'),
            [$this->now(), $this->staff_id(), mb_substr($why, 0, 500), $kind ? 'rescue:' . (int) $rid . ':' . $kind : 'rescue:' . (int) $rid . ':%']);
    }

    // =================================================================
    // متابعة التحصيل (مارينا): الفواتير اللي محتاجة تتحصل ← إيميل + جرس + واتساب
    // كل كام يوم شغل · الجمعة والسبت أجازة · من 9 لـ 5 بتوقيت القاهرة · والمد بيفكّرها لما ميعاده ييجي
    // =================================================================
    /** الوقت بتوقيت القاهرة */
    public function cairo($fmt)
    {
        $d = new DateTime('@' . $this->t());
        $d->setTimezone(new DateTimeZone('Africa/Cairo'));
        return $d->format($fmt);
    }

    private function weekend()
    {
        return array_map('intval', array_filter(explode(',', (string) ($this->opt('dse_kpi_weekend', '') ?: '5,6')), 'strlen'));
    }

    /** كام يوم شغل بين تاريخين (من غير الجمعة والسبت) */
    private function workdays_between($a, $b)
    {
        $n = 0;
        for ($t = strtotime($a . ' +1 day'); $t <= strtotime($b); $t += 86400) {
            if (!in_array((int) date('w', $t), $this->weekend(), true)) {
                $n++;
            }
        }
        return $n;
    }

    public function collect_staff_ids()
    {
        $ids = array_filter(array_map('intval', preg_split('/[\s,;]+/', (string) $this->opt('dse_collect_staff_ids', ''))));
        return $ids ?: $this->rescue_chase_ids();
    }

    /** الفواتير اللي عليها فلوس (متدفعتش / جزء / متأخرة) وميعادها جه أو قرّب — مع حالة المتابعة */
    public function collections($all = false)
    {
        $this->ensure_renewal_columns();
        $today  = $this->cairo('Y-m-d');
        $before = max(0, (int) $this->opt('dse_collect_before_days', 2));
        $out    = [];
        $hasdue = $this->db->field_exists('duedate', $this->tbl('invoices'));
        // 2.10.2: الباقي على الباقات بس — باقة شغالة (أو خلصت من أقل من dse_collect_max_age يوم) واتدفع جزء وعليها الباقي.
        // الفواتير اللي اتعملت في Perfex بإيدها ومش مربوطة بباقة مش هنا، والباقات اللي لسه مادفعتش (تجديد مستني) في "محتاج يجدد".
        $recent = date('Y-m-d', strtotime($today . ' -' . max(7, (int) $this->opt('dse_collect_max_age', 60)) . ' days'));
        $pkginv = [];
        foreach ($this->rows('SELECT x.invoice_id FROM ' . $this->tbl('dse_package_invoices') . ' x JOIN ' . $this->tbl('dse_packages') . " p ON p.id = x.package_id WHERE p.historic = 0 AND (p.status = 'active' OR (p.status = 'expired' AND p.end_date >= ?))", [$recent]) as $r) {
            $pkginv[(int) $r['invoice_id']] = true;
        }
        foreach ($this->rows('SELECT i.id, i.clientid, i.prefix, i.number, i.total, i.status, i.date AS inv_date, ' . ($hasdue ? 'COALESCE(i.duedate, i.date)' : 'i.date') . ' AS due, ' . $this->name_sql('c') . ' AS company
              FROM ' . $this->tbl('invoices') . ' i JOIN ' . $this->tbl('clients') . ' c ON c.userid = i.clientid WHERE i.status IN (1,3,4) ORDER BY due, i.id') as $i) {
            if (!isset($pkginv[(int) $i['id']])) {
                continue;
            }
            if ($this->row('SELECT id FROM ' . $this->tbl('dse_collect') . ' WHERE invoice_id = ? AND ignored = 1', [(int) $i['id']])) {
                continue; // اتشالت من المتابعة (مش هتتحصل)
            }
            $left = round((float) $i['total'] - $this->invoice_paid_amount($i['id']), 2);
            if ($left <= 0.5 || !$i['due']) {
                continue;
            }
            $due = substr($i['due'], 0, 10);
            if (!$all && $due > date('Y-m-d', strtotime($today . ' +' . $before . ' days'))) {
                continue;
            }
            $st  = $this->row('SELECT * FROM ' . $this->tbl('dse_collect') . ' WHERE invoice_id = ?', [(int) $i['id']]) ?: [];
            $pk  = $this->row('SELECT p.name, p.start_date, p.end_date FROM ' . $this->tbl('dse_package_invoices') . ' x JOIN ' . $this->tbl('dse_packages') . ' p ON p.id = x.package_id WHERE x.invoice_id = ? LIMIT 1', [(int) $i['id']]);
            $late = (int) round((strtotime($today) - strtotime($due)) / 86400);
            $snz  = $st['snooze_until'] ?? null;
            $dup  = null;
            $out[] = $i + [
                'dup' => $dup, 'on_package' => isset($pkginv[(int) $i['id']]),
                'left' => $left, 'due' => $due, 'late' => $late, 'state' => $st, 'package' => $pk ?: null,
                'code' => trim(($i['prefix'] ?? '') . str_pad((string) $i['number'], 6, '0', STR_PAD_LEFT)),
                'snoozed' => $snz && $snz > $today, 'snooze_due' => $snz && $snz <= $today,
            ];
            $out[count($out) - 1]['msg'] = $this->collect_client_text($out[count($out) - 1]);
        }
        return $out;
    }

    // =================================================================
    // 2.9.0 وقف العميل (مؤقت لحد تاريخ / خالص) — مبيتحسبش على الفريق
    // =================================================================
    /** تنبيهات الشغل اللي بتسكت لما العميل واقف (الفلوس والتحصيل بيكمّلوا) */
    public static $pause_quiet = ['client_inactive', 'no_content', 'package_ending', 'renewal_due', 'rating_missing', 'rating_ask', 'rescue_script', 'rescue_chase', 'rescue_design', 'plan_review', 'plan_returned', 'no_group'];
    private $pause_cache = null;

    private function pauses_all()
    {
        if ($this->pause_cache === null) {
            $this->pause_cache = [];
            if ($this->has_table('dse_client_pauses')) {
                foreach ($this->rows('SELECT * FROM ' . $this->tbl('dse_client_pauses') . ' ORDER BY start_date, id') as $r) {
                    $this->pause_cache[(int) $r['clientid']][] = $r;
                }
            }
        }
        return $this->pause_cache;
    }

    /** العميل واقف في اليوم ده (أو في أي يوم من الفترة لو اديت $to)؟ ← الوقفة نفسها */
    public function is_paused($clientid, $day = null, $to = null)
    {
        $day = $day ?: $this->today();
        $to  = $to ?: $day;
        foreach ($this->pauses_all()[(int) $clientid] ?? [] as $r) {
            if ($r['start_date'] <= $to && ($r['end_date'] === null || $r['end_date'] === '' || $r['end_date'] >= $day)) {
                return $r;
            }
        }
        return null;
    }

    public function client_pauses($clientid)
    {
        return array_reverse($this->pauses_all()[(int) $clientid] ?? []);
    }

    /** العملاء الواقفين النهارده */
    public function paused_clients()
    {
        $out = [];
        foreach ($this->pauses_all() as $cid => $rows) {
            if ($r = $this->is_paused($cid)) {
                $out[] = $r + ['company' => $this->client($cid)['company']];
            }
        }
        return $out;
    }

    /**
     * وقّف العميل (الأدمن بس): from (افتراضي النهارده) · until (فاضي = خالص، مش هيكمل) · reason (أسباب الخسارة) · note (لازم).
     * بيقفل تنبيهات الشغل المفتوحة عليه ومواعيد الإنقاذ، والوقف الخالص بيعلّمه "مش هيجدد" (مفيش تجديد تلقائي).
     */
    public function pause_client($clientid, array $in)
    {
        $this->ensure_renewal_columns();
        $c     = $this->client($clientid);
        $from  = (string) ($in['from'] ?? '') ?: $this->today();
        $until = trim((string) ($in['until'] ?? ''));
        $note  = trim((string) ($in['note'] ?? ''));
        $why   = (string) ($in['reason'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || ($until !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) || $until < $from))) {
            throw new Exception('التواريخ غلط — "لحد" لازم تبقى بعد "من"');
        }
        if ($from < date('Y-m-d', strtotime($this->today() . ' -60 days'))) {
            throw new Exception('أقصى حاجة بأثر رجعي 60 يوم');
        }
        if (!isset(dse_churn_reasons()[$why])) {
            throw new Exception('اختار السبب');
        }
        if ($note === '') {
            throw new Exception('اكتب حصل إيه بالظبط');
        }
        if ($this->is_paused($clientid, $from, $until ?: '9999-12-31')) {
            throw new Exception($c['company'] . ' واقف أصلًا في الفترة دي — رجّعه الأول أو عدّل الوقفة');
        }
        $this->db->insert($this->tbl('dse_client_pauses'), [
            'clientid' => (int) $clientid, 'start_date' => $from, 'end_date' => $until ?: null, 'reason' => $why, 'note' => mb_substr($note, 0, 255),
            'created_by' => $this->staff_id(), 'created_at' => $this->now(),
        ]);
        $this->pause_cache = null;
        // تنبيهات الشغل المفتوحة عليه ← تتقفل · مواعيد الإنقاذ من أول الوقف ← تتلغي
        $this->db->query('UPDATE ' . $this->tbl('dse_alerts') . " SET handled_at = ?, resolution = ? WHERE clientid = ? AND handled_at IS NULL AND alert_key IN ('" . implode("','", self::$pause_quiet) . "')",
            [$this->now(), 'العميل واقف', (int) $clientid]);
        if ($this->has_table('dse_slot_rescue')) {
            $this->db->query('UPDATE ' . $this->tbl('dse_slot_rescue') . " SET status = 'cancelled', note = ?, resolved_at = ? WHERE clientid = ? AND status IN ('open','voice','design') AND slot_day >= ?" . ($until ? ' AND slot_day <= ?' : ''),
                array_merge(['العميل واقف', $this->now(), (int) $clientid, $from], $until ? [$until] : []));
        }
        if ($until === '') {
            $this->set_renewal_status($clientid, 'lost', $note, $why === 'pause' ? null : $why);
        }
        return $until === '' ? $c['company'] . ' وقف خالص من ' . dse_day($from) . ' — مبقاش بيتحسب على حد ومفيش تجديد تلقائي'
            : $c['company'] . ' واقف من ' . dse_day($from) . ' لحد ' . dse_day($until) . ' — مبيتحسبش على حد في الفترة دي';
    }

    /** رجّع العميل (الوقفة بتخلص امبارح) — ولو الوقفة لسه مبدأتش بتتلغي */
    public function resume_client($clientid)
    {
        $r = $this->is_paused($clientid) ?: $this->row('SELECT * FROM ' . $this->tbl('dse_client_pauses') . ' WHERE clientid = ? AND start_date > ? ORDER BY start_date LIMIT 1', [(int) $clientid, $this->today()]);
        if (!$r) {
            throw new Exception('العميل مش واقف');
        }
        if ($r['start_date'] >= $this->today()) {
            $this->db->delete($this->tbl('dse_client_pauses'), ['id' => (int) $r['id']]); // وقفة لسه مبدأتش
        } else {
            $this->db->update($this->tbl('dse_client_pauses'), ['end_date' => date('Y-m-d', strtotime($this->today() . ' -1 day')), 'ended_by' => $this->staff_id()], ['id' => (int) $r['id']]);
        }
        $this->pause_cache = null;
        $x = $this->row('SELECT renewal_status FROM ' . $this->tbl('dse_clients') . ' WHERE clientid = ?', [(int) $clientid]);
        if (($x['renewal_status'] ?? '') === 'lost' && ($r['end_date'] ?? null) === null) {
            $this->set_renewal_status($clientid, '', 'رجع بعد الوقف');
        }
        return $this->client($clientid)['company'] . ' رجع — بيتحسب من النهارده';
    }

    /** فواتير العميل اللي محتاجة تتحصل (لصفحة العميل) */
    public function client_collections($clientid)
    {
        return array_values(array_filter($this->collections(true), function ($x) use ($clientid) { return (int) $x['clientid'] === (int) $clientid; }));
    }

    /**
     * 2.8.0 التجديد التلقائي — آخر يوم في الباقة (أو قبله بـ dse_autorenew_before_days):
     * باقة جديدة بنفس الرصيد والسعر والخدمات الشهرية (بتبدأ اليوم اللي بعد نهاية القديمة) + فاتورة استحقاقها أول يوم في الجديدة،
     * بتتبعت للعميل (إيميل Perfex + جروب الواتساب) وتنزل في متابعة التحصيل + تنبيه لمارينا.
     * مبيجددش: "مش هيجدد" · باقة قديمة (قبل السيستم) · سعرها صفر · باقة خلصت قبل ما الميزة تشتغل · اتجددت قبل كده (حتى لو التجديد اتلغى).
     */
    public function auto_renew($force = false)
    {
        $this->ensure_renewal_columns();
        if ($this->opt('dse_autorenew_enabled', '0') !== '1') {
            return [];
        }
        $today = $this->cairo('Y-m-d');
        if (!$force) {
            [$h1, $h2] = array_map('intval', explode('-', (string) ($this->opt('dse_collect_hours', '') ?: '9-17')) + [1 => 17]);
            $h = (int) $this->cairo('G');
            if (in_array((int) $this->cairo('w'), $this->weekend(), true) || $h < $h1 || $h >= $h2 || $this->opt('dse_autorenew_last_run', '') === $today) {
                return [];
            }
        }
        update_option('dse_autorenew_last_run', $today);
        $since = (string) $this->opt('dse_autorenew_since', '');
        if ($since === '') { // أول مرة: من النهارده وبس — مفيش تجديد بأثر رجعي للباقات اللي خلصت قبل كده
            $since = $today;
            update_option('dse_autorenew_since', $since);
        }
        $this->sync_all_packages();
        $upto = date('Y-m-d', strtotime($today . ' +' . max(0, (int) $this->opt('dse_autorenew_before_days', 0)) . ' days'));
        $out  = [];
        foreach ($this->last_packages() as $cid => $p) {
            if (!in_array($p['status'], ['active', 'expired'], true) || (int) $p['historic'] === 1 || (float) $p['price'] <= 0 || $p['end_date'] > $upto || $p['end_date'] < $since) {
                continue;
            }
            $x = $this->row('SELECT renewal_status FROM ' . $this->tbl('dse_clients') . ' WHERE clientid = ?', [$cid]);
            if (($x['renewal_status'] ?? '') === 'lost' || $this->is_paused($cid, $p['end_date']) || $this->is_paused($cid) || $this->row('SELECT id FROM ' . $this->tbl('dse_package_events') . " WHERE event = 'renew' AND note = ?", ['تجديد من باقة #' . $p['id']])) {
                continue;
            }
            try {
                $out[] = $this->auto_renew_one($p);
            } catch (Exception $e) {
                if (function_exists('log_message')) {
                    log_message('error', 'dse_studio auto renew #' . $p['id'] . ': ' . $e->getMessage());
                }
            }
        }
        return $out;
    }

    private function auto_renew_one(array $p)
    {
        $start = date('Y-m-d', strtotime($p['end_date'] . ' +1 day'));
        $id    = $this->renew_package($p['id'], ['start_date' => $start]);
        $np    = $this->package($id);
        $c     = $this->client($p['clientid']);
        if ((float) $np['price'] < 0.5) { // الباقة كانت خدمات مرة واحدة بس (ويب سايت…) ← مفيش حاجة تتجدد
            $this->db->update($this->tbl('dse_packages'), ['status' => 'cancelled'], ['id' => $id]);
            return ['package' => $id, 'invoice' => null, 'alert' => null];
        }
        $inv  = $this->create_package_invoice($np, (float) $np['price'], 'فاتورة تجديد', $start);
        $ir   = $this->row('SELECT * FROM ' . $this->tbl('invoices') . ' WHERE id = ?', [$inv]) ?: [];
        $code = trim(($ir['prefix'] ?? '') . str_pad((string) ($ir['number'] ?? $inv), 6, '0', STR_PAD_LEFT));
        $link = !empty($ir['hash']) && function_exists('site_url') ? site_url('invoice/' . $inv . '/' . $ir['hash']) : '';
        $how  = [];
        if ($this->opt('dse_autorenew_email', '1') === '1') { // إيميل Perfex للعميل (بالـ PDF)
            $im = $this->perfex_model('invoices_model');
            if ($im && method_exists($im, 'send_invoice_to_client')) {
                try {
                    if ($im->send_invoice_to_client($inv)) {
                        $how[] = 'إيميل';
                    }
                } catch (Throwable $e) {
                    if (function_exists('log_message')) {
                        log_message('error', 'dse_studio renewal invoice email #' . $inv . ': ' . $e->getMessage());
                    }
                }
            }
        }
        if ($this->opt('dse_autorenew_wa', '1') === '1' && $this->opt('dse_wa_enabled', '0') === '1') {
            $ok = $this->queue_wa($p['clientid'], 'renewal_invoice', 'renewinv:' . $inv, [
                'client_name' => $c['company'], 'package_name' => $p['name'], 'end_date' => $p['end_date'], 'start_date' => $np['start_date'], 'new_end' => $np['end_date'],
                'invoice' => $code, 'amount' => (float) $np['price'], 'due' => $start, 'late' => '0', 'invoice_link' => $link,
            ]);
            if ($ok) {
                $how[] = 'واتساب الجروب';
            }
        }
        $aid = $this->add_alert($p['clientid'], 'renewal_invoice', 'renewinv:' . $inv,
            $c['company'] . ' — باقة "' . $p['name'] . '" خلصت ' . dse_day($p['end_date']) . ' واتجددت لوحدها (' . dse_day($np['start_date']) . ' ← ' . dse_day($np['end_date']) . ').'
            . ' فاتورة ' . $code . ' بـ ' . dse_money($np['price']) . ' استحقاقها ' . dse_day($start) . ($how ? ' — اتبعتت للعميل (' . implode(' + ', $how) . ')' : ' — ماتبعتتش للعميل، ابعتها من صفحة التحصيل') . '.'
            . ' تابعي تحصيلها من "متابعة التحصيل". لو العميل مش هيجدد: الغي الباقة الجديدة من صفحته والفاتورة بتتلغي معاها.');
        if ($aid) {
            $this->db->update($this->tbl('dse_alerts'), ['handled_at' => $this->now(), 'resolution' => 'تجديد تلقائي — المتابعة في صفحة التحصيل'], ['id' => $aid]);
        }
        return ['package' => $id, 'invoice' => $inv, 'alert' => $aid, 'sent' => $how];
    }

    /**
     * 2.10.2 "محتاج يجدد" لمارينا: باقة خلصت ومجددش (لحد dse_collect_max_age يوم) + تجديد اتعمل ولسه مادفعش.
     * مش فيها: "مش هيجدد" · العميل الواقف · الباقات القديمة اللي قبل السيستم.
     */
    public function renew_watch()
    {
        $this->ensure_renewal_columns();
        $today = $this->today();
        $max   = max(7, (int) $this->opt('dse_collect_max_age', 60));
        $out   = [];
        foreach ($this->renewals('open') as $r) {
            if (!$r['ended'] || $r['historic'] || $r['days'] > $max || $this->is_paused($r['clientid'])) {
                continue;
            }
            $out[] = ['clientid' => $r['clientid'], 'company' => $r['company'], 'kind' => 'ended', 'package' => $r['package']['name'], 'date' => $r['package']['end_date'],
                'days' => $r['days'], 'status' => $r['renewal_status'], 'note' => $r['renewal_note'], 'left' => 0.0];
        }
        foreach ($this->rows('SELECT * FROM ' . $this->tbl('dse_packages') . " WHERE status = 'pending' AND historic = 0 AND start_date <= ? ORDER BY start_date", [date('Y-m-d', strtotime($today . ' +7 days'))]) as $p) {
            if ($this->is_paused($p['clientid'])) {
                continue;
            }
            $left = max(0, (float) $p['price'] - $this->package_paid_amount($p));
            $out[] = ['clientid' => (int) $p['clientid'], 'company' => $this->client($p['clientid'])['company'], 'kind' => 'pending', 'package' => $p['name'], 'date' => $p['start_date'],
                'days' => (int) round((strtotime($today) - strtotime($p['start_date'])) / 86400), 'status' => '', 'note' => null, 'left' => $left, 'package_id' => (int) $p['id']];
        }
        foreach ($out as &$r) {
            $r['text'] = mb_substr($this->renew_line($r), mb_strlen($r['company']) + 3);
        }
        unset($r);
        return $out;
    }

    public function renew_line(array $r)
    {
        return $r['company'] . ' — ' . ($r['kind'] === 'ended'
            ? 'باقة "' . $r['package'] . '" خلصت ' . dse_day($r['date']) . ($r['days'] > 0 ? ' (من ' . $r['days'] . ' يوم)' : '') . ' ومجددش' . ($r['status'] === 'contacted' ? ' · اتكلمنا' : ($r['status'] === 'later' ? ' · هيرد بعدين' : ''))
            : 'التجديد "' . $r['package'] . '" ' . ($r['days'] >= 0 ? 'بدأ ' : 'بيبدأ ') . dse_day($r['date']) . ' ومستني الدفع (' . dse_money($r['left']) . ')');
    }

    /** باقات اتجددت لوحدها (التجديد التلقائي) ولسه مادفعتش ولا اتحجز عليها — للرجوع فيها */
    public function auto_renewed_pending()
    {
        $out = [];
        foreach ($this->rows('SELECT DISTINCT p.* FROM ' . $this->tbl('dse_packages') . ' p JOIN ' . $this->tbl('dse_package_invoices') . " x ON x.package_id = p.id AND x.note = 'فاتورة تجديد'
            WHERE p.status = 'pending' ORDER BY p.start_date") as $p) { // "فاتورة تجديد" = اتعملت من التجديد التلقائي بس
            if ($this->package_paid_amount($p) < 0.01 && !$this->row('SELECT id FROM ' . $this->tbl('dse_sessions') . " WHERE package_id = ? AND status <> 'cancelled' LIMIT 1", [(int) $p['id']])) {
                $out[] = $p + ['company' => $this->client($p['clientid'])['company']];
            }
        }
        return $out;
    }

    /** الغي التجديدات التلقائية اللي مادفعتش (الباقة "ملغية" وفاتورتها "ملغية" في Perfex — مفيش مسح) */
    public function undo_auto_renewals()
    {
        $n = 0;
        foreach ($this->auto_renewed_pending() as $p) {
            $this->cancel_package($p['id'], 'mistake');
            $this->db->insert($this->tbl('dse_package_events'), ['package_id' => $p['id'], 'event' => 'fix', 'note' => 'اتلغى: رجوع عن التجديد التلقائي', 'staff_id' => $this->staff_id(), 'created_at' => $this->now()]);
            $n++;
        }
        return $n ? 'اتلغى ' . $n . ' تجديد تلقائي وفواتيرهم بقت "ملغية" في Perfex' : 'مفيش تجديدات تلقائية مستنية';
    }

    /** نص سطر الفاتورة في الملخص */
    public function collect_line(array $x)
    {
        $when = $x['late'] > 0 ? 'متأخرة ' . $x['late'] . ' يوم (استحقاقها كان ' . dse_day($x['due']) . ')' : ($x['late'] === 0 ? 'استحقاقها النهارده' : 'استحقاقها ' . dse_day($x['due']) . ' (بعد ' . -$x['late'] . ' يوم)');
        $line = $x['company'] . ' — فاتورة ' . $x['code'] . ' · الباقي ' . dse_money($x['left']) . ' · ' . $when;
        if ($x['snooze_due']) {
            $line .= "\n   ⏰ ميعاد المد اللي سجلتيه (" . dse_day($x['state']['snooze_until']) . ') جه' . (!empty($x['state']['snooze_note']) ? ' — "' . $x['state']['snooze_note'] . '"' : '') . ' — كلّميه تاني';
        }
        if ($x['package']) {
            $line .= "\n   باقة " . $x['package']['name'] . ' (' . dse_day($x['package']['start_date']) . ' ← ' . dse_day($x['package']['end_date']) . ')';
        }
        return $line;
    }

    /** رسالة العميل الجاهزة (بروفيشنال) — بتتبعت لجروبه أو تتنسخ */
    public function collect_client_text(array $x)
    {
        return dse_wa_text('invoice_reminder', [
            'client_name' => $x['company'], 'invoice' => $x['code'], 'amount' => $x['left'], 'due' => $x['due'], 'late' => (string) (int) ($x['late'] > 0),
            'package_text' => $x['package'] ? 'الفاتورة دي لباقة ' . $x['package']['name'] . ' (' . dse_day($x['package']['start_date']) . ' ← ' . dse_day($x['package']['end_date']) . ').' : '',
        ]);
    }

    /**
     * الـ cron: مرة في اليوم في ساعات الشغل (القاهرة)، مش الجمعة والسبت.
     * الفاتورة بتظهر في الملخص أول مرة، وبعدين كل (gap + 1) يوم شغل، أو يوم ما ميعاد المد يجي — والمتأجلة لسه ميعادها مجاش مبتظهرش.
     * @return array ['alert' => id|null, 'items' => [...], 'text' => ..., 'wa' => [...]]
     */
    public function run_collections($force = false)
    {
        $this->ensure_renewal_columns();
        if (!$force) {
            if ($this->opt('dse_collect_enabled', '1') !== '1' || in_array((int) $this->cairo('w'), $this->weekend(), true)) {
                return null;
            }
            [$h1, $h2] = array_map('intval', explode('-', (string) ($this->opt('dse_collect_hours', '') ?: '9-17')) + [1 => 17]);
            $h = (int) $this->cairo('G');
            if ($h < $h1 || $h >= $h2 || $this->opt('dse_collect_last_run', '') === $this->cairo('Y-m-d')) {
                return null;
            }
        }
        $today = $this->cairo('Y-m-d');
        update_option('dse_collect_last_run', $today);
        $gap   = max(0, (int) $this->opt('dse_collect_gap_days', 2));
        $pick  = [];
        foreach ($this->collections() as $x) {
            if ($x['snoozed']) {
                continue;
            }
            $last = !empty($x['state']['last_notified_at']) ? substr($x['state']['last_notified_at'], 0, 10) : null;
            if ($last === $today) {
                continue;
            }
            $snooze_hit = $x['snooze_due'] && (!$last || $last < $x['state']['snooze_until']);
            if (!$last || $snooze_hit || $this->workdays_between($last, $today) > $gap) {
                $pick[] = $x;
            }
        }
        // "محتاج يجدد": مع الملخص، وبنفس الإيقاع (بيسيب gap يوم شغل)
        $ren  = [];
        $rlast = (string) $this->opt('dse_collect_renew_last', '');
        if ($rlast === '' || ($rlast !== $today && $this->workdays_between($rlast, $today) > $gap)) {
            $ren = $this->renew_watch();
        }
        if (!$pick && !$ren) {
            return ['alert' => null, 'items' => [], 'renewals' => [], 'text' => '', 'wa' => []];
        }
        if ($ren) {
            update_option('dse_collect_renew_last', $today);
        }
        $total = array_sum(array_column($pick, 'left'));
        $lines = [];
        $cap   = 20; // الواتساب ميبقاش رسالة طويلة — الباقي في الصفحة
        foreach ($pick as $n => $x) {
            if ($n < $cap) {
                $lines[] = ($n + 1) . ') ' . $this->collect_line($x);
            } elseif ($n === $cap) {
                $lines[] = '… و' . (count($pick) - $cap) . ' فاتورة كمان في صفحة التحصيل';
            }
            $row = ['last_notified_at' => $this->now(), 'notify_count' => (int) ($x['state']['notify_count'] ?? 0) + 1];
            if ($x['state']) {
                $this->db->update($this->tbl('dse_collect'), $row, ['invoice_id' => (int) $x['id']]);
            } else {
                $this->db->insert($this->tbl('dse_collect'), $row + ['invoice_id' => (int) $x['id'], 'clientid' => (int) $x['clientid']]);
            }
        }
        $url  = function_exists('admin_url') ? admin_url('dse_studio/collections') : '';
        $rl = [];
        foreach (array_slice($ren, 0, 20) as $n => $r) {
            $rl[] = ($n + 1) . ') ' . $this->renew_line($r);
        }
        if (count($ren) > 20) {
            $rl[] = '… و' . (count($ren) - 20) . ' كمان في صفحة التحصيل';
        }
        $text = '💵 متابعة التحصيل والتجديد — ' . dse_day($today) . "\n\n"
            . ($pick ? '💵 الباقي على الباقات: ' . count($pick) . ' (' . dse_money($total) . ')' . "\n\n" . implode("\n\n", $lines) . "\n\n" : '')
            . ($ren ? '🔄 محتاج يجدد: ' . count($ren) . "\n\n" . implode("\n", $rl) . "\n\n" : '')
            . 'كلّمي كل عميل بذوق — الرسايل الجاهزة في صفحة التحصيل' . ($url ? ': ' . $url : '') . "\n"
            . 'سجّلي إنك كلّمتيه، أو اتفقي على مد لحد ' . max(1, (int) $this->opt('dse_collect_max_snooze', 7)) . ' أيام — ولما ميعاده ييجي هفكّرك.';
        $aid = $this->add_alert(null, 'collect_digest', 'collect:' . $today, $text, 'normal');
        if ($aid) {
            $this->db->update($this->tbl('dse_alerts'), ['handled_at' => $this->now(), 'resolution' => 'ملخص التحصيل — اتبعت إيميل وواتساب'], ['id' => $aid]); // مش تنبيه بيستنى حد يقفله
        }
        return ['alert' => $aid ?: null, 'items' => $pick, 'renewals' => $ren, 'text' => $text, 'wa' => $this->send_staff_wa('collect', $text)];
    }

    /** واتساب لرقم موظف (مش جروب عميل) — بيتسجل في الطابور كـ sent / failed */
    public function send_staff_wa($key, $text)
    {
        $res = [];
        foreach (dse_phone_list($this->opt('dse_collect_wa_numbers', '')) as $num) {
            $row = ['clientid' => 0, 'msg_key' => 'staff_' . $key, 'dedupe_key' => 'staff_' . $key . ':' . $num . ':' . $this->cairo('Y-m-d'), 'destination' => $num,
                'body' => $text, 'manual' => 1, 'created_by' => $this->staff_id(), 'created_at' => $this->now()];
            if ($this->row('SELECT id FROM ' . $this->tbl('dse_wa_outbox') . ' WHERE dedupe_key = ?', [$row['dedupe_key']])) {
                continue;
            }
            try {
                if ($this->opt('dse_wa_enabled', '0') !== '1' || !$this->evo || !$this->evo->configured()) {
                    throw new Exception('واتساب السيستم مش متوصل');
                }
                $this->evo->send_text($num, $text);
                $row += ['status' => 'sent', 'sent_at' => $this->now()];
            } catch (Exception $e) {
                $row += ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)];
            }
            $this->db->insert($this->tbl('dse_wa_outbox'), $row);
            $res[$num] = $row['status'];
        }
        return $res;
    }

    /** send (رسالة للجروب) · contacted (كلّمته) · snooze (مد لحد يوم) · unsnooze */
    public function collect_action($invoice_id, $action, array $in = [])
    {
        $this->ensure_renewal_columns();
        $x = null;
        foreach ($this->collections(true) as $c) {
            if ((int) $c['id'] === (int) $invoice_id) {
                $x = $c;
            }
        }
        if (!$x) {
            throw new Exception('الفاتورة دي اتدفعت أو مش موجودة');
        }
        $note = trim((string) ($in['note'] ?? ''));
        $set  = function (array $row) use ($x) {
            if ($x['state']) {
                $this->db->update($this->tbl('dse_collect'), $row, ['invoice_id' => (int) $x['id']]);
            } else {
                $this->db->insert($this->tbl('dse_collect'), $row + ['invoice_id' => (int) $x['id'], 'clientid' => (int) $x['clientid']]);
            }
        };
        $contact = ['last_contact_at' => $this->now(), 'last_contact_by' => $this->staff_id()];
        switch ($action) {
            case 'send':
                $this->queue_wa($x['clientid'], 'invoice_reminder', 'invoice_reminder:' . $x['id'] . ':' . $this->t(), [
                    'client_name' => $x['company'], 'invoice' => $x['code'], 'amount' => $x['left'], 'due' => $x['due'], 'late' => (string) (int) ($x['late'] > 0),
                    'package_text' => $x['package'] ? 'الفاتورة دي لباقة ' . $x['package']['name'] . ' (' . dse_day($x['package']['start_date']) . ' ← ' . dse_day($x['package']['end_date']) . ').' : '',
                ], true);
                $set($contact + ['last_sent_at' => $this->now(), 'last_contact_note' => 'رسالة التذكير اتبعتت للجروب']);
                return '📨 رسالة التذكير اتبعتت لجروب ' . $x['company'];
            case 'contacted':
                $set($contact + ['last_contact_note' => $note !== '' ? mb_substr($note, 0, 255) : 'كلّمته']);
                return '📞 اتسجل إنك كلّمته';
            case 'snooze':
                $until = (string) ($in['until'] ?? '');
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) {
                    throw new Exception('اختار هيدفع يوم كام');
                }
                $today = $this->cairo('Y-m-d');
                $max   = function_exists('is_admin') && is_admin() ? 30 : max(1, (int) $this->opt('dse_collect_max_snooze', 7));
                if ($until <= $today) {
                    throw new Exception('ميعاد المد لازم يبقى بعد النهارده');
                }
                if ($until > date('Y-m-d', strtotime($today . ' +' . $max . ' days'))) {
                    throw new Exception('أقصى مد ' . $max . ' أيام' . ($max < 30 ? ' — لو أكتر من كده الأدمن يسجّله' : ''));
                }
                if ($note === '') {
                    throw new Exception('اكتب اتفقتوا على إيه (هيدفع إزاي / ليه أجّل)');
                }
                $set($contact + ['snooze_until' => $until, 'snooze_note' => mb_substr($note, 0, 255), 'snoozed_by' => $this->staff_id(), 'snoozed_at' => $this->now(), 'last_contact_note' => 'مد لحد ' . dse_day($until) . ': ' . mb_substr($note, 0, 200)]);
                return '⏰ اتسجل — مش هفكّرك بالفاتورة دي لحد ' . dse_day($until) . '، ويومها هفكّرك تكلّميه';
            case 'ignore':
                if ($note === '') {
                    throw new Exception('اكتب ليه مش هتتحصل');
                }
                $set(['ignored' => 1, 'last_contact_note' => 'اتشالت من المتابعة: ' . mb_substr($note, 0, 200), 'last_contact_at' => $this->now(), 'last_contact_by' => $this->staff_id()]);
                return 'الفاتورة اتشالت من متابعة التحصيل';
            case 'unsnooze':
                $set(['snooze_until' => null, 'snooze_note' => null]);
                return 'المد اتشال — الفاتورة رجعت للمتابعة';
        }
        throw new Exception('حركة غلط');
    }

    /** العملاء اللي عندهم جروب أو باقة — للمودريشن */
    public function clients_for_publishing()
    {
        return $this->rows('SELECT c.userid, ' . $this->name_sql('c') . ' AS company, x.wa_group_jid,
                   (SELECT p.status FROM ' . $this->tbl('dse_packages') . " p WHERE p.clientid = c.userid AND p.status = 'active' LIMIT 1) AS pkg
              FROM " . $this->tbl('clients') . ' c LEFT JOIN ' . $this->tbl('dse_clients') . ' x ON x.clientid = c.userid
             WHERE c.active = 1 ORDER BY (x.wa_group_jid IS NULL), company');
    }

    public function recent_posts($limit = 40)
    {
        return $this->rows('SELECT po.*, ' . $this->name_sql('c') . ' AS company,
                   (SELECT o.status FROM ' . $this->tbl('dse_wa_outbox') . " o WHERE o.dedupe_key = CONCAT('published:', po.id)) AS wa_status
              FROM " . $this->tbl('dse_posts') . ' po JOIN ' . $this->tbl('clients') . ' c ON c.userid = po.clientid
             ORDER BY po.id DESC LIMIT ' . (int) $limit);
    }

    public function client_posts($clientid, $limit = 30)
    {
        return $this->rows('SELECT * FROM ' . $this->tbl('dse_posts') . ' WHERE clientid = ? ORDER BY id DESC LIMIT ' . (int) $limit, [(int) $clientid]);
    }

    // =================================================================
    // الواتساب: جروب العميل + الـ outbox (بيتبعت من الـ cron)
    // =================================================================
    /** رسايل العميل بتروح جروبه بس — مفيش خاص */
    public function wa_destination($clientid)
    {
        $c = $this->client($clientid);
        if (!$c['wa_group_jid'] && $c['wa_group_link']) {
            return $this->resolve_group($clientid); // اللينك اتحفظ ولسه مااتربطش ← جرّب دلوقتي
        }
        return $c['wa_group_jid'] ?: null;
    }

    /**
     * بيحط رسالة في الطابور مرة واحدة بس لكل dedupe_key.
     * لو العميل مالوش جروب: الرسالة اليدوية بترجع خطأ، والأوتوماتيك بيطلع تنبيه للفريق (ومبتتبعتش خاص)
     */
    public function queue_wa($clientid, $key, $dedupe, array $payload, $manual = false)
    {
        if ($this->row('SELECT id FROM ' . $this->tbl('dse_wa_outbox') . ' WHERE dedupe_key = ?', [$dedupe])) {
            return false;
        }
        $body = dse_wa_text($key, $payload);
        if ($body === null || $body === '') {
            return false;
        }
        $dest = $this->wa_destination($clientid);
        if (!$dest && $this->client($clientid)['wa_group_link']) {
            $dest = 'pending'; // اللينك اتحفظ ولسه مااتربطش ← الرسالة تستنى في الطابور وتتبعت أول ما يتربط
        }
        if (!$dest) {
            if ($manual) {
                throw new Exception('العميل مالوش جروب واتساب — اعمل الجروب أو اربطه الأول (الرسايل بتروح الجروب بس)');
            }
            $c  = $this->client($clientid);
            $id = $this->add_alert($clientid, 'no_group', 'no_group:' . $clientid . ':' . $this->today(),
                $c['company'] . ' مالوش جروب واتساب — رسالة "' . (dse_wa_labels()[$key] ?? $key) . '" ماتبعتتش. اعمل الجروب من صفحة العميل.');
            if ($id) {
                $this->new_alerts[] = $id;
            }
            return false;
        }
        $this->db->insert($this->tbl('dse_wa_outbox'), [
            'clientid' => (int) $clientid, 'msg_key' => $key, 'dedupe_key' => $dedupe, 'destination' => $dest,
            'body' => $body, 'manual' => $manual ? 1 : 0, 'status' => 'queued',
            'created_by' => $this->staff_id(), 'created_at' => $this->now(),
        ]);
        return (int) $this->db->insert_id();
    }

    /** رسايل المانوال (زرار من بروفايل العميل) */
    public function send_manual($clientid, $key)
    {
        if (!isset(dse_manual_keys()[$key])) {
            throw new Exception('نوع رسالة غير معروف');
        }
        $c    = $this->client($clientid);
        $last = $this->last_packages()[(int) $clientid] ?? null;
        $id   = $this->queue_wa($clientid, $key, 'manual:' . $key . ':' . $clientid . ':' . microtime(true), [
            'client_name' => $c['company'], 'rules' => $this->opt('dse_rules_text', ''),
            'package_name' => $last['name'] ?? '', 'end_date' => $last['end_date'] ?? '',
        ], true);
        if ($key === 'renewal_request') {
            $x = $this->row('SELECT renewal_status FROM ' . $this->tbl('dse_clients') . ' WHERE clientid = ?', [(int) $clientid]);
            if (empty($x['renewal_status'])) {
                $this->set_renewal_status($clientid, 'contacted', 'اتبعتله طلب التجديد على الجروب');
            }
        }
        return $id;
    }

    /**
     * بيبعت اللي في الطابور: بيحجز الرسالة قبل الإرسال (مستحيل تتبعت مرتين)،
     * والأوتوماتيك ليه حد في اليوم لكل جروب علشان الرقم مياخدش بان.
     */
    public function process_outbox($limit = 10)
    {
        $res = ['sent' => 0, 'failed' => 0, 'waiting' => 0];
        if ($this->opt('dse_wa_enabled', '0') !== '1' || !$this->evo || !$this->evo->configured()) {
            return $res;
        }
        // الرقم خرج فعلًا (Evolution قال close / connecting): منبعتش خالص — الرسايل تفضل مستنية بدل ما تفشل
        if ($this->wa_hard_down()) {
            $res['waiting'] = (int) $this->row('SELECT COUNT(*) AS n FROM ' . $this->tbl('dse_wa_outbox') . " WHERE status = 'queued'")['n'];
            return $res;
        }
        // الرسايل المتراكمة وقت الوقعة (أو وإحنا بنجرّب والرسايل بتفشل): واحدة كل نص ساعة عشان الرقم ميتحظرش.
        // الرسايل الجديدة (بوست نزل / حجز …) بتتبعت على طول عادي.
        $pb     = (string) $this->opt('dse_wa_paced_before', '');
        $probe  = (string) $this->opt('dse_wa_down_since', '') !== '';
        $gap_ok = $this->wa_gap_ok();
        $cap   = (int) $this->opt('dse_wa_daily_cap', 6);
        $since = date('Y-m-d H:i:s', $this->t() - 86400);
        $queue = $this->rows('SELECT * FROM ' . $this->tbl('dse_wa_outbox') . " WHERE status = 'queued' ORDER BY manual DESC, id LIMIT " . (int) ($limit * 3));
        $done  = 0;
        foreach ($queue as $m) {
            if ($done >= $limit) {
                break;
            }
            $slow = $probe || ($pb !== '' && $m['created_at'] <= $pb);
            if ($slow && !$gap_ok) {
                $res['waiting']++;
                continue;
            }
            if ($m['destination'] === 'pending') {
                $jid = $this->resolve_group($m['clientid']);
                if (!$jid) {
                    $res['waiting']++;
                    continue;
                }
                $this->db->update($this->tbl('dse_wa_outbox'), ['destination' => $jid], ['id' => $m['id']]);
                $m['destination'] = $jid;
            }
            if (substr($m['destination'], -5) !== '@g.us') {
                $this->db->update($this->tbl('dse_wa_outbox'), ['status' => 'failed', 'error' => 'مش جروب — رسايل العملاء بتروح الجروب بس'], ['id' => $m['id'], 'status' => 'queued']);
                continue;
            }
            if (!$m['manual']) {
                $n = $this->row('SELECT COUNT(*) AS n FROM ' . $this->tbl('dse_wa_outbox') . " WHERE destination = ? AND manual = 0 AND status IN ('sent','sending') AND sent_at >= ?", [$m['destination'], $since]);
                if ((int) $n['n'] >= $cap) {
                    $res['waiting']++;
                    continue;
                }
            }
            // claim
            $this->db->update($this->tbl('dse_wa_outbox'), ['status' => 'sending', 'sent_at' => $this->now()], ['id' => $m['id'], 'status' => 'queued']);
            if ($this->db->affected_rows() !== 1) {
                continue;
            }
            $done++;
            if ($slow) {
                $gap_ok = false; // واحدة بس من المتراكم في المرة
            }
            try {
                $this->evo->send_text($m['destination'], $m['body']);
                $this->db->update($this->tbl('dse_wa_outbox'), ['status' => 'sent'], ['id' => $m['id']]);
                $res['sent']++;
            } catch (Exception $e) {
                $this->db->update($this->tbl('dse_wa_outbox'), ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)], ['id' => $m['id']]);
                $res['failed']++;
            }
        }
        if ($pb !== '' && !$this->row('SELECT id FROM ' . $this->tbl('dse_wa_outbox') . " WHERE status = 'queued' AND destination <> 'pending' AND created_at <= ? LIMIT 1", [$pb])) {
            update_option('dse_wa_paced_before', ''); // الرسايل اللي اتراكمت وقت الوقعة خلصت ← رجوع للطبيعي
        }
        return $res;
    }

    /** الرقم خرج فعلًا: Evolution قال إنه مش متصل، أو مش بيرد مرتين ورا بعض */
    public function wa_hard_down()
    {
        return (string) $this->opt('dse_wa_down_since', '') !== '' && in_array($this->opt('dse_wa_down_state', ''), ['close', 'connecting', 'refused', 'error'], true);
    }

    /** فات نص ساعة (أو اللي في الإعدادات) من آخر رسالة اتبعتت؟ */
    private function wa_gap_ok()
    {
        $gap  = max(1, (int) $this->opt('dse_wa_gap_minutes', 30));
        $last = $this->row('SELECT MAX(sent_at) AS t FROM ' . $this->tbl('dse_wa_outbox') . " WHERE status IN ('sent','sending','failed') AND sent_at IS NOT NULL");
        return !($last && $last['t'] && strtotime($last['t']) > $this->t() - $gap * 60);
    }

    /** ليه الرسالة دي لسه مستنية؟ (لصفحة الرسايل) */
    public function queue_reason(array $m)
    {
        if ($m['status'] !== 'queued') {
            return '';
        }
        if ($this->opt('dse_wa_enabled', '0') !== '1') {
            return 'الإرسال مقفول من الإعدادات';
        }
        if ($this->wa_hard_down()) {
            return 'واتساب السيستم واقف — هتتبعت لما يرجع';
        }
        if ($m['destination'] === 'pending') {
            return 'جروب العميل لسه مااتربطش (رقم السيستم مش في الجروب)';
        }
        $pb = (string) $this->opt('dse_wa_paced_before', '');
        if ((string) $this->opt('dse_wa_down_since', '') !== '' || ($pb !== '' && $m['created_at'] <= $pb)) {
            return 'متراكمة من وقت ما الواتساب وقف — بتتبعت واحدة كل ' . max(1, (int) $this->opt('dse_wa_gap_minutes', 30)) . ' دقيقة';
        }
        if (!$m['manual']) {
            $n = $this->row('SELECT COUNT(*) AS n FROM ' . $this->tbl('dse_wa_outbox') . " WHERE destination = ? AND manual = 0 AND status IN ('sent','sending') AND sent_at >= ?",
                [$m['destination'], date('Y-m-d H:i:s', $this->t() - 86400)]);
            if ((int) $n['n'] >= (int) $this->opt('dse_wa_daily_cap', 6)) {
                return 'العميل وصل لأقصى عدد رسايل أوتوماتيك في اليوم (' . (int) $this->opt('dse_wa_daily_cap', 6) . ') — هتتبعت بكرة';
            }
        }
        return 'هتتبعت مع الـ cron الجاي (لو فضلت كتير يبقى الـ cron بتاع Perfex مش شغال)';
    }

    /** زرار "رجّع الإرسال طبيعي": يلغي حالة الوقعة والإرسال بالراحة */
    public function wa_reset_health()
    {
        foreach (['dse_wa_down_since', 'dse_wa_down_state', 'dse_wa_last_error', 'dse_wa_paced_before', 'dse_wa_check_at', 'dse_wa_err_count'] as $k) {
            update_option($k, '');
        }
    }

    /**
     * فحص صحة الواتساب (كل 10 دقايق من الكرون):
     *  - الرقم مش "open" في Evolution (خرج / اتقفل / Evolution نفسه مش بيرد) ← وقعة
     *  - أو آخر 3 محاولات إرسال كلها فشلت ← وقعة حتى لو الرقم ظاهر متصل
     * أول ما يقع: تنبيه urgent للأدمن (جرس + إيميل) وتذكير كل 6 ساعات لحد ما يرجع.
     * لما يرجع: تنبيه "رجع"، والرسايل اللي فشلت وقت الوقعة بترجع للطابور وبتتبعت واحدة كل نص ساعة.
     * بيرجع أرقام التنبيهات الجديدة.
     */
    public function wa_health_check($force = false)
    {
        if ($this->opt('dse_wa_enabled', '0') !== '1' || !$this->evo || !$this->evo->configured()) {
            return [];
        }
        $now = $this->t();
        if (!$force && (int) $this->opt('dse_wa_check_at', 0) > $now - 600) {
            return [];
        }
        update_option('dse_wa_check_at', (string) $now);
        $inst = (string) $this->opt('dse_evo_instance', '');
        try {
            $state = strtolower(trim((string) $this->evo->state()));
            $state = in_array($state, ['open', 'connected'], true) ? 'open' : ($state === '' ? 'unknown' : $state);
            $err   = $state === 'open' ? '' : 'حالة الرقم في Evolution: ' . $state;
            update_option('dse_wa_err_count', '0');
        } catch (Exception $e) {
            // غلطة واحدة ممكن تبقى عابرة (النت / Evolution بيعمل restart) — مرتين ورا بعض (20 دقيقة) يبقى واقف
            $n = (int) $this->opt('dse_wa_err_count', 0) + 1;
            update_option('dse_wa_err_count', (string) $n);
            if ($n < 2) {
                return [];
            }
            $state = 'error';
            $err   = 'Evolution مش بيرد: ' . mb_substr($e->getMessage(), 0, 200);
        }
        if (!in_array($state, ['open', 'close', 'connecting', 'refused', 'error'], true)) {
            $state = 'open'; // حالة مش معروفة: منوقفش الإرسال عليها — فحص الرسايل الفاشلة تحت هو اللي بيحكم
        }
        if ($state === 'open') {
            $tries = $this->rows('SELECT status, error FROM ' . $this->tbl('dse_wa_outbox') . " WHERE status IN ('sent','failed') AND sent_at >= ? ORDER BY sent_at DESC, id DESC LIMIT 3",
                [date('Y-m-d H:i:s', $now - 6 * 3600)]);
            $fails = array_filter($tries, function ($r) { return $r['status'] === 'failed' && strpos((string) $r['error'], 'مش جروب') === false; });
            if (count($tries) === 3 && count($fails) === 3) {
                $state = 'failing';
                $err   = 'الرقم ظاهر متصل بس آخر 3 رسايل فشلت: ' . mb_substr((string) reset($fails)['error'], 0, 200);
            }
        }
        update_option('dse_wa_down_state', $state);
        update_option('dse_wa_last_error', $err);
        $since = (string) $this->opt('dse_wa_down_since', '');
        $new   = [];
        if ($state !== 'open') {
            if ($since === '') {
                $since = $this->now();
                update_option('dse_wa_down_since', $since);
            }
            $hours  = (int) floor(($now - strtotime($since)) / 3600);
            $queued = (int) $this->row('SELECT COUNT(*) AS n FROM ' . $this->tbl('dse_wa_outbox') . " WHERE status = 'queued'")['n'];
            $msg    = '📵 واتساب السيستم (رقم ' . $inst . ') مش بيبعت رسايل' . ($hours >= 1 ? ' — بقاله ' . $hours . ' ساعة' : '') . ".
" . $err
                . "
فيه " . $queued . " رسالة مستنية في الطابور ومش هتتبعت لحد ما يرجع."
                . ($state === 'failing' ? "
شوف الرقم على الموبايل (ممكن يكون اتحظر أو اتقفل)." : "
افتح Evolution واعمل Scan للـ QR من موبايل الرقم.");
            $id = $this->add_alert(null, 'wa_down', 'wa_down:' . $since . ':' . (int) floor($hours / 6), $msg, 'urgent');
            if ($id) {
                $new[] = $id;
            }
            return $new;
        }
        if ($since !== '') {
            // رجع: الرسايل اللي فشلت وقت الوقعة (ومن ساعتين قبلها) ترجع للطابور
            $from = date('Y-m-d H:i:s', strtotime($since) - 7200);
            $this->db->query('UPDATE ' . $this->tbl('dse_wa_outbox') . " SET status = 'queued', error = NULL WHERE status = 'failed' AND sent_at >= ? AND destination LIKE '%@g.us'", [$from]);
            $queued = (int) $this->row('SELECT COUNT(*) AS n FROM ' . $this->tbl('dse_wa_outbox') . " WHERE status = 'queued'")['n'];
            $gap    = max(1, (int) $this->opt('dse_wa_gap_minutes', 30));
            update_option('dse_wa_down_since', '');
            update_option('dse_wa_paced_before', $this->now());
            $mins = (int) round(($now - strtotime($since)) / 60);
            $id   = $this->add_alert(null, 'wa_up', 'wa_up:' . $since, '✅ واتساب السيستم (رقم ' . $inst . ') رجع يشتغل بعد ' . ($mins >= 60 ? round($mins / 60, 1) . ' ساعة' : $mins . ' دقيقة') . '.'
                . ($queued ? "
" . $queued . ' رسالة مستنية هتتبعت لوحدها — واحدة كل ' . $gap . ' دقيقة عشان الرقم ميتحظرش.' : ''));
            if ($id) {
                $new[] = $id;
            }
            // تنبيهات الوقعة القديمة تتقفل
            $this->db->query('UPDATE ' . $this->tbl('dse_alerts') . " SET handled_at = ?, resolution = ? WHERE alert_key = 'wa_down' AND handled_at IS NULL", [$this->now(), 'رجع يشتغل لوحده']);
        }
        return $new;
    }

    /** للبانر في صفحات الموديول: null لو كله تمام */
    public function wa_health()
    {
        $since = (string) $this->opt('dse_wa_down_since', '');
        $paced = (string) $this->opt('dse_wa_paced_before', '');
        if ($since === '' && $paced === '') {
            return null;
        }
        $queued = (int) $this->row('SELECT COUNT(*) AS n FROM ' . $this->tbl('dse_wa_outbox') . " WHERE status = 'queued'")['n'];
        return ['down' => $since !== '', 'since' => $since, 'state' => $this->opt('dse_wa_down_state', ''), 'error' => $this->opt('dse_wa_last_error', ''),
            'queued' => $queued, 'gap' => max(1, (int) $this->opt('dse_wa_gap_minutes', 30))];
    }

    public function retry_message($id)
    {
        $this->db->update($this->tbl('dse_wa_outbox'), ['status' => 'queued', 'error' => null], ['id' => (int) $id, 'status' => 'failed']);
    }

    public function outbox($limit = 100, $clientid = null)
    {
        $sql = 'SELECT o.*, ' . $this->name_sql('c') . ' AS company FROM ' . $this->tbl('dse_wa_outbox') . ' o JOIN ' . $this->tbl('clients') . ' c ON c.userid = o.clientid';
        $b   = [];
        if ($clientid) {
            $sql .= ' WHERE o.clientid = ?';
            $b[] = (int) $clientid;
        }
        return $this->rows($sql . ' ORDER BY o.id DESC LIMIT ' . (int) $limit, $b);
    }

    public function create_group($clientid)
    {
        $c = $this->client($clientid);
        if ($c['wa_group_jid']) {
            throw new Exception('العميل عنده جروب خلاص');
        }
        if (!$c['wa_phone']) {
            throw new Exception('حط رقم واتساب العميل الأول');
        }
        if (!$this->evo || !$this->evo->configured()) {
            throw new Exception('ظبط Evolution API من إعدادات الـ module الأول');
        }
        $members = array_values(array_unique(array_merge([$c['wa_phone']], dse_phone_list($this->opt('dse_wa_team_numbers', '')))));
        list($jid, $link) = $this->evo->create_group($c['company'] . ' × Digital Solution', 'جروب المتابعة مع Digital Solution — مواعيد التصوير والمحتوى والتحديثات', $members);
        $this->save_client_wa($clientid, ['wa_group_jid' => $jid, 'wa_group_link' => $link]);
        return ['jid' => $jid, 'link' => $link];
    }

    /**
     * اربط جروب العميل باللينك: اللينك بيتحفظ على طول (العميل بيبقى ليه جروب)، والسيستم بيدخل الجروب ويجيب الـ JID.
     * لو Evolution مقدرش دلوقتي (رقم السيستم مستني موافقة / مش واصل) اللينك بيفضل محفوظ وبيتجرّب تاني لوحده
     * مع أول رسالة ومع الـ cron — من غير ما حد يعمل حاجة. بيرجّع الـ JID أو null لو لسه.
     */
    public function link_group($clientid, $link)
    {
        $this->ensure_renewal_columns();
        $this->client($clientid);
        $link = trim((string) $link);
        if (preg_match('/^\d[\d-]{8,}@g\.us$/', $link)) {
            $url = null;
        } else {
            $code = explode('?', (string) basename(parse_url($link, PHP_URL_PATH) ?: $link))[0];
            if (stripos($link, 'chat.whatsapp.com') === false || !preg_match('/^[A-Za-z0-9]{10,}$/', $code)) {
                throw new Exception('ده مش لينك جروب واتساب — انسخه من الجروب: معلومات الجروب ← دعوة عن طريق رابط (https://chat.whatsapp.com/...)');
            }
            $url = 'https://chat.whatsapp.com/' . $code;
        }
        $this->save_client_wa($clientid, ['wa_group_link' => $url ?: $link, 'wa_group_jid' => null, 'wa_link_error' => null]);
        return $this->resolve_group($clientid);
    }

    /** يجيب الـ JID من اللينك المحفوظ (ويدخّل رقم السيستم الجروب) — بيرجّع الـ JID أو null ويسجّل السبب */
    public function resolve_group($clientid)
    {
        $c = $this->client($clientid);
        if ($c['wa_group_jid']) {
            return $c['wa_group_jid'];
        }
        if (!$c['wa_group_link']) {
            return null;
        }
        try {
            if (!$this->evo || !$this->evo->configured()) {
                throw new Exception('Evolution API مش متظبط في الإعدادات');
            }
            list($jid) = $this->evo->group_from_link($c['wa_group_link']);
            $other = $this->row('SELECT clientid FROM ' . $this->tbl('dse_clients') . ' WHERE wa_group_jid = ? AND clientid <> ?', [$jid, (int) $clientid]);
            if ($other) {
                throw new Exception('الجروب ده مربوط بعميل تاني (' . $this->client($other['clientid'])['company'] . ')');
            }
            $this->save_client_wa($clientid, ['wa_group_jid' => $jid, 'wa_link_error' => null]);
            return $jid;
        } catch (Exception $e) {
            $this->save_client_wa($clientid, ['wa_link_error' => mb_substr($e->getMessage(), 0, 250)]);
            return null;
        }
    }

    /** الـ cron: يجرّب يربط اللينكات اللي لسه مستنية */
    public function resolve_pending_groups($limit = 20)
    {
        $this->ensure_renewal_columns();
        $n = 0;
        foreach ($this->rows('SELECT clientid FROM ' . $this->tbl('dse_clients') . ' WHERE wa_group_jid IS NULL AND wa_group_link IS NOT NULL LIMIT ' . (int) $limit) as $r) {
            $n += $this->resolve_group($r['clientid']) ? 1 : 0;
        }
        return $n;
    }

    /** جروبات رقم السيستم علشان تختار جروب العميل منها — وجنب كل جروب مربوط بمين */
    public function system_groups()
    {
        if (!$this->evo || !$this->evo->configured()) {
            throw new Exception('ظبط Evolution API من إعدادات الـ module الأول');
        }
        $linked = [];
        foreach ($this->rows('SELECT x.clientid, x.wa_group_jid, ' . $this->name_sql('c') . ' AS company FROM ' . $this->tbl('dse_clients') . ' x JOIN ' . $this->tbl('clients') . ' c ON c.userid = x.clientid WHERE x.wa_group_jid IS NOT NULL') as $r) {
            $linked[$r['wa_group_jid']] = $r;
        }
        return array_map(function ($g) use ($linked) { return $g + ['linked' => $linked[$g['id']] ?? null]; }, $this->evo->fetch_groups());
    }

    public function add_team_to_group($clientid)
    {
        $c = $this->client($clientid);
        if (!$c['wa_group_jid']) {
            throw new Exception('العميل مالوش جروب لسه');
        }
        return $this->evo->add_members($c['wa_group_jid'], dse_phone_list($this->opt('dse_wa_team_numbers', '')));
    }

    // =================================================================
    // التنبيهات للفريق
    // =================================================================
    public function add_alert($clientid, $key, $dedupe, $message, $priority = 'normal')
    {
        if ($clientid && in_array($key, self::$pause_quiet, true) && $this->is_paused($clientid)) {
            return false; // العميل واقف ← مفيش تنبيهات شغل عليه (الفلوس بس)
        }
        if ($this->row('SELECT id FROM ' . $this->tbl('dse_alerts') . ' WHERE dedupe_key = ?', [$dedupe])) {
            return false;
        }
        $this->db->insert($this->tbl('dse_alerts'), [
            'clientid' => $clientid ? (int) $clientid : null, 'alert_key' => $key, 'dedupe_key' => $dedupe,
            'message' => $message, 'priority' => $priority, 'created_at' => $this->now(),
        ]);
        return (int) $this->db->insert_id();
    }

    public function alerts($open_only = true, $limit = 200)
    {
        return $this->rows(
            'SELECT a.*, ' . $this->name_sql('c') . ' AS company FROM ' . $this->tbl('dse_alerts') . ' a LEFT JOIN ' . $this->tbl('clients') . ' c ON c.userid = a.clientid'
            . " WHERE a.alert_key NOT IN ('rating_ask','rating_missing','plan_review','plan_returned')" . ($open_only ? ' AND a.handled_at IS NULL' : '') . " ORDER BY a.handled_at IS NULL DESC, a.priority = 'urgent' DESC, a.id DESC LIMIT " . (int) $limit
        );
    }

    public function resolve_alert($id, $resolution)
    {
        if (trim((string) $resolution) === '') {
            throw new Exception('اكتب حصل إيه');
        }
        $this->db->update($this->tbl('dse_alerts'), [
            'handled_at' => $this->now(), 'handled_by' => $this->staff_id(), 'resolution' => trim($resolution),
        ], ['id' => (int) $id]);
    }

    /**
     * العميل بقاله فترة مابيصوّرش: عنده باقة شغالة فيها رصيد، وآخر تصوير (أو بداية الباقة)
     * من أكتر من dse_inactive_days يوم، ومفيش حجز جاي.
     * لو مفيش أي ريل جاهز للنشر خلال الأسبوع اللي فات يبقى urgent.
     * @return int[] ids التنبيهات الجديدة
     */
    public function check_inactive_clients()
    {
        $days  = (int) $this->opt('dse_inactive_days', 21);
        $limit = date('Y-m-d', $this->t() - 86400 * $days);
        $new   = [];
        foreach ($this->rows('SELECT DISTINCT clientid FROM ' . $this->tbl('dse_packages') . " WHERE status IN ('pending','active')") as $r) {
            $pkg = $this->active_package($r['clientid']);
            if (!$pkg) {
                continue;
            }
            $bal  = $this->balance($pkg['id']);
            $left = 0;
            foreach (['reel', 'trainer_hours', 'podcast'] as $t) {
                $left += isset($bal[$t]) ? $bal[$t]['remaining'] : 0;
            }
            if ($left <= 0) {
                continue;
            }
            $last = $this->row('SELECT MAX(end_at) AS d FROM ' . $this->tbl('dse_sessions') . " WHERE clientid = ? AND status = 'done'", [$r['clientid']]);
            $from = max($last && $last['d'] ? substr($last['d'], 0, 10) : '0000-00-00', $pkg['start_date']);
            if ($from > $limit) {
                continue;
            }
            if ($this->row('SELECT id FROM ' . $this->tbl('dse_sessions') . " WHERE clientid = ? AND status = 'booked' AND start_at > ? LIMIT 1", [$r['clientid'], $this->now()])) {
                continue;
            }
            $recent = $this->row('SELECT COUNT(*) AS n FROM ' . $this->tbl('dse_posts') . ' WHERE clientid = ? AND published_at >= ?', [$r['clientid'], date('Y-m-d H:i:s', $this->t() - 7 * 86400)]);
            $out    = (int) $recent['n'] === 0;
            $c      = $this->client($r['clientid']);
            $since  = (int) floor(($this->t() - strtotime($from)) / 86400);
            $msg    = $c['company'] . ' بقاله ' . $since . ' يوم مابيصوّرش'
                . ($last && $last['d'] ? ' (آخر تصوير ' . dse_day($last['d']) . ')' : ' (مصوّرش خالص في الباقة دي)')
                . ' · فاضله ' . $this->balance_text($pkg['id'])
                . ($out ? ' · ⚠️ مفيش حاجة نزلت على السوشيال بتاعه آخر أسبوع — المحتوى خلص' : '')
                . ' · كلّمه واحجزله ميعاد.';
            $id = $this->add_alert($r['clientid'], 'client_inactive', 'inactive:' . $r['clientid'] . ':' . $from, $msg, $out ? 'urgent' : 'normal');
            if ($id) {
                $new[] = $id;
            }
        }
        return $new;
    }

    // =================================================================
    // اللوحة المالية (للأدمن بس) — كاش · مصروفات · ربح · مبيعات متعاقد عليها · فلوس برا · تجديد وفقد
    // =================================================================
    private function month_range($month)
    {
        $from = $month . '-01';
        return [$from, date('Y-m-t', strtotime($from))];
    }

    // ---------------------------------------------------------------- العملات
    private $fx_cache = null;

    /** أسعار الصرف المتسجلة: ["USD" => 48.5, "EUR" => 52] (الجنيه = 1) */
    public function fx_settings()
    {
        $r = json_decode((string) get_option('dse_fx_rates'), true);
        return is_array($r) ? $r : [];
    }

    public function save_fx_settings(array $rates)
    {
        $out = [];
        foreach ($rates as $code => $v) {
            $code = strtoupper(trim((string) $code));
            if (preg_match('/^[A-Z0-9]{2,10}$/', $code) && (float) $v > 0) {
                $out[$code] = round((float) $v, 4);
            }
        }
        update_option('dse_fx_rates', json_encode($out));
        $this->fx_cache = null;
        return $out;
    }

    /** عملات Perfex: [id => [code, rate, missing]] — الجنيه (EGP) = 1، والعملة اللي مالهاش سعر بتتحسب 1 وبتتعلّم ناقصة */
    public function currencies_fx()
    {
        if ($this->fx_cache !== null) {
            return $this->fx_cache;
        }
        $cache = [];
        if (!$this->db->table_exists($this->tbl('currencies'))) {
            return $this->fx_cache = $cache;
        }
        $rates = $this->fx_settings();
        foreach ($this->rows('SELECT id, name FROM ' . $this->tbl('currencies')) as $c) {
            $code = strtoupper(trim($c['name']));
            $egp  = in_array($code, ['EGP', 'LE', 'جنيه'], true);
            $cache[(int) $c['id']] = ['code' => $code, 'rate' => $egp ? 1.0 : (float) ($rates[$code] ?? 0), 'egp' => $egp];
        }
        foreach ($cache as &$c) {
            $c['missing'] = !$c['egp'] && $c['rate'] <= 0;
            if ($c['missing']) {
                $c['rate'] = 1.0;
            }
        }
        unset($c);
        return $this->fx_cache = $cache;
    }

    /** معامل التحويل لجنيه لعملة فاتورة (0/مش معروفة = 1) */
    private function fx($currency_id)
    {
        $all = $this->currencies_fx();
        return isset($all[(int) $currency_id]) ? $all[(int) $currency_id]['rate'] : 1.0;
    }

    private function has_invoice_currency()
    {
        static $has = null;
        if ($has === null) {
            $has = $this->db->table_exists($this->tbl('invoices')) && $this->db->field_exists('currency', $this->tbl('invoices'));
        }
        return $has;
    }

    /**
     * كل الكاش اللي دخل (مدفوعات Perfex) في فترة — بالجنيه بعد تحويل الدولار واليورو بسعر الصرف المتسجل.
     * by_currency = المبالغ الأصلية بكل عملة (علشان تبان)
     */
    private function cash_in($from, $to)
    {
        $out = ['all' => 0.0, 'studio' => 0.0, 'by_currency' => []];
        if (!$this->db->table_exists($this->tbl('invoicepaymentrecords'))) {
            return $out;
        }
        $b   = [$from, $to . ' 23:59:59'];
        $cur = $this->has_invoice_currency() ? 'i.currency' : '0';
        $fx  = $this->currencies_fx();
        foreach ($this->rows('SELECT ' . $cur . ' AS cur, SUM(r.amount) s, MAX(CASE WHEN pi.invoice_id IS NULL THEN 0 ELSE 1 END) AS x FROM ' . $this->tbl('invoicepaymentrecords') . ' r
                LEFT JOIN ' . $this->tbl('invoices') . ' i ON i.id = r.invoiceid
                LEFT JOIN ' . $this->tbl('dse_package_invoices') . ' pi ON pi.invoice_id = r.invoiceid
                WHERE r.date >= ? AND r.date <= ? GROUP BY ' . $cur . ', CASE WHEN pi.invoice_id IS NULL THEN 0 ELSE 1 END', $b) as $r) {
            $egp = (float) $r['s'] * $this->fx($r['cur']);
            $out['all'] += $egp;
            if ((int) $r['x'] === 1) {
                $out['studio'] += $egp;
            }
            $code = $fx[(int) $r['cur']]['code'] ?? 'EGP';
            $out['by_currency'][$code] = ($out['by_currency'][$code] ?? 0) + (float) $r['s'];
        }
        return $out;
    }

    /** المصروفات من Expenses في Perfex (بالتصنيف) */
    private function expenses($from, $to)
    {
        if (!$this->db->table_exists($this->tbl('expenses'))) {
            return ['total' => 0.0, 'by' => []];
        }
        $cats = $this->db->table_exists($this->tbl('expenses_categories'));
        $rows = $this->rows('SELECT e.amount' . ($cats ? ', c.name AS cat' : '') . ' FROM ' . $this->tbl('expenses') . ' e'
            . ($cats ? ' LEFT JOIN ' . $this->tbl('expenses_categories') . ' c ON c.id = e.category' : '') . ' WHERE e.date >= ? AND e.date <= ?', [$from, $to]);
        $by = [];
        foreach ($rows as $r) {
            $k      = trim((string) ($r['cat'] ?? '')) ?: 'من غير تصنيف';
            $by[$k] = ($by[$k] ?? 0) + (float) $r['amount'];
        }
        arsort($by);
        return ['total' => array_sum($by), 'by' => $by];
    }

    /** الباقات الحقيقية (مش ملغية ومش قديمة قبل السيستم) */
    private function real_packages()
    {
        $this->ensure_renewal_columns();
        return $this->rows('SELECT * FROM ' . $this->tbl('dse_packages') . " WHERE status <> 'cancelled' AND (historic IS NULL OR historic = 0) ORDER BY clientid, start_date, id");
    }

    /**
     * التجديد والفقد للباقات اللي خلصت في الشهر:
     * جدّد = نفس العميل عمل باقة بتبدأ بعد دي (لحد 30 يوم بعد نهايتها) · لسه = خلصت من أقل من 30 يوم ومجددش · فقدناه = عدّى 30 يوم
     */
    private function renewals_for($from, $to)
    {
        $by = [];
        foreach ($this->rows('SELECT * FROM ' . $this->tbl('dse_packages') . " WHERE status <> 'cancelled' ORDER BY clientid, start_date, id") as $p) {
            $by[(int) $p['clientid']][] = $p;
        }
        $out = ['due' => 0, 'renewed' => 0, 'churned' => 0, 'pending' => 0, 'churned_clients' => []];
        foreach ($by as $cid => $list) {
            foreach ($list as $p) {
                if ($p['end_date'] < $from || $p['end_date'] > $to) {
                    continue;
                }
                $out['due']++;
                $limit = date('Y-m-d', strtotime($p['end_date'] . ' +30 days'));
                $next  = array_filter($list, function ($x) use ($p, $limit) { return (int) $x['id'] !== (int) $p['id'] && $x['start_date'] > $p['start_date'] && $x['start_date'] <= $limit; });
                if ($next) {
                    $out['renewed']++;
                } elseif ($limit >= $this->today()) {
                    $out['pending']++;
                } else {
                    $out['churned']++;
                    $out['churned_clients'][] = $cid;
                }
            }
        }
        $decided              = $out['renewed'] + $out['churned'];
        $out['renewal_rate']  = $decided ? (int) round(100 * $out['renewed'] / $decided) : null;
        $out['churn_rate']    = $decided ? (int) round(100 * $out['churned'] / $decided) : null;
        return $out;
    }

    /** المبيعات المتعاقد عليها في الشهر (باقات بدأت فيه): جديدة ولا تجديد + توزيعها على الخدمات */
    private function booked($from, $to)
    {
        $first = [];
        foreach ($this->rows('SELECT clientid, MIN(start_date) d FROM ' . $this->tbl('dse_packages') . " WHERE status <> 'cancelled' GROUP BY clientid") as $r) {
            $first[(int) $r['clientid']] = $r['d'];
        }
        $out = ['total' => 0.0, 'new' => 0.0, 'renew' => 0.0, 'new_count' => 0, 'renew_count' => 0,
            'mix' => ['content' => 0.0, 'ads_fee' => 0.0, 'ads_budget' => 0.0, 'programming' => 0.0]];
        foreach ($this->real_packages() as $p) {
            if ($p['start_date'] < $from || $p['start_date'] > $to) {
                continue;
            }
            $price = (float) $p['price'];
            $isnew = ($first[(int) $p['clientid']] ?? $p['start_date']) >= $p['start_date'];
            $out['total'] += $price;
            $out[$isnew ? 'new' : 'renew'] += $price;
            $out[$isnew ? 'new_count' : 'renew_count']++;
            $svc = 0.0;
            foreach ($this->package_services($p['id']) as $s) {
                if ($s['service'] === 'ads') {
                    $out['mix']['ads_fee']    += (float) $s['amount'];
                    $out['mix']['ads_budget'] += (float) $s['ad_budget'];
                } else {
                    $out['mix']['programming'] += (float) $s['amount'];
                }
                $svc += (float) $s['amount'] + (float) $s['ad_budget'];
            }
            $out['mix']['content'] += max(0, $price - $svc);
        }
        return $out;
    }

    /** الفلوس اللي برا: باقي الباقات (بعمرها) + فواتير Perfex تانية مش متدفعة */
    private function receivables()
    {
        $rows  = [];
        $aging = ['0-30' => 0.0, '31-60' => 0.0, '61-90' => 0.0, '90+' => 0.0];
        $waiting = ['count' => 0, 'amount' => 0.0];
        foreach ($this->real_packages() as $p) {
            $paid = $this->package_paid_amount($p);
            $left = round((float) $p['price'] - $paid, 2);
            if ($left <= 0.5) {
                continue;
            }
            if ($p['status'] === 'pending' && $paid <= 0.004) { // لسه مادفعش ولا جنيه = عرض مستني، مش قسط متأخر
                $waiting['count']++;
                $waiting['amount'] += $left;
                continue;
            }
            $age = max(0, (int) floor(($this->t() - strtotime($p['start_date'])) / 86400));
            $aging[$age <= 30 ? '0-30' : ($age <= 60 ? '31-60' : ($age <= 90 ? '61-90' : '90+'))] += $left;
            $rows[] = ['clientid' => (int) $p['clientid'], 'company' => $this->client($p['clientid'])['company'], 'package' => $p['name'],
                'price' => (float) $p['price'], 'left' => $left, 'age' => $age, 'status' => $p['status'], 'package_id' => (int) $p['id']];
        }
        usort($rows, function ($a, $b) { return $b['left'] <=> $a['left']; });
        $other = 0.0;
        if ($this->db->table_exists($this->tbl('invoices'))) {
            foreach ($this->rows('SELECT i.id, i.total, ' . ($this->has_invoice_currency() ? 'i.currency' : '0') . ' AS cur FROM ' . $this->tbl('invoices') . ' i WHERE i.status IN (1, 3, 4) AND i.id NOT IN (SELECT invoice_id FROM ' . $this->tbl('dse_package_invoices') . ')') as $i) {
                $other += max(0, (float) $i['total'] - $this->invoice_paid_amount($i['id'])) * $this->fx($i['cur']);
            }
        }
        return ['packages' => array_sum(array_column($rows, 'left')), 'rows' => $rows, 'aging' => $aging, 'other_invoices' => $other, 'waiting' => $waiting];
    }

    /** أكتر العملاء دفعوا (آخر 12 شهر — كل مدفوعاتهم في Perfex) */
    private function top_clients($from, $to, $limit = 10)
    {
        if (!$this->db->table_exists($this->tbl('invoicepaymentrecords'))) {
            return [];
        }
        $cur = $this->has_invoice_currency() ? 'i.currency' : '0';
        $by  = [];
        foreach ($this->rows('SELECT i.clientid, ' . $cur . ' AS cur, SUM(r.amount) s FROM ' . $this->tbl('invoicepaymentrecords') . ' r JOIN ' . $this->tbl('invoices') . ' i ON i.id = r.invoiceid
            WHERE r.date >= ? AND r.date <= ? GROUP BY i.clientid, ' . $cur, [$from, $to . ' 23:59:59']) as $r) {
            $by[(int) $r['clientid']] = ($by[(int) $r['clientid']] ?? 0) + (float) $r['s'] * $this->fx($r['cur']);
        }
        arsort($by);
        $out = [];
        foreach (array_slice($by, 0, (int) $limit, true) as $cid => $v) {
            $out[] = ['clientid' => (int) $cid, 'company' => $this->client($cid)['company'], 'paid' => round($v, 2)];
        }
        return $out;
    }

    // ---------------------------------------------------------------- تفاصيل شهر واحد
    /** مصادر الإيراد وكلماتها (بالترتيب — أول مصدر كلمته موجودة في البند بياخده: الكورسات ← البرمجة ← الإعلانات ← الميديا آخر حاجة لأن كلماتها عامة). بتتعدل من صفحة الشهر */
    public function revenue_streams()
    {
        $saved = json_decode((string) get_option('dse_revenue_streams'), true);
        if (is_array($saved) && $saved) {
            return $saved;
        }
        return [
            'course_n8n'   => ['label' => '🎓 كورس n8n / أوتوميشن', 'keywords' => ['كورس n8n', 'course n8n', 'n8n course', 'دبلومة n8n', 'كورس اوتوميشن', 'كورس أوتوميشن']],
            'course_vibe'  => ['label' => '🎓 كورس Vibe Coding', 'keywords' => ['vibe', 'فايب']],
            'course_ai'    => ['label' => '🎓 كورس AI Video', 'keywords' => ['ai video', 'فيديو ai', 'فيديو بالذكاء', 'ذكاء اصطناعي']],
            'website'      => ['label' => '🌐 ويب سايت / أبلكيشن', 'keywords' => ['website', 'web site', 'موقع', 'ويب', 'app', 'ابلكيشن', 'أبلكيشن', 'تطبيق', 'برمجة']],
            'automation'   => ['label' => '⚙️ أوتوميشن (خدمة)', 'keywords' => ['n8n', 'automation', 'اوتوميشن', 'أوتوميشن', 'بوت', 'bot', 'chatbot']],
            'ads'          => ['label' => '📣 إعلانات ممولة', 'keywords' => ['إعلان', 'اعلان', 'ads', 'ممول', 'campaign', 'حملة']],
            'reels'        => ['label' => '🎬 ريلز / ميديا برودكشن', 'keywords' => ['ريل', 'reel', 'تصوير', 'media', 'ميديا', 'محتوى', 'content', 'تصميم', 'design', 'بودكاست', 'podcast', 'يوتيوب', 'youtube', 'مونتاج', 'باقة']],
        ];
    }

    public function save_revenue_streams(array $streams)
    {
        $out = [];
        foreach ($streams as $k => $x) {
            $label = trim((string) ($x['label'] ?? ''));
            $kw    = array_values(array_filter(array_map('trim', preg_split('/[,،\n]+/u', (string) ($x['keywords'] ?? '')))));
            if ($label === '' || !$kw) {
                continue;
            }
            $key       = preg_match('/^[a-z0-9_]+$/', (string) $k) ? $k : 's' . substr(md5($label), 0, 6);
            $out[$key] = ['label' => mb_substr($label, 0, 60), 'keywords' => $kw];
        }
        if (!$out) {
            throw new Exception('لازم مصدر واحد على الأقل بكلماته');
        }
        update_option('dse_revenue_streams', json_encode($out, JSON_UNESCAPED_UNICODE));
        return count($out);
    }

    /** البند ده تبع أنهي مصدر؟ (null = مش متصنف) */
    public function classify_line($text, array $streams = null)
    {
        $t = mb_strtolower((string) $text);
        foreach ($streams ?: $this->revenue_streams() as $k => $x) {
            foreach ($x['keywords'] as $kw) {
                if ($kw !== '' && mb_strpos($t, mb_strtolower($kw)) !== false) {
                    return $k;
                }
            }
        }
        return null;
    }

    /** بنود فاتورة (tblitemable) بقيمة كل بند */
    private function invoice_lines($invoice_id)
    {
        if (!$this->db->table_exists($this->tbl('itemable'))) {
            return [];
        }
        return array_map(function ($l) { return $l + ['amount' => (float) $l['qty'] * (float) $l['rate']]; },
            $this->rows('SELECT description, long_description, qty, rate FROM ' . $this->tbl('itemable') . " WHERE rel_type = 'invoice' AND rel_id = ? ORDER BY item_order, id", [(int) $invoice_id]));
    }

    /**
     * الإيراد حسب المصدر في الشهر:
     *  cash = الدفعات اللي دخلت في الشهر متوزعة على بنود فاتورتها بنسبة قيمة كل بند
     *  invoiced = بنود الفواتير اللي اتعملت في الشهر
     */
    private function revenue_by_stream($from, $to)
    {
        $streams = $this->revenue_streams();
        $cash    = array_fill_keys(array_keys($streams), 0.0) + ['other' => 0.0];
        $inv     = $cash;
        $unclass = [];
        $classify = function ($l) use ($streams) { return $this->classify_line($l['description'] . ' ' . $l['long_description'], $streams) ?: 'other'; };
        if ($this->db->table_exists($this->tbl('invoicepaymentrecords'))) {
            foreach ($this->rows('SELECT r.invoiceid, SUM(r.amount) s, ' . ($this->has_invoice_currency() ? 'MAX(i.currency)' : '0') . ' AS cur FROM ' . $this->tbl('invoicepaymentrecords') . ' r LEFT JOIN ' . $this->tbl('invoices') . ' i ON i.id = r.invoiceid WHERE r.date >= ? AND r.date <= ? GROUP BY r.invoiceid', [$from, $to . ' 23:59:59']) as $p) {
                $p['s'] = (float) $p['s'] * $this->fx($p['cur']); // بالجنيه
                $lines = $this->invoice_lines($p['invoiceid']);
                $sum   = array_sum(array_column($lines, 'amount'));
                if (!$lines || $sum <= 0) {
                    $cash['other'] += (float) $p['s'];
                    $unclass[] = ['text' => 'فاتورة #' . (int) $p['invoiceid'] . ' من غير بنود', 'amount' => (float) $p['s']];
                    continue;
                }
                foreach ($lines as $l) {
                    $share = (float) $p['s'] * $l['amount'] / $sum;
                    $k     = $classify($l);
                    $cash[$k] += $share;
                    if ($k === 'other') {
                        $unclass[] = ['text' => trim($l['description']), 'amount' => $share];
                    }
                }
            }
        }
        if ($this->db->table_exists($this->tbl('invoices'))) {
            foreach ($this->rows('SELECT id, ' . ($this->has_invoice_currency() ? 'currency' : '0') . ' AS cur FROM ' . $this->tbl('invoices') . ' WHERE date >= ? AND date <= ? AND status <> 5', [$from, $to]) as $i) {
                foreach ($this->invoice_lines($i['id']) as $l) {
                    $inv[$classify($l)] += $l['amount'] * $this->fx($i['cur']);
                }
            }
        }
        // البنود اللي مش متصنفة: متجمعة بالاسم، الأكبر الأول
        $u = [];
        foreach ($unclass as $x) {
            $u[$x['text']] = ($u[$x['text']] ?? 0) + $x['amount'];
        }
        arsort($u);
        arsort($cash);
        return ['streams' => $streams, 'cash' => $cash, 'invoiced' => $inv, 'unclassified' => array_slice($u, 0, 15, true)];
    }

    /** أكبر المصروفات في الشهر */
    private function top_expenses($from, $to, $limit = 15)
    {
        if (!$this->db->table_exists($this->tbl('expenses'))) {
            return [];
        }
        $cats = $this->db->table_exists($this->tbl('expenses_categories'));
        return $this->rows('SELECT e.amount, e.date, e.expense_name' . ($cats ? ', c.name AS cat' : '') . ' FROM ' . $this->tbl('expenses') . ' e'
            . ($cats ? ' LEFT JOIN ' . $this->tbl('expenses_categories') . ' c ON c.id = e.category' : '') . ' WHERE e.date >= ? AND e.date <= ? ORDER BY e.amount DESC LIMIT ' . (int) $limit, [$from, $to]);
    }

    /** الفواتير اللي اتعملت في الشهر: عددها وقيمتها واتحصّل منها كام */
    private function invoices_summary($from, $to)
    {
        $out = ['count' => 0, 'total' => 0.0, 'paid' => 0.0, 'unpaid' => 0.0];
        if (!$this->db->table_exists($this->tbl('invoices'))) {
            return $out;
        }
        foreach ($this->rows('SELECT id, total, ' . ($this->has_invoice_currency() ? 'currency' : '0') . ' AS cur FROM ' . $this->tbl('invoices') . ' WHERE date >= ? AND date <= ? AND status <> 5', [$from, $to]) as $i) {
            $rate = $this->fx($i['cur']);
            $out['count']++;
            $out['total'] += (float) $i['total'] * $rate;
            $out['paid']  += $this->invoice_paid_amount($i['id']) * $rate;
        }
        $out['unpaid'] = max(0, $out['total'] - $out['paid']);
        return $out;
    }

    /** لوحة شهر واحد بالتفصيل (مقارنة بالشهر اللي قبله) */
    public function finance_month($month)
    {
        $this->month_ok($month);
        [$from, $to]   = $this->month_range($month);
        $pm            = date('Y-m', strtotime($from . ' -1 month'));
        [$pf, $pt]     = $this->month_range($pm);
        $cash          = $this->cash_in($from, $to);
        $pcash         = $this->cash_in($pf, $pt);
        $exp           = $this->expenses($from, $to);
        $pexp          = $this->expenses($pf, $pt);
        $rev           = $this->revenue_by_stream($from, $to);
        $prev_rev      = $this->revenue_by_stream($pf, $pt);
        $change        = function ($now, $before) { return $before > 0 ? (int) round(100 * ($now - $before) / $before) : null; };
        $cats = [];
        foreach ($exp['by'] as $k => $v) {
            $cats[] = ['name' => $k, 'amount' => $v, 'share' => $exp['total'] > 0 ? (int) round(100 * $v / $exp['total']) : 0, 'prev' => $pexp['by'][$k] ?? 0.0, 'change' => $change($v, $pexp['by'][$k] ?? 0)];
        }
        $streams = [];
        foreach ($rev['cash'] as $k => $v) {
            if ($v <= 0.004 && ($rev['invoiced'][$k] ?? 0) <= 0.004) {
                continue;
            }
            $streams[] = ['key' => $k, 'label' => $k === 'other' ? '❓ مش متصنف' : $rev['streams'][$k]['label'], 'cash' => $v,
                'share' => $cash['all'] > 0 ? (int) round(100 * $v / $cash['all']) : 0, 'invoiced' => $rev['invoiced'][$k] ?? 0.0,
                'prev' => $prev_rev['cash'][$k] ?? 0.0, 'change' => $change($v, $prev_rev['cash'][$k] ?? 0)];
        }
        return [
            'month' => $month, 'prev_month' => $pm, 'fx' => $this->currencies_fx(), 'cash_by_currency' => $cash['by_currency'],
            'cash' => $cash['all'], 'prev_cash' => $pcash['all'], 'cash_change' => $change($cash['all'], $pcash['all']),
            'expenses' => $exp['total'], 'prev_expenses' => $pexp['total'], 'expenses_change' => $change($exp['total'], $pexp['total']),
            'profit' => $cash['all'] - $exp['total'], 'prev_profit' => $pcash['all'] - $pexp['total'],
            'margin' => $cash['all'] > 0 ? (int) round(100 * ($cash['all'] - $exp['total']) / $cash['all']) : null,
            'categories' => $cats, 'top_expenses' => $this->top_expenses($from, $to), 'streams' => $streams,
            'unclassified' => $rev['unclassified'], 'invoices' => $this->invoices_summary($from, $to), 'stream_defs' => $rev['streams'],
            'booked' => $this->booked($from, $to),
        ];
    }

    public function finance_dashboard($month)
    {
        $this->month_ok($month);
        $this->sync_all_packages();
        [$from, $to] = $this->month_range($month);
        $cash    = $this->cash_in($from, $to);
        $exp     = $this->expenses($from, $to);
        $booked  = $this->booked($from, $to);
        $ren     = $this->renewals_for($from, $to);
        $active  = (int) ($this->row('SELECT COUNT(DISTINCT clientid) n FROM ' . $this->tbl('dse_packages') . " WHERE status = 'active' AND start_date <= ?", [$this->today()])['n'] ?? 0);
        $profit  = $cash['all'] - $exp['total'];

        // الترند: آخر 12 شهر لحد الشهر المختار
        $trend = [];
        for ($i = 11; $i >= 0; $i--) {
            $m          = date('Y-m', strtotime($from . ' -' . $i . ' months'));
            [$f, $t]    = $this->month_range($m);
            $c          = $this->cash_in($f, $t);
            $e          = $this->expenses($f, $t)['total'];
            $bk         = $this->booked($f, $t);
            $rr         = $this->renewals_for($f, $t);
            $trend[]    = ['month' => $m, 'cash' => $c['all'], 'expenses' => $e, 'profit' => $c['all'] - $e, 'new' => $bk['new'], 'renew' => $bk['renew'], 'renewal_rate' => $rr['renewal_rate'], 'churned' => $rr['churned'], 'renewed' => $rr['renewed']];
        }
        // معدل الفقد على 6 شهور (أدق من شهر واحد)
        $r6 = ['renewed' => 0, 'churned' => 0];
        foreach (array_slice($trend, -6) as $t) {
            $r6['renewed'] += $t['renewed'];
            $r6['churned'] += $t['churned'];
        }
        $dec6   = $r6['renewed'] + $r6['churned'];
        $churn6 = $dec6 ? $r6['churned'] / $dec6 : null;
        $arpa   = $active ? $cash['studio'] / $active : 0;
        [$yf]   = $this->month_range(date('Y-m', strtotime($from . ' -11 months')));

        return [
            'month' => $month, 'from' => $from, 'to' => $to, 'fx' => $this->currencies_fx(), 'fx_rates' => $this->fx_settings(),
            'cash' => $cash, 'expenses' => $exp, 'profit' => $profit, 'margin' => $cash['all'] > 0 ? (int) round(100 * $profit / $cash['all']) : null,
            'booked' => $booked, 'renewals' => $ren, 'active' => $active,
            'churn_6m' => $churn6 !== null ? (int) round(100 * $churn6) : null, 'renewal_6m' => $dec6 ? (int) round(100 * $r6['renewed'] / $dec6) : null,
            'arpa' => $arpa, 'ltv' => $churn6 ? $arpa / $churn6 : null,
            'receivables' => $this->receivables(), 'trend' => $trend, 'top' => $this->top_clients($yf, $to), 'churn' => $this->churn_report($yf, $to),
            'ytd_cash' => array_sum(array_column($trend, 'cash')), 'ytd_expenses' => array_sum(array_column($trend, 'expenses')),
        ];
    }

    // =================================================================
    // مواعيد الأقساط + تنبيه يوم الاستحقاق
    // =================================================================
    /**
     * أقساط الباقة بحالتها. المدفوع بيغطي الأقساط بالترتيب (الأقدم الأول):
     * paid ✅ · partial (اتدفع جزء) · due (النهارده) · overdue (فات) · upcoming (لسه)
     */
    public function package_installments($package_id)
    {
        $this->ensure_renewal_columns();
        if (!$this->db->table_exists($this->tbl('dse_package_installments'))) {
            return [];
        }
        $p    = $this->package($package_id);
        $list = $this->rows('SELECT * FROM ' . $this->tbl('dse_package_installments') . ' WHERE package_id = ? ORDER BY due_date, id', [(int) $package_id]);
        // اللي متدفعش = سعر الباقة − المدفوع؛ بيتوزع على آخر الأقساط (الأحدث) — يعني الأقدم بيتغطى الأول
        $owed = max(0, (float) $p['price'] - $this->package_paid_amount($p));
        for ($i = count($list) - 1; $i >= 0; $i--) {
            $unpaid = min((float) $list[$i]['amount'], $owed);
            $owed  -= $unpaid;
            $list[$i]['unpaid'] = round($unpaid, 2);
        }
        foreach ($list as &$x) {
            $days      = (int) round((strtotime($x['due_date']) - strtotime($this->today())) / 86400);
            $x['days'] = $days;
            if ($x['unpaid'] <= 0.5) {
                $x['state'] = 'paid';
            } elseif ($days < 0) {
                $x['state'] = 'overdue';
            } elseif ($days === 0) {
                $x['state'] = 'due';
            } else {
                $x['state'] = $x['unpaid'] < (float) $x['amount'] - 0.5 ? 'partial' : 'upcoming';
            }
        }
        unset($x);
        return $list;
    }

    public function add_installment($package_id, $due_date, $amount, $note = null)
    {
        $this->ensure_renewal_columns();
        $p = $this->package($package_id);
        if ($p['status'] === 'cancelled') {
            throw new Exception('الباقة دي اتلغت');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $due_date)) {
            throw new Exception('اختار تاريخ القسط');
        }
        $amount = round((float) $amount, 2);
        if ($amount <= 0) {
            throw new Exception('اكتب مبلغ القسط');
        }
        $this->db->insert($this->tbl('dse_package_installments'), [
            'package_id' => $p['id'], 'clientid' => $p['clientid'], 'due_date' => $due_date, 'amount' => $amount,
            'note' => trim((string) $note) ?: null, 'created_by' => $this->staff_id(), 'created_at' => $this->now(),
        ]);
        return (int) $this->db->insert_id();
    }

    /** قسّم الباقي على N أقساط شهرية من تاريخ — بيمسح الأقساط اللي لسه متدفعتش ويعمل الجديدة */
    public function split_installments($package_id, $count, $first_date)
    {
        $p     = $this->package($package_id);
        $count = (int) $count;
        if ($count < 1 || $count > 24) {
            throw new Exception('عدد الأقساط من 1 لـ 24');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $first_date)) {
            throw new Exception('اختار تاريخ أول قسط');
        }
        $left = round((float) $p['price'] - $this->package_paid_amount($p), 2);
        if ($left <= 0.5) {
            throw new Exception('الباقة خالصة — مفيش باقي يتقسّط');
        }
        $this->ensure_renewal_columns();
        foreach ($this->package_installments($p['id']) as $x) {
            if ($x['state'] !== 'paid') {
                $this->db->query('DELETE FROM ' . $this->tbl('dse_package_installments') . ' WHERE id = ?', [(int) $x['id']]);
            }
        }
        $each = floor($left / $count);
        for ($i = 0; $i < $count; $i++) {
            $amt = $i === $count - 1 ? $left - $each * ($count - 1) : $each; // الفكة على آخر قسط
            $this->add_installment($p['id'], date('Y-m-d', strtotime($first_date . ' +' . $i . ' month')), $amt, 'قسط ' . ($i + 1) . ' من ' . $count);
        }
        return $count;
    }

    public function delete_installment($id)
    {
        $x = $this->row('SELECT * FROM ' . $this->tbl('dse_package_installments') . ' WHERE id = ?', [(int) $id]);
        if (!$x) {
            throw new Exception('القسط مش موجود');
        }
        $this->db->query('DELETE FROM ' . $this->tbl('dse_package_installments') . ' WHERE id = ?', [(int) $id]);
        return $x;
    }

    /**
     * الـ cron (يومي): تنبيه (CRM + إيميل لإنجي ومريم) يوم ميعاد القسط لو لسه متدفعش،
     * وتنبيه تاني عاجل لو عدّى أسبوع ومتدفعش. كل قسط مرة واحدة لكل نوع تنبيه.
     */
    public function check_installments()
    {
        $this->ensure_renewal_columns();
        if (!$this->db->table_exists($this->tbl('dse_package_installments'))) {
            return [];
        }
        $new = [];
        foreach ($this->rows('SELECT DISTINCT i.package_id FROM ' . $this->tbl('dse_package_installments') . ' i JOIN ' . $this->tbl('dse_packages') . " p ON p.id = i.package_id WHERE p.status <> 'cancelled' AND i.due_date <= ?", [$this->today()]) as $r) {
            $p = $this->package($r['package_id']);
            $c = $this->client($p['clientid']);
            foreach ($this->package_installments($p['id']) as $x) {
                if (!in_array($x['state'], ['due', 'overdue'], true)) {
                    continue;
                }
                $late = -$x['days'];
                $msg  = $c['company'] . ' — ' . ($late ? 'قسط متأخر ' . $late . ' يوم' : 'النهارده ميعاد قسط') . ' 💵' . "\n"
                    . 'المبلغ: ' . dse_money($x['unpaid']) . ($x['unpaid'] < (float) $x['amount'] - 0.5 ? ' (من ' . dse_money($x['amount']) . ')' : '')
                    . ' · ميعاده ' . dse_day($x['due_date']) . ' · باقة "' . $p['name'] . '"' . ($x['note'] ? ' — ' . $x['note'] : '') . "\n"
                    . 'كلّم العميل، وأول ما يدفع سجّل الدفعة من صفحته.';
                $id = $this->add_alert($p['clientid'], 'installment_due', 'inst:' . $x['id'] . ':due', $msg);
                if ($id) {
                    $new[] = $id;
                }
                if ($late >= 7) {
                    $id = $this->add_alert($p['clientid'], 'installment_due', 'inst:' . $x['id'] . ':late7', $msg, 'urgent');
                    if ($id) {
                        $new[] = $id;
                    }
                }
            }
        }
        return $new;
    }

    // =================================================================
    // خدمات الباقة: إعلانات ممولة + برمجة
    // =================================================================
    public function package_services($package_id)
    {
        $this->ensure_renewal_columns();
        if (!$this->db->table_exists($this->tbl('dse_package_services'))) {
            return [];
        }
        return $this->rows('SELECT * FROM ' . $this->tbl('dse_package_services') . ' WHERE package_id = ? ORDER BY id', [(int) $package_id]);
    }

    /**
     * ضيف خدمة للباقة (ترقية أو جوه باقة جديدة). الإعلانات: ميزانية للمنصة + أتعاب الشركة (رقم ثابت بالجنيه).
     * $raise_price: سعر الباقة بيزيد بسعر الخدمة (+ الميزانية لو بتتدفع عن طريقنا) — وبيتسجل في تاريخ الباقة
     */
    public function add_package_service($package_id, array $d, $raise_price = true)
    {
        $this->ensure_renewal_columns();
        $p       = $this->package($package_id);
        $service = (string) ($d['service'] ?? '');
        if (!isset(dse_services()[$service])) {
            throw new Exception('اختار الخدمة');
        }
        if ($p['status'] === 'cancelled') {
            throw new Exception('الباقة دي اتلغت');
        }
        $amount = round(max(0, (float) ($d['amount'] ?? 0)), 2);
        $budget = $service === 'ads' ? round(max(0, (float) ($d['ad_budget'] ?? 0)), 2) : null;
        if ($amount <= 0 && !$budget) {
            throw new Exception($service === 'ads' ? 'اكتب ميزانية الإعلانات أو أتعاب الشركة بالجنيه' : 'اكتب سعر الخدمة بالجنيه');
        }
        $plat = $service === 'ads' ? implode(',', array_intersect(array_map('strval', (array) ($d['platforms'] ?? [])), array_keys(dse_ad_platforms()))) : null;
        if ($service === 'ads' && is_string($d['platforms'] ?? null)) {
            $plat = implode(',', array_intersect(explode(',', $d['platforms']), array_keys(dse_ad_platforms())));
        }
        $this->db->insert($this->tbl('dse_package_services'), [
            'package_id' => $p['id'], 'clientid' => $p['clientid'], 'service' => $service,
            'title' => trim((string) ($d['title'] ?? '')) !== '' ? mb_substr(trim($d['title']), 0, 150) : null,
            'amount' => $amount, 'ad_budget' => $budget, 'platforms' => $plat ?: null,
            'status' => $service === 'ads' ? 'running' : 'pending', 'note' => trim((string) ($d['note'] ?? '')) ?: null,
            'created_by' => $this->staff_id(), 'created_at' => $this->now(),
        ]);
        $sid = (int) $this->db->insert_id();
        if ($raise_price) {
            $add = $amount + (float) $budget;
            $this->db->update($this->tbl('dse_packages'), ['price' => (float) $p['price'] + $add], ['id' => $p['id']]);
            $this->db->insert($this->tbl('dse_package_events'), [
                'package_id' => $p['id'], 'event' => 'service', 'old_price' => $p['price'], 'new_price' => (float) $p['price'] + $add,
                'old_end_date' => $p['end_date'], 'new_end_date' => $p['end_date'],
                'note' => 'ضاف ' . dse_services()[$service]['label'] . ($budget ? ' (ميزانية ' . dse_money($budget) . ' + أتعاب ' . dse_money($amount) . ')' : ''),
                'staff_id' => $this->staff_id(), 'created_at' => $this->now(),
            ]);
            $this->check_payment_due($p['id']);
        }
        return $sid;
    }

    public function update_service($service_id, array $d)
    {
        $sv = $this->row('SELECT * FROM ' . $this->tbl('dse_package_services') . ' WHERE id = ?', [(int) $service_id]);
        if (!$sv) {
            throw new Exception('الخدمة مش موجودة');
        }
        $row = ['updated_at' => $this->now()];
        if (isset($d['status'])) {
            if (!isset(dse_service_statuses()[$d['status']])) {
                throw new Exception('حالة غلط');
            }
            $row['status'] = $d['status'];
        }
        if (array_key_exists('note', $d)) {
            $row['note'] = trim((string) $d['note']) ?: null;
        }
        $this->db->update($this->tbl('dse_package_services'), $row, ['id' => (int) $sv['id']]);
        return $sv;
    }

    /** شيل خدمة اتضافت بالغلط — وسعر الباقة بيقل بيها لو $lower_price */
    public function remove_service($service_id, $lower_price = true)
    {
        $sv = $this->row('SELECT * FROM ' . $this->tbl('dse_package_services') . ' WHERE id = ?', [(int) $service_id]);
        if (!$sv) {
            throw new Exception('الخدمة مش موجودة');
        }
        $p = $this->package($sv['package_id']);
        $this->db->query('DELETE FROM ' . $this->tbl('dse_package_services') . ' WHERE id = ?', [(int) $sv['id']]);
        if ($lower_price) {
            $new = max(0, (float) $p['price'] - (float) $sv['amount'] - (float) $sv['ad_budget']);
            $this->db->update($this->tbl('dse_packages'), ['price' => $new], ['id' => $p['id']]);
            $this->db->insert($this->tbl('dse_package_events'), [
                'package_id' => $p['id'], 'event' => 'service', 'old_price' => $p['price'], 'new_price' => $new,
                'old_end_date' => $p['end_date'], 'new_end_date' => $p['end_date'], 'note' => 'شال ' . dse_services()[$sv['service']]['label'],
                'staff_id' => $this->staff_id(), 'created_at' => $this->now(),
            ]);
        }
        return $sv;
    }

    /** "📣 إعلانات 5,000 + أتعاب 1,250 · 🌐 ويب سايت" */
    public function services_text($package_id)
    {
        return implode(' · ', array_map(function ($x) {
            $l = dse_services()[$x['service']]['label'] ?? $x['service'];
            return $l . ($x['title'] ? ' (' . $x['title'] . ')' : '') . ($x['service'] === 'ads' && $x['ad_budget'] ? ' ' . dse_money($x['ad_budget']) . ' + أتعاب ' . dse_money($x['amount']) : '');
        }, $this->package_services($package_id)));
    }

    // =================================================================
    // كالندر المحتوى (الميديا): هدف شهري + مواضيع بتواريخ + سكربت + مانوال
    // =================================================================
    private function month_ok($month)
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $month)) {
            throw new Exception('الشهر غلط');
        }
        return $month;
    }

    /** خطة الشهر (ولو مش موجودة: null، أو بتتعمل لو $create) */
    public function content_plan($clientid, $month, $create = false)
    {
        $this->ensure_renewal_columns();
        $this->month_ok($month);
        $p = $this->row('SELECT * FROM ' . $this->tbl('dse_content_plans') . ' WHERE clientid = ? AND month = ?', [(int) $clientid, $month]);
        if (!$p && $create) {
            $this->client($clientid);
            $prev = $this->row('SELECT * FROM ' . $this->tbl('dse_content_plans') . ' WHERE clientid = ? AND month < ? ORDER BY month DESC LIMIT 1', [(int) $clientid, $month]);
            $goal = $prev['goal'] ?? 'sales';
            $this->db->insert($this->tbl('dse_content_plans'), [
                'clientid' => (int) $clientid, 'month' => $month, 'goal' => $goal, 'target' => $prev['target'] ?? null,
                'cta' => $prev['cta'] ?? dse_content_goals()[$goal]['cta'], 'cta_link' => $prev['cta_link'] ?? null,
                'created_by' => $this->staff_id(), 'created_at' => $this->now(),
            ]);
            $p = $this->row('SELECT * FROM ' . $this->tbl('dse_content_plans') . ' WHERE id = ?', [(int) $this->db->insert_id()]);
        }
        return $p ?: null;
    }

    public function save_content_plan($clientid, $month, array $d)
    {
        $p    = $this->content_plan($clientid, $month, true);
        $goal = (string) ($d['goal'] ?? $p['goal']);
        if (!isset(dse_content_goals()[$goal])) {
            throw new Exception('اختار هدف الشهر');
        }
        $row = ['goal' => $goal, 'updated_at' => $this->now()];
        foreach (['target', 'result'] as $k) {
            if (array_key_exists($k, $d)) {
                $row[$k] = $d[$k] === '' || $d[$k] === null ? null : max(0, (int) $d[$k]);
            }
        }
        foreach (['cta' => 255, 'cta_link' => 255, 'result_note' => 255] as $k => $len) {
            if (array_key_exists($k, $d)) {
                $row[$k] = trim((string) $d[$k]) === '' ? null : mb_substr(trim($d[$k]), 0, $len);
            }
        }
        if (array_key_exists('notes', $d)) {
            $row['notes'] = trim((string) $d['notes']) ?: null;
        }
        if ($goal !== $p['goal'] && empty($d['cta'])) {
            $row['cta'] = dse_content_goals()[$goal]['cta']; // الهدف اتغيّر ← CTA الهدف الجديد
        }
        $this->db->update($this->tbl('dse_content_plans'), $row, ['id' => (int) $p['id']]);
        return (int) $p['id'];
    }

    public function content_items($plan_id)
    {
        return $this->rows('SELECT * FROM ' . $this->tbl('dse_content_items') . ' WHERE plan_id = ? ORDER BY publish_date, id', [(int) $plan_id]);
    }

    public function content_item($id)
    {
        $it = $this->row('SELECT * FROM ' . $this->tbl('dse_content_items') . ' WHERE id = ?', [(int) $id]);
        if (!$it) {
            throw new Exception('الموضوع مش موجود');
        }
        return $it;
    }

    /** ضيف / عدّل موضوع: التاريخ جوه الشهر · النوع والعمود صح · الـ CTA الفاضي بياخد CTA الشهر */
    public function save_content_item($plan_id, array $d, $id = null)
    {
        $plan = $this->row('SELECT * FROM ' . $this->tbl('dse_content_plans') . ' WHERE id = ?', [(int) $plan_id]);
        if (!$plan) {
            throw new Exception('خطة الشهر مش موجودة');
        }
        $old  = $id ? $this->content_item($id) : null;
        $date = (string) ($d['publish_date'] ?? ($old['publish_date'] ?? ''));
        [$ra, $rb] = $this->plan_range($plan['clientid'], $plan['month']);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < $ra || $date > $rb) {
            throw new Exception('تاريخ النشر لازم يبقى جوه فترة الخطة (' . dse_day($ra) . ' – ' . dse_day($rb) . ')');
        }
        $type   = (string) ($d['type'] ?? ($old['type'] ?? 'reel'));
        $pillar = (string) ($d['pillar'] ?? ($old['pillar'] ?? 'educational'));
        $status = (string) ($d['status'] ?? ($old['status'] ?? 'idea'));
        if (!isset(dse_post_types()[$type]) || !isset(dse_content_pillars()[$pillar]) || !isset(dse_content_statuses()[$status])) {
            throw new Exception('النوع أو العمود أو الحالة غلط');
        }
        $row = ['publish_date' => $date, 'type' => $type, 'pillar' => $pillar, 'status' => $status, 'updated_at' => $this->now()];
        foreach (['topic' => 255, 'hook' => 255, 'cta' => 255, 'post_url' => 500, 'notes' => 255] as $k => $len) {
            if (array_key_exists($k, $d)) {
                $row[$k] = mb_substr(trim((string) $d[$k]), 0, $len);
            }
        }
        if (array_key_exists('script', $d)) {
            $row['script'] = trim((string) $d['script']) ?: null;
        }
        if (array_key_exists('viral', $d)) {
            $row['viral'] = (string) $d['viral'] === '1' ? 1 : 0;
        }
        if (array_key_exists('views', $d)) {
            $v = preg_replace('/[^\d]/', '', (string) $d['views']);
            $row['views'] = $v === '' ? null : (int) $v;
        }
        if (!empty($row['viral']) && trim((string) ($row['topic'] ?? $old['topic'] ?? '')) === '') {
            throw new Exception('اكتب الموضوع قبل ما تعلّمه Viral');
        }
        if (in_array($status, ['script', 'review', 'approved', 'filmed', 'published'], true) && trim((string) ($row['topic'] ?? $old['topic'] ?? '')) === '') {
            throw new Exception('اكتب الموضوع الأول');
        }
        if ($status === 'script' && trim((string) ($row['script'] ?? $old['script'] ?? '')) === '') {
            throw new Exception('اكتب السكربت قبل ما تعلّمه "جاهز"');
        }
        if ($status === 'published' && !preg_match('~^https?://~i', (string) ($row['post_url'] ?? $old['post_url'] ?? ''))) {
            throw new Exception('حط لينك البوست علشان تعلّمه "نزل"');
        }
        if (($row['cta'] ?? $old['cta'] ?? '') === '') {
            $row['cta'] = $plan['cta'] ?: dse_content_goals()[$plan['goal']]['cta'];
        }
        if ($old) {
            $this->db->update($this->tbl('dse_content_items'), $row, ['id' => (int) $old['id']]);
            return (int) $old['id'];
        }
        $this->db->insert($this->tbl('dse_content_items'), $row + [
            'plan_id' => (int) $plan['id'], 'clientid' => (int) $plan['clientid'], 'topic' => $row['topic'] ?? '',
            'created_by' => $this->staff_id(), 'created_at' => $this->now(),
        ]);
        return (int) $this->db->insert_id();
    }

    /**
     * مكتبة المواضيع والسكربتات اللي عملت viral — بتخصص العميل.
     * $specialty: مفتاح من dse_specialties ('' = الكل) · $type: reel/… ('' = الكل) · $q: بحث في الموضوع/الهوك/السكربت
     */
    public function content_library($specialty = '', $type = '', $q = '', $limit = 200)
    {
        $this->ensure_renewal_columns();
        $sql = 'SELECT i.*, ' . $this->name_sql('c') . ' AS company, x.specialty, x.specialty_other FROM ' . $this->tbl('dse_content_items') . ' i
                  JOIN ' . $this->tbl('clients') . ' c ON c.userid = i.clientid
                  LEFT JOIN ' . $this->tbl('dse_clients') . ' x ON x.clientid = i.clientid
                 WHERE i.viral = 1';
        $b = [];
        if ($specialty === 'none') {
            $sql .= " AND (x.specialty IS NULL OR x.specialty = '')";
        } elseif ($specialty !== '') {
            $sql .= ' AND x.specialty = ?';
            $b[]  = $specialty;
        }
        if ($type !== '') {
            $sql .= ' AND i.type = ?';
            $b[]  = $type;
        }
        if (trim($q) !== '') {
            $sql .= ' AND (i.topic LIKE ? OR i.hook LIKE ? OR i.script LIKE ?)';
            $like = '%' . trim($q) . '%';
            array_push($b, $like, $like, $like);
        }
        $rows = $this->rows($sql . ' ORDER BY i.views IS NULL, i.views DESC, i.publish_date DESC, i.id DESC LIMIT ' . (int) $limit, $b);
        foreach ($rows as &$r) {
            $r['specialty_label'] = dse_specialty_label($r['specialty'], $r['specialty_other']);
        }
        return $rows;
    }

    /** عدد الـ viral لكل تخصص (لأزرار الفلتر) */
    public function library_counts()
    {
        $this->ensure_renewal_columns();
        $out = [];
        foreach ($this->rows('SELECT COALESCE(x.specialty, \'\') AS sp, COUNT(*) AS n FROM ' . $this->tbl('dse_content_items') . ' i LEFT JOIN ' . $this->tbl('dse_clients') . ' x ON x.clientid = i.clientid WHERE i.viral = 1 GROUP BY COALESCE(x.specialty, \'\')') as $r) {
            $out[$r['sp'] === '' ? 'none' : $r['sp']] = (int) $r['n'];
        }
        return $out;
    }

    /** خد موضوع من المكتبة لخطة عميل (نسخة جديدة "فكرة" — الـ viral مش بيتنسخ لحد ما يثبت نفسه) */
    public function copy_from_library($item_id, $plan_id, $publish_date)
    {
        $src = $this->content_item($item_id);
        if (!(int) $src['viral']) {
            throw new Exception('الموضوع ده مش في المكتبة');
        }
        $plan = $this->row('SELECT * FROM ' . $this->tbl('dse_content_plans') . ' WHERE id = ?', [(int) $plan_id]);
        $id   = $this->save_content_item($plan_id, [
            'publish_date' => $publish_date, 'type' => $src['type'], 'pillar' => $src['pillar'], 'status' => trim((string) $src['script']) !== '' ? 'script' : 'idea',
            'topic' => $src['topic'], 'hook' => (string) $src['hook'], 'script' => (string) $src['script'],
            'cta' => $plan && $plan['cta'] ? '' : (string) $src['cta'], // CTA الشهر بتاع العميل الجديد أولى
            'notes' => 'من المكتبة 🔥 (' . mb_substr((string) $this->client($src['clientid'])['company'], 0, 60) . ')',
        ]);
        return $id;
    }

    public function delete_content_item($id)
    {
        $it = $this->content_item($id);
        $this->db->query('DELETE FROM ' . $this->tbl('dse_content_items') . ' WHERE id = ?', [(int) $it['id']]);
        return $it;
    }

    /**
     * فترة خطة الشهر = فترة الباقة: لو العميل باقته بدأت في الشهر ده (مثلًا 17/12) ← من 17/12 لحد آخر يوم في الباقة (16/1).
     * لو مفيش باقة بدأت في الشهر ← الشهر كله، من بعد آخر يوم في باقة الشهر اللي فات لو كانت داخلة فيه.
     * بيرجع [من, لحد].
     */
    public function plan_range($clientid, $month)
    {
        $first = $month . '-01';
        $last  = date('Y-m-t', strtotime($first));
        $pkg   = $this->row('SELECT start_date, end_date FROM ' . $this->tbl('dse_packages') . " WHERE clientid = ? AND status <> 'cancelled' AND (historic IS NULL OR historic = 0)
            AND start_date BETWEEN ? AND ? ORDER BY start_date DESC, id DESC LIMIT 1", [(int) $clientid, $first, $last]);
        if ($pkg) {
            return [$pkg['start_date'], max($pkg['start_date'], $pkg['end_date'])];
        }
        $prev = $this->row('SELECT end_date FROM ' . $this->tbl('dse_packages') . " WHERE clientid = ? AND status <> 'cancelled' AND (historic IS NULL OR historic = 0)
            AND start_date BETWEEN ? AND ? ORDER BY start_date DESC, id DESC LIMIT 1", [(int) $clientid, date('Y-m-01', strtotime($first . ' -1 month')), date('Y-m-d', strtotime($first) - 86400)]);
        if ($prev && $prev['end_date'] >= $first && $prev['end_date'] < $last) {
            $first = date('Y-m-d', strtotime($prev['end_date']) + 86400); // أول الشهر تبع خطة الباقة اللي فاتت
        }
        return [$first, $last];
    }

    /** التاريخ ده تبع خطة أنهي شهر؟ (17/1 ممكن يبقى تبع خطة ديسمبر لو الباقة من 17/12 لـ 16/1) */
    public function plan_month_for_date($clientid, $date)
    {
        $m = substr($date, 0, 7);
        foreach ([date('Y-m', strtotime($m . '-01 -1 month')), $m] as $mm) {
            [$a, $b] = $this->plan_range($clientid, $mm);
            if ($date >= $a && $date <= $b) {
                return $mm;
            }
        }
        return $m;
    }

    /** املا الشهر من مواعيد التنزيل: خانة فاضية لكل ميعاد (مبيكررش اللي موجود) ← بيرجع كام اتضاف */
    public function fill_plan_from_schedule($plan_id)
    {
        $plan  = $this->row('SELECT * FROM ' . $this->tbl('dse_content_plans') . ' WHERE id = ?', [(int) $plan_id]);
        $slots = $plan ? $this->publish_slots($plan['clientid']) : [];
        if (!$slots) {
            throw new Exception('حط مواعيد التنزيل في بروفايل العميل الأول (الأحد ريل · التلات تصميم …)');
        }
        $have = [];
        foreach ($this->content_items($plan['id']) as $it) {
            $have[$it['publish_date'] . '|' . $it['type']] = 1;
        }
        // بيتوزّع على الأعمدة بنسب هدف الشهر
        $mix   = dse_content_goals()[$plan['goal']]['mix'];
        $cycle = [];
        foreach ($mix as $p => $pct) {
            for ($i = 0; $i < round($pct / 10); $i++) {
                $cycle[] = $p;
            }
        }
        $n = 0;
        [$ra, $rb] = $this->plan_range($plan['clientid'], $plan['month']); // فترة الباقة (17/12 → 16/1) أو الشهر
        for ($ts = strtotime($ra); $ts <= strtotime($rb); $ts += 86400) {
            $date = date('Y-m-d', $ts);
            $wd   = (int) date('w', strtotime($date));
            if (!isset($slots[$wd]) || isset($have[$date . '|' . $slots[$wd]])) {
                continue;
            }
            $this->save_content_item($plan['id'], ['publish_date' => $date, 'type' => $slots[$wd], 'pillar' => $cycle[$n % count($cycle)], 'topic' => '']);
            $n++;
        }
        return $n;
    }

    /** ملخص الخطة: بالحالة · بالعمود (والنسبة المقترحة) · بالنوع · فاضي من غير موضوع */
    public function content_summary(array $plan, array $items)
    {
        $by = ['status' => [], 'pillar' => [], 'type' => []];
        foreach ($items as $it) {
            foreach (['status', 'pillar', 'type'] as $k) {
                $by[$k][$it[$k]] = ($by[$k][$it[$k]] ?? 0) + 1;
            }
        }
        $total = count($items);
        $mix   = [];
        foreach (dse_content_goals()[$plan['goal']]['mix'] as $p => $want) {
            $mix[$p] = ['want' => $want, 'have' => $total ? (int) round(100 * ($by['pillar'][$p] ?? 0) / $total) : 0, 'count' => $by['pillar'][$p] ?? 0];
        }
        return [
            'total' => $total, 'by' => $by, 'mix' => $mix,
            'no_topic' => count(array_filter($items, function ($i) { return trim($i['topic']) === ''; })),
            'no_script' => count(array_filter($items, function ($i) { return in_array($i['type'], ['reel', 'youtube', 'podcast'], true) && trim((string) $i['script']) === ''; })),
            'published' => $by['status']['published'] ?? 0,
            'achieved' => $plan['target'] ? ($plan['result'] !== null ? (int) round(100 * (int) $plan['result'] / max(1, (int) $plan['target'])) : null) : null,
        ];
    }

    /** صفحة الميديا: كل العملاء اللي باقتهم شغالة + حالة خطة الشهر */
    public function content_overview($month)
    {
        $this->ensure_renewal_columns();
        $this->month_ok($month);
        $out = [];
        foreach ($this->rows('SELECT DISTINCT p.clientid, ' . $this->name_sql('c') . ' AS company FROM ' . $this->tbl('dse_packages') . ' p JOIN ' . $this->tbl('clients') . " c ON c.userid = p.clientid WHERE p.status IN ('active','pending') ORDER BY company") as $r) {
            $plan  = $this->content_plan($r['clientid'], $month);
            $items = $plan ? $this->content_items($plan['id']) : [];
            $out[] = ['clientid' => (int) $r['clientid'], 'company' => $r['company'], 'plan' => $plan, 'state' => $this->plan_state($plan),
                'summary' => $plan ? $this->content_summary($plan, $items) : null, 'slots' => count($this->publish_slots($r['clientid']))];
        }
        return $out;
    }

    // =================================================================
    // مواعيد التنزيل (الأحد ريل · التلات تصميم …)
    // =================================================================
    /** [weekday => type] */
    public function publish_slots($clientid)
    {
        $this->ensure_renewal_columns();
        if (!$this->db->table_exists($this->tbl('dse_publish_slots'))) {
            return [];
        }
        $out = [];
        foreach ($this->rows('SELECT weekday, type FROM ' . $this->tbl('dse_publish_slots') . ' WHERE clientid = ? ORDER BY weekday', [(int) $clientid]) as $r) {
            $out[(int) $r['weekday']] = $r['type'];
        }
        return $out;
    }

    /** $days = [weekday => ''|reel|design] */
    public function save_publish_slots($clientid, array $days)
    {
        $this->ensure_renewal_columns();
        $this->client($clientid);
        $this->db->query('DELETE FROM ' . $this->tbl('dse_publish_slots') . ' WHERE clientid = ?', [(int) $clientid]);
        $n = 0;
        foreach ($days as $wd => $type) {
            $wd = (int) $wd;
            if ($wd < 0 || $wd > 6 || !isset(dse_post_types()[$type])) {
                continue;
            }
            $this->db->insert($this->tbl('dse_publish_slots'), ['clientid' => (int) $clientid, 'weekday' => $wd, 'type' => $type]);
            $n++;
        }
        return $n;
    }

    /** نزل النهارده بوست من النوع ده؟ */
    private function posted_on($clientid, $type, $day)
    {
        return (bool) $this->row('SELECT id FROM ' . $this->tbl('dse_posts') . " WHERE clientid = ? AND (type = ? OR (? = 'reel' AND source = 'sub')) AND published_at >= ? AND published_at < ? LIMIT 1",
            [(int) $clientid, $type, $type, $day . ' 00:00:00', date('Y-m-d', strtotime($day . ' +1 day')) . ' 00:00:00']);
    }

    /**
     * بيمشي على مواعيد التنزيل يوم بيوم: الريلز الجاهزة تكفي لحد إمتى؟
     * بيرجّع [runout => أول يوم تنزيل ريل مفيهوش محتوى (أو null), days => كام يوم لحده, upcoming => أقرب 4 مواعيد]
     */
    public function schedule_runout($clientid, $ready, array $slots, $stock_type = 'reel')
    {
        $today    = $this->today();
        $upcoming = [];
        $runout   = null;
        $stock    = $ready;
        for ($d = 0; $d < 180 && (!$runout || count($upcoming) < 4); $d++) {
            $day = date('Y-m-d', strtotime($today . ' +' . $d . ' days'));
            $wd  = (int) date('w', strtotime($day));
            if (!isset($slots[$wd])) {
                continue;
            }
            $type = $slots[$wd];
            if ($d === 0 && $this->posted_on($clientid, $type, $day)) {
                continue; // ميعاد النهارده نزل خلاص
            }
            if (count($upcoming) < 4) {
                $upcoming[] = ['day' => $day, 'type' => $type];
            }
            if ($type === $stock_type && !$runout) {
                if ($stock <= 0) {
                    $runout = $day;
                } else {
                    $stock--;
                }
            }
        }
        return ['runout' => $runout, 'days' => $runout ? (int) round((strtotime($runout) - strtotime($today)) / 86400) : null, 'upcoming' => $upcoming];
    }

    /** مواعيد تنزيل النهارده لكل العملاء (لصفحة "نزل على السوشيال") — ونزل ولا لأ */
    public function due_today()
    {
        $this->ensure_renewal_columns();
        if (!$this->db->table_exists($this->tbl('dse_publish_slots'))) {
            return [];
        }
        $day = $this->today();
        $out = [];
        foreach ($this->rows('SELECT s.clientid, s.type, ' . $this->name_sql('c') . ' AS company FROM ' . $this->tbl('dse_publish_slots') . ' s JOIN ' . $this->tbl('clients') . ' c ON c.userid = s.clientid WHERE s.weekday = ? ORDER BY company', [(int) date('w', $this->t())]) as $r) {
            if (!$this->active_package($r['clientid']) || $this->is_paused($r['clientid'], $day)) {
                continue;
            }
            $r['done'] = $this->posted_on($r['clientid'], $r['type'], $day);
            $out[]     = $r;
        }
        return $out;
    }

    // =================================================================
    // المحتوى الجاهز (اتصوّر ومنزلش) ومين محتاج ييجي يصوّر
    // =================================================================
    /**
     * لكل عميل باقته شغالة وفيها ريلز: اتصوّر كام · نزل كام · جاهز كام · بينزل كام في الأسبوع ·
     * الجاهز يكفي كام يوم · آخر تصوير · عنده ميعاد جاي؟ · فاضله ريلز في الباقة؟
     */
    public function content_runway($only_client = null)
    {
        if ($only_client) {
            $this->sync_client_packages($only_client);
        } else {
            $this->sync_all_packages();
        }
        $out  = [];
        $def  = max(0.5, (float) $this->opt('dse_default_posts_per_week', 2));
        $from = date('Y-m-d H:i:s', $this->t() - 28 * 86400);
        foreach ($this->rows('SELECT DISTINCT clientid FROM ' . $this->tbl('dse_packages') . " WHERE status = 'active' AND start_date <= ?" . ($only_client ? ' AND clientid = ' . (int) $only_client : ''), [$this->today()]) as $r) {
            $cid = (int) $r['clientid'];
            $pkg = $this->active_package($cid);
            if (!$pkg) {
                continue;
            }
            $bal   = $this->balance($pkg['id']);
            $slots = $this->publish_slots($cid);
            $last  = $this->row('SELECT MAX(start_at) d FROM ' . $this->tbl('dse_sessions') . " WHERE clientid = ? AND status = 'done'", [$cid])['d'] ?? null;
            $next  = $this->row('SELECT MIN(start_at) d FROM ' . $this->tbl('dse_sessions') . " WHERE clientid = ? AND status = 'booked' AND start_at > ?", [$cid, $this->now()])['d'] ?? null;
            $since = $last ? (int) floor(($this->t() - strtotime($last)) / 86400) : (int) floor(($this->t() - strtotime($pkg['start_date'])) / 86400);
            $c     = $this->client($cid);
            // المخزون بيتحسب للأنواع اللي بالعدد وبتتصوّر: الريلز وحلقات البودكاست (اليوتيوب بالساعات فمفيش "عدد جاهز")
            foreach (['reel' => 'ريل', 'podcast' => 'حلقة'] as $type => $unit) {
                if (!isset($bal[$type])) {
                    continue;
                }
                // 2.10.4: الجاهز = أكبر (اللي اتصوّر من جلسة معيّنة لحد دلوقتي − اللي نزل من يومها) على كل الجلسات.
                // يعني الجلسة الأخيرة متاكلهاش ريلز نزلت قبلها (تصوير قديم / تسجيل ناقص) — اللي لسه متصوّر ومنزلش بيفضل جاهز
                $src     = " AND (source IS NULL OR source NOT IN ('voice','repost'))"; // ريل الفويس والريل القديم مش من التصوير
                $ready   = 0.0;
                $cum     = 0.0;
                foreach ($this->rows('SELECT start_at, actual_qty FROM ' . $this->tbl('dse_sessions') . " WHERE clientid = ? AND status = 'done' AND type = ? ORDER BY start_at DESC", [$cid, $type]) as $ss) {
                    $cum += (float) $ss['actual_qty'];
                    $pub  = (int) ($this->row('SELECT COUNT(*) n FROM ' . $this->tbl('dse_posts') . ' WHERE clientid = ? AND type = ? AND published_at >= ?' . $src, [$cid, $type, $ss['start_at']])['n'] ?? 0);
                    $ready = max($ready, $cum - $pub);
                }
                $filmed    = $cum; // للعرض: الإجمالي
                $published = (int) ($this->row('SELECT COUNT(*) n FROM ' . $this->tbl('dse_posts') . ' WHERE clientid = ? AND type = ?' . $src, [$cid, $type])['n'] ?? 0);
                $recent    = (int) ($this->row('SELECT COUNT(*) n FROM ' . $this->tbl('dse_posts') . ' WHERE clientid = ? AND type = ? AND published_at >= ?', [$cid, $type, $from])['n'] ?? 0);
                $sched     = count(array_filter($slots, function ($t) use ($type) { return $t === $type; }));
                // في الأسبوع: من مواعيد التنزيل، وإلا من آخر 4 أسابيع، وإلا الافتراضي (للريلز) / حلقة في الأسبوع (للبودكاست)
                $rate      = $sched > 0 ? $sched : ($recent > 0 ? $recent / 4 : ($type === 'reel' ? $def : 1));
                $plan      = $sched > 0 ? $this->schedule_runout($cid, $ready, $slots, $type) : ['runout' => null, 'days' => null, 'upcoming' => $slots ? $this->schedule_runout($cid, 0, $slots, $type)['upcoming'] : []];
                $out[] = [
                    'clientid' => $cid, 'company' => $c['company'], 'package' => $pkg, 'type' => $type, 'unit' => $unit, 'type_name' => dse_type_name($type),
                    'filmed' => $filmed, 'published' => $published,
                    'ready' => $ready, 'rate' => round($rate, 1), 'rate_known' => $sched > 0 || $recent > 0, 'from_schedule' => $sched > 0,
                    'days_left' => $plan['days'] !== null ? $plan['days'] : (int) floor($ready / $rate * 7), 'runout' => $plan['runout'],
                    'slots' => $slots, 'upcoming' => $plan['upcoming'],
                    'last_film' => $last, 'days_since_film' => $since, 'next_session' => $next,
                    'reels_left' => (float) $bal[$type]['remaining'], 'balance_text' => $this->balance_text($pkg['id']),
                ];
            }
        }
        usort($out, function ($a, $b) { return [$a['next_session'] !== null, $a['days_left'], -$a['days_since_film']] <=> [$b['next_session'] !== null, $b['days_left'], -$b['days_since_film']]; });
        return $out;
    }

    /**
     * الـ cron (يومي): تنبيه للفريق (مريم وإنجي وإبراهيم) لو العميل محتاج ييجي يصوّر:
     * مفيش محتوى جاهز، أو الجاهز ميكفيش أسبوع نشر، أو بقاله أسبوع مصوّرش — وعنده ريلز في الباقة ومفيش ميعاد محجوز.
     * مرة واحدة في الأسبوع لكل عميل.
     */
    public function check_content_runway()
    {
        $gap = max(1, (int) $this->opt('dse_film_gap_days', 7));
        $new = [];
        foreach ($this->content_runway() as $r) {
            if ($r['next_session'] || $r['reels_left'] <= 0) {
                continue; // جاي يصوّر خلاص، أو مفيش رصيد تصوير (تنبيه الباقة بيغطيه)
            }
            $empty = $r['ready'] <= 0;
            $short = !$empty && $r['days_left'] <= 7; // المحتوى بيخلص خلال أسبوع ← لازم يحجز دلوقتي
            $idle  = $r['days_since_film'] >= $gap;
            if (!$empty && !$short && !$idle) {
                continue;
            }
            $u   = $r['unit'];
            list($plural, $one) = $r['type'] === 'podcast' ? ['حلقات البودكاست الجاهزة', 'حلقة بودكاست'] : ['الريلز الجاهزة', 'ريل'];
            $why = $empty ? '⚠️ مفيش ولا ' . $one . ' متصوّر جاهز للنشر' . ($r['runout'] ? ' — ميعاد التنزيل الجاي ' . dse_day($r['runout']) . ' هيفوت' : '')
                : ($short ? $plural . ' (' . dse_num($r['ready']) . ') بتخلص ' . ($r['runout'] ? 'يوم ' . dse_day($r['runout']) : 'بعد ~' . $r['days_left'] . ' يوم') : 'فيه ' . dse_num($r['ready']) . ' ' . $u . ' جاهز');
            $msg = $r['company'] . ' — محتاج ييجي يصوّر 🎬' . "\n"
                . $why . ' · بينزله ' . dse_num($r['rate']) . ' ' . $u . ' في الأسبوع' . ($r['from_schedule'] ? ' (حسب مواعيد التنزيل)' : ($r['rate_known'] ? '' : ' (تقديري — حط مواعيد التنزيل في بروفايله)')) . "\n"
                . ($r['last_film'] ? 'آخر تصوير ' . dse_day($r['last_film']) . ' (من ' . $r['days_since_film'] . ' يوم)' : 'مصوّرش خالص في الباقة دي') . ' · فاضله في الباقة: ' . $r['balance_text'] . "\n"
                . 'كلّمه واحجزله ميعاد تصوير.' . "\n"
                . '💡 لو العميل مشغول: ابعتله سكربت يسجّل عليه فويس بصوته، وإحنا نعمل عليه فيديوهات B-roll.';
            $id = $this->add_alert($r['clientid'], 'no_content', 'content:' . $r['clientid'] . ':' . ($r['type'] === 'reel' ? '' : $r['type'] . ':') . date('o-W', $this->t()), $msg, $empty ? 'urgent' : 'normal');
            if ($id) {
                $new[] = $id;
            }
        }
        return $new;
    }

    /** الـ cron (يومي): الباقات اللي هتخلص خلال dse_renewal_days_before يوم ومفيش تجديد — مرة واحدة لكل باقة */
    public function check_packages_ending()
    {
        $soon = date('Y-m-d', strtotime($this->today() . ' +' . max(1, (int) $this->opt('dse_renewal_days_before', 7)) . ' days'));
        $new  = [];
        foreach ($this->rows('SELECT * FROM ' . $this->tbl('dse_packages') . " WHERE status = 'active' AND end_date >= ? AND end_date <= ?", [$this->today(), $soon]) as $p) {
            if ($this->row('SELECT id FROM ' . $this->tbl('dse_packages') . " WHERE clientid = ? AND id <> ? AND status IN ('pending','active') AND end_date > ? LIMIT 1", [$p['clientid'], $p['id'], $p['end_date']])) {
                continue; // جدد خلاص
            }
            $c    = $this->client($p['clientid']);
            $days = (int) round((strtotime($p['end_date']) - strtotime($this->today())) / 86400);
            $id   = $this->add_alert($p['clientid'], 'package_ending', 'ending:' . $p['id'],
                $c['company'] . ' — باقة "' . $p['name'] . '" هتخلص ' . dse_day($p['end_date']) . ($days ? ' (بعد ' . $days . ' يوم)' : ' (النهارده)')
                . ' · فاضله: ' . $this->balance_text($p['id']) . "\nكلّمه على التجديد، واحجز اللي فاضل قبل ما تخلص.");
            if ($id) {
                $new[] = $id;
            }
        }
        return $new;
    }

    /** كل الباقات الشغالة: هل الشغل سبق الفلوس؟ (مع الـ cron — لو اتسجل دفع أو اتلغى) */
    public function check_all_payments()
    {
        $this->new_alerts = [];
        foreach ($this->rows('SELECT id FROM ' . $this->tbl('dse_packages') . " WHERE status = 'active'") as $p) {
            $this->check_payment_due($p['id']);
        }
        return $this->new_alerts;
    }

    /** كل الباقات: تفعيل بالفاتورة + انتهاء المدة */
    // =================================================================
    // الدفعات (أقساط من غير عدد) + التجديد
    // =================================================================
    /** موديل Perfex (invoices_model / payments_model) لو موجود — في الاختبارات بيرجع null */
    private function perfex_model($name)
    {
        if (!function_exists('get_instance')) {
            return null;
        }
        $CI = &get_instance();
        if (!is_object($CI) || !isset($CI->load) || !method_exists($CI->load, 'model')) {
            return null;
        }
        try {
            $CI->load->model($name);
        } catch (Throwable $e) {
            return null;
        }
        return isset($CI->$name) && is_object($CI->$name) ? $CI->$name : null;
    }

    public function payment_modes()
    {
        if (!$this->db->table_exists($this->tbl('payment_modes'))) {
            return [];
        }
        return $this->rows('SELECT id, name FROM ' . $this->tbl('payment_modes') . ' WHERE active = 1 ORDER BY id');
    }

    /** كل الدفعات اللي اتسجلت على فواتير الباقة */
    public function package_payments($package_id)
    {
        $modes = $this->db->table_exists($this->tbl('payment_modes'));
        return $this->rows('SELECT r.*' . ($modes ? ', pm.name AS mode_name' : '') . ' FROM ' . $this->tbl('invoicepaymentrecords') . ' r
              JOIN ' . $this->tbl('dse_package_invoices') . ' pi ON pi.invoice_id = r.invoiceid'
            . ($modes ? ' LEFT JOIN ' . $this->tbl('payment_modes') . ' pm ON pm.id = r.paymentmode' : '')
            . ' WHERE pi.package_id = ? ORDER BY r.date, r.id', [(int) $package_id]);
    }

    /** فاتورة Perfex للباقة بالمبلغ ده (لما مفيش فاتورة مربوطة فيها مكان للدفعة) */
    private function create_package_invoice(array $p, $amount, $label, $due = null)
    {
        // أسعار الباقات بالجنيه ← الفاتورة بالجنيه (EGP) حتى لو العميل عملته الافتراضية دولار / يورو
        $currency = 0;
        foreach ($this->currencies_fx() as $cid => $cx) {
            if ($cx['egp']) {
                $currency = $cid;
                break;
            }
        }
        if (!$currency) {
            $c        = $this->row('SELECT default_currency FROM ' . $this->tbl('clients') . ' WHERE userid = ?', [(int) $p['clientid']]);
            $currency = (int) ($c['default_currency'] ?? 0);
        }
        if (!$currency && $this->db->table_exists($this->tbl('currencies'))) {
            $currency = (int) ($this->row('SELECT id FROM ' . $this->tbl('currencies') . ' WHERE isdefault = 1')['id'] ?? 0);
        }
        $desc = $label . ' — ' . $p['name'];
        $long = dse_day($p['start_date']) . ' ← ' . dse_day($p['end_date']);
        $inv  = $this->perfex_model('invoices_model');
        if ($inv) {
            $d  = function ($v) { return function_exists('_d') ? _d($v) : $v; };
            $id = $inv->add([
                'clientid' => (int) $p['clientid'], 'number' => get_option('next_invoice_number'), 'date' => $d($this->today()), 'duedate' => $d($due ?: $this->today()),
                'currency' => $currency, 'subtotal' => $amount, 'total' => $amount, 'discount_total' => 0, 'adjustment' => 0, 'show_quantity_as' => 1,
                'clientnote' => '', 'terms' => '', 'adminnote' => 'اتعملت من الاستوديو والباقات',
                'newitems' => [['description' => $desc, 'long_description' => $long, 'qty' => 1, 'unit' => '', 'rate' => $amount, 'order' => 1, 'taxname' => []]],
            ]);
            if (!$id) {
                throw new Exception('Perfex مارضيش يعمل الفاتورة — اعملها من الفواتير واربطها');
            }
        } else { // من غير Perfex (الاختبارات)
            $row = ['clientid' => (int) $p['clientid'], 'total' => $amount, 'status' => 1, 'date' => $this->today()];
            if ($this->db->field_exists('duedate', $this->tbl('invoices'))) {
                $row['duedate'] = $due ?: $this->today();
            }
            $this->db->insert($this->tbl('invoices'), $row);
            $id = (int) $this->db->insert_id();
        }
        $this->db->insert($this->tbl('dse_package_invoices'), [
            'package_id' => $p['id'], 'invoice_id' => (int) $id, 'note' => $label, 'created_by' => $this->staff_id(), 'created_at' => $this->now(),
        ]);
        return (int) $id;
    }

    /**
     * سجّل دفعة على الباقة — من غير حد لعدد الدفعات.
     * بتتسجل Payment على فاتورة الباقة في Perfex (أول فاتورة فيها باقي)، ولو الفواتير المربوطة مش مكفية سعر الباقة
     * بتتعمل فاتورة بالباقي لوحدها. بعدها الباقة بتتفعل لو وصلت نسبة التفعيل، وتنبيه "الشغل عدّى المدفوع" بيتحسب تاني.
     */
    public function record_payment($package_id, $amount, $date = null, $mode = null, $note = null)
    {
        $p      = $this->package($package_id);
        $amount = round((float) $amount, 2);
        if ($p['status'] === 'cancelled') {
            throw new Exception('الباقة دي اتلغت — رجّعها الأول لو الدفعة عليها');
        }
        if ($amount <= 0) {
            throw new Exception('اكتب المبلغ');
        }
        $date = $date ?: $this->today();
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > $this->today()) {
            throw new Exception('تاريخ الدفعة غلط (مينفعش يبقى في المستقبل)');
        }
        $left = (float) $p['price'] - $this->package_paid_amount($p);
        if ($amount > $left + 0.5) {
            throw new Exception('المبلغ أكبر من الباقي على الباقة (' . dse_money(max(0, $left)) . ')');
        }
        $modes = $this->payment_modes();
        $mode  = (int) $mode ?: (int) ($modes[0]['id'] ?? 0);

        // الفواتير اللي فيها مكان، ولو مش مكفية ← فاتورة بالباقي من سعر الباقة
        $room = [];
        $cap  = 0.0;
        foreach ($this->package_invoices($p['id']) as $i) {
            if ((int) $i['status'] === 5) {
                continue; // ملغية
            }
            $r = (float) $i['total'] - (float) $i['paid'];
            if ($r > 0.004) {
                $room[] = [(int) $i['invoice_id'], $r];
                $cap   += $r;
            }
        }
        if ($cap + 0.004 < $amount) {
            $billed = array_sum(array_map(function ($i) { return (int) $i['status'] === 5 ? 0 : (float) $i['total']; }, $this->package_invoices($p['id'])));
            $need   = round(max($amount - $cap, (float) $p['price'] - $billed), 2);
            $room[] = [$this->create_package_invoice($p, $need, $billed > 0 ? 'باقي الباقة' : 'فاتورة الباقة'), $need];
        }

        $pay  = $this->perfex_model('payments_model');
        $left = $amount;
        $ids  = [];
        foreach ($room as [$inv, $r]) {
            if ($left <= 0.004) {
                break;
            }
            $a    = round(min($left, $r), 2);
            $left = round($left - $a, 2);
            if ($pay) {
                $ids[] = $pay->add([
                    'invoiceid' => $inv, 'amount' => $a, 'paymentmode' => $mode, 'date' => function_exists('_d') ? _d($date) : $date,
                    'note' => (string) $note, 'transactionid' => '', 'do_not_send_email_template' => 'on',
                ]);
            } else { // من غير Perfex (الاختبارات)
                $this->db->insert($this->tbl('invoicepaymentrecords'), [
                    'invoiceid' => $inv, 'amount' => $a, 'paymentmode' => (string) $mode, 'date' => $date, 'daterecorded' => $this->now(), 'note' => (string) $note,
                ]);
                $ids[] = (int) $this->db->insert_id();
                $paid  = (float) ($this->row('SELECT SUM(amount) s FROM ' . $this->tbl('invoicepaymentrecords') . ' WHERE invoiceid = ?', [$inv])['s'] ?? 0);
                $total = (float) $this->row('SELECT total FROM ' . $this->tbl('invoices') . ' WHERE id = ?', [$inv])['total'];
                $this->db->update($this->tbl('invoices'), ['status' => $paid + 0.004 >= $total ? 2 : 3], ['id' => $inv]);
            }
        }
        $st = $this->sync_package_status($p['id']);
        $this->check_payment_due($p['id']);
        return ['status' => $st, 'payments' => $ids, 'left' => round((float) $p['price'] - $this->package_paid_amount($this->package($p['id'])), 2)];
    }

    /**
     * جدّد الاشتراك: باقة جديدة بنفس الخدمات والسعر والمدة، بتبدأ اليوم اللي بعد ما القديمة تخلص (أو النهارده لو خلصت).
     * بتفضل "مستنية الدفع" لحد ما تتسجل دفعة توصل نسبة التفعيل — والقديمة بتكمل لحد آخر يوم فيها.
     */
    public function renew_package($package_id, array $over = [])
    {
        $p = $this->package($package_id);
        if ($p['status'] === 'cancelled') {
            throw new Exception('الباقة دي ملغية — اعمل باقة جديدة بدل التجديد');
        }
        $items = [];
        foreach ($this->rows('SELECT type, qty FROM ' . $this->tbl('dse_package_items') . ' WHERE package_id = ?', [(int) $p['id']]) as $i) {
            $items[$i['type']] = (float) $i['qty'];
        }
        foreach ((array) ($over['items'] ?? []) as $t => $q) {
            if ($q !== '' && $q !== null) {
                $items[$t] = (float) $q;
            }
        }
        $days  = (int) ($over['validity_days'] ?? 0) ?: (int) round((strtotime($p['end_date']) - strtotime($p['start_date'])) / 86400) + 1;
        $start = $over['start_date'] ?? '';
        if ($start === '') {
            $start = max($this->today(), date('Y-m-d', strtotime($p['end_date'] . ' +1 day')));
        }
        // الإعلانات شهرية ← بتتجدد · الويب سايت والأبلكيشن والأوتوميشن مرة واحدة ← سعرهم بيتشال من سعر التجديد
        $svc     = $this->package_services($p['id']);
        $monthly = array_values(array_filter($svc, function ($x) { return !empty(dse_services()[$x['service']]['monthly']) && $x['status'] !== 'stopped'; }));
        $oneoff  = array_sum(array_map(function ($x) { return empty(dse_services()[$x['service']]['monthly']) ? (float) $x['amount'] + (float) $x['ad_budget'] : 0; }, $svc));
        $price = isset($over['price']) && $over['price'] !== '' ? (float) $over['price'] : max(0, (float) $p['price'] - $oneoff);
        $name  = trim((string) ($over['name'] ?? '')) ?: $p['name'];
        $copy  = array_map(function ($x) { return ['service' => $x['service'], 'title' => $x['title'], 'amount' => $x['amount'], 'ad_budget' => $x['ad_budget'], 'platforms' => $x['platforms']]; }, $monthly);
        $id    = $this->create_package($p['clientid'], $name, $price, $start, $days, $items, null, 'تجديد لباقة ' . $p['name'] . ' (' . dse_day($p['start_date']) . ' ← ' . dse_day($p['end_date']) . ')', false, $copy);
        $this->db->insert($this->tbl('dse_package_events'), [
            'package_id' => $id, 'event' => 'renew', 'old_items' => json_encode($items), 'new_items' => json_encode($items),
            'old_price' => $p['price'], 'new_price' => $price, 'old_end_date' => $p['end_date'], 'new_end_date' => $this->package($id)['end_date'],
            'note' => 'تجديد من باقة #' . $p['id'], 'staff_id' => $this->staff_id(), 'created_at' => $this->now(),
        ]);
        return $id;
    }

    // =================================================================
    // العملاء القدام + "مستنيين تجديد"
    // =================================================================
    /** آخر باقة لكل عميل (غير الملغية) — المفتاح clientid */
    /** أعمدة 1.0.5 (التجديد + الباقات القديمة) — بتتضاف لو ناقصة، مرة واحدة في الطلب */
    public static $renewal_cols_checked = false;

    private function ensure_renewal_columns()
    {
        if (!self::$renewal_cols_checked && function_exists('dse_studio_add_missing_columns') && function_exists('get_instance')) {
            dse_studio_add_missing_columns(['dse_clients' => ['renewal_status', 'renewal_note', 'renewal_updated_at', 'wa_link_error'], 'dse_packages' => ['historic', 'grace_days'], 'dse_posts' => ['scheduled'],
                'dse_content_items' => ['viral', 'views']]);
            dse_studio_add_missing_columns(['dse_clients' => ['specialty', 'specialty_other']]); // 1.9.5
            dse_studio_add_missing_columns(['dse_packages' => ['promise_date', 'promise_target', 'promise_note', 'promise_inst_id']]); // 2.6.0 وعد الدفع
            dse_studio_add_missing_columns(['dse_posts' => ['source']]); // 2.7.0 إنقاذ الميعاد
            dse_studio_add_missing_columns(['dse_collect' => ['ignored']]); // 2.7.1
            dse_studio_add_missing_columns(['dse_posts' => ['shooter_id', 'editor_id', 'rate_token']]); // 2.0.0 KPI
            dse_studio_add_missing_columns(['dse_content_plans' => ['review_status', 'due_date', 'requested_at', 'request_reason', 'submitted_at', 'reviewed_at', 'reviewed_by', 'review_note', 'task_id']]); // 2.2.0
            $CI = &get_instance();
            foreach (['dse_publish_slots', 'dse_content_plans', 'dse_content_items', 'dse_package_services', 'dse_package_installments', 'dse_churn', 'dse_slot_rescue', 'dse_collect', 'dse_client_pauses'] as $t) { // جداول اتضافت بعد كده
                if (is_object($CI) && isset($CI->db) && !$CI->db->table_exists($this->tbl($t))) {
                    foreach (dse_studio_create_sql($t, dse_studio_schema()[$t], db_prefix(), ($CI->db->dbdriver ?? 'mysqli') === 'sqlite' ? 'sqlite' : 'mysql', 'utf8mb4') as $sql) {
                        $CI->db->query($sql);
                    }
                }
            }
            self::$renewal_cols_checked = true;
        }
    }

    private function last_packages()
    {
        $this->ensure_renewal_columns();
        $out = [];
        foreach ($this->rows('SELECT * FROM ' . $this->tbl('dse_packages') . " WHERE status <> 'cancelled' ORDER BY end_date, id") as $p) {
            $out[(int) $p['clientid']] = $p; // الأحدث بيكتب على اللي قبله
        }
        return $out;
    }

    /**
     * العملاء اللي محتاجين يجددوا: آخر باقة خلصت أو هتخلص خلال dse_renewal_days_before يوم، ومفيش باقة جديدة بعدها.
     * $status: '' كله · open (مش "مش هيجدد") · contacted · later · lost
     */
    public function renewals($status = 'open')
    {
        $this->sync_all_packages();
        $soon = date('Y-m-d', strtotime($this->today() . ' +' . max(0, (int) $this->opt('dse_renewal_days_before', 7)) . ' days'));
        $out  = [];
        foreach ($this->last_packages() as $cid => $p) {
            if ($p['end_date'] > $soon || $p['status'] === 'pending') {
                continue; // لسه بدري، أو فيه باقة جديدة (تجديد) مستنية الدفع
            }
            $c  = $this->client($cid);
            $x  = $this->row('SELECT renewal_status, renewal_note, renewal_updated_at FROM ' . $this->tbl('dse_clients') . ' WHERE clientid = ?', [$cid]) ?: [];
            $st = (string) ($x['renewal_status'] ?? '');
            if (($status === 'open' && $st === 'lost') || ($status !== 'open' && $status !== '' && $st !== $status)) {
                continue;
            }
            $msg = $this->row('SELECT created_at, status FROM ' . $this->tbl('dse_wa_outbox') . " WHERE clientid = ? AND msg_key = 'renewal_request' ORDER BY id DESC LIMIT 1", [$cid]);
            $out[] = [
                'clientid' => $cid, 'company' => $c['company'], 'code' => $c['code'], 'phone' => $c['wa_phone'], 'group' => (bool) $c['wa_group_jid'],
                'package' => $p, 'ended' => $p['end_date'] < $this->today(), 'days' => (int) round((strtotime($this->today()) - strtotime($p['end_date'])) / 86400),
                'historic' => (int) $p['historic'] === 1, 'renewal_status' => $st, 'renewal_note' => $x['renewal_note'] ?? null,
                'renewal_updated_at' => $x['renewal_updated_at'] ?? null, 'last_msg' => $msg,
            ];
        }
        // اللي هتخلص قريب الأول، وبعدها اللي خلصت من أقرب لأبعد
        usort($out, function ($a, $b) { return [$a['ended'], $a['days']] <=> [$b['ended'], $b['days']]; });
        return $out;
    }

    public function set_renewal_status($clientid, $status, $note = null, $reason = null, $require_reason = false)
    {
        $this->ensure_renewal_columns();
        if (!in_array($status, ['', 'contacted', 'later', 'lost'], true)) {
            throw new Exception('حالة غلط');
        }
        $this->client($clientid);
        if ($status === 'lost') {
            if ($require_reason && (!isset(dse_churn_reasons()[(string) $reason]) || $reason === 'mistake')) {
                throw new Exception('اختار ليه مش هيجدد — علشان نتعلم ومنخسرش غيره');
            }
            if ((string) $reason === 'other' && trim((string) $note) === '') {
                throw new Exception('اكتب السبب في الملاحظة');
            }
            $prev = $this->row('SELECT renewal_status FROM ' . $this->tbl('dse_clients') . ' WHERE clientid = ?', [(int) $clientid]);
            if ($reason && ($prev['renewal_status'] ?? '') !== 'lost') {
                $last = $this->last_packages()[(int) $clientid] ?? null;
                $this->log_churn($clientid, 'not_renewed', $reason, $note, $last['id'] ?? null, $last ? (float) $last['price'] : 0);
            }
        }
        $row = ['renewal_status' => $status ?: null, 'renewal_note' => trim((string) $note) !== '' ? mb_substr(trim($note), 0, 255) : null, 'renewal_updated_at' => $this->now()];
        if ($this->row('SELECT clientid FROM ' . $this->tbl('dse_clients') . ' WHERE clientid = ?', [(int) $clientid])) {
            $this->db->update($this->tbl('dse_clients'), $row, ['clientid' => (int) $clientid]);
        } else {
            $this->db->insert($this->tbl('dse_clients'), $row + ['clientid' => (int) $clientid, 'updated_at' => $this->now()]);
        }
    }

    /** الـ cron: تنبيه مرة واحدة لكل باقة خلصت ومجددتش (للسيلز) */
    public function check_renewals()
    {
        $new = [];
        foreach ($this->renewals('open') as $r) {
            if (!$r['ended'] || $r['historic'] || $r['days'] > 30) {
                continue; // القديمة اللي اتضافت بإيدك بتتابعها من صفحة التجديد من غير تنبيهات
            }
            $id = $this->add_alert($r['clientid'], 'renewal_due', 'renewal:' . $r['package']['id'],
                $r['company'] . ' — باقة "' . $r['package']['name'] . '" خلصت ' . dse_day($r['package']['end_date']) . ' ومجددش. كلمه وابعتله "طلب تجديد الاشتراك" من صفحة التجديد.');
            if ($id) {
                $new[] = $id;
            }
        }
        return $new;
    }

    public function sync_all_packages()
    {
        foreach ($this->rows('SELECT id FROM ' . $this->tbl('dse_packages') . " WHERE status IN ('pending','active') OR (status = 'expired' AND end_date >= ?)", [date('Y-m-d', strtotime($this->today() . ' -' . ($this->grace_days() + 180) . ' days'))]) as $p) {
            $this->sync_package_status($p['id']);
        }
    }

    // =================================================================
    // الملخص للصفحة الرئيسية
    // =================================================================
    public function client_summary($clientid)
    {
        $pkg = $this->active_package($clientid);
        return [
            'client'   => $this->client($clientid),
            'package'  => $pkg,
            'balance'  => $pkg ? $this->balance($pkg['id']) : [],
            'paid'     => $pkg ? $this->package_paid_ratio($pkg) : 0,
            'delivered'=> $pkg ? $this->delivered($pkg['id']) : [],
            'packages' => $this->client_packages($clientid),
            'next'     => $this->row('SELECT s.*, st.name AS studio FROM ' . $this->tbl('dse_sessions') . ' s JOIN ' . $this->tbl('dse_studios') . " st ON st.id = s.studio_id WHERE s.clientid = ? AND s.status = 'booked' AND s.start_at >= ? ORDER BY s.start_at LIMIT 1", [(int) $clientid, $this->now()]),
            'report'   => $this->client_report($clientid),
        ];
    }

    /**
     * بطاقة العميل: جه كام مرة · مجاش كام · محجوز كام · آخر تصوير — والفلوس على الباقات المفتوحة
     * (pending/active): السعر، المدفوع، الباقي، القسط الجاي، الأقساط المتأخرة.
     */
    public function client_report($clientid)
    {
        $clientid = (int) $clientid;
        $v = ['done' => 0, 'no_show' => 0, 'booked' => 0, 'cancelled' => 0, 'late_cancel' => 0, 'last_done' => null, 'first_done' => null, 'shot' => 0.0];
        foreach ($this->rows('SELECT status, COUNT(*) n, SUM(late_cancel) lc, SUM(actual_qty) q, MIN(start_at) a, MAX(start_at) z FROM ' . $this->tbl('dse_sessions') . ' WHERE clientid = ? GROUP BY status', [$clientid]) as $r) {
            if (!isset($v[$r['status']])) {
                continue;
            }
            $v[$r['status']] = (int) $r['n'];
            if ($r['status'] === 'done') {
                $v['last_done']  = $r['z'];
                $v['first_done'] = $r['a'];
                $v['shot']       = (float) $r['q'];
            }
            if ($r['status'] === 'cancelled') {
                $v['late_cancel'] = (int) $r['lc'];
            }
        }
        $m = ['packages' => 0, 'price' => 0.0, 'paid' => 0.0, 'left' => 0.0, 'next' => null, 'overdue' => 0, 'overdue_amount' => 0.0, 'unpaid_count' => 0];
        foreach ($this->client_packages($clientid) as $p) {
            if (!in_array($p['status'], ['pending', 'active'], true)) {
                continue;
            }
            $paid = $this->package_paid_amount($p);
            $m['packages']++;
            $m['price'] += (float) $p['price'];
            $m['paid']  += $paid;
            $m['left']  += max(0, (float) $p['price'] - $paid);
            foreach ($this->package_installments($p['id']) as $x) {
                if ($x['state'] === 'paid') {
                    continue;
                }
                $m['unpaid_count']++;
                if ($x['state'] === 'overdue') {
                    $m['overdue']++;
                    $m['overdue_amount'] += (float) $x['unpaid'];
                }
                if (!$m['next'] || $x['due_date'] < $m['next']['due_date']) {
                    $m['next'] = ['due_date' => $x['due_date'], 'amount' => (float) $x['unpaid'], 'state' => $x['state'], 'days' => (int) $x['days'], 'package' => $p['name']];
                }
            }
        }
        $m['left'] = round($m['left'], 2);
        return ['visits' => $v, 'money' => $m];
    }

    public function clients_with_packages()
    {
        $this->sync_all_packages();
        $out = [];
        foreach ($this->rows('SELECT p.*, ' . $this->name_sql('c') . ' AS company FROM ' . $this->tbl('dse_packages') . ' p JOIN ' . $this->tbl('clients') . " c ON c.userid = p.clientid WHERE p.status IN ('pending','active') ORDER BY company") as $p) {
            $p['balance_text'] = trim($this->balance_text($p['id'], false) . ' · ' . $this->services_text($p['id']), ' ·');
            $p['busy']         = $this->package_has_activity($p['id']);
            $p['activity']     = $p['busy'] ? $this->package_activity_text($p['id']) : '';
            $out[]             = $p;
        }
        return $out;
    }

    /**
     * لوحة العملاء (الصفحة الرئيسية): سطر واحد لكل عميل فيه 3 حاجات — المحتوى · الفلوس · الباقة.
     * كل خانة: ['level' => red|yellow|ok|none, 'text' => جملة واحدة]. الترتيب: الأخطر فوق.
     * نفس الحسابات اللي في "محتاج ييجي يصوّر" و"مستنيين تجديد" والأقساط — من غير ما يتكرر العميل.
     */
    public function client_board(array $runway = null)
    {
        $runway = $runway ?? $this->content_runway();
        $gap    = (int) ($this->opt('dse_film_gap_days', 7) ?: 7);
        $today  = $this->today();
        $rows   = [];
        $row    = function ($cid) use (&$rows) {
            if (!isset($rows[$cid])) {
                $c = $this->client($cid);
                $rows[$cid] = ['clientid' => (int) $cid, 'company' => $c['company'], 'group' => (bool) $c['wa_group_jid'],
                    'content' => ['level' => 'none', 'text' => '—'], 'money' => ['level' => 'ok', 'text' => 'خالص'], 'renewal' => ['level' => 'none', 'text' => '—'],
                    'owed' => 0.0, 'actions' => []];
            }
            return $cid;
        };
        // 1) الباقات الشغالة والمستنية الدفع ← الفلوس + الباقة
        foreach ($this->rows('SELECT * FROM ' . $this->tbl('dse_packages') . " WHERE status IN ('pending','active') ORDER BY end_date") as $p) {
            $cid  = $row($p['clientid']);
            $paid = $this->package_paid_amount($p);
            $owed = max(0, (float) $p['price'] - $paid);
            $r    = &$rows[$cid];
            if ($p['status'] === 'pending') {
                $r['money'] = ['level' => 'red', 'text' => 'الباقة مستنية الدفع' . ($owed > 0.5 ? ' — عليه ' . dse_money($owed) : '')];
                $r['owed'] += $owed;
            } elseif ($owed > 0.5) {
                $r['owed'] += $owed;
                $next = null;
                $late = null;
                foreach ($this->package_installments($p['id']) as $x) {
                    if (in_array($x['state'], ['overdue', 'due'], true) && !$late) {
                        $late = $x;
                    } elseif (in_array($x['state'], ['upcoming', 'partial'], true) && !$next) {
                        $next = $x;
                    }
                }
                if ($late) {
                    $r['money'] = ['level' => 'red', 'text' => ($late['state'] === 'due' ? 'قسط النهارده' : 'قسط متأخر ' . (-(int) $late['days']) . ' يوم') . ' — ' . dse_money($late['unpaid']) . ' · عليه ' . dse_money($r['owed'])];
                } elseif ($r['money']['level'] !== 'red') {
                    $r['money'] = ['level' => 'yellow', 'text' => 'عليه ' . dse_money($r['owed']) . ($next ? ' · القسط الجاي ' . dse_day($next['due_date']) : '')];
                }
            }
            if ($p['status'] === 'active') {
                $left = (int) round((strtotime($p['end_date']) - strtotime($today)) / 86400);
                $soon = max(0, (int) $this->opt('dse_renewal_days_before', 7));
                $r['renewal'] = $left < 0
                    ? ['level' => 'yellow', 'text' => 'في فترة السماح (خلصت ' . dse_day($p['end_date']) . ')']
                    : ($left <= $soon ? ['level' => 'yellow', 'text' => 'بتخلص ' . ($left === 0 ? 'النهارده' : 'بعد ' . $left . ' يوم') . ' (' . dse_day($p['end_date']) . ')']
                        : ['level' => 'ok', 'text' => 'شغالة لحد ' . dse_day($p['end_date'])]);
            } elseif ($r['renewal']['level'] === 'none') {
                $r['renewal'] = ['level' => 'ok', 'text' => 'هتبدأ بعد الدفع'];
            }
            unset($r);
        }
        // 2) خلصت ومجددش (من صفحة مستنيين تجديد)
        foreach ($this->renewals('open') as $x) {
            if (!$x['ended']) {
                continue; // "هتخلص قريب" اتحسبت فوق
            }
            $cid = $row($x['clientid']);
            if ($rows[$cid]['renewal']['level'] === 'ok' || $rows[$cid]['renewal']['level'] === 'none') {
                $rows[$cid]['renewal'] = ['level' => 'red', 'text' => 'خلصت من ' . (int) $x['days'] . ' يوم ومجددش' . ($x['renewal_status'] ? ' · ' . (['contacted' => 'اتكلمنا', 'later' => 'هيرد بعدين'][$x['renewal_status']] ?? '') : '')];
                $rows[$cid]['renewal_ask'] = true;
            }
        }
        // 3) المحتوى (نفس "مين محتاج ييجي يصوّر")
        foreach ($runway as $x) {
            if (!isset($rows[$x['clientid']])) {
                $row($x['clientid']);
            }
            $need = !$x['next_session'] && $x['reels_left'] > 0 && ($x['ready'] <= 0 || $x['days_left'] <= 7 || $x['days_since_film'] >= $gap);
            $film = $x['last_film'] ? ((int) $x['days_since_film'] === 0 ? 'صوّر النهارده' : 'آخر تصوير من ' . (int) $x['days_since_film'] . ' يوم') : 'لسه مصوّرش';
            if ($x['next_session']) {
                $c = ['level' => 'ok', 'text' => '📅 تصوير ' . dse_day($x['next_session'])];
            } elseif ($x['reels_left'] <= 0) {
                $c = ['level' => 'ok', 'text' => 'رصيد ' . $x['type_name'] . ' خلص'];
            } elseif ($need && $x['ready'] <= 0) {
                $c = ['level' => 'red', 'text' => 'المحتوى خلص (اتصوّر ' . dse_num($x['filmed']) . ' · نزل ' . (int) $x['published'] . ') — ' . $film . ' · فاضله ' . dse_num($x['reels_left']) . ' ' . $x['unit']];
            } elseif ($need) {
                $c = ['level' => 'yellow', 'text' => ($x['ready'] > 0 ? 'يكفي ' . ($x['runout'] ? 'لحد ' . dse_day($x['runout']) : (int) $x['days_left'] . ' يوم') : '') . ($x['days_since_film'] >= $gap ? ' · ' . $film : '')];
            } else {
                $c = ['level' => 'ok', 'text' => 'فيه محتوى' . ($x['runout'] ? ' لحد ' . dse_day($x['runout']) : ($x['ready'] > 0 ? ' لـ ' . (int) $x['days_left'] . ' يوم' : ''))];
            }
            $c['text'] = trim($c['text'], ' ·');
            $cur = $rows[$x['clientid']]['content'];
            $rank = ['none' => 0, 'ok' => 1, 'yellow' => 2, 'red' => 3];
            if ($rank[$c['level']] >= $rank[$cur['level']]) { // لو العميل عنده ريلز وبودكاست: الأخطر يظهر
                $rows[$x['clientid']]['content'] = $c;
            }
        }
        // العملاء الواقفين: مفيش محتوى ولا تجديد مطلوب (الفلوس بس) ← تحت خالص
        foreach ($rows as $cid => &$r) {
            $r['paused'] = $this->is_paused($cid) ?: null;
            if ($r['paused']) {
                $t = $r['paused']['end_date'] ? '⏸ واقف لحد ' . dse_day($r['paused']['end_date']) : '⏸ واقف خالص';
                $r['content'] = ['level' => 'paused', 'text' => $t];
                $r['renewal'] = ['level' => 'paused', 'text' => $t];
            }
        }
        unset($r);
        // ترتيب: الأحمر الأكتر فوق ← الأصفر ← الاسم
        $out = array_values($rows);
        foreach ($out as &$r) {
            $red = 0;
            $yel = 0;
            foreach (['content', 'money', 'renewal'] as $k) {
                $red += $r[$k]['level'] === 'red' ? 1 : 0;
                $yel += $r[$k]['level'] === 'yellow' ? 1 : 0;
            }
            $r['score'] = $r['paused'] ? -1 : $red * 10 + $yel;
            $r['all_ok'] = $red + $yel === 0 && !$r['paused'];
        }
        unset($r);
        usort($out, function ($a, $b) { return [$b['score'], $a['company']] <=> [$a['score'], $b['company']]; });
        $counts = ['content' => 0, 'money' => 0, 'owed' => 0.0, 'renewal' => 0, 'ok' => 0];
        foreach ($out as $r) {
            $counts['content'] += in_array($r['content']['level'], ['red', 'yellow'], true) ? 1 : 0;
            $counts['money']   += in_array($r['money']['level'], ['red', 'yellow'], true) ? 1 : 0;
            $counts['owed']    += $r['owed'];
            $counts['renewal'] += in_array($r['renewal']['level'], ['red', 'yellow'], true) ? 1 : 0;
            $counts['ok']      += $r['all_ok'] ? 1 : 0;
        }
        return ['rows' => $out, 'counts' => $counts];
    }

    // =================================================================
    // طلبات الخطة الشهرية (مادونا) ومراجعتها
    // =================================================================
    private function off_days()
    {
        $v = (string) (get_option('dse_kpi_weekend') ?: '5,6'); // نفس أيام إجازة الـ KPI (الجمعة والسبت)
        return array_map('intval', array_filter(explode(',', $v), 'strlen'));
    }

    /** تاريخ + كام يوم شغل */
    public function add_workdays($date, $n)
    {
        $ts  = strtotime($date);
        $off = $this->off_days();
        while ($n > 0) {
            $ts += 86400;
            if (!in_array((int) date('w', $ts), $off, true)) {
                $n--;
            }
        }
        return date('Y-m-d', $ts);
    }

    private function last_workday($month)
    {
        $ts  = strtotime(date('Y-m-t', strtotime($month . '-01')));
        $off = $this->off_days();
        while (in_array((int) date('w', $ts), $off, true)) {
            $ts -= 86400;
        }
        return date('Y-m-d', $ts);
    }

    /** مين بيعمل الخطط (دور "محتوى" في الـ KPI، وإلا الإعداد) */
    public function plan_staff_id()
    {
        foreach ((json_decode((string) get_option('dse_kpi_roles'), true) ?: []) as $sid => $role) {
            if ($role === 'content') {
                return (int) $sid;
            }
        }
        $ids = array_filter(array_map('intval', preg_split('/[\s,;]+/', (string) $this->opt('dse_plan_staff_ids', '15'))));
        return $ids ? (int) reset($ids) : null;
    }

    public function plan_reviewers()
    {
        return array_values(array_filter(array_map('intval', preg_split('/[\s,;]+/', (string) $this->opt('dse_plan_reviewer_ids', '1,2,7')))));
    }

    public function can_review_plan($sid = null)
    {
        $sid = $sid === null ? (int) $this->staff_id() : (int) $sid;
        return in_array($sid, $this->plan_reviewers(), true); // إبراهيم · مينا · أندرو إسحاق (من الإعدادات)
    }

    /**
     * اطلب خطة شهر لعميل: بتتعمل تاسك على Perfex لمادونا بميعاد.
     * مبيتكررش: لو الخطة اتطلبت أو اتبعتت أو اتوافق عليها خلاص ← مفيش حاجة.
     * بيرجع id الخطة أو null.
     */
    public function request_plan($clientid, $month, $due, $reason = 'new')
    {
        $this->ensure_renewal_columns();
        if (!$this->db->table_exists($this->tbl('dse_content_plans'))) {
            return null;
        }
        $plan = $this->content_plan($clientid, $month, true);
        if (!empty($plan['review_status']) || !empty($plan['due_date'])) {
            return null;
        }
        $c    = $this->client($clientid);
        $task = null;
        $sid  = $this->plan_staff_id();
        if ($sid && $this->db->table_exists($this->tbl('tasks')) && $this->db->table_exists($this->tbl('task_assigned'))) {
            $names = ['01' => 'يناير', '02' => 'فبراير', '03' => 'مارس', '04' => 'أبريل', '05' => 'مايو', '06' => 'يونيو', '07' => 'يوليو', '08' => 'أغسطس', '09' => 'سبتمبر', '10' => 'أكتوبر', '11' => 'نوفمبر', '12' => 'ديسمبر'];
            $this->db->insert($this->tbl('tasks'), [
                'name' => 'خطة ' . ($names[substr($month, 5, 2)] ?? $month) . ' لـ ' . $c['company'],
                'description' => (['new' => 'عميل جديد / جدد', 'monthly' => 'خطة الشهر الجاي', 'backlog' => 'عميل شغال مالوش خطة'][$reason] ?? '') . ' — اكتب الخطة في كالندر المحتوى وابعتها للمراجعة.',
                'priority' => 2, 'dateadded' => $this->now(), 'startdate' => $this->today(), 'duedate' => $due, 'addedfrom' => $this->staff_id() ?: $sid,
                'status' => 1, 'rel_id' => (int) $clientid, 'rel_type' => 'customer', 'is_public' => 0, 'billable' => 0, 'visible_to_client' => 0,
            ]);
            $task = (int) $this->db->insert_id();
            $this->db->insert($this->tbl('task_assigned'), ['staffid' => $sid, 'taskid' => $task, 'assigned_from' => $this->staff_id() ?: $sid]);
        }
        $this->db->update($this->tbl('dse_content_plans'), ['review_status' => 'requested', 'due_date' => $due, 'requested_at' => $this->now(), 'request_reason' => $reason, 'task_id' => $task], ['id' => (int) $plan['id']]);
        return (int) $plan['id'];
    }

    /** من الكرون: يوم 20 ← خطة الشهر الجاي لكل عميل باقته مكمّلة الشهر الجاي (ميعادها آخر يوم شغل في الشهر) */
    public function request_monthly_plans()
    {
        $day  = (int) $this->opt('dse_plan_monthly_day', 20);
        $next = date('Y-m', strtotime(date('Y-m-01', $this->t()) . ' +1 month'));
        if ((int) date('j', $this->t()) < $day || get_option('dse_plan_monthly_done') === $next) {
            return 0;
        }
        update_option('dse_plan_monthly_done', $next);
        $due = $this->last_workday(date('Y-m', $this->t()));
        $n   = 0;
        foreach ($this->rows('SELECT DISTINCT clientid FROM ' . $this->tbl('dse_packages') . " WHERE status IN ('active','pending') AND (historic IS NULL OR historic = 0) AND end_date >= ?", [$next . '-01']) as $r) {
            $n += $this->request_plan($r['clientid'], $next, $due, 'monthly') ? 1 : 0;
        }
        return $n;
    }

    /** زرار: العملاء الشغالين اللي مالهمش خطة للشهر ده ← طلب لكل واحد، 2 في اليوم من بكرة */
    public function request_backlog_plans($per_day = 2)
    {
        $month = date('Y-m', $this->t());
        $day   = $this->today();
        $i     = 0;
        $n     = 0;
        foreach ($this->rows('SELECT DISTINCT p.clientid, ' . $this->name_sql('c') . ' AS company FROM ' . $this->tbl('dse_packages') . ' p JOIN ' . $this->tbl('clients') . " c ON c.userid = p.clientid
            WHERE p.status = 'active' AND (p.historic IS NULL OR p.historic = 0) ORDER BY company") as $r) {
            $plan = $this->content_plan($r['clientid'], $month);
            if ($plan && (!empty($plan['review_status']) || !empty($plan['due_date']))) {
                continue;
            }
            if ($i % max(1, $per_day) === 0) {
                $day = $this->add_workdays($day, 1);
            }
            if ($this->request_plan($r['clientid'], $month, $day, 'backlog')) {
                $n++;
                $i++;
            }
        }
        return $n;
    }

    /**
     * إيميل الصبح لمادونا: الخطط المتأخرة (بتتخصم) · ميعادها النهارده / بكرة · اللي رجعت بتعديل.
     * null لو مفيش حاجة.
     */
    public function plan_digest()
    {
        $today = $this->today();
        $tom   = $this->add_workdays($today, 1);
        $rows  = $this->rows('SELECT p.*, ' . $this->name_sql('c') . ' AS company FROM ' . $this->tbl('dse_content_plans') . ' p JOIN ' . $this->tbl('clients') . " c ON c.userid = p.clientid
            WHERE p.review_status IN ('requested','returned') AND p.due_date IS NOT NULL AND p.month >= ?
              AND EXISTS (SELECT 1 FROM " . $this->tbl('dse_packages') . " k WHERE k.clientid = p.clientid AND k.status IN ('active','pending'))
            ORDER BY p.due_date, company", [date('Y-m', $this->t())]); // الشهور اللي فاتت والعملاء اللي مشيوا مش بيتبعتوا (بس بيفضلوا محسوبين في شهرهم)
        $late = $now = $soon = $ret = [];
        $base = function_exists('admin_url') ? admin_url('dse_studio/media_plan/') : '';
        foreach ($rows as $r) {
            $li = '<li><a href="' . $base . (int) $r['clientid'] . '?month=' . $r['month'] . '"><b>' . html_escape($r['company']) . '</b></a> — خطة ' . $r['month'];
            if ($r['review_status'] === 'returned') {
                $ret[] = $li . ($r['review_note'] ? ': ' . html_escape($r['review_note']) : '') . '</li>';
            } elseif ($r['due_date'] < $today) {
                $d      = (int) round((strtotime($today) - strtotime($r['due_date'])) / 86400);
                $late[] = $li . ' · كان ميعادها ' . dse_day($r['due_date']) . ' (متأخرة ' . $d . ' يوم — بتتخصم 20 كل يوم)</li>';
            } elseif ($r['due_date'] === $today) {
                $now[] = $li . '</li>';
            } elseif ($r['due_date'] <= $tom) {
                $soon[] = $li . '</li>';
            }
        }
        if (!$late && !$now && !$soon && !$ret) {
            return null;
        }
        $sec = function ($title, $color, $list) { return $list ? '<p style="margin:10px 0 2px;color:' . $color . '"><b>' . $title . ' (' . count($list) . '):</b></p><ul style="margin:0">' . implode('', $list) . '</ul>' : ''; };
        $html = '<div dir="rtl" style="font-family:Tahoma,Arial;line-height:1.8"><h3 style="margin:0 0 6px">📝 الخطط الشهرية للعملاء</h3>'
            . '<p style="margin:0;color:#475569">كل عميل باقته شغالة لازم يبقى ليه خطة الشهر. اكتبها في كالندر المحتوى ودوس "ابعت للمراجعة" قبل الميعاد عشان متتخصمش.</p>'
            . $sec('⛔ متأخرة', '#b91c1c', $late) . $sec('⏰ ميعادها النهارده', '#b45309', $now) . $sec('🗓 ميعادها بكرة', '#475569', $soon) . $sec('↩️ رجعتلك بتعديل', '#7c3aed', $ret) . '</div>';
        $subject = $late ? '⛔ ' . count($late) . ' خطة متأخرة — بتتخصم من الـ KPI' : ($now ? '⏰ ' . count($now) . ' خطة ميعادها النهارده' : ($ret ? '↩️ ' . count($ret) . ' خطة رجعتلك بتعديل' : '🗓 ' . count($soon) . ' خطة ميعادها بكرة'));
        return ['subject' => $subject, 'html' => $html, 'late' => count($late)];
    }

    /** مادونا: ابعت الخطة للمراجعة ← التاسك بتتقفل · إبراهيم / مينا / أندرو بيجيلهم تنبيه */
    public function submit_plan($plan_id)
    {
        $plan = $this->row('SELECT * FROM ' . $this->tbl('dse_content_plans') . ' WHERE id = ?', [(int) $plan_id]);
        if (!$plan) {
            throw new Exception('الخطة مش موجودة');
        }
        if ($plan['review_status'] === 'approved') {
            throw new Exception('الخطة دي اتوافق عليها خلاص');
        }
        $items = $this->content_items($plan['id']);
        if (!$items) {
            throw new Exception('الخطة فاضية — ضيف المواضيع الأول (أو املا الشهر من مواعيد التنزيل)');
        }
        $empty = count(array_filter($items, function ($i) { return trim((string) $i['topic']) === ''; }));
        if ($empty) {
            throw new Exception('فيه ' . $empty . ' ميعاد من غير موضوع — اكتب المواضيع كلها قبل ما تبعت');
        }
        $first = $plan['submitted_at'] ?: $this->now(); // الميعاد بيتحسب بأول مرة اتبعتت
        $this->db->update($this->tbl('dse_content_plans'), ['review_status' => 'submitted', 'submitted_at' => $first, 'updated_at' => $this->now()], ['id' => (int) $plan['id']]);
        if ($plan['task_id'] && $this->db->table_exists($this->tbl('tasks'))) {
            $this->db->query('UPDATE ' . $this->tbl('tasks') . ' SET status = 5, datefinished = COALESCE(datefinished, ?) WHERE id = ?', [$this->now(), (int) $plan['task_id']]);
        }
        $c  = $this->client($plan['clientid']);
        $this->db->query('DELETE FROM ' . $this->tbl('dse_alerts') . ' WHERE dedupe_key = ? AND handled_at IS NULL', ['plan_review:' . (int) $plan['id']]);
        $id = $this->add_alert($plan['clientid'], 'plan_review', 'plan_review:' . (int) $plan['id'],
            '📝 خطة ' . $plan['month'] . ' لـ ' . $c['company'] . ' (' . count($items) . ' موضوع) جاهزة للمراجعة — وافق أو رجّعها بتعديل.');
        if ($id) {
            $this->new_alerts[] = $id;
        }
        return count($items);
    }

    /**
     * 2.10.5: الخطة اتعملت PDF واتبعتت للدكتور برا السيستم ← "اتبعتت" على طول (من غير مواضيع ولا مراجعة جوه السيستم).
     * ميعاد مادونا بيتحسب من دلوقتي (أول مرة). مفيش واتساب بيتبعت.
     */
    public function mark_plan_sent_pdf($plan_id, $note = '')
    {
        $plan = $this->row('SELECT * FROM ' . $this->tbl('dse_content_plans') . ' WHERE id = ?', [(int) $plan_id]);
        if (!$plan) {
            throw new Exception('الخطة مش موجودة');
        }
        if ($plan['review_status'] === 'approved') {
            throw new Exception('الخطة دي متعلّمة خلاص');
        }
        $note = trim((string) $note);
        $this->db->update($this->tbl('dse_content_plans'), ['review_status' => 'approved', 'submitted_at' => $plan['submitted_at'] ?: $this->now(), 'reviewed_at' => $this->now(),
            'reviewed_by' => $this->staff_id(), 'review_note' => '📄 اتبعتت للدكتور واتوافق عليها' . ($note !== '' ? ': ' . mb_substr($note, 0, 450) : ''), 'updated_at' => $this->now()], ['id' => (int) $plan['id']]);
        if ($plan['task_id'] && $this->db->table_exists($this->tbl('tasks'))) {
            $this->db->query('UPDATE ' . $this->tbl('tasks') . ' SET status = 5, datefinished = COALESCE(datefinished, ?) WHERE id = ?', [$this->now(), (int) $plan['task_id']]);
        }
        $this->db->query('UPDATE ' . $this->tbl('dse_alerts') . ' SET handled_at = ?, handled_by = ?, resolution = ? WHERE dedupe_key IN (?, ?) AND handled_at IS NULL',
            [$this->now(), $this->staff_id(), 'اتبعتت PDF', 'plan_review:' . (int) $plan['id'], 'plan_returned:' . (int) $plan['id']]);
    }

    /** إبراهيم / مينا / أندرو: وافق ✅ أو رجّعها بتعديل ↩️ (السبب إجباري) */
    public function review_plan($plan_id, $approve, $note = '')
    {
        if (!$this->can_review_plan()) {
            throw new Exception('مراجعة الخطة لإبراهيم ومينا وأندرو بس (من الإعدادات)');
        }
        $plan = $this->row('SELECT * FROM ' . $this->tbl('dse_content_plans') . ' WHERE id = ?', [(int) $plan_id]);
        if (!$plan || $plan['review_status'] !== 'submitted') {
            throw new Exception('الخطة مش مستنية مراجعة');
        }
        $note = trim((string) $note);
        if (!$approve && mb_strlen($note) < 3) {
            throw new Exception('اكتب محتاجة تتعدّل في إيه');
        }
        $this->db->update($this->tbl('dse_content_plans'), ['review_status' => $approve ? 'approved' : 'returned', 'reviewed_at' => $this->now(), 'reviewed_by' => $this->staff_id(),
            'review_note' => $note !== '' ? mb_substr($note, 0, 500) : null, 'updated_at' => $this->now()], ['id' => (int) $plan['id']]);
        $this->db->query('UPDATE ' . $this->tbl('dse_alerts') . ' SET handled_at = ?, handled_by = ?, resolution = ? WHERE dedupe_key = ? AND handled_at IS NULL',
            [$this->now(), $this->staff_id(), $approve ? 'اتوافق عليها' : 'اترجعت: ' . $note, 'plan_review:' . (int) $plan['id']]);
        if (!$approve) {
            $c  = $this->client($plan['clientid']);
            $this->db->query('DELETE FROM ' . $this->tbl('dse_alerts') . ' WHERE dedupe_key = ?', ['plan_returned:' . (int) $plan['id']]);
            $id = $this->add_alert($plan['clientid'], 'plan_returned', 'plan_returned:' . (int) $plan['id'], '↩️ خطة ' . $plan['month'] . ' لـ ' . $c['company'] . ' محتاجة تعديل: ' . $note);
            if ($id) {
                $this->new_alerts[] = $id;
            }
        }
    }

    /** حالة الخطة بالمصري (للصفحات) */
    public function plan_state(array $plan = null)
    {
        if (!$plan || empty($plan['review_status'])) {
            return null;
        }
        $late = $plan['due_date'] && !$plan['submitted_at'] && $plan['due_date'] < $this->today();
        $map  = [
            'requested' => [$late ? '⏰ متأخرة — كان ميعادها ' . dse_day($plan['due_date']) : '✍️ مطلوبة لحد ' . dse_day($plan['due_date']), $late ? 'danger' : 'warning'],
            'submitted' => ['👀 مستنية المراجعة', 'info'],
            'approved'  => ['✅ اتبعتت واتوافق عليها', 'success'],
            'returned'  => ['↩️ اترجعت بتعديل', 'danger'],
        ];
        return $map[$plan['review_status']] ?? null;
    }
}
