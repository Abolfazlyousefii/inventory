/* Demo presentation layer. All metrics and write rules are in sales-followup-demo-model.js. */
(() => {
    'use strict';
    const M = window.SalesFollowupDemo;
    if (!M) return;
    const $ = id => document.getElementById(id);
    const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const n = value => M.num.format(value);
    const icon = name => `<svg class="icon" aria-hidden="true"><use href="#i-${name}"/></svg>`;
    const empty = message => `<p class="empty">${esc(message)}</p>`;
    const label = (id, value) => ({customer: M.customer, person: M.person}[id](store,value)?.name || '—');
    const customerName = id => label('customer',id);
    const personName = id => label('person',id);
    const badge = (key, text) => `<span class="badge ${key}">${esc(text)}</span>`;
    const reviewBadge = v => badge(v.review.status,M.reviews[v.review.status]);
    const taskBadge = t => badge(M.taskStatus(t),M.statuses[M.taskStatus(t)]);
    const short = (s,max=70) => String(s??'').length>max?String(s).slice(0,max)+'…':String(s??'');
    const dateTimeLabel = (day,time) => `${M.dateLabel(day)} · ${M.fa(time)}`;
    const normalize = s => String(s??'').trim().replace(/ي/g,'ی').replace(/ك/g,'ک').toLowerCase();
    const options = (values,selected) => Object.entries(values).map(([v,t])=>`<option value="${esc(v)}"${v===selected?' selected':''}>${esc(t)}</option>`).join('');
    const selectedOutcome = v => v?.outcome ? M.outcomes[v.outcome]?.label : M.outcomes.legacy.label;
    const store = M.seed();
    const mobile = () => window.matchMedia('(max-width: 760px)').matches;
    let actor = 'manager', seller = 'all', period = 'week', filters = M.range(period), active = 'overview';
    let sort = 'customers', queueStatus = 'waiting', queueLimit = 12;
    let calView = mobile() ? 'day' : 'month', anchor = M.TODAY, simulatedOffline = false, lastSuccess = new Date(), dragId = null, formSerial = 0;
    let drawerOpener = null, chartData = null, tooltipTarget = null;
    const manager = () => M.isManager(store,actor);
    const filter = () => ({...filters,seller: manager()?seller:actor});
    const online = () => !simulatedOffline && navigator.onLine !== false;
    const data = () => M.dashboard(store,actor,filter());
    const scope = () => ({seller:manager()?seller:actor});
    const reportScope = () => M.reportList(store,actor,scope());
    const taskScope = () => M.taskList(store,actor,scope());
    const set = (id,html) => {$(id).innerHTML=html;};
    const rangeText = () => filters.start===filters.end ? M.shortLabel(filters.start) : `${M.shortLabel(filters.start)} تا ${M.shortLabel(filters.end)}`;
    const actionsFor = (action,text,classes='button',attrs='') => `<button type="button" class="${classes}" data-action="${action}" ${attrs}>${esc(text)}</button>`;
    const byRecent = (a,b) => M.reportStamp(M.current(b))-M.reportStamp(M.current(a)) || Number(b.id.slice(1))-Number(a.id.slice(1));
    const byDue = (a,b) => a.day-b.day || a.time.localeCompare(b.time) || a.id.localeCompare(b.id);
    const queueOptions = {actions:'همهٔ نیازمند اقدام در بازه',waiting:'همهٔ نیازمند تصمیم',pending:'منتظر تأیید',clarification:'نیازمند توضیح',approved:'تأییدشده',legacy:'بدون سابقه تأیید',all:'همه گزارش‌ها',overdue:'پیگیری‌های معطل در بازه',oldOverdue:'عقب‌افتاده‌های قبل از بازه'};
    const personalQueueOptions = {all:'همه گزارش‌های من',waiting:'در انتظار تصمیم',pending:'منتظر تأیید',clarification:'نیازمند توضیح',approved:'تأییدشده',legacy:'بدون سابقه تأیید'};
    const kpis = [
        {key:'customers',label:'مشتری‌های پیگیری‌شده',sub:'ارتباط با مشتریان یکتا',icon:'users',tone:'blue',basis:'تعداد مشتری یکتایی که در روزهای بازه فعالیت واقعی ثبت‌شده دارند. چند ارتباط با یک مشتری فقط یک بار در این شاخص شمرده می‌شود.'},
        {key:'pending',label:'منتظر تأیید مدیر',sub:'گزارش ارتباط نیازمند تصمیم',icon:'check',tone:'amber',basis:'آخرین نسخهٔ گزارش‌هایی که در بازه ثبت شده و هنوز تأیید نهایی نشده‌اند؛ شامل منتظر تأیید و نیازمند توضیح. تاریخ ثبت نسخه مبناست.'},
        {key:'overdue',label:'پیگیری‌های معطل',sub:'نیازمند اقدام و تعیین تکلیف',icon:'clock',tone:'red',basis:'پیگیری باز با موعد گذشته در بازهٔ انتخابی. تاریخ موعد مبناست، نه تاریخ انجام ارتباط. عقب‌افتاده‌های قدیمی‌تر جداگانه نمایش داده می‌شوند.'},
        {key:'orders',label:'مشتری‌های دارای سفارش مرتبط',sub:'دارای سفارش معتبر نمونه',icon:'cart',tone:'green',basis:'مشتری یکتا با فعالیت در بازه و پیوند معتبر به سفارش نمونه. یک سفارش یا مشتری با چند ارتباط تکراری شمارش نمی‌شود. این شاخص فروش قطعی یا وصول وجه نیست.'}
    ];
    function updateFreshness() {
        const stamp = new Intl.DateTimeFormat('fa-IR',{timeZone:'Asia/Tehran',hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23'}).format(lastSuccess);
        const el=$('freshness');el.classList.toggle('offline',!online());
        el.textContent = `${online()?'آخرین دریافت نمونه':'قطع ارتباط · آخرین دریافت موفق'}: ${stamp}`;
        $('connection').setAttribute('aria-pressed',String(simulatedOffline));
        $('connection').textContent=simulatedOffline?'وصل مجدد نمونه':'آزمایش قطع ارتباط';
        $('drawer-connection').hidden=!simulatedOffline;
    }
    function refresh() {
        if(document.hidden)return;
        if(online())lastSuccess=new Date();
        // Sample state is local; a refresh never replaces a filter, open drawer or draft.
        updateFreshness();
    }
    function notify(text) {
        $('page-status').textContent=text;$('page-status').hidden=!text;
    }
    function updateRoleControls() {
        const team = M.team(store,'manager');
        set('actor',options({'manager':'مدیر فروش · نمونه',...Object.fromEntries(team.map(p=>[p.id,p.name+' · نمونه']))},actor));
        set('seller',options({'all':'همه فروشندگان تیم',...Object.fromEntries(team.map(p=>[p.id,p.name]))},seller));
        $('seller-filter').hidden=!manager();
        $('avatar').textContent=manager()?'م':'ف';
        $('page-eyebrow').textContent=manager()?'پیگیری مشتریان و عملکرد تیم':'برنامه‌ریزی و ثبت ارتباط مشتریان من';
        $('page-title').textContent=manager()?'نمای مدیریت فروش':'پیگیری‌های من';
        $('crumb').textContent=$('sidebar-active').textContent=manager()?'مدیریت فعالیت فروش':'پیگیری‌های من';
        $('new-report').hidden=manager();$('new-task').hidden=manager();
        $('queue-title').textContent=manager()?'بررسی ارتباط‌ها':'گزارش‌های ارتباط من';
        $('calendar-title').textContent=manager()?'تقویم تیم':'تقویم پیگیری من';
        $('calendar-description').textContent=manager()?'موعدهای پیگیری اعضای مجاز · فقط مشاهده':'انتخاب روز یا ساعت برای ثبت پیگیری؛ تغییر موعد با دلیل';
    }
    function renderTabs(d) {
        const tabs = manager() ? [['overview','نمای کلی','chart'],['queue','بررسی ارتباط‌ها','check'],['calendar','تقویم تیم','calendar']]
            : [['calendar','تقویم پیگیری من','calendar'],['queue','گزارش‌های ارتباط من','check']];
        const pending = d.pending;
        set('tabs',tabs.map(([key,text,symbol])=>`<button type="button" data-action="tab" data-tab="${key}" ${key===active?'aria-current="page"':''}>${icon(symbol)}${text}${key==='queue'?`<span class="tab-count">${n(pending)}</span>`:''}</button>`).join(''));
    }
    function render() {
        hideChartTooltip();
        ['overview','queue','calendar'].forEach(id=>{$(id).hidden=active!==id;});
        $('period-filter').hidden=active==='calendar';
        $('edit-range').hidden=active==='calendar'||period!=='custom';
        if(active==='calendar')$('custom-range').hidden=true;
        $('period').value=period;
        const d=data();
        renderTabs(d);
        if(active==='overview')renderOverview(d);else if(active==='queue')renderQueue(d);else renderCalendar();
    }
    function renderOverview(d) {
        chartData=d;
        set('kpis',kpis.map(k=>`<button class="kpi" data-action="kpi" data-key="${k.key}" aria-label="${k.label}: ${n(d[k.key])}"><span class="kpi-icon ${k.tone}">${icon(k.icon)}</span><span class="kpi-text"><span class="kpi-label">${k.label}</span><strong>${n(d[k.key])}</strong><small>${k.sub}</small></span></button>`).join(''));
        renderOutcomeGuide();renderTrend(d);renderDonut(d);renderTeam(d);renderActions(d);
    }
    const categoryMap = () => chartMode === 'documents' ? M.documentStages : M.outcomes;
    const legendDot = (key, defs = categoryMap()) => `<i class="legend-dot" style="--chart-color:${defs[key].color}" aria-hidden="true"></i>`;
    function renderOutcomeGuide() {
        const docsMode = chartMode === 'documents';
        const defs = docsMode ? M.documentStages : M.outcomes;
        $('guide-title').textContent = docsMode ? 'راهنمای وضعیت اسناد فروش و منبع داده' : 'راهنمای نتیجه‌ها و منبع داده';
        $('guide-meta').textContent = docsMode ? 'گروه‌بندی از وضعیت‌های واقعی پیش‌فاکتور و فاکتور · دادهٔ نمونه' : 'دسته‌بندی پیشنهادی · دادهٔ نمونه';
        $('guide-intro').textContent = docsMode ? 'در این حالت، رنگ‌ها مرحلهٔ فعلی سند فروش مرتبط با مشتری را نشان می‌دهند؛ یعنی وضعیت پیش‌فاکتور یا فاکتور، نه نتیجهٔ مکالمه یا تأیید مدیر.' : 'رنگ‌ها در هر دو نمودار، نتیجهٔ هر گزارش ارتباط با مشتری را نشان می‌دهند؛ نه نوع ارتباط، وضعیت تأیید مدیر یا وضعیت مالی.';
        $('guide-source-title').textContent = docsMode ? 'این وضعیت‌ها از کجا آمده‌اند؟' : 'این دسته‌بندی از کجا آمده است؟';
        $('guide-source-text').textContent = docsMode ? 'این گروه‌بندی بر اساس وضعیت‌های موجود در مدل‌های پیش‌فاکتور و فاکتور نرم‌افزار است. در اجرای واقعی، هر مشتری بر پایهٔ آخرین سند فروش مرتبط در یکی از گروه‌های بالا قرار می‌گیرد. در این دمو، خودِ داده‌ها نمونه هستند، اما نام و منطق مرحله‌ها از وضعیت‌های واقعی برنامه الهام گرفته شده‌اند.' : 'در نرم‌افزار فعلی، نوع ارتباط (تماس، پیام، مراجعه و یادداشت) و شرح ارتباط ثبت می‌شوند؛ نتیجهٔ پیگیری به‌صورت متن آزاد است. پنج نتیجهٔ مشخص بالا، دسته‌بندی پیشنهادی این طرح‌اند و هنوز در ثبت ارتباط‌های نرم‌افزار به‌صورت ساختاریافته وجود ندارند. نمودارهای این دمو با داده‌های نمونه محاسبه شده‌اند، نه داده‌های واقعی نرم‌افزار.';
        set('outcome-definitions',Object.entries(defs).map(([key,outcome])=>`<div data-outcome-key="${esc(key)}"><dt data-key="${esc(key)}">${legendDot(key, defs)}${esc(outcome.label)}</dt><dd>${esc(outcome.description)}</dd></div>`).join(''));
    }
    const positiveReviews = reviews => Object.entries(reviews).filter(([,count])=>count>0);
    const metric = (value,label,tone='') => ({value,label,tone});
    const nonzeroMetrics = metrics => metrics.filter(m=>m.value>0);
    const metricText = m => `${n(m.value)} ${m.label}`;
    const categoryDefs = () => chartMode === 'documents' ? M.documentStages : M.outcomes;
    const reportMetrics = (slice,groups=false) => {
        const metrics=[metric(slice.total,'ارتباط'),metric(slice.customers,'مشتری یکتا')];
        return nonzeroMetrics(groups?metrics.reverse():metrics);
    };
    const percent = (part,total) => `${n(total?Math.round(part/total*1000)/10:0)}٪`;
    const chartAttrs = (chart,attrs='') => `data-action="chart-detail" data-chart="${chart}" ${attrs}`;
    function dayDescription(day) {
        const defs = categoryDefs();
        const counts = chartMode === 'documents' ? day.documentStages : day.outcomes;
        return [M.longLabel(day.day),...reportMetrics(day).map(metricText),...Object.entries(counts).filter(([k,v])=>v>0 && (chartMode==='documents' || k!=='legacy')).map(([k,v])=>`${defs[k].label}: ${n(v)}`)].join('؛ ');
    }
    function renderTrend(d) {
        const docsMode = chartMode === 'documents';
        const defs = categoryDefs();
        $('trend-title').textContent = docsMode ? 'روند مرحلهٔ اسناد فروش' : 'روند ارتباط با مشتری';
        $('trend-subtitle').textContent = docsMode ? 'مرحلهٔ فعلی پیش‌فاکتور یا فاکتور مرتبط برای مشتریانِ دارای ارتباط در هر روز' : 'نتیجهٔ ارتباط‌های ثبت‌شده بر اساس روز انجام فعالیت';
        $('distribution-title').textContent = docsMode ? 'توزیع وضعیت اسناد فروش' : 'نتیجهٔ ارتباط‌ها';
        $('distribution-subtitle').textContent = docsMode ? 'مرحلهٔ فعلی سند مرتبط برای ارتباط‌های ثبت‌شده در بازه' : 'توزیع نتایج ثبت‌شدهٔ تیم';
        document.querySelectorAll('#chart-mode [data-mode]').forEach(b=>b.setAttribute('aria-pressed', String(b.dataset.mode===chartMode)));
        $('trend-range').textContent=rangeText();
        const keys = Object.keys(defs).filter(k=>docsMode || k!=='legacy' || d.legacy>0);
        set('trend-legend',keys.map(k=>`<span data-outcome-key="${esc(k)}" title="${esc(defs[k].description)}">${legendDot(k, defs)}${esc(defs[k].label)}</span>`).join(''));
        const largest=Math.max(0,...d.days.map(x=>x.total));
        const step=largest<=5?1:largest<=20?5:largest<=60?10:Math.ceil(largest/4/10)*10;
        const intervals=Math.max(3,Math.ceil(largest/step)),max=step*intervals;
        const dayCounts = day => docsMode ? day.documentStages : day.outcomes;
        set('trend',`<div class="trend-plot"><div class="axis" aria-hidden="true">${Array.from({length:intervals+1},(_,i)=>`<span style="bottom:${100*i/intervals}%">${n(i*step)}</span>`).join('')}</div><div class="plot-scroll"><div class="plot" style="--days:${d.days.length}"><div class="gridlines" aria-hidden="true">${'<i></i>'.repeat(intervals+1)}</div>${d.days.map(day=>`<div class="day-bar" data-day="${day.day}"><button class="day-total" type="button" ${chartAttrs('trend',`data-day="${day.day}"`)} aria-label="${esc(dayDescription(day))}"></button><div class="bar-column">${Object.entries(dayCounts(day)).filter(([k,v])=>v && (docsMode || k!=='legacy')).map(([k,v])=>`<button class="bar-segment" type="button" ${chartAttrs('trend',`data-day="${day.day}" data-key="${k}"`)} aria-label="${esc(`${M.longLabel(day.day)} · ${defs[k].label} · ${n(v)} ارتباط`)}" style="height:${v/max*100}%;--chart-color:${defs[k].color}"></button>`).join('')}</div><span class="bar-label" aria-hidden="true">${esc(M.shortLabel(day.day))}</span></div>`).join('')}</div></div></div>`);
        set('trend-foot',docsMode?`واحد: تعداد ارتباط · رنگ هر بخش، مرحلهٔ فعلی سند فروش مرتبط با همان ارتباط را نشان می‌دهد.`:`واحد: تعداد ارتباط · ${n(d.reports.length)} ثبت‌شده · ${n(d.reviewCounts.approved)} تأییدشده · رنگ: جزئیات همان نتیجه؛ تاریخ: کل روز.`);
    }
    function renderDonut(d) {
        const docsMode = chartMode === 'documents';
        const defs = categoryDefs();
        const counts = docsMode ? d.documentStages : d.outcomes;
        const total = docsMode ? d.reports.length : d.structured;
        const entries=Object.entries(counts).filter(([k,v])=>docsMode ? v>0 : k!=='legacy');
        let offset=0;
        const circles=entries.filter(([,v])=>v>0).map(([k,v])=>{
            const length=total ? v/total*100 : 0;
            const painted=length-Math.min(.55,length*.18);
            const c=`<circle class="donut-segment" cx="60" cy="60" r="47" pathLength="100" stroke="${defs[k].color}" stroke-dasharray="${painted} ${100-painted}" stroke-dashoffset="${-offset}" transform="rotate(-90 60 60)" tabindex="0" role="button" ${chartAttrs('outcome',`data-key="${k}"`)} aria-label="${defs[k].label}: ${n(v)}، ${percent(v,total)}"/>`;
            offset+=length;return c;
        }).join('');
        set('donut',`<svg viewBox="0 0 120 120" aria-label="${docsMode?'توزیع وضعیت اسناد فروش':'سهم نتایج ساختاریافته'}"><circle cx="60" cy="60" r="47" stroke="var(--grey-soft)" stroke-width="13" fill="none"/>${circles}</svg><div class="donut-center"><strong>${n(total)}</strong><span>ارتباط</span></div>`);
        set('outcome-legend',entries.map(([k,v])=>`<button type="button" ${chartAttrs('outcome',`data-key="${k}"`)} aria-label="${defs[k].label}: ${n(v)}، ${percent(v,total)}">${legendDot(k, defs)}<span class="result-label">${defs[k].label}</span><strong>${n(v)} <small>(${percent(v,total)})</small></strong></button>`).join(''));
        set('donut-foot',docsMode?`مبنای نمودار: مرحلهٔ فعلی سند فروش برای هر ارتباط در بازه · <span class="document-pill">${legendDot('no_document', defs)}${n(counts.no_document||0)} بدون سند مرتبط</span>`:`مبنای نمودار: ارتباط‌های دارای نتیجهٔ مشخص · <button type="button" class="text-button" ${chartAttrs('outcome','data-key="legacy"')}>${n(d.legacy)} فاقد نتیجه</button>`);
    }
    function renderTeam(d) {
        hideChartTooltip();chartData=d;
        const max=Math.max(1,...d.team.map(t=>t.customers));
        const rows=[...d.team].sort((a,b)=>b[sort]-a[sort]||a.id.localeCompare(b.id));
        set('team-list',rows.map(t=>`<div class="team-row"><div class="team-meta"><button class="team-name" data-action="seller-detail" data-id="${t.id}"><span class="team-avatar">${n(Number(t.id.slice(1)))}</span>${esc(t.name)}</button><div class="team-values"><button type="button" class="badge amber" ${chartAttrs('team-pending',`data-id="${t.id}"`)} aria-label="${esc(t.name)}: ${n(t.pending)} منتظر تصمیم">${n(t.pending)} منتظر تصمیم</button><button type="button" class="badge red" ${chartAttrs('team-overdue',`data-id="${t.id}"`)} aria-label="${esc(t.name)}: ${n(t.overdue)} معطل">${n(t.overdue)} معطل</button><span>${n(t.customers)} مشتری</span></div></div><button type="button" class="track" ${chartAttrs('team',`data-id="${t.id}"`)} aria-label="${esc(t.name)}: ${n(t.customers)} مشتری یکتا"><span class="track-rail"><i style="width:${t.customers/max*100}%"></i></span></button></div>`).join('') || empty('فروشنده‌ای در این دامنه نیست.'));
    }
    // One selection feeds both the tooltip and the drill-down. Never reconstruct
    // detail rows from chart labels, independent counters or unfiltered records.
    function chartSelection(target) {
        const d=chartData;if(!d||!manager()||active!=='overview')return null;
        const {chart,key,id}=target.dataset;
        const day=target.dataset.day===undefined?undefined:Number(target.dataset.day);
        let slice,title,heading,context,basis,share='',note='',additional=[],groups=false,color='var(--blue)';
        const defs = categoryDefs();
        if(chart==='trend'){
            const daily=d.days.find(x=>x.day===day);
            if(!daily||key!==undefined&&!Object.hasOwn(defs,key))return null;
            slice=M.reportSlice(d.reports, chartMode==='documents' ? {day,docStage:key} : {day,outcome:key});
            heading=key?defs[key].label:(chartMode==='documents'?'همهٔ وضعیت‌های سند':'همهٔ نتیجه‌ها');
            context=`${M.weekdayLabel(day)}، ${M.shortLabel(day)} ${M.fa(M.parts(day).year)}`;
            title=`${M.longLabel(day)} · ${heading}`;
            color=key?defs[key].color:color;
            basis=chartMode==='documents' ? 'بر اساس تاریخ واقعی فعالیت؛ مرحلهٔ فعلی سند فروش مرتبط با همان مشتری مبناست.' : 'بر اساس تاریخ واقعی فعالیت؛ '+(key?'فقط نتیجهٔ انتخاب‌شده.':'همهٔ ارتباط‌های روز انتخاب‌شده.');
            if(key&&slice.total)share=`${percent(slice.total,daily.total)} از ${n(daily.total)} ارتباط همان روز`;
        }else if(chart==='outcome'){
            if(!Object.hasOwn(defs,key))return null;
            slice=M.reportSlice(d.reports, chartMode==='documents' ? {docStage:key} : {outcome:key});title=heading=defs[key].label;
            context=rangeText();color=defs[key].color;
            if(chartMode==='documents'){
                basis=`مرحلهٔ فعلی سند فروش در ${context} · هر ارتباط بر پایهٔ آخرین سند مرتبط مشتری در این گروه قرار می‌گیرد.`;
                if(slice.total)share=`${percent(slice.total,d.reports.length)} از ${n(d.reports.length)} ارتباط بازه`;
            }else{
                basis=`نتایج فعالیت در ${context} · ${key==='legacy'?'خارج از مخرج نمودار حلقه‌ای':'فقط همین نتیجه از ارتباط‌های دارای نتیجهٔ مشخص'}.`;
                if(key==='legacy')note='جدا از نمودار حلقه‌ای';
                else if(slice.total)share=`${percent(slice.total,d.structured)} از ${n(d.structured)} ارتباط دارای نتیجه`;
            }
        }else{
            const member=d.team.find(t=>t.id===id);if(!member)return null;
            heading=member.name;
            if(chart==='team-overdue'){
                const rows=d.overdueRows.filter(t=>t.assignedTo===id);
                return {title:`${member.name} · پیگیری‌های معطل`,heading,context:`موعد پیگیری · ${rangeText()}`,color:'var(--red)',basis:`موعد گذشته و وضعیت باز در ${rangeText()}.`,metrics:nonzeroMetrics([metric(rows.length,'پیگیری معطل')]),reviews:[],additional:[],rows,renderer:rowTask};
            }
            if(chart==='team-pending'){
                slice=M.reportSlice(d.pendingRows,{seller:id});title=`${member.name} · منتظر تصمیم`;
                context=`تاریخ ثبت گزارش · ${rangeText()}`;color='var(--amber)';
                basis=`تاریخ ثبت آخرین نسخه در ${rangeText()}؛ فقط گزارش‌های نیازمند تصمیم.`;
            }else if(chart==='team'){
                slice=M.reportSlice(d.reports,{seller:id});title=`${member.name} · فعالیت مشتریان`;
                context=`فعالیت مشتریان · ${rangeText()}`;
                basis=`مشتری یکتا با فعالیت واقعی در ${rangeText()}؛ ارتباط‌های هر مشتری زیر نام او قرار دارند.`;
                additional=nonzeroMetrics([metric(member.pending,'گزارش منتظر تصمیم','pending'),metric(member.overdue,'پیگیری معطل','overdue')]);groups=true;
            }else return null;
        }
        return {title,heading,context,color,basis,metrics:reportMetrics(slice,groups),share,note,additional,reviews:positiveReviews(slice.reviews),rows:groups?slice.customerGroups:[...slice.rows].sort(byRecent),renderer:groups?rowChartCustomer:rowReport};
    }
    function rowChartCustomer(group) {
        return `<details class="chart-customer"><summary><strong>${esc(customerName(group.customerId))}</strong><span>${n(group.rows.length)} ارتباط</span></summary>${[...group.rows].sort(byRecent).map(rowReport).join('')}</details>`;
    }
    function hideChartTooltip() {
        $('chart-tooltip').hidden=true;
        if(tooltipTarget)tooltipTarget.removeAttribute('aria-describedby');
        tooltipTarget=null;
    }
    function showChartTooltip(target) {
        const selection=chartSelection(target);if(!selection){hideChartTooltip();return;}
        if(tooltipTarget&&tooltipTarget!==target)tooltipTarget.removeAttribute('aria-describedby');
        tooltipTarget=target;target.setAttribute('aria-describedby','chart-tooltip');
        const tip=$('chart-tooltip');
        const {heading,context,color,metrics,share,note,reviews,additional}=selection;
        const reviewRows=reviews.map(([key,count])=>`<div class="tip-review ${key}" data-review-status="${key}"><span class="tip-status-label"><i aria-hidden="true"></i>${esc(M.reviews[key])}</span><strong class="tip-value">${n(count)}</strong></div>`).join('');
        const extraRows=additional.map(m=>`<div class="tip-review ${m.tone}"><span class="tip-status-label"><i aria-hidden="true"></i>${esc(m.label)}</span><strong class="tip-value">${n(m.value)}</strong></div>`).join('');
        tip.innerHTML=`<div class="tip-heading"><span class="tip-dot" style="--tip-color:${color}" aria-hidden="true"></span><div><strong>${esc(heading)}</strong><small>${esc(context)}</small></div></div>${metrics.length?`<div class="tip-metrics">${metrics.map((m,i)=>`<span class="tip-metric${i===0?' primary':''}"><strong class="tip-value">${n(m.value)}</strong> <span>${esc(m.label)}</span></span>`).join('')}</div>`:'<p class="tip-empty">موردی برای نمایش نیست</p>'}${share?`<p class="tip-share">${esc(share)}</p>`:''}${note?`<p class="tip-share">${esc(note)}</p>`:''}${reviewRows?`<div class="tip-breakdown">${reviewRows}</div>`:''}${extraRows?`<div class="tip-breakdown"><small>شاخص‌های جداگانه</small>${extraRows}</div>`:''}<div class="tip-hint">${icon('arrow')} مشاهدهٔ جزئیات با کلیک</div>`;
        tip.hidden=false;
        positionChartTooltip(target);
    }
    function positionChartTooltip(target) {
        const tip=$('chart-tooltip'),rect=target.getBoundingClientRect(),width=tip.offsetWidth,height=tip.offsetHeight;
        if(rect.bottom<=0||rect.top>=innerHeight||rect.right<=0||rect.left>=innerWidth){hideChartTooltip();return;}
        const x=Math.max(8,Math.min(innerWidth-width-8,rect.left+(rect.width-width)/2));
        const above=rect.top-height-8,below=rect.bottom+8;
        const y=above>=8?above:Math.max(8,Math.min(innerHeight-height-8,below));
        tip.style.left=`${x}px`;tip.style.top=`${y}px`;
    }
    function openChartSelection(target) {
        const selection=chartSelection(target);if(!selection)return;
        hideChartTooltip();
        const details=[...selection.metrics.map(metricText),selection.share,selection.note,...selection.reviews.map(([key,count])=>`${M.reviews[key]}: ${n(count)}`)];
        if(selection.additional.length)details.push(`شاخص‌های جداگانه: ${selection.additional.map(metricText).join(' · ')}`);
        openRows(selection.title,[selection.basis,...details.filter(Boolean)].join(' · '),selection.rows,selection.renderer);
    }
    function waitLabel(day,time) {
        const minutes=(M.TODAY-day)*1440+Number(M.NOW_TIME.slice(0,2))*60+Number(M.NOW_TIME.slice(3))-(Number(time.slice(0,2))*60+Number(time.slice(3)));
        if(minutes<60)return `${n(Math.max(0,minutes))} دقیقه`;
        if(minutes<1440)return `${n(Math.floor(minutes/60))} ساعت`;
        return `${n(Math.floor(minutes/1440))} روز`;
    }
    function renderActions(d) {
        const pending=d.pendingRows.filter(r=>M.current(r).review.status==='pending').sort(byRecent);
        const clarification=d.pendingRows.filter(r=>M.current(r).review.status==='clarification').sort(byRecent);
        const overdue=[...d.overdueRows].sort((a,b)=>(b.priority==='high')-(a.priority==='high')||byDue(a,b));
        const show=[];
        if(pending.length)show.push({type:'report',row:pending[0]});
        if(clarification.length)show.push({type:'report',row:clarification[0]});
        if(overdue.length)show.push({type:'task',row:overdue[0]});
        for(const r of pending.slice(1))if(show.length<3)show.push({type:'report',row:r});
        for(const r of clarification.slice(1))if(show.length<3)show.push({type:'report',row:r});
        for(const t of overdue.slice(1))if(show.length<3)show.push({type:'task',row:t});
        set('actions-list',show.map(({type,row})=>{
            const r=type==='report',v=r?M.current(row):null,key=r?v.review.status:'overdue',title=r?short(v.body.split('؛')[0]):row.title;
            const wait=r?waitLabel(v.recordedDay,v.recordedTime):waitLabel(row.day,row.time);
            return `<div class="action-row"><span class="action-icon ${key}">${icon(r?(key==='pending'?'check':'users'):'clock')}</span><div class="action-copy"><strong>${esc(title)}</strong><small>${esc(personName(r?row.authorId:row.assignedTo))} · ${esc(customerName(row.customerId))}</small><small>${r?(key==='pending'?'در انتظار تصمیم':'در انتظار پاسخ فروشنده'):'تأخیر'}: ${wait}</small></div>${actionsFor(r?'report':'task',r?(key==='pending'?'بررسی و تأیید':'مشاهدهٔ توضیح'):'مشاهدهٔ پیگیری',r&&key==='pending'?'button success':'button',`data-id="${row.id}"`)}</div>`;
        }).join('') || empty('موردی نیازمند اقدام نیست.'));
        set('old-warning',d.oldOverdue.length?`<div class="old-warning"><span>${icon('warning')} ${n(d.oldOverdue.length)} پیگیری عقب‌افتاده قبل از بازه</span>${actionsFor('old-overdue','مشاهده','text-button')}</div>`:'');
    }
    function rowReport(r) {
        const v=M.current(r), doc=M.salesDocument(store,r.customerId);
        const docKind = doc.kind === 'preinvoice' ? 'پیش‌فاکتور' : doc.kind === 'invoice' ? 'فاکتور' : 'بدون سند';
        return `<button type="button" class="record-row" data-action="report" data-id="${r.id}"><span class="action-icon ${v.review.status}">${icon('check')}</span><span class="record-main"><strong>${esc(customerName(r.customerId))} · ${esc(M.kinds[r.kind])}</strong><small>${esc(personName(r.authorId))} · ${esc(short(v.body,105))}</small><small>فعالیت: ${dateTimeLabel(v.activityDay,v.activityTime)}</small><small>سند فروش: ${esc(doc.stageLabel)}${doc.kind ? ' · ' + esc(docKind + ' / ' + doc.statusLabel) : ''}</small><small>ثبت: ${dateTimeLabel(v.recordedDay,v.recordedTime)} · نسخه ${n(v.version)}</small></span><span class="record-side">${reviewBadge(v)}<small>${esc(selectedOutcome(v))}</small></span></button>`;
    }
    function rowTask(t) {
        return `<button type="button" class="record-row" data-action="task" data-id="${t.id}"><span class="action-icon ${M.taskStatus(t)}">${icon('clock')}</span><span class="record-main"><strong>${esc(t.title)}</strong><small>${esc(customerName(t.customerId))} · ${esc(personName(t.assignedTo))}</small><small>موعد: ${dateTimeLabel(t.day,t.time)}</small></span><span class="record-side">${taskBadge(t)}<small>اولویت ${esc(M.priorities[t.priority])}</small></span></button>`;
    }
    function renderQueue(d=data()) {
        const available=manager()?queueOptions:personalQueueOptions;
        if(!Object.hasOwn(available,queueStatus))queueStatus=manager()?'waiting':'all';
        if($('queue-status').dataset.role!==actor){set('queue-status',options(available,queueStatus));$('queue-status').dataset.role=actor;}
        $('queue-status').value=queueStatus;
        const query=normalize($('queue-search').value),tasks=['overdue','oldOverdue'].includes(queueStatus),allActions=queueStatus==='actions';
        const matches=row=>normalize([row.versions?M.current(row).body:row.title,customerName(row.customerId),personName(row.versions?row.authorId:row.assignedTo)].join(' ')).includes(query);
        const reports=rows=>rows.filter(matches).sort(byRecent);
        const followups=rows=>rows.filter(matches).sort(byDue);
        let rows;
        if(allActions)rows=[...reports(d.pendingRows),...followups(d.overdueRows)];
        else if(tasks)rows=followups(queueStatus==='overdue'?d.overdueRows:d.oldOverdue);
        else rows=reports(d.registered.filter(r=>queueStatus==='all'||(queueStatus==='waiting'?M.waiting(r):M.current(r).review.status===queueStatus)));
        $('queue-description').textContent=allActions?'گزارش‌های ثبت‌شده و موعدهای معطل در بازه؛ موارد قبل از بازه در فیلتر جداگانه.':tasks?(queueStatus==='oldOverdue'?'موعدهای باز و گذشته، قبل از بازهٔ گزارش':'موعدهای باز و گذشته در بازهٔ انتخابی'):`مبنای صف: تاریخ ثبت آخرین نسخه · ${rangeText()}`;
        set('queue-results',rows.slice(0,queueLimit).map(row=>row.versions?rowReport(row):rowTask(row)).join('')||empty('موردی با این فیلتر یافت نشد.'));
        $('queue-count').textContent=`${n(Math.min(rows.length,queueLimit))} از ${n(rows.length)} مورد`;
        $('queue-more').hidden=rows.length<=queueLimit;
    }
    function latestReport(t) {
        const candidates=M.reportList(store,actor,scope()).filter(r=>r.customerId===t.customerId).sort((a,b)=>M.current(b).activityDay-M.current(a).activityDay||M.current(b).activityTime.localeCompare(M.current(a).activityTime)||byRecent(a,b));
        return candidates.find(r=>r.id===t.reportId)||candidates[0]||null;
    }
    function event(t) {
        const status=M.taskStatus(t),r=latestReport(t),v=r?M.current(r):null;
        return `<button type="button" class="event ${status}" data-action="task" data-id="${t.id}" ${!manager()&&t.status==='open'?'draggable="true"':''} aria-label="${esc([M.fa(t.time),customerName(t.customerId),t.title,M.statuses[status],v?M.reviews[v.review.status]:'بدون گزارش'].join('، '))}"><span>${M.fa(t.time)} · ${esc(customerName(t.customerId))}</span><strong>${esc(t.title)}</strong><small>${esc(M.statuses[status])}${manager()?' · '+esc(personName(t.assignedTo)):''}</small>${v?`<small class="event-review">${reviewBadge(v)}</small>`:''}</button>`;
    }
    function renderCalendar() {
        const days=M.calendarDays(anchor,calView),month=M.parts(anchor).month;
        const scoped=M.taskList(store,actor,{...scope(),start:days[0],end:days.at(-1)}).sort(byDue);
        $('calendar-label').textContent=calView==='month'?M.monthLabel(anchor):calView==='day'?M.longLabel(anchor):`${M.shortLabel(days[0])} تا ${M.shortLabel(days.at(-1))}`;
        $('calendar-views').querySelectorAll('button').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.view===calView)));
        set('calendar-legend',Object.entries(M.statuses).map(([k,v])=>badge(k,v)).join('')+'<small>نشان تأیید آخرین گزارش جداگانه است.</small>');
        if(calView==='day'){
            const hours=[...new Set([...Array.from({length:12},(_,i)=>i+8),...scoped.map(t=>Number(t.time.slice(0,2)))])].sort((a,b)=>a-b);
            set('calendar-body',`<div class="agenda">${hours.map(h=>{
                const time=String(h).padStart(2,'0')+':00',items=scoped.filter(t=>Number(t.time.slice(0,2))===h);
                return `<div class="agenda-row" data-drop-day="${anchor}" data-drop-time="${time}"><div class="agenda-time"><span>${M.fa(time)}</span>${manager()?'':`<button class="cell-add" data-action="new-task" data-day="${anchor}" data-time="${time}" aria-label="ثبت پیگیری ساعت ${M.fa(time)}">${icon('plus')}</button>`}</div><div class="agenda-events">${items.map(event).join('')||`<span class="agenda-empty">${manager()?'—':'بدون پیگیری'}</span>`}</div></div>`;
            }).join('')}</div>`);return;
        }
        const headings=['شنبه','یکشنبه','دوشنبه','سه‌شنبه','چهارشنبه','پنجشنبه','جمعه'];
        set('calendar-body',`<div class="calendar-grid ${calView}">${headings.map(h=>`<div class="weekday">${h}</div>`).join('')}${days.map(day=>{
            const items=scoped.filter(t=>t.day===day),visible=calView==='month'?items.slice(0,2):items;
            return `<div class="calendar-cell ${calView==='month'&&M.parts(day).month!==month?'other-month':''} ${day===M.TODAY?'today':''}" data-drop-day="${day}"><div class="cell-head"><button class="day-select" data-action="calendar-day" data-day="${day}" aria-label="نمای روز ${esc(M.longLabel(day))}" ${day===M.TODAY?'aria-current="date"':''}>${calView==='week'?esc(M.weekdayLabel(day))+' ':''}${n(M.parts(day).day)}</button>${manager()?'':`<button class="cell-add" data-action="new-task" data-day="${day}" aria-label="ثبت پیگیری ${esc(M.longLabel(day))}">${icon('plus')}</button>`}</div><div class="cell-events">${visible.map(event).join('')}${calView==='month'&&items.length?`<button class="event-more mobile-day-count" data-action="calendar-day" data-day="${day}">${n(items.length)} مورد</button>`:''}${items.length>visible.length?`<button class="event-more desktop-day-more" data-action="calendar-day" data-day="${day}">${n(items.length-visible.length)} مورد دیگر</button>`:''}</div></div>`;
        }).join('')}</div>`);
    }
    function openDrawer(title,body,kicker='جزئیات نمونه') {
        hideChartTooltip();
        const drawer=$('drawer');
        if(!drawer.open)drawerOpener=document.activeElement;
        $('drawer-title').textContent=title;$('drawer-kicker').textContent=kicker;set('drawer-body',body);$('drawer-body').scrollTop=0;
        if(!drawer.open)drawer.showModal();
        drawer.querySelector('[data-action=close-drawer]').focus();
    }
    function closeDrawer() {if($('drawer').open)$('drawer').close();}
    $('drawer').addEventListener('close',()=>{if(drawerOpener?.isConnected)drawerOpener.focus();drawerOpener=null;});
    const summary = rows => `<div class="drawer-summary">${rows.map(([k,v])=>`<div><small>${esc(k)}</small><strong>${esc(v)}</strong></div>`).join('')}</div>`;
    const section = (title,content) => `<section class="detail-section"><h3>${esc(title)}</h3><p>${esc(content||'ثبت نشده')}</p></section>`;
    function openRows(title,basis,rows,renderer=rowReport,extra='') {
        openDrawer(title,`<p class="drawer-intro">${esc(basis)}</p>${extra}${rows.length?rows.map(renderer).join(''):empty('در این دامنه موردی وجود ندارد.')}`);
    }
    function openKpi(key) {
        const d=data(),k=kpis.find(x=>x.key===key);if(!k)return;
        const rows=key==='customers'?d.reports:key==='pending'?d.pendingRows:key==='overdue'?d.overdueRows:d.reports.filter(r=>M.orderValid(store,r));
        const distinct=['customers','orders'].includes(key)?` · ${n(rows.length)} ارتباط مرتبط (ممکن است یک مشتری چند ارتباط داشته باشد)`:'';
        openRows(k.label,`${k.basis} · ${rangeText()} · ${n(d[key])} ${key==='customers'||key==='orders'?'مشتری':'مورد'}${distinct}`,rows,key==='overdue'?rowTask:rowReport);
    }
    function reportFields(v=null) {
        const resultOptions=Object.fromEntries(Object.entries(M.outcomes).filter(([k])=>k!=='legacy').map(([k,o])=>[k,o.label]));
        return `<label>شرح ارتباط<textarea name="body" required maxlength="3000" placeholder="شرح نتیجه و جزئیات ارتباط">${esc(v?.body||'')}</textarea></label><label>نتیجهٔ ارتباط<select name="outcome" required><option value="">انتخاب نتیجه</option>${options(resultOptions,v?.outcome)}</select></label><label>اقدام بعدی<textarea name="nextAction" required maxlength="1500" placeholder="مثلاً ارسال قیمت؛ یا نیازی به پیگیری نیست">${esc(v?.nextAction||'')}</textarea></label>`;
    }
    function formMarkup(type,body,labelText,attrs='') {
        return `<form class="form-fields" data-form="${type}" ${attrs}>${body}<p class="form-error" role="alert"></p><div class="form-actions"><button class="button primary" type="submit">${esc(labelText)}</button><button class="button" type="button" data-action="close-drawer">انصراف</button></div></form>`;
    }
    function reportDetails(r) {
        const v=M.current(r),review=v.review,prior=r.versions.slice(0,-1).reverse();
        const reviewText=review.actorId?`${M.reviews[review.status]} توسط ${personName(review.actorId)} · ${dateTimeLabel(review.at.day,review.at.time)}${review.reason?'\n'+review.reason:''}`:M.reviews[review.status];
        return `<div class="detail-badges">${reviewBadge(v)}${r.orderId&&M.orderValid(store,r)?badge('green','دارای سفارش مرتبط نمونه'):''}</div>${summary([['مشتری',customerName(r.customerId)],['عامل تاریخی',personName(r.authorId)],['مسئول جاری مشتری',personName(M.customer(store,r.customerId)?.ownerId)],['نوع ارتباط',M.kinds[r.kind]],['زمان واقعی ارتباط',dateTimeLabel(v.activityDay,v.activityTime)],['ثبت آخرین نسخه',dateTimeLabel(v.recordedDay,v.recordedTime)],['نسخه گزارش',n(v.version)],['ثبت اولیه',dateTimeLabel(r.versions[0].recordedDay,r.versions[0].recordedTime)]])}${v.recordedDay>v.activityDay?`<p class="form-hint">${icon('clock')} ثبت گزارش پس از روز انجام ارتباط بوده است.</p>`:''}${section('شرح ارتباط',v.body)}${section('نتیجهٔ ارتباط',selectedOutcome(v))}${section('اقدام بعدی',v.nextAction)}${section('مرحلهٔ سند فروش مرتبط',docText)}${section('تصمیم مدیر برای همین نسخه',reviewText)}${r.orderId&&M.orderValid(store,r)?section('سند مرتبط نمونه',`سفارش ${M.fa(r.orderId)}؛ به معنای فروش قطعی نیست.`):''}${prior.length?`<details class="history"><summary>سابقهٔ ${n(prior.length)} نسخه پیشین</summary>${prior.map(p=>`<article><strong>نسخه ${n(p.version)}</strong> · ${reviewBadge(p)}<p>${esc(p.body)}</p><p>نتیجه: ${esc(selectedOutcome(p))} · اقدام: ${esc(p.nextAction||'—')}</p><small>ثبت نسخه: ${dateTimeLabel(p.recordedDay,p.recordedTime)}</small>${p.review.actorId?`<p>تصمیم: ${esc(personName(p.review.actorId))} · ${dateTimeLabel(p.review.at.day,p.review.at.time)} ${esc(p.review.reason||'')}</p>`:''}</article>`).join('')}</details>`:''}`;
    }
    function openReport(id) {
        const r=reportScope().find(x=>x.id===id);if(!r)return;
        const v=M.current(r);let form='';
        if(manager()&&v.review.status==='pending')form=`<form class="form-fields" data-form="review" data-id="${r.id}" data-version="${v.version}"><label>توضیح برای فروشنده (برای درخواست توضیح الزامی)<textarea name="reason" maxlength="1500" placeholder="موضوع نیازمند توضیح"></textarea></label><p class="form-error" role="alert"></p><div class="form-actions"><button class="button success" type="submit" name="decision" value="approved">تأیید همین نسخه</button><button class="button danger" type="submit" name="decision" value="clarification">درخواست توضیح</button></div></form>`;
        else if(!manager()&&M.customer(store,r.customerId)?.ownerId===actor)form=`<div class="form-actions">${actionsFor('revise','اصلاح و ارسال نسخه جدید','button primary',`data-id="${r.id}"`)}</div>`;
        openDrawer('گزارش ارتباط مشتری',reportDetails(r)+form,`گزارش ${M.fa(r.id)} · نسخه ${n(v.version)}`);
    }
    function openRevise(id) {
        const r=reportScope().find(x=>x.id===id);if(!r||manager()||M.customer(store,r.customerId)?.ownerId!==actor)return;
        const v=M.current(r);
        openDrawer('اصلاح گزارش ارتباط',`<p class="drawer-intro">نسخهٔ ${n(v.version)} و تصمیم آن در سابقه حفظ می‌شوند. نسخهٔ جدید دوباره برای تأیید ارسال می‌شود.</p>${v.review.reason?section('توضیح مدیر',v.review.reason):''}${formMarkup('revise',reportFields(v),'ارسال نسخه جدید',`data-id="${r.id}" data-version="${v.version}"`)}`);
    }
    function customerFields() {
        return `<label>جستجوی مشتری<input type="search" data-customer-search placeholder="نام مشتری مجاز" autocomplete="off"></label><label>مشتری<select name="customerId" required><option value="">انتخاب مشتری</option>${options(Object.fromEntries(M.ownCustomers(store,actor).map(c=>[c.id,c.name])))}</select></label>`;
    }
    function dateFields(day,time) {
        return `<div class="form-grid"><label>تاریخ شمسی<input name="date" value="${M.dateLabel(day)}" placeholder="۱۴۰۵/۰۹/۲۰" maxlength="10" required autocomplete="off"></label><label>ساعت<input type="time" name="time" required value="${time}"></label></div>`;
    }
    function openNewReport() {
        if(manager())return;
        openDrawer('ثبت ارتباط مشتری',`<p class="drawer-intro">ارتباط مستقل از موعد پیگیری است. ثبت نمونه بلافاصله در صف مدیر نمایش داده می‌شود.</p>${formMarkup('new-report',`${customerFields()}<label>نوع ارتباط<select name="kind">${options(M.kinds,'call')}</select></label>${dateFields(M.TODAY,M.NOW_TIME)}${reportFields()}`,'ثبت و ارسال برای بررسی',`data-request-key="contact-${++formSerial}"`)}`);
    }
    function openTask(id) {
        const t=taskScope().find(x=>x.id===id);if(!t)return;
        const r=latestReport(t),v=r?M.current(r):null;
        const details=`<div class="detail-badges">${taskBadge(t)}${v?reviewBadge(v):badge('grey','بدون گزارش')}</div>${summary([['مشتری',customerName(t.customerId)],['مسئول جاری پیگیری',personName(t.assignedTo)],['موعد',dateTimeLabel(t.day,t.time)],['اولویت',M.priorities[t.priority]],['نوع ارتباط',M.kinds[t.kind]],['نسخه پیگیری',n(t.version)]])}${section('آخرین گزارش مرتبط',v?.body)}${section('نتیجهٔ گزارش',v?selectedOutcome(v):null)}${section('نتیجهٔ پیگیری',t.result)}${section('اقدام بعدی',v?.nextAction)}${r?actionsFor('report','مشاهدهٔ گزارش ارتباط','text-button',`data-id="${r.id}"`):''}${t.history.length?`<details class="history"><summary>سابقهٔ تغییرات (${n(t.history.length)})</summary>${[...t.history].reverse().map(h=>`<article><strong>${({reschedule:'تغییر موعد',cancel:'لغو',complete:'ثبت نتیجه'})[h.action]}</strong><p>${esc(personName(h.actorId))} · ${dateTimeLabel(h.at.day,h.at.time)}</p>${h.newDay?`<p>${dateTimeLabel(h.oldDay,h.oldTime)} ← ${dateTimeLabel(h.newDay,h.newTime)}</p>`:''}<p>${esc(h.reason||'')}</p></article>`).join('')}</details>`:''}`;
        const form=manager()?'<p class="form-hint">مدیر فقط مشاهده می‌کند؛ مجوز تغییر پیگیری دیگران در این دمو فعال نیست.</p>':t.status==='open'?`<div class="form-actions">${actionsFor('task-action','ثبت نتیجه','button primary',`data-id="${t.id}" data-op="complete"`)}${actionsFor('task-action','تغییر موعد','button',`data-id="${t.id}" data-op="reschedule"`)}${actionsFor('task-action','لغو با دلیل','button danger',`data-id="${t.id}" data-op="cancel"`)}</div>`:'';
        openDrawer(t.title,details+form,`پیگیری ${M.fa(t.id)} · موعد مستقل از تأیید گزارش`);
    }
    function openNewTask(day=anchor,time='09:00') {
        if(manager())return;
        openDrawer('ثبت پیگیری مشتری',`<p class="drawer-intro">این رویداد فقط یک پیگیری است و تا ثبت نتیجه، به‌عنوان ارتباط انجام‌شده شمارش نمی‌شود.</p>${formMarkup('new-task',`${customerFields()}<label>عنوان پیگیری<input name="title" required maxlength="200" placeholder="مثلاً تماس مجدد با مشتری"></label><div class="form-grid"><label>نوع ارتباط<select name="kind">${options(M.kinds,'call')}</select></label><label>اولویت<select name="priority">${options(M.priorities,'normal')}</select></label></div>${dateFields(day,time)}`,'ثبت پیگیری نمونه',`data-request-key="task-${++formSerial}"`)}`);
    }
    function openTaskAction(id,op,day=null,time=null) {
        const t=taskScope().find(x=>x.id===id);if(!t||manager()||t.status!=='open')return;
        const attrs=`data-id="${t.id}" data-version="${t.version}" data-op="${op}"`;
        const intro=`<p class="drawer-intro">${esc(customerName(t.customerId))} · ${esc(t.title)} · موعد فعلی: ${dateTimeLabel(t.day,t.time)}</p>`;
        if(op==='complete')openDrawer('ثبت نتیجهٔ پیگیری',intro+formMarkup('task-action',`<p class="form-hint">زمان واقعی انجام ارتباط را وارد کنید؛ ثبت نتیجه، پیگیری را انجام‌شده و یک گزارش مستقل را منتظر تأیید می‌کند.</p>${dateFields(M.TODAY,M.NOW_TIME)}${reportFields()}`,'ثبت نتیجه و ارسال گزارش',attrs));
        else if(op==='reschedule')openDrawer('تأیید تغییر موعد',intro+formMarkup('task-action',`<p class="form-hint">موعد جدید فقط پس از ثبت دلیل ذخیره می‌شود.</p>${dateFields(day??t.day,time??t.time)}<label>دلیل تغییر موعد<textarea name="reason" maxlength="1500" required placeholder="علت تغییر زمان"></textarea></label>`,'تأیید موعد جدید',attrs));
        else if(op==='cancel')openDrawer('لغو پیگیری',intro+formMarkup('task-action','<label>دلیل لغو<textarea name="reason" required maxlength="1500" placeholder="علت لغو"></textarea></label>','تأیید لغو پیگیری',attrs));
    }
    function switchTab(tab) {
        if(!['overview','queue','calendar'].includes(tab)||tab==='overview'&&!manager())return;
        active=tab;notify('');$('custom-range').hidden=true;render();
    }
    function selectQueue(status) {
        queueStatus=status;queueLimit=12;$('queue-search').value='';switchTab('queue');
    }
    function changePeriod(mode) {
        if(mode==='custom'){
            $('custom-range').hidden=false;
            const f=$('custom-range');f.elements.from.value=M.dateLabel(filters.start);f.elements.to.value=M.dateLabel(filters.end);$('range-error').textContent='';f.elements.from.focus();return;
        }
        period=mode;filters=M.range(mode);$('custom-range').hidden=true;queueLimit=12;render();
    }
    $('period').addEventListener('change',e=>changePeriod(e.target.value));
    $('custom-range').addEventListener('submit',e=>{
        e.preventDefault();const f=e.currentTarget;
        try{filters=M.range('custom',f.elements.from.value,f.elements.to.value);period='custom';f.hidden=true;queueLimit=12;render();}
        catch(err){$('range-error').textContent=err.message;}
    });
    $('actor').addEventListener('change',e=>{
        const next=e.target.value;if(!['manager',...M.team(store,'manager').map(p=>p.id)].includes(next))return;
        actor=next;seller='all';queueStatus=manager()?'waiting':'all';queueLimit=12;$('queue-search').value='';active=manager()?'overview':'calendar';anchor=M.TODAY;calView=mobile()?'day':'month';$('custom-range').hidden=true;
        updateRoleControls();notify('');render();
    });
    $('seller').addEventListener('change',e=>{seller=e.target.value;queueLimit=12;render();});
    $('sort').addEventListener('change',e=>{sort=e.target.value;renderTeam(data());});
    $('queue-status').addEventListener('change',e=>{queueStatus=e.target.value;queueLimit=12;renderQueue();});
    $('queue-search').addEventListener('input',()=>{queueLimit=12;renderQueue();});
    $('drawer-body').addEventListener('input',e=>{
        if(!e.target.matches('[data-customer-search]'))return;
        const select=e.target.form.elements.customerId,old=select.value;
        const customers=M.ownCustomers(store,actor).filter(c=>normalize(c.name).includes(normalize(e.target.value)));
        select.innerHTML='<option value="">انتخاب مشتری</option>'+options(Object.fromEntries(customers.map(c=>[c.id,c.name])),old);
    });
    // Delegation keeps dynamically filtered/re-rendered charts interactive.
    const chartTarget = element => element instanceof Element ? element.closest('[data-chart]') : null;
    const overview=$('overview');
    overview.addEventListener('pointerover',e=>{const target=chartTarget(e.target);if(target&&target!==chartTarget(e.relatedTarget))showChartTooltip(target);});
    overview.addEventListener('focusin',e=>{const target=chartTarget(e.target);if(target)showChartTooltip(target);});
    overview.addEventListener('pointerout',e=>{const target=chartTarget(e.target);if(target&&target!==chartTarget(e.relatedTarget))hideChartTooltip();});
    overview.addEventListener('focusout',e=>{if(chartTarget(e.target))hideChartTooltip();});
    window.addEventListener('scroll',()=>{
        // A scroll event can arrive just after the pointer enters a newly visible
        // chart (especially on mobile). Keep the tooltip only while still relevant.
        if(tooltipTarget?.isConnected&&(tooltipTarget.matches(':hover')||tooltipTarget.matches(':focus-visible')))positionChartTooltip(tooltipTarget);
        else hideChartTooltip();
    },{capture:true,passive:true});
    window.addEventListener('resize',hideChartTooltip);
    document.addEventListener('keydown',e=>{if(e.key==='Escape')hideChartTooltip();});
    document.addEventListener('click',e=>{
        const b=e.target.closest('[data-action]');if(!b)return;
        const {action,id,key,tab,view,op}=b.dataset,day=b.dataset.day===undefined?null:Number(b.dataset.day);
        switch(action){
            case 'home':switchTab(manager()?'overview':'calendar');$('sidebar').classList.remove('visible');document.querySelector('.mobile-menu').setAttribute('aria-expanded','false');break;
            case 'menu':{const shown=$('sidebar').classList.toggle('visible');b.setAttribute('aria-expanded',String(shown));break;}
            case 'tab':switchTab(tab);break;
            case 'refresh':refresh();break;
            case 'connection':simulatedOffline=!simulatedOffline;refresh();break;
            case 'chart-mode':chartMode=b.dataset.mode==='documents'?'documents':'outcomes';renderOverview(data());break;
            case 'edit-range':changePeriod('custom');break;
            case 'cancel-range':$('custom-range').hidden=true;$('period').value=period;break;
            case 'kpi':openKpi(key);break;
            case 'chart-detail':openChartSelection(b);break;
            case 'seller-detail':if(manager()&&M.team(store,actor).some(p=>p.id===id)){seller=id;$('seller').value=id;switchTab('overview');notify(`نمای اختصاصی ${personName(id)}؛ برای بازگشت، همه فروشندگان تیم را انتخاب کنید.`);}break;
            case 'all-actions':selectQueue('actions');break;
            case 'old-overdue':selectQueue('oldOverdue');break;
            case 'queue-more':queueLimit+=12;renderQueue();break;
            case 'report':openReport(id);break;
            case 'revise':openRevise(id);break;
            case 'new-report':openNewReport();break;
            case 'task':openTask(id);break;
            case 'new-task':openNewTask(day??anchor,b.dataset.time||'09:00');break;
            case 'task-action':openTaskAction(id,op);break;
            case 'calendar-prev':case 'calendar-next':try{const next=M.moveCalendar(anchor,calView,action==='calendar-prev'?-1:1);M.calendarDays(next,calView);anchor=next;renderCalendar();}catch(err){notify(err.message);}break;
            case 'calendar-today':anchor=M.TODAY;renderCalendar();break;
            case 'calendar-view':calView=view;renderCalendar();break;
            case 'calendar-day':anchor=day;calView='day';renderCalendar();break;
            case 'close-drawer':closeDrawer();break;
        }
    });
    $('donut').addEventListener('keydown',e=>{if(['Enter',' '].includes(e.key)&&e.target.matches('[data-chart="outcome"]')){e.preventDefault();e.target.dispatchEvent(new MouseEvent('click',{bubbles:true}));}});
    $('drawer-body').addEventListener('submit',e=>{
        const form=e.target.closest('[data-form]');if(!form)return;e.preventDefault();
        const error=form.querySelector('.form-error');error.textContent='';
        if(form.dataset.busy==='true')return;
        if(!online()){error.textContent='ارتباط نمونه قطع است. متن فرم حفظ شده؛ بعد از وصل مجدد تلاش کنید.';return;}
        form.dataset.busy='true';const buttons=[...form.querySelectorAll('button[type="submit"]')];buttons.forEach(b=>b.disabled=true);
        try{
            const v=Object.fromEntries(new FormData(form)),{form:type,id,op,requestKey}=form.dataset,version=Number(form.dataset.version);
            if(v.date!==undefined)v.day=M.parseDate(v.date);
            if(type==='review')M.reviewReport(store,actor,id,version,e.submitter?.value,v.reason);
            else if(type==='revise')M.reviseReport(store,actor,id,version,v);
            else if(type==='new-report')M.createReport(store,actor,{...v,requestKey});
            else if(type==='new-task'){const t=M.createTask(store,actor,{...v,requestKey});anchor=t.day;}
            else if(type==='task-action'){const t=M.updateTask(store,actor,id,version,op,v);if(op==='reschedule')anchor=t.day;}
            else throw Error('فرم معتبر نیست.');
            closeDrawer();refresh();render();notify(type==='review'?'تصمیم همین نسخه ثبت شد.':type==='revise'||type==='new-report'?'گزارش نمونه برای تأیید ارسال شد.':'تغییر پیگیری نمونه ثبت شد.');
        }catch(err){error.textContent=err.message;form.dataset.busy='false';buttons.forEach(b=>b.disabled=false);}
    });
    $('calendar-body').addEventListener('dragstart',e=>{
        const b=e.target.closest('.event[draggable="true"]');if(!b||manager())return;
        dragId=b.dataset.id;e.dataTransfer.setData('text/plain',dragId);e.dataTransfer.effectAllowed='move';
    });
    $('calendar-body').addEventListener('dragover',e=>{const target=e.target.closest('[data-drop-day]');if(dragId&&target&&!manager()){e.preventDefault();e.dataTransfer.dropEffect='move';target.classList.add('drop-target');}});
    $('calendar-body').addEventListener('dragleave',e=>{const target=e.target.closest('[data-drop-day]');if(target&&!target.contains(e.relatedTarget))target.classList.remove('drop-target');});
    const clearDrag=()=>{dragId=null;document.querySelectorAll('.drop-target').forEach(x=>x.classList.remove('drop-target'));};
    $('calendar-body').addEventListener('drop',e=>{
        const target=e.target.closest('[data-drop-day]');if(!dragId||!target||manager())return;e.preventDefault();
        const t=taskScope().find(t=>t.id===dragId);clearDrag();if(t)openTaskAction(t.id,'reschedule',Number(target.dataset.dropDay),target.dataset.dropTime||t.time);
    });
    $('calendar-body').addEventListener('dragend',clearDrag);
    window.addEventListener('online',refresh);window.addEventListener('offline',updateFreshness);
    document.addEventListener('visibilitychange',()=>{if(!document.hidden)refresh();});
    window.setInterval(refresh,45000);
    $('demo-date').textContent=`تاریخ مبنای نمونه: ${M.dateLabel(M.TODAY)} · ${M.fa(M.NOW_TIME)} تهران`;
    renderOutcomeGuide();
    updateRoleControls();render();refresh();
})();
