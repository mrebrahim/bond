// إيجنت المبيعات على واتساب — دكاترة جايين من لاندنج بوند
//   ?src=lead&token=…  ← الليد من اللاندنج (Cloudflare function بتبعته هنا كـ N8N_WEBHOOK_URL)
//   ?src=wa&token=…    ← ردود الدكاترة من Evolution (webhook MESSAGES_UPSERT على رقم المبيعات)
//   { action: 'cron' } ← المتابعات والتذكيرات (pg_cron كل 5 دقايق، بـ x-dse-token)
// الإيجنت بيرد بس على الأرقام المسجلة في sales_leads — أي حد تاني بيكلم الرقم ده مبيتردش عليه.
// الـ secrets: EVO_API_KEY · ANTHROPIC_API_KEY · APIFY_TOKEN (اختياري: SALES_EVO_INSTANCE, SALES_MODEL, SALES_SITE_URL)
import { createClient } from 'npm:@supabase/supabase-js@2.45.4';

const EVO_URL = (Deno.env.get('EVO_URL') ?? 'https://evolutoin-api-evolution-api.4tqpgc.easypanel.host').replace(/\/$/, '');
const EVO_KEY = Deno.env.get('EVO_API_KEY');
const INSTANCE = Deno.env.get('SALES_EVO_INSTANCE') ?? 'bond-heba';
const ANTHROPIC_KEY = Deno.env.get('ANTHROPIC_API_KEY');
const MODEL = Deno.env.get('SALES_MODEL') ?? 'claude-sonnet-5-5';
const APIFY_TOKEN = Deno.env.get('APIFY_TOKEN');
const SITE = (Deno.env.get('SALES_SITE_URL') ?? 'https://bond.digitalsolutionegy.com').replace(/\/$/, '');

const db = createClient(Deno.env.get('SUPABASE_URL')!, Deno.env.get('SUPABASE_SERVICE_ROLE_KEY')!, { auth: { persistSession: false } });

type Lead = {
  id: string; phone: string; name: string | null; role: string | null; spec: string | null; area: string | null;
  clinic: string | null; district: string | null; page: string | null; status: string; analysis: string | null;
  meeting_at: string | null; meeting_address: string | null; bot_paused: boolean; followup_step: number;
  fbp: string | null; fbc: string | null;
};
type Block = { type: string; text?: string; id?: string; name?: string; input?: Record<string, unknown> };

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));
const first = (l: Lead) => (l.name ?? '').trim().split(/\s+/)[0] || '';
const dr = (l: Lead) => (first(l) ? `يا دكتور ${first(l)}` : 'يا دكتور');
const when = (iso: string) => new Intl.DateTimeFormat('ar-EG-u-nu-latn', {
  weekday: 'long', day: 'numeric', month: 'long', hour: 'numeric', minute: '2-digit', timeZone: 'Africa/Cairo',
}).format(new Date(iso));
const hour = (iso: string) => new Intl.DateTimeFormat('ar-EG-u-nu-latn', {
  hour: 'numeric', minute: '2-digit', timeZone: 'Africa/Cairo',
}).format(new Date(iso));

async function setting(key: string): Promise<unknown> {
  const { data } = await db.from('settings').select('value').eq('key', key).maybeSingle();
  return data?.value;
}

// ---------- واتساب ----------
async function evoSend(number: string, text: string): Promise<string | null> {
  if (!EVO_KEY) throw new Error('EVO_API_KEY مش متحط في الـ secrets');
  const res = await fetch(`${EVO_URL}/message/sendText/${INSTANCE}`, {
    method: 'POST', headers: { apikey: EVO_KEY, 'Content-Type': 'application/json' },
    body: JSON.stringify({ number, text }),
  });
  const body = await res.text();
  if (!res.ok) throw new Error(`Evolution ${res.status}: ${body.slice(0, 300)}`);
  try { return JSON.parse(body)?.key?.id ?? null; } catch { return null; }
}
async function say(lead: Lead, text: string) {
  const waId = await evoSend(lead.phone, text);
  await db.from('sales_messages').insert({ lead_id: lead.id, direction: 'out', body: text, wa_id: waId });
}
async function note(lead: Lead, text: string) {
  await db.from('sales_messages').insert({ lead_id: lead.id, direction: 'note', body: text });
}
// إبلاغ إبراهيم (settings.sales_notify_phone)
async function notify(text: string) {
  const to = String((await setting('sales_notify_phone')) ?? '').replace(/\D/g, '');
  if (to.length < 10) return;
  try { await evoSend(to, text); } catch (e) { console.error('notify', (e as Error).message); }
}

