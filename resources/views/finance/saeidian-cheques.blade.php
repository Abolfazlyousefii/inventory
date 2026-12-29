@extends('layouts.app')
@section('title', 'تقویم مالی آریا')
@section('content')
@php
$fa=fn($v)=>strtr((string)$v,array_combine(str_split('0123456789'),preg_split('//u','۰۱۲۳۴۵۶۷۸۹',-1,PREG_SPLIT_NO_EMPTY)));
$money=fn($v)=>$fa(number_format($v)).' ریال';
$chequeDate=function($value)use($fa){ if(!$value)return '—'; try { if($value->year<1700)return $fa($value->format('Y/m/d')); return $fa(\Morilog\Jalali\Jalalian::fromDateTime($value)->format('Y/m/d')); }catch(\Throwable $e){return 'تاریخ نیازمند بررسی';} };
$previous=$start->subMonths(1)->format('Y/m');$next=$end->format('Y/m');
$days=$start->getMonthDays();$offset=($start->toCarbon()->dayOfWeek+1)%7;
@endphp
<style>
.scq{max-width:1400px;margin:auto;color:var(--bs-body-color,#17384d)}.scq-head,.scq-nav{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}.scq-cards{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin:20px 0}.scq-card,.scq-panel{background:var(--bs-body-bg,#fff);border:1px solid #d6e1e8;border-radius:14px;padding:18px}.scq-card strong{display:block;font-size:23px;margin-top:12px}.scq-grid{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));margin-top:16px;border-top:1px solid #d6e1e8;border-right:1px solid #d6e1e8}.scq-day,.scq-week{border-left:1px solid #d6e1e8;border-bottom:1px solid #d6e1e8;padding:8px;min-width:0}.scq-day{height:68px;min-height:68px;vertical-align:top;cursor:pointer;background:transparent;color:inherit;text-align:right}.scq-day:hover,.scq-day.selected{background:#e9f3fb;outline:2px solid #2684c8;outline-offset:-2px}.scq-week{text-align:center;background:#eef2f6;color:#17384d}.scq-pill{display:block;font-size:11px;padding:1px 4px;border-radius:4px;margin:2px 0;line-height:1.4}.scq-in{background:#e2f3ea;color:#13633f}.scq-out{background:#fce8ec;color:#9e2743}.scq-layout{display:grid;grid-template-columns:1fr;gap:18px}.scq-detail{margin-top:12px}.scq-head{margin-bottom:12px}.scq-actions{display:flex;gap:8px;flex-wrap:wrap}.scq-choice{border:1px solid #d6e1e8;border-radius:8px;padding:9px;cursor:pointer}.scq-choice strong{float:left;font-size:13px}.scq-choice:has(input:checked){border-color:#26845d;background:#e2f3ea;color:#17384d}.scq dialog{max-height:90vh;overflow:auto}.scq [hidden]{display:none!important}.scq-detail td,.scq-detail th{padding:12px;border-bottom:1px solid #d6e1e8}.scq dialog{width:min(620px,95vw);border:1px solid #d6e1e8;border-radius:15px;padding:24px;background:var(--bs-body-bg,#fff);color:inherit}.scq dialog::backdrop{background:#10233488}.scq label{display:block;margin:12px 0}.scq input,.scq textarea{width:100%;padding:10px;border:1px solid #bacbd6;border-radius:7px;background:var(--bs-body-bg,#fff);color:inherit}.scq .scq-radio{width:auto}.scq-note{color:#607586;font-size:13px;line-height:1.9}@media(max-width:900px){.scq-layout{grid-template-columns:1fr}.scq-cards{grid-template-columns:1fr}.scq-day{height:64px;min-height:64px;padding:4px}.scq-pill{font-size:10px}}

/* Compact calendar and one scrolling surface per dialog. */
.scq-layout {max-width:960px;margin:18px auto 0}
.scq-layout > .scq-panel {padding:18px 22px}
.scq-grid {gap:6px;border:0;margin-top:14px}
.scq-week {border:0;border-radius:18px;background:#20546a;color:#fff;padding:7px 2px;font-size:12px}
.scq-day {height:62px;min-height:62px;border:1px solid #dce5e9;border-radius:8px;padding:6px 8px;display:flex;flex-direction:column;align-items:stretch;justify-content:flex-start;font-weight:600;line-height:1.3;background:var(--bs-body-bg,#fff)}
.scq-day[aria-hidden="true"] {border:0;background:transparent;pointer-events:none}
.scq-day.selected {outline:2px solid #29738e;background:#e7f2f6;color:#17384d}
.scq-day:hover:not([aria-hidden]) {border-color:#29738e}
.scq-pill {font-size:10px;line-height:1.3;margin:1px 0;font-weight:400}
.scq .scq-note {line-height:1.7}
.scq dialog {padding:0;max-height:88dvh;overflow:hidden;width:min(640px,calc(100vw - 28px));border-radius:14px;box-shadow:0 20px 70px #10233426}
.scq-modal-head {padding:16px 20px;border-bottom:1px solid #dce5e9;display:flex;justify-content:space-between;align-items:center;gap:12px}
.scq-modal-head h5 {margin:0;font-size:17px;font-weight:700}
.scq-modal-body {padding:16px 20px;overflow:auto;max-height:calc(88dvh - 150px);overscroll-behavior:contain;scrollbar-gutter:stable}
.scq-modal-foot {padding:12px 20px;border-top:1px solid #dce5e9;display:flex;align-items:center;justify-content:space-between;gap:12px;background:var(--bs-body-bg,#fff)}
.scq-modal-foot .scq-note {margin:0}
.scq-search {display:flex;gap:8px;align-items:end;margin-bottom:12px;position:sticky;top:-16px;background:var(--bs-body-bg,#fff);padding:8px 0;z-index:1}
.scq-search label {flex:1;margin:0}
.scq-search input {height:42px}
.scq-choice {margin:8px 0!important;padding:11px 12px;display:grid!important;grid-template-columns:20px 1fr;gap:4px 10px;align-items:center}
.scq-choice input {grid-row:1/3;margin:0}
.scq-choice-top {display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;font-size:13px}
.scq-choice strong {float:none;white-space:nowrap}
.scq-choice small {grid-column:2;color:#607586;font-size:11px}
.scq-selected {border:1px solid #a3cab7;border-radius:9px;background:#eef8f2;padding:13px;color:#17384d;margin-bottom:14px}
.scq-modal-body textarea {min-height:64px;max-height:110px}
.scq-step-note {font-size:12px;color:#607586;margin:0 0 6px}
html:has(dialog[open]) {overflow:hidden}
@media(max-width:600px){.scq-layout > .scq-panel{padding:12px}.scq-grid{gap:4px}.scq-day{height:62px;min-height:62px;padding:5px 4px}.scq-week{font-size:10px}.scq-modal-head,.scq-modal-body,.scq-modal-foot{padding:12px}.scq-modal-foot .scq-note{font-size:11px}.scq-choice-top{gap:4px}.scq-pill{font-size:9px}}


.scq {--scq-ink:#17384d;--scq-accent:#20546a}
.scq-form-grid {display:grid;grid-template-columns:1fr 1fr;gap:12px 16px}
.scq-form-grid label {margin:0;font-size:13px;font-weight:600}
.scq-full {grid-column:1/-1}
.scq-form-grid input,.scq-form-grid textarea {margin-top:6px;font-weight:400}
.scq input:focus-visible,.scq textarea:focus-visible,.scq button:focus-visible,.scq a:focus-visible{outline:2px solid #29738e;outline-offset:3px}
.scq-feedback {min-height:0;font-size:12px;color:#607586}
.scq-feedback:not(:empty){padding:6px 0}
.scq-layout[aria-busy="true"] {opacity:.5;pointer-events:none;transition:opacity 120ms}
.scq h3{font-size:21px;font-weight:700}
.scq-nav h5{font-size:18px;font-weight:700;margin:0}
.scq-modal-head .scq-step-note{margin-bottom:5px}
.scq-modal-body .scq-note {margin-top:14px}
.scq-choice:hover{border-color:#70a394}
@keyframes scq-reveal{from{opacity:.2;transform:translateY(4px)}to{opacity:1;transform:none}}
.scq-layout,.scq dialog[open]{animation:scq-reveal 180ms ease-out}
@media(prefers-reduced-motion:reduce){.scq-layout,.scq dialog[open]{animation:none}.scq-layout[aria-busy="true"]{transition:none}}
@media(max-width:480px){.scq-form-grid{grid-template-columns:1fr}.scq-full{grid-column:auto}}


.scq [data-cheque-date]{cursor:pointer;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='18' height='18' fill='none' stroke='%2320546a' stroke-width='1.6'%3E%3Crect x='2' y='4' width='14' height='12' rx='2'/%3E%3Cpath d='M2 8h14M6 2v4M12 2v4'/%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 12px center;padding-right:40px}
.scq #chequeDateDialog{width:min(360px,94vw);padding-bottom:16px;overflow:visible}
.scq #chequeDatePicker{width:calc(100% - 32px);margin:12px 16px;border-color:#dce5e9;text-align:center}
.scq #chequeDateDialog jdp-container{position:relative!important;transform:none!important;top:auto!important;left:auto!important;right:auto!important;margin:0 auto!important;box-shadow:none!important;width:calc(100% - 24px)!important;max-width:100%}
.scq #chequeDateDialog jdp-overlay{display:none!important}
.scq-day:focus-visible{outline:2px solid #29738e;outline-offset:2px}


/* Management overview: scoped to this report. */
.scq{--scq-line:var(--bs-border-color,#dce5ed);--scq-surface:var(--bs-body-bg,#fff);--scq-soft:var(--bs-tertiary-bg,#f3f6fa);--scq-text:var(--bs-body-color,#18384d)}
.scq-layout{max-width:none;grid-template-columns:250px minmax(0,1fr);align-items:start;margin-top:16px;gap:18px}
.scq-panel{border-color:var(--scq-line);background:var(--scq-surface)}
.scq-summary{padding:18px!important}.scq-summary h5{font-size:16px;margin:0}.scq-summary .scq-head{gap:5px}
.scq-stat{padding:14px 0;border-bottom:1px solid var(--scq-line)}.scq-stat span,.scq-stat small,.scq-shortfall small{display:block;font-size:12px}.scq-stat strong,.scq-shortfall strong{display:block;font-size:21px;margin-top:7px;font-variant-numeric:tabular-nums}.scq-stat small{margin-top:5px;color:var(--bs-secondary-color,#62788a)}
.scq-shortfall{margin-top:14px;background:var(--bs-danger-bg-subtle,#fff0f1);color:var(--bs-danger-text-emphasis,#98283b);padding:13px;border-radius:9px;font-size:12px}
.scq-grid{gap:0;border-top:1px solid var(--scq-line);border-right:1px solid var(--scq-line);overflow:hidden;border-radius:8px}.scq-week{border-radius:0;padding:10px 2px;background:var(--scq-soft);color:var(--scq-text);border-bottom:1px solid var(--scq-line)}
.scq-day{height:auto;min-height:112px;border:0;border-bottom:1px solid var(--scq-line);border-left:1px solid var(--scq-line);border-radius:0;padding:7px 5px;gap:3px;color:var(--scq-text);background:var(--scq-surface)}.scq-day[aria-hidden=true]{background:var(--scq-soft)}.scq-day-number{font-size:14px;padding:2px 3px;font-weight:700}.scq-pill{font-size:11px;display:flex;justify-content:space-between;gap:4px;padding:4px 5px;border-radius:5px;white-space:normal}.scq-in{background:var(--bs-success-bg-subtle,#e8f5ed);color:var(--bs-success-text-emphasis,#12674f)}.scq-out{background:var(--bs-danger-bg-subtle,#fff0f1);color:var(--bs-danger-text-emphasis,#a03049)}.scq-promise{background:#f0e9fa;color:#69429f}.scq-bounced{background:var(--bs-secondary-bg,#edf0f3);color:var(--bs-secondary-color,#647584)}.scq-coverage{font-size:11px;padding:3px;border-radius:4px;text-align:center}.scq-unfunded{color:var(--bs-danger-text-emphasis,#98283b)}.scq-funded{color:var(--bs-success-text-emphasis,#12674f)}
.scq-entry{padding:15px 0;border-bottom:1px solid var(--scq-line)}.scq-entry .scq-head{margin-bottom:5px;font-size:14px}.scq-entry-meta{display:flex;flex-wrap:wrap;gap:6px 14px;align-items:center;font-size:12px}.scq-entry-meta .scq-pill{display:inline-flex}.scq-status-form{padding:8px 0}.scq-form-grid select{width:100%;padding:10px;margin-top:6px;background:var(--scq-surface);color:inherit;border:1px solid var(--scq-line);border-radius:7px}.scq #dayDetails{width:min(720px,95vw)}
[data-bs-theme="dark"] .scq-promise{background:#382e50;color:#d3b9ff}
@media(max-width:1100px){.scq-layout{grid-template-columns:215px minmax(0,1fr)}.scq-stat strong,.scq-shortfall strong{font-size:18px}.scq-layout>.scq-panel{padding:14px}}
@media(max-width:800px){.scq-layout{grid-template-columns:1fr}.scq-summary{display:grid;grid-template-columns:1fr 1fr;gap:0 15px}.scq-summary>.scq-head,.scq-summary>.scq-shortfall,.scq-summary>.scq-note{grid-column:1/-1}.scq-day{min-height:105px}.scq-calendar-panel{padding:10px!important}}
@media(max-width:450px){.scq-day{padding:4px 2px}.scq-pill{font-size:11px;display:block;text-align:center;padding:3px 1px}.scq-pill b{display:block}.scq-note{font-size:12px}}


/* Compact pastel presentation; financial calculations are unchanged. */
.scq-layout{grid-template-columns:265px minmax(0,1fr);gap:16px;margin-top:12px}
.scq-layout>.scq-panel{padding:16px;border-radius:18px;box-shadow:0 4px 20px #23465e05}
.scq>.scq-head{margin-bottom:8px}.scq>.scq-head h3{font-size:23px;margin-bottom:4px}.scq>.scq-head p{margin-bottom:0}
.scq .scq-actions .btn{border-radius:11px;font-size:13px;padding:9px 13px;transition:transform .18s ease,box-shadow .18s ease}
.scq .scq-actions .btn:hover{transform:translateY(-2px);box-shadow:0 5px 12px #23465e12}
.scq-summary{padding:16px!important}.scq-summary>.scq-head{margin-bottom:10px}
.scq-stat{padding:11px 13px;margin:8px 0;border:0;border-radius:12px;background:#f5f7fb}
.scq-stat strong,.scq-shortfall strong{font-size:19px;margin-top:4px;line-height:1.5}
.scq-stat-issued{background:#fff1f1;color:#a84960}.scq-stat-promise{background:#f4effd;color:#7954ab}.scq-stat-deposit{background:#edf8f4;color:#27816a}
.scq-stat small{font-size:10px;margin-top:2px}.scq-shortfall{margin-top:9px;padding:11px 13px;background:#fff5e7;color:#9a6521;border:1px solid #f6e7cc;border-radius:12px}.scq-shortfall small{font-size:10px}
.scq-summary-help{font-size:11px;color:#768896;margin-top:12px;cursor:pointer}.scq-summary-help p{font-size:11px;margin:6px 0 0;line-height:1.8}
.scq-nav{margin-bottom:0}.scq-nav h5{margin:0;font-size:17px}.scq-nav .btn{border:0;background:#edf4fc;color:#4275a1;border-radius:9px;padding:7px 12px}
.scq-calendar-panel>.scq-note{font-size:11px;margin-top:6px!important}
.scq-grid{gap:5px;border:0;margin-top:10px;overflow:visible;border-radius:0;align-items:stretch}
.scq-week{padding:7px 2px;border:0;border-radius:8px;font-size:11px;background:#f0f5f8;color:#688394}
.scq-week:nth-child(7){background:#fff0f2;color:#b56579}
.scq-day{height:auto;min-height:64px;padding:5px 6px;gap:2px;border:1px solid #e9eef3;border-radius:10px;background:#fcfdff;transition:background .18s ease,border-color .18s ease,box-shadow .18s ease,transform .18s ease}
.scq-day[aria-hidden=true]{background:transparent;border-color:transparent;min-height:64px}
.scq-day:nth-child(7n){background:#fffafb}.scq-day-number{font-size:12px;padding:1px 2px;line-height:1.4}
.scq-day:hover:not([aria-hidden]){background:#f0f7fc;border-color:#b5cedf;transform:translateY(-2px);box-shadow:0 4px 10px #2148600c;outline:0}
.scq-day.selected{background:#eaf4fb;border-color:#8db7d1;outline:0;box-shadow:0 0 0 2px #dbeaf5}
.scq-pill{font-size:10px;padding:2px 4px;line-height:1.5;border-radius:5px;margin:1px 0}.scq-coverage{font-size:9px;line-height:1.5;padding:2px}
.scq-in{background:#e6f5ed;color:#337b62}.scq-out{background:#fbeaed;color:#ae5268}.scq-promise{background:#f0eafa;color:#7c58ad}.scq-bounced{background:#eff1f5;color:#7c8797}
.scq-calendar-panel>.btn{font-size:11px;border-color:#e1e9ef;border-radius:8px;padding:6px 10px}
@keyframes scq-soft-in{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:translateY(0)}}
.scq-layout{animation:scq-soft-in .28s ease-out}.scq dialog[open]{animation:scq-soft-in .22s ease-out}.scq dialog::backdrop{background:#18334666;backdrop-filter:blur(3px)}
[data-bs-theme="dark"] .scq-stat-issued{background:#3c2c36;color:#edb0be}[data-bs-theme="dark"] .scq-stat-promise{background:#332e47;color:#ccb6ee}[data-bs-theme="dark"] .scq-stat-deposit{background:#243e38;color:#a0d8c4}[data-bs-theme="dark"] .scq-shortfall{background:#40382b;color:#e2c38d;border-color:#554833}[data-bs-theme="dark"] .scq-day{background:#202e3b;border-color:#344352}[data-bs-theme="dark"] .scq-week,[data-bs-theme="dark"] .scq-nav .btn{background:#2b3b4a;color:#bad0e0}[data-bs-theme="dark"] .scq-day:hover:not([aria-hidden]),[data-bs-theme="dark"] .scq-day.selected{background:#30495a}
@media(max-width:1100px){.scq-layout{grid-template-columns:230px minmax(0,1fr)}.scq-layout>.scq-panel{padding:12px}.scq-stat strong,.scq-shortfall strong{font-size:17px}}
@media(max-width:800px){.scq-layout{grid-template-columns:1fr}.scq-summary{display:grid;grid-template-columns:1fr 1fr;gap:6px 10px}.scq-summary>.scq-head,.scq-summary-help{grid-column:1/-1}.scq-summary>.scq-shortfall{grid-column:auto}.scq-stat,.scq-shortfall{margin:0}.scq-day{min-height:60px}.scq-summary .scq-stat small{display:none}}
@media(max-width:450px){.scq-grid{gap:3px}.scq-day{padding:4px 2px;min-height:58px}.scq-pill{font-size:9px;display:block;padding:2px;text-align:center}.scq-pill b{display:block}.scq-week{font-size:9px}.scq>.scq-head h3{font-size:20px}}
@media(prefers-reduced-motion:reduce){.scq-layout,.scq dialog[open]{animation:none}.scq-day,.scq .scq-actions .btn{transition:none}.scq-day:hover:not([aria-hidden]),.scq .scq-actions .btn:hover{transform:none}.scq dialog::backdrop{backdrop-filter:none}}

/* Daily workspace: clear borders, distinct operations, compact details. */
.scq-day-top{display:flex;justify-content:space-between;align-items:center}.scq-day-add{color:#7f9bb2;font-size:14px}.scq-day{border-color:#cedce9;min-height:83px;background:linear-gradient(145deg,var(--scq-surface),var(--scq-soft))}.scq-day:has(.scq-pill){border-top:3px solid #2c75b2}.scq-coverage{margin-top:auto;border-top:1px solid #c9d9e6;padding-top:4px;text-align:right;font-size:10px}.scq-day-tools{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px;padding-bottom:14px;border-bottom:1px solid var(--scq-line)}.scq-day-tools .btn{font-size:12px;border-radius:10px}.scq-entry{border:1px solid var(--scq-line);border-inline-start:4px solid #2f7db2;border-radius:12px;margin:10px 0;padding:14px;background:var(--scq-surface)}.scq-entry-deposit{border-inline-start-color:#219a77}.scq-entry-issued{border-inline-start-color:#d3657e}.scq-entry-promise{border-inline-start-color:#9063ca}#dayCoverage{padding:12px;border:1px solid var(--scq-line);border-radius:10px;background:var(--scq-soft);line-height:2.1}.scq-modal-head{background:var(--scq-soft)}.scq-modal-body{scrollbar-width:thin;scrollbar-color:#9db8cf transparent}.scq-modal-body::-webkit-scrollbar{width:6px}.scq-modal-body::-webkit-scrollbar-thumb{background:#9db8cf;border-radius:9px}.scq #chequeDateDialog::backdrop{backdrop-filter:none}.scq #chequeDateDialog{filter:none;background:var(--scq-surface)}
@media(max-width:600px){.scq-day{min-height:76px}.scq-coverage{font-size:9px}.scq-day-tools .btn{flex:1 1 140px}.scq-entry .scq-head{align-items:flex-start}}
.scq-export{margin-top:14px}.scq-export>summary{cursor:pointer;font-weight:700}.scq-export>summary small{font-weight:400;color:#718698;margin-inline-start:10px}.scq-export form{margin-top:16px}.scq-manage-actions{display:flex;gap:6px;flex-wrap:wrap;margin-top:10px}.scq-manage-actions .btn{font-size:11px;padding:5px 10px;border-radius:8px}.scq-state{display:inline-block;padding:3px 9px;border-radius:20px;background:#edf3f8;color:#42647e;font-size:11px}.scq-state-settled{background:#dcf4e8;color:#19744e}.scq-state-cancelled{background:#edf0f3;color:#74818e}.scq-state-bounced{background:#fce9eb;color:#a34758}.scq-history-row{padding:12px;border:1px solid var(--scq-line);border-radius:10px;margin:8px 0}.scq-history-row p{margin:6px 0;font-size:12px;line-height:1.8}.scq-history-row small{color:#698195}.scq-entry-cancelled{opacity:.7;border-inline-start-color:#9ba8b3}
.scq-search.scq-cheque-filters{display:grid;grid-template-columns:1fr 1fr;gap:8px;position:static;padding:0 0 12px}.scq-cheque-filters .scq-wide{grid-column:1/-1}.scq-filter-actions{display:flex;gap:8px;align-items:end}.scq-cheque-filters label{min-width:0}.scq-choice:has(input:disabled){opacity:.65;cursor:default}.scq-cheque-pagination{margin-top:14px}.scq-cheque-pagination nav{overflow:auto}@media(max-width:480px){.scq-search.scq-cheque-filters{grid-template-columns:1fr}.scq-cheque-filters .scq-wide{grid-column:auto}}

/* Full-width calendar with readable, unabridged daily amounts. */
.scq{max-width:none}.scq-layout{grid-template-columns:minmax(0,1fr)}
.scq-layout>.scq-summary{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}
.scq-summary>.scq-head,.scq-summary>.scq-summary-help{grid-column:1/-1}
.scq-summary .scq-stat,.scq-summary .scq-shortfall{margin:0;min-width:0}
.scq-summary .scq-stat strong,.scq-summary .scq-shortfall strong{font-size:clamp(15px,1.3vw,20px);overflow-wrap:anywhere}
.scq-calendar-panel{min-width:0}.scq-calendar-scroll{overflow-x:auto;overscroll-behavior-inline:contain;scrollbar-width:thin;padding-bottom:6px}
.scq-calendar-scroll .scq-grid{min-width:840px}.scq-calendar-scroll .scq-day{min-height:110px}
.scq-calendar-scroll .scq-pill{justify-content:center;text-align:center;white-space:nowrap;font-size:12px;padding:4px 2px;font-variant-numeric:tabular-nums}
.scq-legend{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-top:12px;font-size:11px}
.scq-legend .scq-pill{display:inline-flex;padding:3px 8px}
.scq-calendar-scroll .scq-coverage{margin-top:0;text-align:center;font-size:11px}
.scq-settled{color:var(--bs-success-text-emphasis,#12674f);border:1px dashed currentColor;border-radius:4px;padding:2px 5px}
.scq-day-balance{display:grid;gap:2px;border-top:1px solid var(--scq-line);padding-top:4px;margin-top:auto;text-align:center;font-variant-numeric:tabular-nums}
.scq-day-balance small{font-size:11px;white-space:nowrap}
@media(max-width:800px){.scq-layout>.scq-summary{grid-template-columns:repeat(2,minmax(0,1fr))}.scq-summary>.scq-shortfall{grid-column:auto}}
@media(max-width:450px){.scq-layout>.scq-panel{padding:10px}.scq-summary .scq-stat small{display:block}}

@media print{
 @page{size:A4 landscape;margin:8mm}
 html,body,.app-layout,.app-main-shell,.app-content{width:100%!important;min-height:0!important;height:auto!important;margin:0!important;padding:0!important;overflow:visible!important;display:block!important;background:#fff!important}
 .app-sidebar,.sidebar-backdrop,.app-topbar,.sidebar-symbols,body>section,body>.app-page-loading,.app-content>.alert,.app-content>[class*="freeze"],.scq>.alert{display:none!important}
 .scq{width:100%;margin:0;color:#17384d!important;print-color-adjust:exact;-webkit-print-color-adjust:exact}
 .scq dialog,.scq-export,.scq-actions,.scq-nav .btn,.scq-day-add,.scq-calendar-panel>.btn,.scq-calendar-panel>p,.scq-summary-help,.scq>.scq-head p{display:none!important}
 .scq>.scq-head{margin-bottom:3mm}.scq>.scq-head h3{font-size:17px}
 .scq-layout{display:grid!important;grid-template-columns:1fr!important;gap:3mm;animation:none}
 .scq-layout>.scq-panel{padding:3mm!important;box-shadow:none;border-radius:3mm;break-inside:avoid}
 .scq-calendar-scroll{overflow:visible;padding:0}.scq-calendar-scroll .scq-grid{min-width:0!important;gap:1mm;margin-top:2mm}
 .scq-calendar-scroll .scq-day{min-height:21mm;padding:1mm;transform:none;box-shadow:none}
 .scq-calendar-scroll .scq-pill{font-size:10px;padding:1px;line-height:1.3}
 .scq-day-balance small,.scq-calendar-scroll .scq-coverage{font-size:9px;line-height:1.3}
 .scq-week{font-size:10px;padding:1mm}.scq-legend{margin-top:1mm;gap:2mm;font-size:9px}
 .scq-layout>.scq-summary{grid-template-columns:repeat(4,minmax(0,1fr));gap:2mm}
 .scq-summary>.scq-head{margin:0}.scq-summary h5{font-size:12px}.scq-summary .scq-stat,.scq-summary .scq-shortfall{padding:2mm}
 .scq-summary .scq-stat strong,.scq-summary .scq-shortfall strong{font-size:13px}.scq-summary .scq-stat span,.scq-summary .scq-shortfall span{font-size:10px}.scq-summary .scq-stat small,.scq-summary .scq-shortfall small{font-size:8px;display:block}
}

/* Keep the selected month and its summary on one sheet, including A5. */
@media print{
 @page{size:A4 landscape;margin:6mm}
 .scq{zoom:.95}
 .scq>.scq-head{margin-bottom:2mm}.scq>.scq-head h3{font-size:15px}
 .scq-layout{gap:2mm;break-inside:avoid}
 .scq-layout>.scq-panel{padding:2mm!important;border-radius:2mm}
 .scq-calendar-scroll .scq-day{min-height:14mm;padding:.6mm;border-radius:1.5mm}
 .scq-calendar-scroll .scq-grid{gap:.7mm;margin-top:1mm}
 .scq-calendar-scroll .scq-pill{font-size:9px;line-height:1.15;padding:1px;margin:0}
 .scq-day-number{font-size:10px;line-height:1.1}.scq-day-top{line-height:1}
 .scq-day-balance{padding-top:1px;gap:0}.scq-day-balance small,.scq-calendar-scroll .scq-coverage{font-size:8px;line-height:1.2;padding:0}
 .scq-week{font-size:9px;padding:.7mm}.scq-nav h5{font-size:13px}
 .scq-legend{font-size:8px;gap:1mm}.scq-legend .scq-pill{font-size:8px;padding:1px 4px}
 .scq-summary .scq-stat,.scq-summary .scq-shortfall{padding:1.5mm;border-radius:1.5mm}
 .scq-summary .scq-stat strong,.scq-summary .scq-shortfall strong{font-size:11px;margin-top:1mm}
 .scq-summary .scq-stat span,.scq-summary .scq-shortfall span{font-size:9px}
 .scq-summary .scq-stat small,.scq-summary .scq-shortfall small{font-size:7px;line-height:1.2}
 .scq-summary>.scq-head{margin-bottom:0}.scq-summary h5{font-size:10px}
 .scq .scq-day.selected{box-shadow:none;background:inherit;outline:0}
 body #erp-messenger,body>[class*="chat"],body>[id*="chat"],body>[class*="support"],body>[id*="support"]{display:none!important}
}
.scq-entry[data-entry-focus]{outline:2px solid #408ab1;outline-offset:-2px;border-radius:8px;padding-inline:12px}
</style>
<div class="scq" dir="rtl">
@php($canPostCalendar = !\App\Support\AccountStatementAccess::cannotPost(auth()->user()))
<div class="scq-head"><div><h3>تقویم مالی آریا</h3><p class="scq-note">تعهدات و تأمین وجه • چک‌های مشتری براساس سررسید • مبالغ به ریال</p></div><div class="scq-actions"><button type="button" class="btn btn-outline-primary" onclick="window.print()">چاپ تقویم / PDF</button>
@if($canPostCalendar)
<button class="btn btn-primary" data-open="issuedDialog">＋ ثبت چک صادره</button><button class="btn btn-outline-success" data-open="depositDialog">خواباندن چک مشتری</button><button class="btn scq-promise" data-open="promiseDialog">＋ ثبت تعهد</button>
@endif
</div></div>
@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-danger">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
<div id="calendarFeedback" class="scq-feedback" role="status" aria-live="polite"></div>
@include('finance.partials.saeidian-calendar')
<dialog id="depositDialog" aria-labelledby="depositTitle">
    <header class="scq-modal-head"><div><p class="scq-step-note" id="depositStep">۱ از ۲ · انتخاب چک</p><h5 id="depositTitle">خواباندن چک مشتری</h5></div><button type="button" class="btn btn-outline-secondary" data-close="depositDialog">بستن</button></header>
    <section id="depositSelect">
        <div class="scq-modal-body">
            <form method="get" class="scq-search scq-cheque-filters"><input type="hidden" name="selected_date" id="depositContextDate" value="{{ request('selected_date') }}"><input type="hidden" name="dialog" value="deposit"><input type="hidden" name="month" value="{{ $month }}">
                <label class="scq-wide">نام مشتری، شماره چک، بانک یا سررسید<input name="q" value="{{ $search }}" placeholder="مثلاً نام مشتری یا ۱۴۰۵/۰۹/۲۰"></label>
                <label>سررسید از (شمسی)<input name="cheque_from" value="{{ request('cheque_from') }}" placeholder="۱۴۰۵/۰۹/۰۱" dir="ltr" inputmode="numeric"></label>
                <label>سررسید تا (شمسی)<input name="cheque_to" value="{{ request('cheque_to') }}" placeholder="۱۴۰۵/۰۹/۳۰" dir="ltr" inputmode="numeric"></label>
                <label>مبلغ دقیق (ریال)<input name="filter_amount" value="{{ request('filter_amount') }}" placeholder="مثلاً ۲۰۰٬۰۰۰٬۰۰۰" inputmode="numeric"></label>
                <div class="scq-filter-actions"><button class="btn btn-outline-primary">جستجو</button><a class="btn btn-outline-secondary" href="{{ route('finance.saeidian-cheques.index',['month'=>$month,'dialog'=>'deposit']) }}">پاک کردن</a></div>
                <label class="scq-wide"><input class="scq-radio" type="checkbox" name="include_deposited" value="1" @checked(request()->boolean('include_deposited'))> نمایش چک‌های قبلاً خوابانده‌شده</label>
            </form>
            <p class="scq-note" role="status">{{ $fa($cheques->total()) }} نتیجه · صفحه {{ $fa($cheques->currentPage()) }} از {{ $fa($cheques->lastPage()) }}. چک وصول‌شده، برگشتی یا بدون مبلغ و سررسید معتبر قابل انتخاب نیست.</p>
            @forelse($cheques as $c)
                <label class="scq-choice"><input class="scq-radio" type="radio" name="selected_cheque" value="{{ $c->id }}" @disabled($c->calendar_entry_id) data-due-date="{{ $chequeDate($c->due_date) }}" data-caption="{{ $c->customer_name ?: 'مشتری' }} · {{ $money($c->amount) }} · شماره {{ $fa($c->cheque_number ?: '—') }}"><span class="scq-choice-top"><span>{{ $c->customer_name ?: 'مشتری' }}</span><strong>{{ $money($c->amount) }}</strong></span><small>شماره {{ $fa($c->cheque_number ?: '—') }} · سررسید {{ $chequeDate($c->due_date) }} · {{ $c->bank_name }} @if($c->calendar_entry_id) · قبلاً در تقویم ثبت شده و قابل انتخاب نیست @elseif(!$c->collection_state) · وضعیت وصول نیازمند بررسی @endif</small></label>
            @empty<p class="scq-note">{{ request()->filled('cheque_id') ? 'این چک برای واگذاری در دسترس نیست. برای مشاهدهٔ سایر چک‌ها فیلتر را پاک کنید.' : 'چکی یافت نشد. نام یا شمارهٔ دیگری جست‌وجو کنید.' }}</p>@endforelse
            <div class="scq-cheque-pagination">{{ $cheques->links() }}</div>
        </div>
        <footer class="scq-modal-foot"><span class="scq-note">یک چک انتخاب کنید.</span><button type="button" class="btn btn-primary" id="depositNext" disabled>ادامه</button></footer>
    </section>
    <form id="depositConfirm" hidden method="post" action="{{ route('finance.saeidian-cheques.store') }}">@csrf<input type="hidden" name="submission_token" value="{{ old('submission_token',(string)\Illuminate\Support\Str::uuid()) }}"><input type="hidden" name="kind" value="deposit"><input type="hidden" name="cheque_id" id="depositChequeId" value="{{ old('cheque_id') }}">
        <div class="scq-modal-body"><div class="scq-selected" id="selectedChequeCaption">چک انتخاب‌شده</div><label>سررسید چک (شمسی)<input name="effective_date" readonly value="" dir="ltr" placeholder="پس از انتخاب چک نمایش داده می‌شود"></label><p class="scq-note">این تاریخ از سررسید چک خوانده می‌شود؛ ثبت و نمایش در تقویم براساس همین سررسید است.</p><label>توضیحات (اختیاری)<textarea name="notes" maxlength="2000" rows="2">{{ old('kind')==='deposit' ? old('notes') : '' }}</textarea></label><label><input type="checkbox" name="deposited_confirmation" value="1" class="scq-radio" required> در حساب سعیدیان خوابانده شده است</label></div>
        <footer class="scq-modal-foot"><button type="button" class="btn btn-outline-secondary" id="depositBack">تغییر چک</button><button class="btn btn-success">ثبت خواباندن</button></footer>
    </form>
</dialog>
<dialog id="issuedDialog" aria-labelledby="issuedTitle">
<header class="scq-modal-head"><div><p class="scq-step-note">چک پرداختی سعیدیان</p><h5 id="issuedTitle">ثبت چک صادره</h5></div><button type="button" class="btn btn-outline-secondary" id="closeIssued">بستن</button></header>
<form method="post" action="{{ route('finance.saeidian-cheques.store') }}">@csrf<input type="hidden" name="submission_token" value="{{ old('submission_token',(string)\Illuminate\Support\Str::uuid()) }}"><input type="hidden" name="kind" value="issued">
<div class="scq-modal-body"><div class="scq-form-grid">
<label class="scq-full">گیرنده<input name="party" required maxlength="255" autocomplete="off" placeholder="نام شخص یا شرکت" value="{{ old('party') }}"></label>
<label>شماره چک<input name="cheque_number" required maxlength="255" dir="ltr" value="{{ old('cheque_number') }}"></label>
<label>مبلغ (ریال)<input name="amount" type="text" inputmode="numeric" data-cheque-money maxlength="19" autocomplete="off" required dir="ltr" value="{{ old('amount') }}"></label>
<label class="scq-full">سررسید (شمسی)<input name="effective_date" data-cheque-date readonly aria-label="انتخاب سررسید شمسی" required dir="ltr" placeholder="انتخاب از تقویم" value="{{ old('effective_date') }}"></label>
<label class="scq-full">توضیحات (اختیاری)<textarea name="notes" rows="2" maxlength="2000">{{ old('notes') }}</textarea></label>
</div><p class="scq-note mb-0">ثبت در برنامهٔ تأمین وجه؛ بدون تغییر گردش حساب اشخاص.</p></div>
<footer class="scq-modal-foot"><button type="button" class="btn btn-outline-secondary" data-close="issuedDialog">انصراف</button><button class="btn btn-primary">ثبت چک صادره</button></footer>
</form></dialog>
<dialog id="promiseDialog" aria-labelledby="promiseTitle">
<header class="scq-modal-head"><div><p class="scq-step-note">برنامه پرداخت؛ بدون ثبت هزینه حسابداری</p><h5 id="promiseTitle">ثبت تعهد پرداخت</h5></div><button type="button" class="btn btn-outline-secondary" data-close="promiseDialog">بستن</button></header>
<form method="post" action="{{ route('finance.saeidian-cheques.store') }}">@csrf<input type="hidden" name="submission_token" value="{{ old('submission_token',(string)\Illuminate\Support\Str::uuid()) }}"><input type="hidden" name="kind" value="promise">
<div class="scq-modal-body"><div class="scq-form-grid">
<label class="scq-full">طرف حساب / عنوان تعهد<input name="party" required maxlength="255" placeholder="مثلاً حقوق کارکنان آذر" value="{{ old('kind')==='promise'?old('party'):'' }}"></label>
<label>دسته تعهد<select name="category" required><option value="supplier" @selected(old('category','supplier')==='supplier')>تأمین‌کننده</option><option value="customer" @selected(old('category')==='customer')>مشتری</option><option value="investor" @selected(old('category')==='investor')>سرمایه‌گذار</option><option value="construction" @selected(old('category')==='construction')>ساخت و ساز</option><option value="other" @selected(old('category')==='other')>سایر</option><option value="salary" @selected(old('category')==='salary')>حقوق</option><option value="insurance" @selected(old('category')==='insurance')>بیمه</option></select></label>
<label>مبلغ (ریال)<input name="amount" type="text" inputmode="numeric" data-cheque-money required dir="ltr" value="{{ old('kind')==='promise'?old('amount'):'' }}"></label>
<label class="scq-full">موعد پرداخت (شمسی)<input name="effective_date" data-cheque-date readonly required dir="ltr" placeholder="انتخاب از تقویم" value="{{ old('kind')==='promise'?old('effective_date'):'' }}"></label>
<label class="scq-full">توضیحات اختیاری<textarea name="notes" rows="2" maxlength="2000">{{ old('kind')==='promise'?old('notes'):'' }}</textarea></label>
</div></div><footer class="scq-modal-foot"><button type="button" class="btn btn-outline-secondary" data-close="promiseDialog">انصراف</button><button class="btn btn-primary">ثبت تعهد</button></footer></form></dialog>
@include('finance.partials.saeidian-management')
<dialog id="chequeDateDialog" aria-labelledby="chequeDateTitle"><header class="scq-modal-head"><h5 id="chequeDateTitle">انتخاب تاریخ شمسی</h5><button type="button" class="btn btn-outline-secondary" data-close="chequeDateDialog">بستن تقویم</button></header><input id="chequeDatePicker" data-jdp-only-date readonly aria-label="تاریخ انتخاب‌شده" dir="ltr"></dialog>
</div>
<script>
let selectedChequeDay=null;
function openChequeForm(id,day=null){
 const dialog=document.getElementById(id);
 if(day){document.getElementById('depositContextDate').value=day;if(id!=='depositDialog'){const input=dialog.querySelector('[name="effective_date"]');if(input)input.value=day;}}
 document.getElementById('dayDetails').close();
 dialog.showModal();
}
document.querySelector('.scq').addEventListener('click',e=>{
 const open=e.target.closest('[data-open]'),dayCreate=e.target.closest('[data-day-create]'),close=e.target.closest('[data-close]');
 if(open)openChequeForm(open.dataset.open);
 if(dayCreate)openChequeForm(dayCreate.dataset.dayCreate,selectedChequeDay);
 if(close)document.getElementById(close.dataset.close).close();
});document.getElementById('closeIssued').addEventListener('click',()=>document.getElementById('issuedDialog').close());

const normalizeChequeDigits=value=>String(value).replace(/[۰-۹]/g,d=>'۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/[٠-٩]/g,d=>'٠١٢٣٤٥٦٧٨٩'.indexOf(d));
document.querySelectorAll('[data-cheque-money]').forEach(input=>{
 const format=()=>{const before=input.value;const caret=input.selectionStart??before.length;const digitsBefore=normalizeChequeDigits(before.slice(0,caret)).replace(/[^0-9]/g,'').length;const digits=normalizeChequeDigits(before).replace(/[^0-9]/g,'').slice(0,15);input.value=digits.replace(/\B(?=(\d{3})+(?!\d))/g,',');let position=0,count=0;while(position<input.value.length&&count<digitsBefore){if(/[0-9]/.test(input.value[position]))count++;position++;}input.setSelectionRange(position,position);};
 input.addEventListener('input',format);format();
});
let chequeDateTarget;
const chequeDateDialog=document.getElementById('chequeDateDialog');
const chequeDatePicker=document.getElementById('chequeDatePicker');
if(window.jalaliDatepicker){window.jalaliDatepicker.startWatch({selector:'#chequeDatePicker',container:'#chequeDateDialog',autoShow:false,autoHide:false,showCloseBtn:false,time:false,persianDigits:false,hideAfterChange:true});window.jalaliDatepicker.hide();document.querySelectorAll('jdp-container,jdp-overlay').forEach(node=>{if(!chequeDateDialog.contains(node))chequeDateDialog.append(node);});}
document.querySelectorAll('[data-cheque-date]').forEach(input=>{
 const open=()=>{chequeDateTarget=input;chequeDatePicker.value=normalizeChequeDigits(input.value);chequeDateDialog.showModal();if(window.jalaliDatepicker){window.jalaliDatepicker.show(chequeDatePicker);document.querySelectorAll('jdp-container,jdp-overlay').forEach(node=>{if(!chequeDateDialog.contains(node))chequeDateDialog.append(node);});}};
 input.addEventListener('click',open);input.addEventListener('keydown',event=>{if(event.key==='Enter'||event.key===' '){event.preventDefault();open();}});
});
chequeDatePicker.addEventListener('jdp:change',()=>{if(chequeDateTarget){chequeDateTarget.value=normalizeChequeDigits(chequeDatePicker.value);chequeDateTarget.dispatchEvent(new Event('change',{bubbles:true}));}chequeDateDialog.close();});
chequeDateDialog.addEventListener('close',()=>{window.jalaliDatepicker?.hide();chequeDateTarget?.focus();});
// The native dialog owns dismissal; the picker must never hide on its own and leave an empty shell.
let dateBackdropPointer=false;
function isDateBackdrop(event){
 const rect=chequeDateDialog.getBoundingClientRect();
 return event.target===chequeDateDialog && (event.clientX<rect.left||event.clientX>rect.right||event.clientY<rect.top||event.clientY>rect.bottom);
}
chequeDateDialog.addEventListener('pointerdown',event=>{dateBackdropPointer=isDateBackdrop(event);});
chequeDateDialog.addEventListener('click',event=>{
 event.stopPropagation(); // Previously registered global datepicker listeners must not hide this nested calendar.
 if(event.target.closest('[data-close="chequeDateDialog"]'))chequeDateDialog.close();
 if(dateBackdropPointer&&isDateBackdrop(event))chequeDateDialog.close();
 dateBackdropPointer=false;
});


// Keep the selected day across the cheque-search GET request.
const restoredDay=@json(request('selected_date'));
if(restoredDay && /^1[34][0-9]{2}\/(0[1-9]|1[0-2])\/(0[1-9]|[12][0-9]|3[01])$/.test(restoredDay)){
 selectedChequeDay=restoredDay;
 // Deposit date is always populated from the selected cheque, never from this context.
}
const chequeRoot=document.querySelector('.scq');
let monthRequest;
async function loadChequeMonth(url,recordHistory=true){
    monthRequest?.abort();
    const controller=new AbortController();monthRequest=controller;
    const feedback=document.getElementById('calendarFeedback');
    document.getElementById('chequeCalendar').setAttribute('aria-busy','true');
    feedback.textContent='در حال دریافت ماه…';
    try {
        const response=await fetch(url,{signal:controller.signal,headers:{'X-Requested-With':'XMLHttpRequest'},credentials:'same-origin'});
        if(!response.ok)throw new Error('load');
        const page=new DOMParser().parseFromString(await response.text(),'text/html');
        const calendar=page.getElementById('chequeCalendar');const details=page.getElementById('dayDetails');
        if(!calendar||!details)throw new Error('invalid');
        document.getElementById('chequeCalendar').replaceWith(calendar);
        document.getElementById('dayDetails').replaceWith(details);
        const month=new URL(url,location.href).searchParams.get('month');
        if(month)document.querySelectorAll('[name="month"]').forEach(input=>input.value=month);
        if(recordHistory)history.pushState({chequeMonth:true},'',url);
        feedback.textContent='';
    } catch(error){if(error.name!=='AbortError')feedback.textContent='دریافت ماه انجام نشد؛ دوباره ماه قبل یا بعد را انتخاب کنید.';}
    finally{if(monthRequest===controller)document.getElementById('chequeCalendar').removeAttribute('aria-busy');}
}
chequeRoot.addEventListener('click',event=>{
    const monthLink=event.target.closest('.scq-nav a');
    if(monthLink&&!event.ctrlKey&&!event.metaKey&&!event.shiftKey&&event.button===0){event.preventDefault();loadChequeMonth(monthLink.href);return;}
    const day=event.target.closest('[data-day]');
    if(day){selectedChequeDay=day.dataset.dayJalali;document.getElementById('dayTools').hidden=false;document.getElementById('dayDetails').showModal();document.querySelectorAll('[data-entry-day]').forEach(row=>row.hidden=row.dataset.entryDay!==day.dataset.day);document.querySelectorAll('[data-day]').forEach(button=>button.classList.toggle('selected',button===day));document.getElementById('dayTitle').textContent='جزئیات '+day.dataset.dateLabel;document.getElementById('dayCoverage').textContent='تعهد این روز: '+day.dataset.outgoing+' | تأمین این روز: '+day.dataset.funded+' | کسری: '+day.dataset.shortfall+' | مازاد: '+day.dataset.surplus+' — مستقل از روزهای دیگر و موجودی بانک.';document.getElementById('emptyDay').hidden=Array.from(document.querySelectorAll('[data-entry-day]')).some(row=>!row.hidden);}
    if(event.target.closest('#showMonth')){selectedChequeDay=null;document.getElementById('dayTools').hidden=true;document.getElementById('dayDetails').showModal();document.getElementById('emptyDay').hidden=true;document.querySelectorAll('[data-entry-day]').forEach(row=>row.hidden=false);document.getElementById('dayTitle').textContent='جزئیات این ماه';document.getElementById('dayCoverage').textContent='محاسبه بر اساس سوابق ثبت‌شده در این بخش است.';document.querySelectorAll('[data-day]').forEach(button=>button.classList.remove('selected'));}
});
window.addEventListener('popstate',()=>loadChequeMonth(location.href,false));

const depositSelect=document.getElementById('depositSelect');
const depositConfirm=document.getElementById('depositConfirm');
const depositNext=document.getElementById('depositNext');
function depositStage(confirm){depositSelect.hidden=confirm;depositConfirm.hidden=!confirm;document.getElementById('depositStep').textContent=confirm?'۲ از ۲ · ثبت خواباندن':'۱ از ۲ · انتخاب چک';}
document.querySelectorAll('[name="selected_cheque"]').forEach(radio=>radio.addEventListener('change',()=>{depositNext.disabled=false;document.getElementById('depositChequeId').value=radio.value;document.getElementById('selectedChequeCaption').textContent=radio.dataset.caption;depositConfirm.querySelector('[name="effective_date"]').value=normalizeChequeDigits(radio.dataset.dueDate||'');}));
depositNext.addEventListener('click',()=>{depositStage(true);depositConfirm.querySelector('[name="effective_date"]').focus();});
document.getElementById('depositBack').addEventListener('click',()=>depositStage(false));
@if(old('kind')==='deposit' && old('cheque_id'))
const oldSelection=Array.from(document.querySelectorAll('[name="selected_cheque"]')).find(r=>r.value===document.getElementById('depositChequeId').value);
if(oldSelection && !oldSelection.disabled){oldSelection.checked=true;oldSelection.dispatchEvent(new Event('change'));depositStage(true);}
@elseif(request()->filled('cheque_id') && !old('kind'))
const preselected = document.querySelector('#depositSelect [name="selected_cheque"]:not(:disabled)');
if(preselected){preselected.checked=true;preselected.dispatchEvent(new Event('change'));}
@endif

@if($canPostCalendar && (old('kind')==='deposit' || (!old('kind') && (request('dialog')==='deposit' || request()->filled('cheque_id')))))
document.getElementById('depositDialog').showModal();
@elseif($canPostCalendar && old('kind')==='promise')
document.getElementById('promiseDialog').showModal();
@elseif($canPostCalendar && old('kind')==='issued')
document.getElementById('issuedDialog').showModal();
@elseif(request()->filled('entry_id'))
const linkedEntry = document.querySelector('#dayDetails [data-entry-id="{{ request()->integer('entry_id') }}"], #archiveDetails [data-archived-entry="{{ request()->integer('entry_id') }}"]');
if (linkedEntry) {
    if (linkedEntry.hasAttribute('data-archived-entry')) {
        document.getElementById('archiveDetails').showModal();
    } else {
        document.querySelector('[data-day="' + linkedEntry.dataset.entryDay + '"]')?.click();
    }
    linkedEntry.setAttribute('data-entry-focus', '');
    linkedEntry.scrollIntoView({block: 'center'});
} else {
    document.getElementById('calendarFeedback').textContent = 'این واگذاری در ماه انتخابی پیدا نشد. تاریخ سررسید یا بایگانی را بررسی کنید.';
}
@endif
</script>
<script src="{{ asset('js/saeidian-management.js') }}?v={{ filemtime(public_path('js/saeidian-management.js')) }}" defer></script>
@endsection
