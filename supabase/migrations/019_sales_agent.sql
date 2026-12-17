-- =====================================================================
-- 019: إيجنت المبيعات على واتساب (دكاترة جايين من إعلانات بوند)
-- - sales_leads / sales_messages: الدكاترة اللي سجلوا من اللاندنج ومحادثاتهم
-- - sales_free_slots(): ميعادين فاضيين من مواعيد إبراهيم (الإيجنت مبيألفش مواعيد)
-- - sales_book(): تثبيت ميعاد الزيارة — بيمنع التضارب وبرّه أوقات الشغل
-- - sales_due() / sales_mark_job(): المتابعات والتذكيرات اللي عليها الدور
-- الجداول دي جديدة ومفيش أي جدول قديم بيتغير. الكتابة كلها من الـ Edge Function (service role).
-- =====================================================================

insert into settings (key, value, description_ar) values
  ('sales_meeting_days',        '[6,0,1,2,3,4]', 'أيام زيارات المبيعات (0 = الأحد … 6 = السبت)'),
  ('sales_meeting_from',        '10',            'أول ساعة لزيارات المبيعات'),
  ('sales_meeting_to',          '21',            'آخر ساعة لزيارات المبيعات (الزيارة لازم تخلص قبلها)'),
  ('sales_meeting_gap_minutes', '90',            'أقل وقت بين زيارتين (مواصلات)'),
  ('sales_notify_phone',        '""',            'رقم واتساب اللي بيتبلّغ بالحجوزات والتحويلات (صيغة دولية)'),
  ('sales_bot_enabled',         'false',         'تشغيل/إيقاف رد إيجنت المبيعات على الدكاترة')
on conflict (key) do nothing;

create table sales_leads (
  id               uuid primary key default gen_random_uuid(),
  phone            text not null unique check (phone ~ '^[0-9]{10,15}$'),
  name             text,
  role             text,
  spec             text,
  area             text,
  clinic           text,
  district         text,
  page             text,
  source           jsonb not null default '{}',   -- utm / fbclid / مكان الزرار
  fbp              text,
  fbc              text,
  status           text not null default 'new'
                   check (status in ('new','talking','booked','confirmed','won','lost','cold','handoff','stopped')),
  analysis         text,
  meeting_at       timestamptz,
  meeting_address  text,
  confirmed_at     timestamptz,
  followup_step    int not null default 0,
  next_followup_at timestamptz,
  reminders        jsonb not null default '{}',
  bot_paused       boolean not null default false,
  handoff_reason   text,
  plan             text,
  deal_value       numeric,
  last_inbound_at  timestamptz,
  created_at       timestamptz not null default now(),
  updated_at       timestamptz not null default now()
);
create index sales_leads_meeting_idx on sales_leads (meeting_at) where meeting_at is not null;
create index sales_leads_followup_idx on sales_leads (next_followup_at) where next_followup_at is not null;

create table sales_messages (
  id         bigint generated always as identity primary key,
  lead_id    uuid not null references sales_leads(id) on delete cascade,
  direction  text not null check (direction in ('in','out','note')),
  body       text not null,
  wa_id      text unique,
  created_at timestamptz not null default now()
);
create index sales_messages_lead_idx on sales_messages (lead_id, id);

alter table sales_leads enable row level security;
alter table sales_messages enable row level security;
create policy sales_leads_read on sales_leads for select to authenticated using (has_role(array['sales']));
create policy sales_messages_read on sales_messages for select to authenticated using (has_role(array['sales']));
revoke all on sales_leads, sales_messages from anon;

-- 01xxxxxxxxx → 201xxxxxxxxx
create or replace function sales_norm_phone(p text) returns text
language sql immutable set search_path = public as $$
  select case
    when d ~ '^00' then substr(d, 3)
    when d ~ '^01[0-9]{9}$' then '2' || d
    when d ~ '^1[0-9]{9}$' then '20' || d
    else d end
  from (select regexp_replace(translate(coalesce(p, ''), '٠١٢٣٤٥٦٧٨٩', '0123456789'), '\D', '', 'g') as d) x