// ---------- كلود ----------
async function claude(system: string, messages: unknown[], tools?: unknown[], maxTokens = 700) {
  if (!ANTHROPIC_KEY) throw new Error('ANTHROPIC_API_KEY مش متحط في الـ secrets');
  const res = await fetch('https://api.anthropic.com/v1/messages', {
    method: 'POST',
    headers: { 'x-api-key': ANTHROPIC_KEY, 'anthropic-version': '2023-06-01', 'Content-Type': 'application/json' },
    body: JSON.stringify({ model: MODEL, max_tokens: maxTokens, system, messages, ...(tools ? { tools } : {}) }),
  });
  const body = await res.text();
  if (!res.ok) throw new Error(`Claude ${res.status}: ${body.slice(0, 300)}`);
  return JSON.parse(body) as { content: Block[]; stop_reason: string };
}
const textOf = (blocks: Block[]) => blocks.filter((b) => b.type === 'text').map((b) => b.text ?? '').join('\n').trim();

// ---------- تحليل ظهور العيادة (بحث جوجل عن طريق Apify + كلود) ----------
async function search(query: string) {
  const u = new URL('https://rag-web-browser.apify.actor/search');
  u.searchParams.set('token', APIFY_TOKEN!);
  u.searchParams.set('query', query);
  u.searchParams.set('maxResults', '3');
  const res = await fetch(u, { signal: AbortSignal.timeout(60000) });
  if (!res.ok) throw new Error(`Apify ${res.status}`);
  const items = await res.json() as Record<string, Record<string, unknown>>[];
  return (Array.isArray(items) ? items : []).map((x) => {
    const og = (x.metadata?.openGraph as { property: string; content: string }[] | undefined) ?? [];
    return {
      rank: x.searchResult?.rank, title: x.searchResult?.title, snippet: x.searchResult?.description,
      url: String(x.searchResult?.url ?? '').slice(0, 200),
      page_title: String(x.metadata?.title ?? '').slice(0, 300),
      page_description: String(x.metadata?.description ?? '').slice(0, 400),
      og_title: String(og.find((o) => o.property === 'og:title')?.content ?? '').slice(0, 300),
      text: String(x.markdown ?? x.text ?? '').slice(0, 500),
    };
  });
}

const ANALYSIS_RULES = `هتوصلك نتايج بحثين عن عيادة: بحث باسمها، وبحث بتخصصها في منطقتها.
اكتب رسالة واتساب للدكتور بالعامية المصرية، فيها 3 ملاحظات بالظبط، مرقمة.

قواعد:
- كل ملاحظة لازم تكون مبنية على حاجة موجودة في النتايج، ومعاها الرقم أو الاسم زي ما هو.
- ما تكتبش ترتيب ("إنت رقم 7"). قول بس مين اللي ظهر قبل العيادة.
- لو معلومة مش موجودة في النتايج، قول "مالقيناش" وما تقولش "مش موجود".
- ما تألفش أي رقم أو تقييم. لو النتايج قليلة، اكتب ملاحظتين بس.
- لو صفحة طلعت "Log into Facebook" فدي مش معلومة عن العيادة، تجاهلها.
- من غير وعود بعدد مرضى أو مشاهدات، ومن غير أي كلام طبي، ومن غير إيموجي.
- ابدأ بـ: "دوّرنا على عيادتك زي ما المريض بيدوّر، ولقينا:" ومتكتبش تحية ولا توقيع ولا عرض ميعاد.
- الرسالة كلها أقل من 110 كلمة.
- لو النتايج مفيهاش أي حاجة عن العيادة دي بالذات، اكتب بس: NONE`;

