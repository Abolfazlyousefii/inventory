(() => {
'use strict';
const $ = id => document.getElementById(id);
const base = '/personnel/attendance-demo';
let stream = null, busy = false, generation = 0, rows = [], locationInfo = null, purpose = 'verify', nonce = null, enrolled = false;
const fmt = new Intl.DateTimeFormat('fa-IR', { dateStyle: 'short', timeStyle: 'medium', timeZone: 'Asia/Tehran' });
const say = s => $('feedback').textContent = s;
async function api(path, method = 'GET', body) {
 const r = await fetch(base + path, { method, credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content }, body: body ? JSON.stringify(body) : undefined });
 const d = await r.json().catch(() => ({}));
 if (!r.ok) throw Error(Object.values(d.errors || {}).flat()[0] || d.message || 'سرویس پاسخ نداد؛ ثبت انجام نشد.');
 return d;
}
function render() {
 $('entries').replaceChildren();
 if (!rows.length) $('entries').textContent = 'ترددی تأیید نشده است.';
 for (const row of [...rows].reverse()) { const el = document.createElement('div'); el.className = 'entry'; el.textContent = fmt.format(new Date(row.time)) + ' — ' + (row.direction === 'in' ? 'ورود آزمایشی' : 'خروج آزمایشی'); $('entries').append(el); }
 const last = rows.at(-1);
 $('status').textContent = last ? (last.direction === 'in' ? 'داخل مجموعه · آزمایشی' : 'خارج از مجموعه · آزمایشی') : 'تردد تأییدشده ندارید';
 $('start').textContent = last?.direction === 'in' ? 'شروع ثبت خروج' : 'شروع ثبت ورود';
}
async function load() {
 try { const state = await api('/state'); enrolled = state.enrolled; rows = state.entries; $('enroll').hidden = enrolled; $('forget').hidden = !enrolled;
 $('engine-status').textContent = !state.configured ? 'موتور روی این سرور تنظیم نشده؛ تأیید تردد ممکن نیست.' : (enrolled ? 'مرجع رمزگذاری‌شدهٔ شما ثبت است؛ آمادهٔ آزمون تطبیق.' : 'ابتدا مرجع چهرهٔ خودتان را برای آزمایش ثبت کنید.'); render(); }
 catch (e) { $('engine-status').textContent = e.message; }
}
function stop() { if (stream) stream.getTracks().forEach(t => t.stop()); stream = null; $('video').srcObject = null; $('placeholder').hidden = false; $('record').hidden = true; $('cancel').hidden = true; $('start').hidden = false; $('start').disabled = false; }
function cancel() { generation++; busy = false; nonce = null; stop(); locationInfo = null; $('step-location').classList.remove('done'); $('step-camera').classList.remove('done'); say('عملیات متوقف شد؛ ثبت ترددی انجام نشد.'); }
const locate = () => new Promise((resolve, reject) => { if (!navigator.geolocation) return reject(Error('موقعیت در دسترس نیست.')); navigator.geolocation.getCurrentPosition(resolve, () => reject(Error('موقعیت دریافت نشد؛ GPS و مجوز موقعیت را بررسی کنید.')), { enableHighAccuracy: true, timeout: 12000, maximumAge: 0 }); });
async function start(kind) {
 if (busy) return;
 if (kind === 'verify' && !enrolled) { say('ابتدا مرجع چهرهٔ خودتان را ثبت کنید.'); return; }
 busy = true; purpose = kind; const turn = ++generation; $('start').disabled = true; $('cancel').hidden = false; locationInfo = null;
 try {
  say('در حال دریافت موقعیت…'); const p = await locate(); if (turn !== generation) return;
  locationInfo = { latitude: p.coords.latitude, longitude: p.coords.longitude, accuracy: p.coords.accuracy, at: Date.now() }; $('step-location').classList.add('done');
  $('location-status').textContent = `موقعیت دریافت شد؛ دقت تقریبی ${Math.round(p.coords.accuracy)} متر. محدودهٔ مجاز هنوز تنظیم نشده است.`;
  const challenge = await api('/challenge?purpose=' + kind); if (turn !== generation) return; nonce = challenge.nonce;
  say('در حال روشن‌کردن دوربین…'); if (!navigator.mediaDevices?.getUserMedia) throw Error('دوربین در دسترس نیست؛ مجوز و HTTPS را بررسی کنید.');
  const incoming = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 } }, audio: false });
  if (turn !== generation) { incoming.getTracks().forEach(t => t.stop()); return; }
  stream = incoming; $('video').srcObject = stream; await $('video').play(); if (turn !== generation) return;
  $('placeholder').hidden = true; $('start').hidden = true; $('record').hidden = false; $('record').textContent = kind === 'enroll' ? 'گرفتن تصویر و ذخیرهٔ مرجع آزمایشی' : 'گرفتن تصویر و تأیید با DeepFace';
  $('step-camera').classList.add('done'); say('صورت داخل کادر و نور مناسب باشد؛ فقط یک نفر مقابل دوربین قرار بگیرد.');
  stream.getVideoTracks()[0].addEventListener('ended', () => { if (turn === generation) cancel(); });
 } catch (e) { if (turn !== generation) return; stop(); say(e.message || 'دوربین یا موقعیت در دسترس نیست؛ ثبت انجام نشد.'); }
 finally { if (turn === generation) { busy = false; $('start').disabled = false; } }
}
$('start').onclick = () => start('verify');
$('record').onclick = async () => {
 if (busy || !stream || !nonce) return;
 busy = true; const turn = generation; $('record').disabled = true;
 try {
  const v = $('video'); if (!locationInfo || Date.now() - locationInfo.at > 60000) throw Error('مهلت ثبت تمام شد؛ دوباره شروع کنید.');
  if (!v.videoWidth || !stream.getVideoTracks().some(t => t.readyState === 'live')) throw Error('تصویر دوربین آماده نیست.');
  const c = $('canvas'); const scale = Math.min(1, 640 / v.videoWidth); c.width = Math.round(v.videoWidth * scale); c.height = Math.round(v.videoHeight * scale); c.getContext('2d').drawImage(v, 0, 0, c.width, c.height); const image = c.toDataURL('image/jpeg', .85); c.width = c.height = 0;
  const payload = { nonce, image, consent: purpose === 'enroll', latitude: locationInfo.latitude, longitude: locationInfo.longitude, accuracy: locationInfo.accuracy }; nonce = null;
  say('در حال بررسی چهره و زنده‌بودن؛ لطفاً صبر کنید…');
  const d = await api('/' + purpose, 'POST', payload);
  if (turn !== generation) { await load(); return; }
  $('result').classList.remove('empty'); $('result').replaceChildren(); const title = document.createElement('strong');
  title.textContent = purpose === 'enroll' ? 'مرجع آزمایشی چهره ذخیره شد' : 'تطبیق چهره و زنده‌سنجی پاس شد';
  const note = document.createElement('p'); note.textContent = 'فقط برای آزمون ادمین؛ این نتیجه در کارکرد واقعی و حقوق اثری ندارد.'; $('result').append(title, note);
  $('step-verify').textContent = '۳. بررسی مدل انجام شد'; say(purpose === 'enroll' ? 'اکنون می‌توانید تطبیق چهرهٔ خودتان را آزمایش کنید.' : 'تردد آزمایشی با ساعت سرور ثبت شد.'); await load();
 } catch (e) { $('result').textContent = e.message; say('تأیید انجام نشد؛ تردد جدیدی ثبت نشد.'); }
 finally { stop(); if (turn === generation) busy = false; $('record').disabled = false; }
};
$('cancel').onclick = cancel;
$('enroll').onclick = () => { $('consent').checked = false; $('enroll-dialog').showModal(); };
$('enroll-cancel').onclick = () => $('enroll-dialog').close();
$('enroll-confirm').onclick = () => { if (!$('consent').checked) return; $('enroll-dialog').close(); start('enroll'); };
$('forget').onclick = async () => { if (busy || !confirm('مرجع چهره و ترددهای آزمایشی خودتان حذف شوند؟')) return; try { await api('/reference', 'DELETE'); cancel(); $('result').textContent = 'مرجع و ترددهای آزمایشی حذف شدند.'; await load(); } catch (e) { say(e.message); } };
$('reports').onclick = () => $('report-dialog').showModal(); $('close-reports').onclick = () => $('report-dialog').close();
$('report-dialog').addEventListener('click', e => { if (e.target === $('report-dialog')) { const r = e.target.getBoundingClientRect(); if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) e.target.close(); } });
$('reset').onclick = () => { cancel(); $('canvas').width = $('canvas').height = 0; $('result').textContent = 'تصویر صفحه پاک شد؛ برای حذف مرجع و سوابق، دکمهٔ حذف مرجع را بزنید.'; };
$('export').onclick = () => { if (!rows.length) return; const csv = '\uFEFFزمان تهران,نوع تردد,وضعیت\r\n' + rows.map(r => `"${fmt.format(new Date(r.time)).replaceAll('"', '""')}","${r.direction === 'in' ? 'ورود' : 'خروج'}","آزمایشی"`).join('\r\n'); const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' })); const a = document.createElement('a'); a.href = url; a.download = 'attendance-demo.csv'; a.click(); setTimeout(() => URL.revokeObjectURL(url), 1000); };
window.addEventListener('pagehide', cancel); document.addEventListener('visibilitychange', () => { if (document.hidden && !busy) cancel(); }); load();
})();