$$;

-- ليد جديد من اللاندنج (أو تحديث بياناته لو سجل تاني)
create or replace function sales_upsert_lead(p jsonb) returns jsonb
language plpgsql security definer set search_path = public as $$
declare v_phone text := sales_norm_phone(p->>'phone'); v sales_leads; v_new boolean;
begin
  if v_phone !~ '^[0-9]{10,15}$' then raise exception 'رقم الواتساب مش صحيح'; end if;
  insert into sales_leads (phone, name, role, spec, area, clinic, district, page, source, fbp, fbc)
  values (v_phone, nullif(p->>'name',''), nullif(p->>'role',''), nullif(p->>'spec',''), nullif(p->>'area',''),
          nullif(p->>'clinic',''), nullif(p->>'district',''), nullif(p->>'page',''),
          coalesce(p->'source', '{}'::jsonb), nullif(p->>'fbp',''), nullif(p->>'fbc',''))
  on conflict (phone) do update set
    name = coalesce(excluded.name, sales_leads.name), role = coalesce(excluded.role, sales_leads.role),
    spec = coalesce(excluded.spec, sales_leads.spec), area = coalesce(excluded.area, sales_leads.area),
    clinic = coalesce(excluded.clinic, sales_leads.clinic), district = coalesce(excluded.district, sales_leads.district),
    page = coalesce(excluded.page, sales_leads.page), fbp = coalesce(excluded.fbp, sales_leads.fbp),
    fbc = coalesce(excluded.fbc, sales_leads.fbc), updated_at = now()
  returning * into v;
  -- صف جديد = اتعمل دلوقتي ومتعدلش
  v_new := v.created_at = v.updated_at;
  return jsonb_build_object('lead', to_jsonb(v), 'is_new', v_new);
end $$;

-- الميعاد ده ينفع؟ بيرجّع null لو تمام، أو السبب بالعربي
create or replace function sales_slot_ok(p_at timestamptz, p_exclude uuid default null) returns text
language plpgsql stable security definer set search_path = public as $$
declare v_local timestamp := p_at at time zone 'Africa/Cairo';
        v_from numeric := setting_num('sales_meeting_from'); v_to numeric := setting_num('sales_meeting_to');
        v_gap int := setting_num('sales_meeting_gap_minutes')::int;
begin
  if p_at is null then return 'اكتب الميعاد'; end if;
  if p_at < now() + interval '2 hours' then return 'الميعاد ده قريب أوي أو عدّى'; end if;
  if not exists (select 1 from settings where key = 'sales_meeting_days'
                 and value @> to_jsonb(extract(dow from v_local)::int)) then
    return 'اليوم ده مفيش فيه زيارات';
  end if;
  if extract(hour from v_local) + extract(minute from v_local) / 60.0 < v_from
     or extract(hour from v_local) + extract(minute from v_local) / 60.0 + 0.5 > v_to then
    return 'الزيارات من ' || v_from || ' الصبح لـ ' || (v_to - 12) || ' بالليل';
  end if;
  if exists (select 1 from sales_leads
             where status in ('booked','confirmed') and id is distinct from p_exclude
               and abs(extract(epoch from (meeting_at - p_at))) < v_gap * 60) then
    return 'في زيارة تانية قريبة من الميعاد ده';
  end if;
  return null;
end $$;

-- ميعاد في كل يوم شغل جاي — مرة الضهر ومرة المغرب عشان الدكتور يلاقي اختيارين مختلفين
create or replace function sales_free_slots(p_count int default 2, p_exclude uuid default null)
returns setof timestamptz language plpgsql stable security definer set search_path = public as $$
declare d date := cairo_today() + 1; n int := 0; i int := 0; h int; ts timestamptz;
begin
  perform require_role(array['sales']);
  while n < p_count and i < 21 loop
    for h in select unnest(case when n % 2 = 0 then array[14,11,16,12,18,20,10,13,15,17,19]
                                else array[18,20,16,19,17,14,11,12,10,13,15] end) loop
      ts := (d::text || ' ' || h || ':00')::timestamp at time zone 'Africa/Cairo';
      if sales_slot_ok(ts, p_exclude) is null then
        return next ts; n := n + 1; exit;
      end if;
    end loop;
    d := d + 1; i := i + 1;
  end loop;