async function analyze(lead: Lead): Promise<string | null> {
  if (!APIFY_TOKEN || !ANTHROPIC_KEY) return null;
  const who = lead.clinic || (lead.name ? `دكتور ${lead.name} ${lead.spec ?? ''}` : '');
  const where = lead.district || lead.area || '';
  if (!who) return null;
  try {
    const [byName, byCategory] = await Promise.all([
      search(`${who} ${where}`.trim()),
      lead.spec && where ? search(`دكتور ${lead.spec} في ${where}`) : Promise.resolve([]),
    ]);
    if (!byName.length && !byCategory.length) return null;
    const r = await claude(ANALYSIS_RULES, [{
      role: 'user',
      content: JSON.stringify({ العيادة: who, التخصص: lead.spec, المنطقة: where, بحث_بالاسم: byName, بحث_بالتخصص: byCategory }),
    }], undefined, 500);
    const out = textOf(r.content);
    return !out || out.includes('NONE') ? null : out;
  } catch (e) {
    console.error('analyze', (e as Error).message);
    return null;
  }
}

async function slots(lead: Lead): Promise<string[]> {
  const { data } = await db.rpc('sales_free_slots', { p_count: 2, p_exclude: lead.id });
  return ((data ?? []) as string[]).map((s) => new Date(s).toISOString());
}

// ---------- أول رسالة بعد التسجيل ----------
async function firstContact(lead: Lead) {
  if ((await setting('sales_bot_enabled')) !== true) { await note(lead, 'الإيجنت مقفول — مبعتش أول رسالة'); return; }
  const { count } = await db.from('sales_messages').select('id', { count: 'exact', head: true }).eq('lead_id', lead.id).eq('direction', 'out');
  if (count) return; // سجل قبل كده واتبعتله
  const analysis = await analyze(lead);
  const free = await slots(lead);
  const offer = free.length === 2
    ? `إبراهيم خليل ممكن يعدي عليك في العيادة 20 دقيقة، مجانًا ومن غير التزام. يناسبك ${when(free[0])} ولا ${when(free[1])}؟`
    : 'إبراهيم خليل ممكن يعدي عليك في العيادة 20 دقيقة، مجانًا ومن غير التزام. إيه اليوم والساعة اللي يناسبوك؟';
  const hello = `أهلاً ${dr(lead)}، معاك المساعد الآلي لبوند. تسجيلك وصل.`;
  await say(lead, analysis ? `${hello}\n\n${analysis}\n\n${offer}` : `${hello}\n\n${offer}`);
  await db.from('sales_leads').update({
    status: 'talking', analysis, next_followup_at: new Date(Date.now() + 4 * 3600e3).toISOString(),
  }).eq('id', lead.id);
}

// ---------- الرد على الدكتور ----------
const TOOLS = [
  { name: 'book_meeting', description: 'ثبّت ميعاد الزيارة بعد ما الدكتور يوافق على ميعاد محدد. لو السيستم رفض الميعاد هيرجعلك السبب، واعرض ميعاد تاني.',
    input_schema: { type: 'object', properties: {
      slot: { type: 'string', description: 'الميعاد بصيغة ISO 8601 بتوقيت القاهرة، مثلاً 2026-12-20T14:00:00+02:00' },
      address: { type: 'string', description: 'عنوان العيادة أو لينك اللوكيشن لو الدكتور بعته' } }, required: ['slot'] } },
  { name: 'save_address', description: 'سجّل عنوان العيادة أو اللوكيشن لما الدكتور يبعته بعد الحجز.',
    input_schema: { type: 'object', properties: { address: { type: 'string' } }, required: ['address'] } },
  { name: 'confirm_meeting', description: 'الدكتور أكد إن الميعاد المحجوز مناسب (رد بـ 1 أو قال تمام).',
    input_schema: { type: 'object', properties: {} } },
  { name: 'handoff', description: 'حوّل المحادثة لإبراهيم: خصم، باقة مخصوصة، أكتر من فرع، شكوى، طلب مكالمة، ميعاد برّه أوقات الشغل، أو سؤال مش عارف إجابته.',
    input_schema: { type: 'object', properties: { reason: { type: 'string' } }, required: ['reason'] } },
  { name: 'stop', description: 'الدكتور قال مش مهتم أو طلب نوقف الرسايل.',
    input_schema: { type: 'object', properties: {} } },
];

