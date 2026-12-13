/* Standalone sample-data model. No ERP calls, credentials, or persistent customer data. */
(function (root, factory) {
    'use strict';
    const api = factory(typeof module === 'object' && module.exports
        ? require('./finance-payment-date-utils.js') : root.FinanceDate);
    if (typeof module === 'object' && module.exports) module.exports = api;
    else root.SalesFollowupDemo = api;
})(typeof window !== 'undefined' ? window : globalThis, function (dates) {
    'use strict';
    const DAY_MS = 86400000;
    const TODAY = dates.toGregorianDay('1405/09/20');
    const NOW_TIME = '16:00';
    const outcomes = {
        negotiation: {label: 'مذاکره', color: '#4278df', description: 'گفت‌وگو با مشتری در جریان است و هنوز درخواست قیمت، توافق سفارش یا تصمیم نهایی ثبت نشده است.'},
        agreed: {label: 'توافق سفارش', color: '#239e88', description: 'مشتری دربارهٔ سفارش به توافق رسیده است؛ این نتیجه به‌تنهایی به معنای ثبت سفارش معتبر، فروش قطعی یا وصول وجه نیست.'},
        quote: {label: 'درخواست قیمت', color: '#e5aa43', description: 'مشتری قیمت یا پیش‌فاکتور خواسته است، اما هنوز دربارهٔ سفارش توافقی ثبت نشده است.'},
        declined: {label: 'عدم خرید', color: '#d46b8b', description: 'مشتری اعلام کرده است که در این مورد قصد خرید ندارد. پاسخ ندادن به معنی عدم خرید نیست.'},
        no_answer: {label: 'پاسخ نداد', color: '#9da9b8', description: 'برای ارتباط با مشتری اقدام شده، اما پاسخی دریافت نشده است. تصمیم خرید مشتری هنوز مشخص نیست.'},
        legacy: {label: 'فاقد نتیجه ساختاریافته', color: '#75808d', description: 'برای گزارش، نتیجهٔ دسته‌بندی‌شده ثبت نشده است؛ ممکن است شرح یا متن آزاد داشته باشد. نتیجه حدس زده نمی‌شود و خارج از مخرج نمودار حلقه‌ای است.'}
    };
    const documentStages = {
        no_document: {label: 'فاقد سند مرتبط', color: '#75808d', description: 'برای مشتریِ این ارتباط، پیش‌فاکتور یا فاکتور فعالی در دادهٔ نمونه وجود ندارد.'},
        preinvoice_draft: {label: 'پیش‌نویس پیش‌فاکتور', color: '#6f8be8', description: 'پیش‌فاکتور ایجاد شده اما هنوز وارد گردش تأیید انبار یا مالی نشده است.'},
        preinvoice_warehouse: {label: 'در انتظار انبار', color: '#4278df', description: 'پیش‌فاکتور در رزرو یا بررسی انبار است.'},
        preinvoice_finance: {label: 'در انتظار مالی', color: '#e5aa43', description: 'پیش‌فاکتور از انبار عبور کرده و در بررسی یا انتظار تأیید مالی است.'},
        converted_invoice: {label: 'تبدیل‌شده به فاکتور', color: '#239e88', description: 'پیش‌فاکتور به فاکتور تبدیل شده است؛ اما وضعیت پردازش و ارسال فاکتور جداگانه دنبال می‌شود.'},
        invoice_processing: {label: 'فاکتور در حال پردازش', color: '#8d64c5', description: 'فاکتور در مراحل دریافت انبار، جمع‌آوری، بررسی، بسته‌بندی یا آماده‌سازی ارسال است.'},
        shipped: {label: 'ارسال شده', color: '#167d69', description: 'فاکتور مرتبط ارسال شده است.'},
        cancelled: {label: 'لغوشده / منقضی', color: '#d46b8b', description: 'پیش‌فاکتور یا فاکتور لغو شده، منقضی شده یا به فروش برگشته است.'}
    };
    const preinvoiceStatusLabels = {
        draft: 'پیش‌نویس', reserved_waiting_warehouse: 'رزرو شده و در انتظار تایید انبار', warehouse_reviewing: 'در حال بررسی توسط انبار',
        warehouse_approved_waiting_finance: 'تایید انبار و در انتظار مالی', finance_reviewing: 'در حال بررسی توسط مالی', pending_finance: 'در انتظار تایید مالی',
        returned_to_sales: 'عودت به فروش', reservation_expired: 'رزرو منقضی شده', converted_to_invoice: 'تبدیل‌شده به فاکتور', cancelled_by_warehouse: 'لغوشده توسط انبار',
        cancelled_by_finance: 'لغوشده توسط مالی', returned_to_warehouse: 'عودت به انبار'
    };
    const invoiceStatusLabels = {
        pending_warehouse_approval: 'در انتظار تایید انبار', warehouse_received: 'دریافت‌شده توسط انبار', pending_collection: 'در صف جمع‌آوری', collecting: 'در حال جمع‌آوری',
        checking_discrepancy: 'در حال مغایرت و بررسی', final_check: 'در حال چک نهایی', packing: 'در حال بسته‌بندی', ready_to_ship: 'آماده ارسال', shipped: 'ارسال شده',
        not_shipped: 'ارسال‌نشده', pending_finance_reapproval: 'در انتظار تایید مجدد مالی', returned_to_sales_after_collection: 'عودت به فروش پس از جمع‌آوری'
    };
    const reviews = {pending: 'منتظر تأیید', clarification: 'نیازمند توضیح', approved: 'تأییدشده', legacy: 'بدون سابقه تأیید'};
    const kinds = {call: 'تماس', message: 'پیام', visit: 'مراجعه', note: 'یادداشت'};
    const priorities = {normal: 'عادی', high: 'زیاد', low: 'کم'};
    const statuses = {open: 'برنامه‌ریزی‌شده', overdue: 'عقب‌افتاده', done: 'انجام‌شده', cancelled: 'لغوشده'};
    const num = new Intl.NumberFormat('fa-IR');
    const dateFormat = new Intl.DateTimeFormat('fa-IR-u-ca-persian', {timeZone: 'UTC', year: 'numeric', month: '2-digit', day: '2-digit'});
    const numericDate = new Intl.DateTimeFormat('en-US-u-ca-persian', {timeZone: 'UTC', year: 'numeric', month: 'numeric', day: 'numeric', numberingSystem: 'latn'});
    const shortDate = new Intl.DateTimeFormat('fa-IR-u-ca-persian', {timeZone: 'UTC', month: 'short', day: 'numeric'});
    const longDate = new Intl.DateTimeFormat('fa-IR-u-ca-persian', {timeZone: 'UTC', weekday: 'long', month: 'long', day: 'numeric', year: 'numeric'});
    const monthFormat = new Intl.DateTimeFormat('fa-IR-u-ca-persian', {timeZone: 'UTC', month: 'long', year: 'numeric'});
    const weekday = new Intl.DateTimeFormat('fa-IR', {timeZone: 'UTC', weekday: 'long'});
    const toDate = day => new Date(day * DAY_MS);
    const dateLabel = day => dateFormat.format(toDate(day));
    const shortLabel = day => shortDate.format(toDate(day));
    const longLabel = day => longDate.format(toDate(day));
    const monthLabel = day => monthFormat.format(toDate(day));
    const weekdayLabel = day => weekday.format(toDate(day));
    const fa = s => String(s).replace(/\d/g, d => '۰۱۲۳۴۵۶۷۸۹'[d]);
    const parseDate = value => dates.toGregorianDay(value);
    const parts = day => Object.fromEntries(numericDate.formatToParts(toDate(day)).filter(p => ['year','month','day'].includes(p.type)).map(p => [p.type, Number(p.value)]));
    const weekStart = day => day - (toDate(day).getUTCDay() + 1) % 7;
    const daysBetween = (start, end) => Array.from({length: end - start + 1}, (_, i) => start + i);
    const monthInfo = day => {const p = parts(day); return dates.jalaliMonthInfo(p.year, p.month);};
    const fail = text => {throw new Error(text);};
    const inRange = (day, filter) => day >= (filter.start ?? -Infinity) && day <= (filter.end ?? Infinity);
    function range(mode, from, to) {
        if (mode === 'today') return {start: TODAY, end: TODAY};
        if (mode === 'week') return {start: weekStart(TODAY), end: weekStart(TODAY) + 6};
        if (mode === 'month') {const m = monthInfo(TODAY); return {start: m.firstDay, end: m.firstDay + m.days - 1};}
        if (mode !== 'custom') fail('بازه معتبر نیست.');
        const start = parseDate(from), end = parseDate(to);
        if (end < start || end - start >= 366) fail('بازهٔ نمونه باید از ابتدا تا انتها و حداکثر ۳۶۶ روز باشد.');
        return {start, end};
    }
    function calendarDays(anchor, view) {
        if (view === 'day') return [anchor];
        if (view === 'week') return daysBetween(weekStart(anchor), weekStart(anchor)+6);
        const m = monthInfo(anchor), start = m.firstDay - m.firstWeekday;
        return daysBetween(start, start + Math.ceil((m.firstWeekday+m.days)/7)*7-1);
    }
    function moveCalendar(anchor, view, step) {
        if (view !== 'month') return anchor + step * (view === 'week' ? 7 : 1);
        const m = monthInfo(anchor);
        return step > 0 ? m.firstDay + m.days : monthInfo(m.firstDay-1).firstDay;
    }
    const current = report => report.versions.at(-1);
    const waiting = report => ['pending','clarification'].includes(current(report).review.status);
    const taskStatus = task => task.status !== 'open' ? task.status : (task.day < TODAY || task.day === TODAY && task.time < NOW_TIME ? 'overdue' : 'open');
    const orderValid = (s, r) => s.orders.some(o => o.id === r.orderId && o.customerId === r.customerId && o.valid);
    const reportStamp = v => v.recordedDay * 1440 + Number(v.recordedTime.slice(0,2))*60 + Number(v.recordedTime.slice(3));
    const sampleStamp = () => ({day:TODAY,time:NOW_TIME});
    const customer = (s,id) => s.customers.find(c => c.id === id);
    const person = (s,id) => s.people.find(p => p.id === id);
    const isManager = (s,id) => person(s,id)?.role === 'manager';
    function team(s, actor) {
        if (!isManager(s,actor)) return s.people.filter(p=>p.id === actor && p.role === 'seller');
        return s.people.filter(p => {
            if (p.role !== 'seller') return false;
            const seen = new Set([p.id]);
            let id = p.managerId;
            while (id && !seen.has(id)) {
                if (id === actor) return true;
                seen.add(id); id = person(s,id)?.managerId;
            }
            return false;
        });
    }
    function scope(s,actor,seller) {
        const ids = team(s,actor).map(p=>p.id);
        if (!ids.length || seller && seller !== 'all' && !ids.includes(seller)) fail('فروشنده خارج از دامنهٔ مجاز نمونه است.');
        return seller && seller !== 'all' ? [seller] : ids;
    }
    function reportList(s,actor,filter={}) {
        const ids=scope(s,actor,filter.seller);
        return s.reports.filter(r=>ids.includes(r.authorId) && inRange(current(r)[filter.dateField === 'recordedDay' ? 'recordedDay' : 'activityDay'],filter));
    }
    function taskList(s,actor,filter={}) {
        const ids=scope(s,actor,filter.seller);
        return s.tasks.filter(t=>ids.includes(t.assignedTo) && inRange(t.day,filter) && (isManager(s,actor) || customer(s,t.customerId)?.ownerId === actor));
    }
    function ownCustomers(s,actor) {return isManager(s,actor)?[]:s.customers.filter(c=>c.ownerId===actor);}
    function unique(rows) {return new Set(rows.map(r=>r.customerId)).size;}
    function countOutcomes(rows) {
        const counts = Object.fromEntries(Object.keys(outcomes).map(k=>[k,0]));
        rows.forEach(r=>counts[current(r).outcome || 'legacy']++);
        return counts;
    }
    function countReviews(rows) {
        const counts = Object.fromEntries(Object.keys(reviews).map(k=>[k,0]));
        rows.forEach(r=>counts[current(r).review.status]++);
        return counts;
    }
    function preinvoiceStage(status) {
        if (status === 'draft') return 'preinvoice_draft';
        if (['reserved_waiting_warehouse','warehouse_reviewing','returned_to_warehouse'].includes(status)) return 'preinvoice_warehouse';
        if (['warehouse_approved_waiting_finance','finance_reviewing','pending_finance'].includes(status)) return 'preinvoice_finance';
        if (status === 'converted_to_invoice') return 'converted_invoice';
        if (['returned_to_sales','reservation_expired','cancelled_by_warehouse','cancelled_by_finance'].includes(status)) return 'cancelled';
        return 'no_document';
    }
    function invoiceStage(status) {
        if (status === 'shipped') return 'shipped';
        if (['pending_warehouse_approval','warehouse_received','pending_collection','collecting','checking_discrepancy','final_check','packing','ready_to_ship','not_shipped','pending_finance_reapproval'].includes(status)) return 'invoice_processing';
        if (['returned_to_sales_after_collection'].includes(status)) return 'cancelled';
        return 'no_document';
    }
    function salesDocument(s, customerId) {
        const doc = (s.salesDocuments || []).find(d => d.customerId === customerId);
        if (!doc) return {key:'no_document', kind:null, status:null, statusLabel:null, stageLabel:documentStages.no_document.label};
        const key = doc.kind === 'preinvoice' ? preinvoiceStage(doc.status) : invoiceStage(doc.status);
        const statusLabel = doc.kind === 'preinvoice' ? (preinvoiceStatusLabels[doc.status] || doc.status) : (invoiceStatusLabels[doc.status] || doc.status);
        return {...doc, key, statusLabel, stageLabel: documentStages[key]?.label || key};
    }
    function countDocumentStages(rows) {
        const counts = Object.fromEntries(Object.keys(documentStages).map(k=>[k,0]));
        rows.forEach(r=>counts[r._documentStage || 'no_document']++);
        return counts;
    }
    // A slice always starts from the already authorized, date-filtered reports.
    // Counts, unique customer groups and detail records share this selection.
    function reportSlice(reports,{day,outcome,seller,docStage}={}) {
        const rows=reports.filter(r=>{
            const v=current(r);
            return (day===undefined||v.activityDay===day) && (outcome===undefined||(v.outcome||'legacy')===outcome) && (seller===undefined||r.authorId===seller) && (docStage===undefined||(r._documentStage||'no_document')===docStage);
        });
        const groups=new Map();
        for(const row of rows){
            if(!groups.has(row.customerId))groups.set(row.customerId,[]);
            groups.get(row.customerId).push(row);
        }
        return {rows,total:rows.length,customers:groups.size,outcomes:countOutcomes(rows),documentStages:countDocumentStages(rows),reviews:countReviews(rows),customerGroups:Array.from(groups,([customerId,rows])=>({customerId,rows}))};
    }
    function dashboard(s,actor,filter) {
        const reports = reportList(s,actor,filter);
        reports.forEach(r=>{ const doc=salesDocument(s,r.customerId); r._document=doc; r._documentStage=doc.key; });
        const registered = reportList(s,actor,{...filter,dateField:'recordedDay'});
        const tasks = taskList(s,actor,filter);
        const pending = registered.filter(waiting);
        const overdue = tasks.filter(t=>taskStatus(t)==='overdue');
        const oldOverdue=taskList(s,actor,{seller:filter.seller,end:filter.start-1}).filter(t=>taskStatus(t)==='overdue');
        const activity=reportSlice(reports),counts=activity.outcomes,documentCounts=activity.documentStages;
        const days = daysBetween(filter.start,filter.end).map(day=>{
            const {total,customers,outcomes,documentStages,reviews}=reportSlice(reports,{day});
            return {day,total,customers,outcomes,documentStages,reviews};
        });
        const members=team(s,actor).filter(p=>filter.seller==='all'||!filter.seller||p.id===filter.seller).map(p=>({
            ...p, customers:reportSlice(reports,{seller:p.id}).customers, pending:pending.filter(r=>r.authorId===p.id).length,
            overdue:overdue.filter(t=>t.assignedTo===p.id).length
        }));
        return {reports,registered,tasks,pendingRows:pending,overdueRows:overdue,oldOverdue,
            customers:activity.customers,pending:pending.length,overdue:overdue.length,orders:unique(reports.filter(r=>orderValid(s,r))),
            structured:reports.length-counts.legacy,legacy:counts.legacy,outcomes:counts,documentStages:documentCounts,days,team:members,reviewCounts:activity.reviews};
    }
    function required(value,max=1500) {
        const v=String(value??'').trim();if(!v||v.length>max)fail('متن الزامی است و باید در محدودهٔ مجاز باشد.');return v;
    }
    function choice(value, options) {if(!Object.hasOwn(options,value))fail('انتخاب معتبر نیست.');return value;}
    function structured(data) {
        const outcome=choice(data.outcome,outcomes);if(outcome==='legacy')fail('نتیجهٔ ساختاریافته را انتخاب کنید.');
        return {body:required(data.body,3000),outcome,nextAction:required(data.nextAction)};
    }
    function dateTime(data) {
        if(!Number.isInteger(data.day)||parts(data.day).year<1200||parts(data.day).year>1499||!/^([01]\d|2[0-3]):[0-5]\d$/.test(data.time))fail('تاریخ و ساعت معتبر وارد کنید.');
        return {day:data.day,time:data.time};
    }
    function requireReport(s,actor,id,version) {
        const r=reportList(s,actor).find(r=>r.id===id);
        if(!r)fail('گزارش در دامنهٔ مجاز نمونه نیست.');
        if(current(r).version!==version)fail('نسخه تغییر کرده است؛ جزئیات را دوباره باز کنید.');
        return r;
    }
    function reviewReport(s,actor,id,version,decision,reason='') {
        if(!isManager(s,actor))fail('فقط مدیر نمونه مجاز به بررسی است.');
        const r=requireReport(s,actor,id,version),v=current(r);
        if(v.review.status!=='pending'||!['approved','clarification'].includes(decision))fail('این نسخه منتظر تصمیم نیست.');
        v.review={status:decision,actorId:actor,reason:decision==='clarification'?required(reason):'',at:sampleStamp()};
        return r;
    }
    function reviseReport(s,actor,id,version,data) {
        const r=requireReport(s,actor,id,version);
        if(isManager(s,actor)||r.authorId!==actor||customer(s,r.customerId)?.ownerId!==actor)fail('اصلاح تنها برای گزارش مشتری مجاز خود فروشنده است.');
        const v=current(r);
        r.versions.push({...v,...structured(data),version:v.version+1,recordedDay:TODAY,recordedTime:NOW_TIME,review:{status:'pending'}});
        return r;
    }
    function newReport(s,actor,data,taskId=null) {
        if(!ownCustomers(s,actor).some(c=>c.id===data.customerId))fail('مشتری در دامنهٔ مجاز فروشنده نیست.');
        const stamp=dateTime(data);
        if(stamp.day>TODAY || stamp.day===TODAY && stamp.time>NOW_TIME)fail('زمان واقعی ارتباط نمی‌تواند پس از زمان مبنای نمونه باشد.');
        const payload={customerId:data.customerId,authorId:actor,kind:choice(data.kind,kinds),...structured(data),activityDay:stamp.day,activityTime:stamp.time,taskId};
        const signature=JSON.stringify(payload);
        if(data.requestKey){
            const previous=s.reports.find(r=>r.requestKey===data.requestKey);
            if(previous){if(previous.creationPayload!==signature)fail('درخواست تکراری با اطلاعات متفاوت.');return previous;}
        }
        const {customerId,authorId,kind,taskId:linkedTask,...fields}=payload;
        const r={id:'r'+s.nextReport++,customerId,authorId,kind,taskId:linkedTask,orderId:null,requestKey:data.requestKey||null,creationPayload:signature,versions:[{...fields,version:1,recordedDay:TODAY,recordedTime:NOW_TIME,review:{status:'pending'}}]};
        s.reports.push(r);return r;
    }
    function createReport(s,actor,data) {return newReport(s,actor,data);}
    function createTask(s,actor,data) {
        if(!ownCustomers(s,actor).some(c=>c.id===data.customerId))fail('مشتری در دامنهٔ مجاز فروشنده نیست.');
        const payload={customerId:data.customerId,assignedTo:actor,title:required(data.title,200),kind:choice(data.kind,kinds),priority:choice(data.priority,priorities),...dateTime(data)};
        if(data.requestKey){
            const existing=s.tasks.find(t=>t.requestKey===data.requestKey);
            if(existing){if(existing.creationPayload!==JSON.stringify(payload))fail('درخواست تکراری با اطلاعات متفاوت.');return existing;}
        }
        const t={...payload,id:'t'+s.nextTask++,status:'open',version:1,history:[],requestKey:data.requestKey||null,creationPayload:JSON.stringify(payload)};
        s.tasks.push(t);return t;
    }
    function updateTask(s,actor,id,version,action,data) {
        if(isManager(s,actor))fail('مدیر نمونه اجازه تغییر موعد یا انجام کار دیگران را ندارد.');
        const t=taskList(s,actor).find(t=>t.id===id);
        if(!t||t.version!==version||t.status!=='open')fail('پیگیری مجاز نیست یا نسخه تغییر کرده است.');
        const event={action,actorId:actor,at:sampleStamp(),oldDay:t.day,oldTime:t.time};
        if(action==='reschedule'){
            const next=dateTime(data);event.reason=required(data.reason);event.newDay=next.day;event.newTime=next.time;Object.assign(t,next);
        }else if(action==='cancel'){
            event.reason=required(data.reason);t.status='cancelled';t.closedAt=sampleStamp();t.result=event.reason;
        }else if(action==='complete'){
            const r=newReport(s,actor,{...data,customerId:t.customerId,kind:t.kind,day:data.day??TODAY,time:data.time??NOW_TIME},t.id);
            t.status='done';t.closedAt=sampleStamp();t.reportId=r.id;t.result=current(r).body;
        }else fail('اقدام معتبر نیست.');
        t.history.push(event);t.version++;return t;
    }
    function seed() {
        const people=[{id:'manager',name:'مدیر فروش',role:'manager'}, {id:'outside-manager',name:'مدیر نمونه دیگر',role:'manager'},
            ...['اول','دوم','سوم','چهارم'].map((name,i)=>({id:'s'+(i+1),name:'فروشنده '+name,role:'seller',managerId:'manager'})),{id:'outside',name:'فروشنده خارج از تیم',role:'seller',managerId:'outside-manager'}];
        const sizes=[18,14,10,6], totals=[30,23,17,10], pending=[4,3,3,2];
        const letters=['الف','ب','ج','د','ه','و','ز','ح','ط','ی','ک','ل','م','ن','س','ع','ف','ص'];
        const customers=sizes.flatMap((size,i)=>Array.from({length:size},(_,j)=>({id:`s${i+1}-c${j+1}`,name:`مشتری نمونه ${letters[j]} · ${fa(i+1)}`,ownerId:'s'+(i+1)})));
        customers.push({id:'outside-c1',name:'مشتری خارج از تیم نمونه',ownerId:'outside'});
        const orders=customers.filter(c=>['s1-c1','s1-c2','s1-c3','s1-c4','s2-c1','s2-c2','s2-c3','s3-c1','s4-c1'].includes(c.id)).map((c,i)=>({id:'O'+(i+1),customerId:c.id,valid:true}));
        const salesDocuments=[{id:'PI1',customerId:'s1-c1',kind:'preinvoice',status:'draft'},{id:'PI2',customerId:'s1-c2',kind:'preinvoice',status:'reserved_waiting_warehouse'},{id:'PI3',customerId:'s1-c3',kind:'preinvoice',status:'warehouse_reviewing'},{id:'PI4',customerId:'s1-c4',kind:'preinvoice',status:'pending_finance'},{id:'PI5',customerId:'s2-c1',kind:'preinvoice',status:'warehouse_approved_waiting_finance'},{id:'PI6',customerId:'s2-c2',kind:'preinvoice',status:'converted_to_invoice'},{id:'I1',customerId:'s2-c3',kind:'invoice',status:'pending_warehouse_approval'},{id:'I2',customerId:'s3-c1',kind:'invoice',status:'collecting'},{id:'I3',customerId:'s3-c2',kind:'invoice',status:'packing'},{id:'I4',customerId:'s3-c3',kind:'invoice',status:'ready_to_ship'},{id:'I5',customerId:'s4-c1',kind:'invoice',status:'shipped'},{id:'PI7',customerId:'s4-c2',kind:'preinvoice',status:'reservation_expired'},{id:'PI8',customerId:'s1-c5',kind:'preinvoice',status:'cancelled_by_finance'},{id:'I6',customerId:'s2-c4',kind:'invoice',status:'returned_to_sales_after_collection'}];
        const distribution=Object.entries({negotiation:30,agreed:20,quote:16,declined:8,no_answer:6}).flatMap(([k,n])=>Array(n).fill(k));
        const daySeries=[5,10,9,14,24,11,7].flatMap((n,i)=>Array(n).fill(TODAY-6+i));
        const titles=['پیگیری تأمین کالا','توضیح شرایط پرداخت','تماس مجدد با مشتری','بررسی درخواست قیمت','هماهنگی سفارش'];
        const reports=[];let serial=1;
        // Round-robin allocation keeps all summaries derived from the same individual records.
        for(let j=0;j<Math.max(...totals);j++)for(let i=0;i<totals.length;i++){
            if(j>=totals[i])continue;
            const authorId='s'+(i+1),customerId=authorId+'-c'+(j%sizes[i]+1),index=serial-1,day=daySeries[index];
            const result=distribution[(index*17)%80],status=j<pending[i]?(i===0&&j===1?'clarification':'pending'):'approved';
            const recordedDay=day<TODAY && index%11===0?day+1:day;
            const review=status==='pending'?{status}:{status,actorId:'manager',reason:status==='clarification'?'شرایط پرداخت را روشن کنید.':'',at:{day:recordedDay,time:'15:30'}};
            reports.push({id:'r'+serial++,authorId,customerId,kind:Object.keys(kinds)[index%4],orderId:orders.find(o=>o.customerId===customerId)?.id||null,versions:[{version:1,body:titles[index%5]+'؛ '+outcomes[result].label+' در ارتباط نمونه.',outcome:result,nextAction:result==='declined'?'نیازی به پیگیری نیست':'هماهنگی مرحله بعد با مشتری',activityDay:day,activityTime:'10:00',recordedDay,recordedTime:'11:00',review}]});
        }
        for(let i=0;i<3;i++)reports.push({id:'r'+serial++,authorId:'s'+(i+1),customerId:'s'+(i+1)+'-c1',kind:'note',orderId:null,versions:[{version:1,body:'یادداشت قدیمی نمونه، بدون نتیجه یا تأیید ساختاریافته.',outcome:null,nextAction:null,activityDay:TODAY-5+i,activityTime:'12:00',recordedDay:TODAY-5+i,recordedTime:'12:00',review:{status:'legacy'}}]});
        // A separate branch is intentionally seeded for scope regression tests, not displayed.
        reports.push({id:'r'+serial++,authorId:'outside',customerId:'outside-c1',kind:'call',orderId:null,versions:[{version:1,body:'نمونه خارج از تیم',outcome:'negotiation',nextAction:'تماس',activityDay:TODAY,activityTime:'10:00',recordedDay:TODAY,recordedTime:'11:00',review:{status:'pending'}}]});
        const tasks=[];let taskSerial=1;
        const add=(i,j,day,time,status='open')=>{
            const assignedTo='s'+(i+1),customerId=assignedTo+'-c'+(j%sizes[i]+1),linked=reports.find(r=>r.customerId===customerId);
            tasks.push({id:'t'+taskSerial++,assignedTo,customerId,day,time,title:titles[j%5],kind:Object.keys(kinds)[j%3],priority:j%3===0?'high':'normal',status,version:1,history:[],sourceReportId:linked?.id||null,...(status==='done'?{reportId:linked?.id,result:'پیگیری نمونه انجام شد.'}:status==='cancelled'?{result:'لغو به درخواست مشتری نمونه'}:{})});
        };
        [2,2,2,1].forEach((n,i)=>{for(let j=0;j<n;j++)add(i,j,TODAY-j-1,'09:30');});
        for(let i=0;i<4;i++){add(i,3,TODAY-8-i,'10:00');add(i,4,TODAY,'17:30');add(i,5,TODAY+1,'10:30');add(i,6,TODAY+2,'14:00');add(i,7,TODAY-2,'11:00','done');add(i,8,TODAY-3,'12:00','cancelled');}
        tasks.push({id:'t'+taskSerial++,assignedTo:'outside',customerId:'outside-c1',title:'پیگیری خارج از تیم',kind:'call',day:TODAY,time:'09:00',priority:'high',status:'open',version:1,history:[]});
        return {people,customers,orders,salesDocuments,reports,tasks,nextReport:serial,nextTask:taskSerial};
    }
    return {TODAY,NOW_TIME,outcomes,documentStages,preinvoiceStatusLabels,invoiceStatusLabels,reviews,kinds,priorities,statuses,num,fa,dateLabel,shortLabel,longLabel,monthLabel,weekdayLabel,parseDate,parts,range,calendarDays,moveCalendar,monthInfo,current,waiting,taskStatus,orderValid,reportStamp,salesDocument,customer,person,isManager,team,ownCustomers,reportList,taskList,reportSlice,dashboard,createTask,createReport,updateTask,reviewReport,reviseReport,seed};
});