end $$;

create or replace function sales_book(p_lead uuid, p_at timestamptz, p_address text default null)
returns sales_leads language plpgsql security definer set search_path = public as $$
declare v sales_leads; v_why text;
begin
  perform require_role(array['sales']);
  select * into v from sales_leads where id = p_lead for update;
  if v.id is null then raise exception 'الدكتور ده مش مسجل'; end if;
  v_why := sales_slot_ok(p_at, p_lead);
  if v_why is not null then raise exception '%', v_why; end if;
  update sales_leads set status = 'booked', meeting_at = p_at,
         meeting_address = coalesce(nullif(p_address, ''), meeting_address),
         confirmed_at = null, reminders = '{}', next_followup_at = null, updated_at = now()
  where id = p_lead returning * into v;
  return v;
end $$;

-- اللي عليه الدور دلوقتي: متابعة اللي ما حجزش + تذكيرات اللي حجز
create or replace function sales_due() returns table (lead_id uuid, kind text)
language sql stable security definer set search_path = public as $$
  with t as (select extract(hour from now() at time zone 'Africa/Cairo')::int as h)
  select l.id, 'followup' from sales_leads l, t
   where l.status in ('new','talking') and not l.bot_paused and l.meeting_at is null
     and l.followup_step < 4 and l.next_followup_at <= now() and t.h between 10 and 20
  union all
  select l.id, 'remind_day' from sales_leads l, t
   where l.status = 'booked' and not l.bot_paused and not (l.reminders ? 'day') and t.h between 18 and 20
     and (l.meeting_at at time zone 'Africa/Cairo')::date = cairo_today() + 1
  union all
  select l.id, 'remind_2h' from sales_leads l
   where l.status in ('booked','confirmed') and not l.bot_paused and not (l.reminders ? '2h')
     and l.meeting_at between now() + interval '30 minutes' and now() + interval '2 hours 10 minutes'
$$;

create or replace function sales_mark_job(p_lead uuid, p_kind text) returns void
language plpgsql security definer set search_path = public as $$
begin
  if p_kind = 'followup' then
    update sales_leads set
      followup_step = followup_step + 1,
      status = case when followup_step + 1 >= 4 then 'cold' else status end,
      next_followup_at = case followup_step + 1
        when 1 then now() + interval '20 hours' when 2 then now() + interval '1 day'
        when 3 then now() + interval '2 days' else null end,
      updated_at = now()
    where id = p_lead;
  else
    update sales_leads set reminders = reminders || jsonb_build_object(replace(p_kind, 'remind_', ''), now()),
           updated_at = now() where id = p_lead;
  end if;
end $$;

revoke execute on function sales_upsert_lead(jsonb), sales_due(), sales_mark_job(uuid, text) from anon, authenticated, public;
revoke execute on function sales_slot_ok(timestamptz, uuid), sales_free_slots(int, uuid), sales_book(uuid, timestamptz, text) from anon, public;

-- ---- الجدولة (Supabase بس): كل 5 دقايق ----
do $$
begin
  if exists (select 1 from pg_available_extensions where name = 'pg_cron')
     and exists (select 1 from pg_available_extensions where name = 'pg_net') then
    create extension if not exists pg_cron;
    create extension if not exists pg_net;
    perform cron.unschedule(jobname) from cron.job where jobname = 'dse-sales-agent';
    perform cron.schedule('dse-sales-agent', '*/5 * * * *', $job$
      select net.http_post(
        url := 'https://izpvbgzwiwyaoctdroxr.supabase.co/functions/v1/sales-agent',
        headers := jsonb_build_object('Content-Type', 'application/json',
          'x-dse-token', (select value #>> '{}' from public.settings where key = 'wa_webhook_token')),
        body := '{"action":"cron"}'::jsonb,
        timeout_milliseconds := 60000)
      where exists (select 1 from public.sales_due())
    $job$);
  end if;
end $$;