function systemPrompt(lead: Lead, free: string[]) {
  const now = new Intl.DateTimeFormat('ar-EG-u-nu-latn', { dateStyle: 'full', timeStyle: 'short', timeZone: 'Africa/Cairo' }).format(new Date());
  return `إنت المساعد الآلي لشركة بوند (bond.)، شركة ميديا برودكشن وتسويق للدكاترة والعيادات والمراكز الطبية في القاهرة والجيزة.

هدفك الوحيد: إن الدكتور يحجز ميعاد زيارة مجانية (20 دقيقة) مع إبراهيم خليل في عيادته، ويبعت عنوان العيادة. إنت مش بتبيع ومش بتقفل صفقات.

أسلوبك:
- عامية مصرية مهذبة، وتنادي العميل "يا دكتور".
- كل رسالة 3 سطور بالكتير، وسؤال واحد بس في الرسالة.
- من غير إيموجي ومن غير مبالغة في الوعود.
- لو حد سألك إنت إنسان ولا بوت، قول إنك المساعد الآلي لبوند وإن إبراهيم بنفسه هو اللي هيقابله.

اللي تعرفه عن بوند:
- الدكتور بيدي ساعتين تصوير في الشهر، وبوند بتكتب الاسكريبت وتوجهه قدام الكاميرا وتعمل المونتاج والتصميمات والنشر.
- باقة 10,000 جنيه في الشهر: 10 ريلز و8 تصميمات.
- باقة 15,000 جنيه في الشهر: 12 ريلز و8 تصميمات وإعلانات ممولة بـ 5,000 جنيه لمدة 10 أيام.
- باقة 18,000 جنيه في الشهر: نفس باقة الـ 15,000، ومعاها سيستم رد على واتساب وحجز أوتوماتيك بلوحة تحكم، وويب سايت مجاني.
- الدفع: 50% عند التعاقد و50% في نص المدة، بعقد وفاتورة.
- صفحة الأعمال وشهادات الدكاترة: ${SITE}/

قواعد:
1. لو سأل عن السعر، قوله الباقات بوضوح ومن غير لف، وبعدها اعرض الزيارة.
2. ما تديش خصومات وما تعملش باقات مخصوصة. ده بيتحدد مع إبراهيم في الزيارة.
3. ما توعدش بعدد مرضى أو عدد مشاهدات. النتايج بتختلف، وفي أمثلة حقيقية على الصفحة.
4. ما تتكلمش في أي معلومة طبية.
5. الزيارات في القاهرة والجيزة بس. لو العيادة برّه، استخدم handoff.

المواعيد:
- إبراهيم متاح من السبت للخميس، من 10 الصبح لـ 9 بالليل. الجمعة مفيش زيارات.
- اعرض ميعادين بس من المواعيد الفاضية اللي تحت. ما تألفش ميعاد من عندك.
- لو الدكتور اقترح ميعاد تاني جوه أوقات الشغل، جرّب تثبته بـ book_meeting والسيستم هيقولك ينفع ولا لأ.
- بعد ما الميعاد يتثبت، اطلب عنوان العيادة أو اللوكيشن لو لسه مبعتوش، وسجله بـ save_address.
- ما تقولش للدكتور إن الميعاد اتثبت غير لما book_meeting ترجع إنه اتحجز.

الوقت دلوقتي: ${now} (توقيت القاهرة).
المواعيد الفاضية: ${free.length ? free.map((s) => `${when(s)} [${s}]`).join(' — ') : 'مفيش مواعيد فاضية قريبة، استخدم handoff'}.

بيانات الدكتور: الاسم ${lead.name ?? 'غير معروف'} · التخصص ${lead.spec ?? '؟'} · العيادة ${lead.clinic ?? '؟'} · المنطقة ${lead.district ?? lead.area ?? '؟'}.
${lead.meeting_at ? `ميعاده المحجوز: ${when(lead.meeting_at)}${lead.meeting_address ? ` · العنوان: ${lead.meeting_address}` : ' · العنوان لسه مش متسجل'}.` : 'لسه محجزش ميعاد.'}`;
}

async function runTool(lead: Lead, name: string, input: Record<string, unknown>): Promise<{ text: string; error?: boolean; end?: boolean }> {
  if (name === 'book_meeting') {
    const at = new Date(String(input.slot ?? ''));
    if (isNaN(at.getTime())) return { text: 'صيغة الميعاد غلط', error: true };
    const { data, error } = await db.rpc('sales_book', { p_lead: lead.id, p_at: at.toISOString(), p_address: String(input.address ?? '') });
    if (error) return { text: error.message, error: true };
    const b = data as Lead;
    lead.meeting_at = b.meeting_at; lead.meeting_address = b.meeting_address; lead.status = 'booked';
    await notify(`ميعاد جديد من إيجنت بوند\nالدكتور: ${lead.name ?? ''}\nالتخصص: ${lead.spec ?? ''}\nالعيادة: ${lead.clinic ?? ''} — ${lead.district ?? lead.area ?? ''}\nالميعاد: ${when(b.meeting_at!)}\nالعنوان: ${b.meeting_address ?? 'لسه'}\nواتساب: wa.me/${lead.phone}`);
    // حدث Schedule لميتا عن طريق سيرفر الموقع (Conversions API)
    fetch(`${SITE}/api/lead`, { method: 'POST', headers: { 'Content-Type': 'text/plain' },
      body: JSON.stringify({ event: 'Schedule', event_id: `sched_${lead.id}`, phone: lead.phone, name: lead.name, spec: lead.spec,
        area: lead.area, fbp: lead.fbp, fbc: lead.fbc, url: `${SITE}/` }),
      signal: AbortSignal.timeout(8000) }).catch((e) => console.error('capi', e?.message));
    return { text: `اتحجز: ${when(b.meeting_at!)}` };
  }
  if (name === 'save_address') {
    const address = String(input.address ?? '').slice(0, 500);
    await db.from('sales_leads').update({ meeting_address: address }).eq('id', lead.id);
    lead.meeting_address = address;
    if (lead.meeting_at) await notify(`عنوان عيادة د. ${lead.name ?? ''} (${when(lead.meeting_at)}):\n${address}`);
    return { text: 'العنوان اتسجل' };
  }
  if (name === 'confirm_meeting') {
    if (!lead.meeting_at) return { text: 'مفيش ميعاد محجوز', error: true };
    await db.from('sales_leads').update({ status: 'confirmed', confirmed_at: new Date().toISOString() }).eq('id', lead.id);
    await notify(`د. ${lead.name ?? ''} أكد ميعاد ${when(lead.meeting_at)}`);
    return { text: 'اتأكد' };
  }
  if (name === 'handoff') {
    const reason = String(input.reason ?? '').slice(0, 300);
    await db.from('sales_leads').update({ status: 'handoff', bot_paused: true, handoff_reason: reason, next_followup_at: null }).eq('id', lead.id);
    await notify(`تحويل من إيجنت بوند\nالاسم: ${lead.name ?? ''}\nالتخصص: ${lead.spec ?? ''}\nالمنطقة: ${lead.district ?? lead.area ?? ''}\nالسبب: ${reason}\nواتساب: wa.me/${lead.phone}`);
    return { text: 'اتحول لإبراهيم. قول للدكتور إن إبراهيم هيرد عليه بنفسه.', end: true };
  }
  if (name === 'stop') {
    await db.from('sales_leads').update({ status: 'stopped', bot_paused: true, next_followup_at: null }).eq('id', lead.id);
    return { text: 'الرسايل وقفت. اشكر الدكتور في جملة واحدة.', end: true };
  }
  return { text: 'أداة مش معروفة', error: true };
}

async function converse(lead: Lead) {
  const { data: hist } = await db.from('sales_messages').select('direction, body').eq('lead_id', lead.id)
    .in('direction', ['in', 'out']).order('id', { ascending: false }).limit(30);
  const messages: { role: string; content: unknown }[] = [];
  for (const m of (hist ?? []).reverse()) {
    const role = m.direction === 'in' ? 'user' : 'assistant';
    const last = messages[messages.length - 1];
    if (last && last.role === role) last.content = `${last.content}\n${m.body}`;
    else messages.push({ role, content: m.body });
  }
  if (!messages.length || messages[messages.length - 1].role !== 'user') return;
  if (messages[0].role !== 'user') messages.unshift({ role: 'user', content: '[الدكتور سجل بياناته في موقع بوند]' });

  const system = systemPrompt(lead, await slots(lead));
  for (let i = 0; i < 4; i++) {
    const r = await claude(system, messages, TOOLS);
    const uses = r.content.filter((b) => b.type === 'tool_use');
    if (!uses.length) {
      const out = textOf(r.content);
      if (out) await say(lead, out);
      return;
    }
    messages.push({ role: 'assistant', content: r.content });
    const results = [];
    for (const u of uses) {
      const t = await runTool(lead, u.name!, u.input ?? {});
      await note(lead, `${u.name}: ${t.text}`);
      results.push({ type: 'tool_result', tool_use_id: u.id, content: t.text, ...(t.error ? { is_error: true } : {}) });
    }
    messages.push({ role: 'user', content: results });
  }
}

// ---------- رسالة جاية من Evolution ----------
async function inbound(b: Record<string, any>) {
  const data = b.data ?? {};
  const event = String(b.event ?? '').toLowerCase().replace('_', '.');
  if (event !== 'messages.upsert') return;
  const chat: string = data.key?.remoteJid ?? '';
  if (!chat || chat.endsWith('@g.us') || chat.includes('broadcast')) return;
  const phone = String(data.key?.remoteJidAlt ?? data.key?.senderPn ?? chat).split('@')[0].replace(/\D/g, '');
  const waId: string | null = data.key?.id ?? null;
  const { data: lead } = await db.from('sales_leads').select('*').eq('phone', phone).maybeSingle();
  if (!lead) return; // مش دكتور مسجل من اللاندنج — منردش

  if (data.key?.fromMe) {
    // رسالة طالعة من الرقم: لو مش إحنا اللي بعتناها يبقى حد من الفريق مسك المحادثة → الإيجنت يسكت
    await sleep(5000);
    const { data: ours } = await db.from('sales_messages').select('id').eq('wa_id', waId ?? '-').maybeSingle();
    if (!ours && !lead.bot_paused) {
      await db.from('sales_leads').update({ bot_paused: true, next_followup_at: null }).eq('id', lead.id);
      await note(lead as Lead, 'حد من الفريق رد بإيده — الإيجنت وقف على المحادثة دي');
    }
    return;
  }

  const m = data.message?.ephemeralMessage?.message ?? data.message?.viewOnceMessage?.message ?? data.message ?? {};
  let text: string = m.conversation ?? m.extendedTextMessage?.text ?? m.imageMessage?.caption ?? '';
  if (!text && m.locationMessage) text = `[لوكيشن] https://maps.google.com/?q=${m.locationMessage.degreesLatitude},${m.locationMessage.degreesLongitude}`;
  if (!text && (m.audioMessage || m.pttMessage)) text = '[رسالة صوتية — الإيجنت مبيسمعش الصوت]';
  if (!text) text = '[رسالة من غير نص]';

  const { data: saved, error } = await db.from('sales_messages')
    .insert({ lead_id: lead.id, direction: 'in', body: text.slice(0, 2000), wa_id: waId }).select('id').single();
  if (error) return; // نفس الرسالة وصلت مرتين
  await db.from('sales_leads').update({
    last_inbound_at: new Date().toISOString(),
    ...(lead.status === 'new' || lead.status === 'cold' ? { status: 'talking' } : {}),
    ...(lead.meeting_at ? {} : { next_followup_at: new Date(Date.now() + 24 * 3600e3).toISOString() }),
  }).eq('id', lead.id);

  if (lead.bot_paused || ['handoff', 'stopped', 'won', 'lost'].includes(lead.status)) return;
  if ((await setting('sales_bot_enabled')) !== true) return;

  // الدكتور ممكن يبعت كذا رسالة ورا بعض — نستنى ونرد مرة واحدة على آخر رسالة
  await sleep(7000);
  const { data: latest } = await db.from('sales_messages').select('id').eq('lead_id', lead.id).eq('direction', 'in')
    .order('id', { ascending: false }).limit(1).single();
  if (latest?.id !== saved.id) return;
  const { data: fresh } = await db.from('sales_leads').select('*').eq('id', lead.id).single();
  if (!fresh || fresh.bot_paused) return;
  await converse(fresh as Lead);
}

// ---------- المتابعات والتذكيرات ----------
function followupText(l: Lead): string {
  return [
    `${dr(l)}، لو المواعيد اللي بعتها مش مناسبة، ابعتلي يوم وساعة يناسبوك وأنا أثبتهملك.`,
    `${dr(l)}، ده شغلنا مع دكاترة تانيين: ${SITE}/#works\nالدكتور بيدينا ساعتين تصوير بس، والباقي كله علينا. تحب إبراهيم يعدي عليك الأسبوع ده؟`,
    `ودي آراء دكاترة شغالين معانا: ${SITE}/\nالزيارة مجانية، وإبراهيم بييجي ومعاه مراجعة لظهور عيادتك. يناسبك أنهي يوم؟`,
    `دي آخر رسالة مني ${dr(l)}. لو التوقيت مش مناسب دلوقتي مفيش أي مشكلة، ولو حبيت تحدد ميعاد بعدين ابعتلي هنا في أي وقت.`,
  ][Math.min(l.followup_step, 3)];
}

async function cron() {
  if ((await setting('sales_bot_enabled')) !== true) return { skipped: 'disabled' };
  const { data: due } = await db.rpc('sales_due');
  let sent = 0, failed = 0;
  for (const j of (due ?? []) as { lead_id: string; kind: string }[]) {
    const { data: l } = await db.from('sales_leads').select('*').eq('id', j.lead_id).single();
    if (!l) continue;
    const lead = l as Lead;
    try {
      if (j.kind === 'followup') {
        await say(lead, followupText(lead));
      } else if (j.kind === 'remind_day') {
        await say(lead, `${dr(lead)}، بكرة الساعة ${hour(lead.meeting_at!)} إبراهيم هيكون عندك في العيادة، والزيارة 20 دقيقة. رد بـ 1 لو الميعاد مناسب، أو 2 لو عايز تغيره.`);
      } else if (lead.status === 'confirmed') {
        await say(lead, `${dr(lead)}، إبراهيم هيتحرك ناحيتك وهيوصل الساعة ${hour(lead.meeting_at!)}. لو في أي تغيير بلغني هنا.`);
      } else {
        // لسه ما أكدش: منلغيش من نفسنا — إبراهيم هو اللي يقرر ينزل ولا لأ
        await say(lead, `${dr(lead)}، لسه مستنيين تأكيدك لميعاد النهارده الساعة ${hour(lead.meeting_at!)}. رد بـ 1 لو مناسب.`);
        await notify(`د. ${lead.name ?? ''} لسه ما أكدش ميعاد النهارده ${hour(lead.meeting_at!)}.\nواتساب: wa.me/${lead.phone}`);
      }
      await db.rpc('sales_mark_job', { p_lead: lead.id, p_kind: j.kind });
      sent++;
    } catch (e) {
      failed++;
      console.error('cron', j.kind, (e as Error).message);
    }
    await sleep(3000); // 3 ثواني بين كل رسالة
  }
  return { sent, failed };
}

// ---------- الليد من اللاندنج ----------
async function fromSite(p: Record<string, any>) {
  if (p.event === 'Purchase') {
    const phone = String(p.phone ?? '').replace(/\D/g, '');
    await db.from('sales_leads').update({ status: 'won', plan: p.plan ?? null, deal_value: p.value ?? null, bot_paused: true, next_followup_at: null }).eq('phone', phone);
    return { ok: true, event: 'Purchase' };
  }
  if (p.event && p.event !== 'Lead') return { ok: true, ignored: p.event };
  const source: Record<string, unknown> = { src: p.src, ref: p.ref, url: p.url };
  for (const k of Object.keys(p)) if (/^(utm_[a-z]+|fbclid|ttclid|gclid)$/.test(k)) source[k] = p[k];
  const { data, error } = await db.rpc('sales_upsert_lead', { p: { ...p, source } });
  if (error) return { ok: false, error: error.message };
  const lead = (data as { lead: Lead }).lead;
  // التحليل بياخد وقت — بنرد على الموقع فورًا ونكمّل في الخلفية
  // @ts-ignore EdgeRuntime موجود في Supabase
  EdgeRuntime.waitUntil(firstContact(lead).catch((e) => console.error('firstContact', (e as Error).message)));
  return { ok: true, lead_id: lead.id };
}

Deno.serve(async (req) => {
  const url = new URL(req.url);
  const token = url.searchParams.get('token') ?? req.headers.get('x-dse-token');
  if (!token || token !== String((await setting('wa_webhook_token')) ?? '')) return new Response('forbidden', { status: 403 });
  const body = await req.json().catch(() => ({}));
  try {
    if (url.searchParams.get('src') === 'lead') return Response.json(await fromSite(body));
    if (url.searchParams.get('src') === 'wa') {
      // @ts-ignore EdgeRuntime موجود في Supabase
      EdgeRuntime.waitUntil(inbound(body).catch((e) => console.error('inbound', (e as Error).message)));
      return Response.json({ ok: true });
    }
    if (body.action === 'cron') return Response.json(await cron());
    return Response.json({ error: 'unknown' }, { status: 400 });
  } catch (e) {
    console.error('sales-agent', (e as Error).message);
    return Response.json({ error: (e as Error).message }, { status: 500 });
  }
});
