<style>
/* Standalone letter workspace. Shared inbox and composer are unaffected. */
.co.cw{gap:16px;--cw-radius:12px;--cw-pad:clamp(16px,2.1cqw,30px)}
.co.cw [hidden]{display:none!important}
.co.cw .cw-top{display:flex;align-items:center;gap:10px;min-width:0;padding:0 2px}
.co.cw .cw-back{display:inline-flex;align-items:center;gap:6px;color:var(--co-ink);text-decoration:none;font-weight:650;font-size:.81rem}
.co.cw .cw-back:hover{text-decoration:underline}.co.cw .cw-back .co-icon{width:17px;height:17px}
.co.cw .cw-breadcrumb,.co.cw .cw-kicker,.co.cw .cw-help{color:var(--co-muted);font-size:.76rem;font-weight:400;line-height:1.75}
.co.cw .cw-print{margin-inline-start:auto;min-height:34px;padding:4px 12px}.co.cw .cw-print .co-icon{width:16px;height:16px}
.co.cw .cw-workspace{display:grid;grid-template-columns:minmax(0,1.65fr) minmax(0,1fr);align-items:start;border:1px solid var(--co-line);border-radius:var(--cw-radius);background:var(--co-surface);min-width:0}
.co.cw .cw-paper{display:grid;gap:0;min-width:0;padding:var(--cw-pad);background:var(--co-surface);border-radius:var(--cw-radius);box-shadow:none;border:0}
.co.cw .cw-letter-head{display:grid;gap:20px;padding-bottom:22px;border-bottom:1px solid var(--co-line);min-width:0}
.co.cw .cw-letter-tag,.co.cw .cw-author{display:flex;align-items:center;gap:10px;min-width:0;flex-wrap:wrap}
.co.cw .cw-letter-tag>div:first-of-type,.co.cw .cw-author>div{display:grid;min-width:0;gap:1px}
.co.cw .cw-letter-icon{display:grid;place-items:center;flex:none;width:40px;height:40px;background:var(--co-tint);color:var(--co-ink);border-radius:9px}
.co.cw .cw-letter-icon .co-icon{width:22px;height:22px}
.co.cw .cw-number{font-size:.82rem;font-weight:700;overflow-wrap:anywhere;direction:ltr;text-align:right}
.co.cw .cw-tags{display:flex;flex-wrap:wrap;gap:5px;margin-inline-start:auto;min-width:0}
.co.cw .cw-letter-head h1{font-size:clamp(1.15rem,2.25cqw,1.65rem);font-weight:780;line-height:1.65;overflow-wrap:anywhere;letter-spacing:0}
.co.cw .cw-avatar{width:34px;height:34px;display:grid;place-items:center;background:var(--co-soft);color:var(--co-muted);border:1px solid var(--co-line);border-radius:50%;flex:none}
.co.cw .cw-author strong{font-size:.86rem;overflow-wrap:anywhere}.co.cw .cw-author time{font-size:.73rem;color:var(--co-muted);margin-inline-start:auto;overflow-wrap:anywhere}
.co.cw .co-meta{background:transparent;border:0;border-bottom:1px solid var(--co-line);border-radius:0;padding:16px 0;gap:13px 20px;grid-template-columns:repeat(2,minmax(0,1fr))}
.co.cw .co-meta dd{font-weight:550;margin-top:1px;font-size:.82rem}
.co.cw .co-body-area{padding:24px 0 20px;min-width:0;display:grid;gap:8px}
.co.cw .co-letter-body{min-height:0;padding:0;line-height:2.15;font-size:.94rem;white-space:pre-wrap}
.co.cw .co-files{padding:14px 0 0;border-top:1px solid var(--co-line);gap:7px}.co.cw .co-files h3{display:flex;align-items:center;gap:7px;font-size:.82rem}.co.cw .co-files h3 .co-icon{width:17px;height:17px}
.co.cw .co-detail-count{font-size:.72rem;color:var(--co-muted);font-weight:400}.co.cw .co-files>.co-muted{font-size:.78rem}
.co.cw .cw-side{border-inline-start:1px solid var(--co-line);padding:var(--cw-pad);display:grid;align-content:start;gap:18px;min-width:0;background:var(--co-soft);border-radius:0 var(--cw-radius) var(--cw-radius) 0;border-radius:var(--cw-radius);border-start-start-radius:0;border-end-start-radius:0;align-self:stretch}
.co.cw .cw-side-top,.co.cw .cw-section-title{display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap}
.co.cw .cw-side-top h2,.co.cw .cw-tracking h2{font-size:1rem;font-weight:750}
.co.cw .cw-tools{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;min-width:0;align-items:stretch}
.co.cw .cw-tools .co-button{width:100%;min-height:36px;font-size:.76rem;padding:6px 9px}.co.cw .cw-tools .co-primary{grid-column:1/-1;grid-row:1;min-height:42px}
.co.cw .cw-tools .co-icon{width:17px;height:17px}.co.cw .cw-tools form{min-width:0;margin:0}.co.cw .cw-tools>:last-child:nth-child(even){grid-column:1/-1}
.co.cw .cw-side-section{border-top:1px solid var(--co-line);padding-top:16px;display:grid;gap:10px;min-width:0}
.co.cw .cw-section-title h3{font-size:.85rem}
.co.cw .co-detail-state{display:inline-flex;align-items:center;font-size:.71rem;font-weight:600;line-height:1.6;border-radius:5px;padding:3px 7px;background:var(--co-soft);color:var(--co-muted);overflow-wrap:anywhere}
.co.cw .co-detail-state-pending{background:var(--co-warn-bg);color:var(--co-warn)}.co.cw .co-detail-state-reviewing{background:var(--co-tint);color:var(--co-ink)}.co.cw .co-detail-state-answered,.co.cw .co-detail-state-completed{background:var(--co-success-bg);color:var(--co-success)}
.co.cw .co-detail-status-form{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:7px;align-items:stretch;min-width:0;margin:0}
.co.cw .co-detail-status-form .co-input,.co.cw .co-detail-status-form .co-button{min-height:37px;padding:6px 9px;font-size:.75rem}.co.cw .co-detail-status-form .co-icon{display:none}
.co.cw .cw-sr{position:absolute!important;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}
.co.cw .cw-tabbar{display:none;min-width:0}.co.cw .cw-enhanced>.cw-tabbar{display:flex}.co.cw .cw-enhanced .cw-fallback-title{display:none}
.co.cw .cw-tabbar button{display:inline-flex;align-items:center;justify-content:center;gap:6px;font:inherit;font-size:.79rem;line-height:1.6;color:var(--co-muted);background:transparent;border:0;cursor:pointer;font-weight:600;min-height:41px;min-width:0}
.co.cw .cw-tabbar button .co-icon{width:17px;height:17px}.co.cw .cw-tabbar button:hover{color:var(--co-ink)}
.co.cw .cw-segment{border:1px solid var(--co-line);background:var(--co-surface);border-radius:8px;padding:3px;gap:3px}.co.cw .cw-segment button{flex:1;min-height:35px;padding:5px;border-radius:5px}
.co.cw .cw-segment button[aria-selected="true"]{background:var(--co-tint);color:var(--co-ink);font-weight:750}
.co.cw .cw-compose [data-cw-panel]{display:grid;gap:9px;min-width:0}.co.cw .cw-compose [data-cw-panel]+[data-cw-panel]{margin-top:5px}.co.cw .cw-compose.cw-enhanced [data-cw-panel]{margin-top:0}
.co.cw .cw-compose .co-stack{gap:9px}.co.cw .cw-compose textarea{min-height:100px;font-size:.82rem}.co.cw .cw-compose .co-stack>.co-button{justify-self:end;min-height:37px;padding:6px 13px}.co.cw .cw-compose .co-people{grid-template-columns:minmax(0,1fr)}
.co.cw .cw-side .co-receipt-panel{margin:0;border:0;border-top:1px solid var(--co-line);padding:16px 0 0;border-radius:0;background:transparent;box-shadow:none}
.co.cw .cw-side .co-receipt-person{flex-wrap:wrap}.co.cw .cw-side .co-receipt-person-status{max-width:100%;overflow-wrap:anywhere}
.co.cw .cw-tracking{border:1px solid var(--co-line);border-radius:var(--cw-radius);background:var(--co-surface);min-width:0;overflow:hidden}
.co.cw .cw-tracking-head{padding:18px var(--cw-pad) 11px}
.co.cw .cw-track-tabs{padding:0 var(--cw-pad);gap:18px;border-bottom:1px solid var(--co-line);overflow-x:auto;scrollbar-width:thin;align-items:stretch}
.co.cw .cw-track-tabs button{flex:0 0 auto;min-height:46px;padding:7px 1px 9px;border-bottom:2px solid transparent;white-space:nowrap}
.co.cw .cw-track-tabs button[aria-selected="true"]{color:var(--co-ink);border-color:var(--co-ink);font-weight:750}
.co.cw .cw-track-tabs button span{font-size:.7rem;line-height:1.5;border-radius:5px;padding:1px 6px;background:var(--co-soft);color:var(--co-muted);font-variant-numeric:tabular-nums}
.co.cw .cw-track-tabs button[aria-selected="true"] span{background:var(--co-tint);color:var(--co-ink)}
.co.cw .cw-track-content{padding:20px var(--cw-pad);min-width:0}.co.cw .cw-track-content>[data-cw-panel]{display:grid;gap:12px;min-width:0}.co.cw .cw-tracking:not(.cw-enhanced) [data-cw-panel]+[data-cw-panel]{margin-top:20px;border-top:1px solid var(--co-line);padding-top:16px}
.co.cw .co-timeline{max-width:950px}.co.cw .co-timeline li{padding-bottom:18px}.co.cw .co-timeline li:last-child{padding-bottom:0}.co.cw .co-timeline-dot{width:11px;height:11px;border-width:2px;margin-top:7px}.co.cw .co-timeline li:not(:last-child)::before{inset-inline-start:5px}.co.cw .co-timeline strong{font-size:.86rem}
.co.cw .co-detail-read{display:inline-flex;align-items:center;flex-wrap:wrap;gap:5px;color:var(--co-muted);font-size:.78rem}.co.cw .co-detail-read.is-read{color:var(--co-success)}.co.cw .co-detail-read .co-icon{width:17px;height:17px}
.co.cw .cw-track-content .co-referral,.co.cw .cw-track-content .co-version{background:var(--co-soft);border-radius:8px}.co.cw .cw-track-content .co-muted{font-size:.8rem}
.co.cw .cw-track-content [id^="referral-"]{scroll-margin-top:90px}
@container co (max-width:880px){
 .co.cw .cw-workspace{grid-template-columns:minmax(0,1fr)}
 .co.cw .cw-side{border-inline-start:0;border-top:1px solid var(--co-line);border-radius:0 0 var(--cw-radius) var(--cw-radius)}
 .co.cw .cw-tools{grid-template-columns:repeat(2,minmax(0,1fr))}.co.cw .cw-compose .co-people{grid-template-columns:repeat(auto-fit,minmax(min(100%,180px),1fr))}
 .co.cw .cw-track-tabs{gap:14px}
}
@container co (max-width:480px){
 .co.cw{--cw-pad:14px;gap:11px}.co.cw .cw-letter-head{gap:14px;padding-bottom:15px}.co.cw .cw-letter-tag{gap:7px}.co.cw .cw-tags{margin-inline-start:0;flex-basis:100%}.co.cw .cw-author time{margin-inline-start:0;flex-basis:100%}
 .co.cw .co-meta{gap:10px 12px}.co.cw .co-body-area{padding:17px 0}.co.cw .cw-side{gap:14px}.co.cw .cw-track-tabs{gap:4px;flex-wrap:wrap;padding-bottom:7px}.co.cw .cw-track-tabs button{font-size:.72rem;flex:0 1 auto;padding:5px 8px;min-height:36px;border:1px solid transparent;border-radius:6px}.co.cw .cw-track-tabs button[aria-selected="true"]{border-color:var(--co-line);background:var(--co-tint)}
 .co.cw .co-table-wrap{overflow:auto}.co.cw .co-table{min-width:0}.co.cw .co-table thead{display:none}.co.cw .co-table,.co.cw .co-table tbody,.co.cw .co-table tr{display:block;width:100%}.co.cw .co-table tr{border-bottom:1px solid var(--co-line);padding:8px 0}.co.cw .co-table td{display:grid;grid-template-columns:90px minmax(0,1fr);gap:5px;padding:5px 8px;border:0;overflow-wrap:anywhere;white-space:normal}.co.cw .co-table td::before{content:attr(data-label);font-size:.72rem;color:var(--co-muted)}
}
@media print{.co.cw .cw-workspace{display:block;border:0}.co.cw .cw-paper{padding:0!important}.co.cw .co-letter-body{padding:0!important}.co.cw .cw-side,.co.cw .cw-tracking,.co.cw .cw-top{display:none!important}}
/* Linked replies use the existing independent letter records, not nested text forms. */
.co.cw .cw-top{flex-wrap:wrap}.co.cw .cw-top [data-co-reply-action]{min-height:38px;padding:6px 13px;font-size:.8rem}.co.cw .cw-top [data-co-reply-action] .co-icon{width:17px;height:17px}
.co.cw .cw-parent-link{display:flex;align-items:center;gap:10px;padding:10px 12px;border:1px solid var(--co-line);border-radius:8px;background:var(--co-soft);text-decoration:none;min-width:0;color:var(--co-ink)}
.co.cw .cw-parent-link>span{display:grid;flex:1;min-width:0;gap:2px}.co.cw .cw-parent-link small{font-size:.71rem;color:var(--co-muted)}.co.cw .cw-parent-link strong{font-size:.82rem;overflow-wrap:anywhere}.co.cw .cw-parent-link>.co-icon{width:17px;height:17px}.co.cw .cw-parent-link:hover{border-color:var(--co-ink)}
.co.cw .cw-referral-form .co-people{grid-template-columns:minmax(0,1fr)}.co.cw .cw-referral-form>summary{padding:0;min-height:32px;font-size:.84rem;color:var(--co-ink)}.co.cw .cw-referral-form[open]>summary{margin-bottom:8px}.co.cw .cw-referral-form[open]>.cw-help{margin-bottom:12px}
.co.cw .cw-thread{padding:var(--cw-pad);border:1px solid var(--co-line);background:var(--co-surface);border-radius:var(--cw-radius);display:grid;gap:12px;min-width:0}
.co.cw .cw-thread-head{display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap}.co.cw .cw-thread-head h2{font-size:1rem;font-weight:750}.co.cw .cw-thread-head p{margin-top:3px}.co.cw .cw-thread-count{font-size:.76rem;color:var(--co-muted);white-space:nowrap}
.co.cw .cw-thread-empty{font-size:.8rem;color:var(--co-muted);background:var(--co-soft);padding:14px;border-radius:8px}
.co.cw .cw-thread-list{display:grid;min-width:0;gap:6px}.co.cw .cw-thread-list:empty{display:none}
.co.cw .cw-thread-row{display:flex;align-items:center;gap:11px;min-width:0;padding:11px 12px;border:1px solid var(--co-line);border-radius:9px;text-decoration:none;color:var(--co-text);background:var(--co-surface)}
.co.cw .cw-thread-row.is-unread{background:var(--co-tint);border-inline-start:3px solid var(--co-accent)}.co.cw .cw-thread-row:hover{border-color:var(--co-ink)}
.co.cw .cw-thread-icon{display:grid;place-items:center;flex:none;width:34px;height:34px;color:var(--co-ink);border:1px solid var(--co-line);border-radius:8px;background:var(--co-surface)}.co.cw .cw-thread-icon .co-icon{width:18px;height:18px}
.co.cw .cw-thread-main{display:grid;gap:3px;flex:1;min-width:0}.co.cw .cw-thread-main>strong{font-size:.86rem;overflow-wrap:anywhere}.co.cw .cw-thread-main>small{font-size:.74rem;color:var(--co-muted);overflow-wrap:anywhere}
.co.cw .cw-thread-meta{display:flex;align-items:center;flex-wrap:wrap;gap:4px 8px;font-size:.7rem;color:var(--co-muted)}.co.cw .cw-thread-meta bdi{overflow-wrap:anywhere}.co.cw .cw-thread-type{color:var(--co-ink);font-weight:700}
.co.cw .cw-thread-end{display:flex;align-items:center;gap:9px;flex:none;color:var(--co-muted);font-size:.73rem}.co.cw .cw-thread-end .co-icon{width:17px;height:17px}
.co.cw .cw-legacy{display:grid;gap:6px;padding-top:12px;border-top:1px solid var(--co-line)}.co.cw .cw-legacy-row{display:flex;align-items:baseline;flex-wrap:wrap;gap:4px 12px;padding:10px 0;border-bottom:1px solid var(--co-line)}.co.cw .cw-legacy-row:last-child{border-bottom:0}.co.cw .cw-legacy-row strong{font-size:.83rem}.co.cw .cw-legacy-row time{font-size:.72rem;color:var(--co-muted)}.co.cw .cw-legacy-row p{flex-basis:100%;font-size:.83rem;overflow-wrap:anywhere}
@container co (max-width:550px){.co.cw .cw-thread-row{align-items:flex-start;flex-wrap:wrap;gap:8px;padding:10px}.co.cw .cw-thread-icon{width:30px;height:30px}.co.cw .cw-thread-main{flex:1 1 calc(100% - 45px)}.co.cw .cw-thread-end{width:100%;justify-content:space-between;padding-inline-start:38px}.co.cw .cw-top .cw-print{margin-inline-start:auto}.co.cw .cw-top [data-co-reply-action]{flex:1 1 100%}}


/* Phase 1 — visual refinement of the existing letter detail workspace. */
.co.cw {
    --cw-radius: 14px;
    --cw-pad: clamp(17px, 2cqw, 28px);
}
.co.cw .cw-top {
    gap: 8px;
    padding: 2px 2px 4px;
}
.co.cw .cw-back {
    min-height: 36px;
    padding: 5px 9px;
    border: 1px solid var(--co-line);
    border-radius: 8px;
    background: var(--co-surface);
    transition: background .15s, border-color .15s, color .15s;
}
.co.cw .cw-back:hover {
    background: var(--co-soft);
    border-color: var(--co-ink);
    text-decoration: none;
}
.co.cw .cw-workspace {
    grid-template-columns: minmax(0, 1.78fr) minmax(260px, .9fr);
    overflow: visible;
    border-radius: var(--cw-radius);
    box-shadow: var(--co-shadow);
}
.co.cw .cw-paper {
    gap: 0;
    padding: var(--cw-pad);
    border-radius: var(--cw-radius);
}
.co.cw .cw-letter-head {
    gap: 17px;
    padding-bottom: 20px;
}
.co.cw .cw-letter-tag {
    gap: 11px;
}
.co.cw .cw-letter-icon {
    width: 44px;
    height: 44px;
    border: 1px solid var(--co-line);
    border-radius: 11px;
    background: var(--co-tint);
    color: var(--co-ink);
}
.co.cw .cw-number {
    display: inline-flex;
    align-items: center;
    width: fit-content;
    margin-top: 3px;
    padding: 2px 8px;
    border: 1px solid var(--co-line);
    border-radius: 6px;
    background: var(--co-soft);
    color: var(--co-text);
    font-size: .75rem;
    line-height: 1.7;
}
.co.cw .cw-tags {
    gap: 6px;
}
.co.cw .cw-tags .co-pill {
    min-height: 26px;
    padding: 3px 9px;
    border: 1px solid var(--co-line);
    border-radius: 7px;
    background: var(--co-soft);
    color: var(--co-muted);
    font-size: .7rem;
    font-weight: 650;
}
.co.cw .cw-tags .co-pill.co-urgent {
    border-color: transparent;
    background: var(--co-danger-bg);
    color: var(--co-danger);
}
.co.cw .cw-tags .co-pill.co-important {
    border-color: transparent;
    background: var(--co-warn-bg);
    color: var(--co-warn);
}
.co.cw .cw-letter-head h1 {
    max-width: 62ch;
    font-size: clamp(1.2rem, 2.1cqw, 1.58rem);
    font-weight: 800;
    line-height: 1.75;
    letter-spacing: -.018em;
}
.co.cw .cw-parent-link {
    border-radius: 10px;
    padding: 11px 13px;
    background: var(--co-soft);
}
.co.cw .cw-parent-link:hover {
    background: var(--co-tint);
}
.co.cw .cw-author {
    gap: 11px;
    padding: 11px 13px;
    border: 1px solid var(--co-line);
    border-radius: 11px;
    background: var(--co-soft);
}
.co.cw .cw-avatar {
    width: 36px;
    height: 36px;
    border-color: var(--co-line);
    background: var(--co-surface);
    color: var(--co-ink);
}
.co.cw .cw-author strong {
    font-size: .84rem;
    font-weight: 750;
}
.co.cw .cw-author time {
    padding: 4px 8px;
    border: 1px solid var(--co-line);
    border-radius: 7px;
    background: var(--co-surface);
    font-size: .7rem;
    font-variant-numeric: tabular-nums;
}
.co.cw .co-meta {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 9px;
    padding: 16px 0;
    border-bottom: 1px solid var(--co-line);
}
.co.cw .co-meta > div {
    min-width: 0;
    padding: 10px 12px;
    border: 1px solid var(--co-line);
    border-radius: 10px;
    background: var(--co-soft);
}
.co.cw .co-meta dt {
    font-size: .7rem;
    font-weight: 600;
}
.co.cw .co-meta dd {
    margin-top: 4px;
    font-size: .8rem;
    font-weight: 700;
    line-height: 1.8;
}
.co.cw .co-body-area {
    gap: 11px;
    margin-top: 17px;
    padding: 17px 19px 19px;
    border: 1px solid var(--co-line);
    border-radius: 12px;
    background: var(--co-soft);
}
.co.cw .co-body-area h3 {
    color: var(--co-ink);
    font-size: .76rem;
    font-weight: 750;
}
.co.cw .co-letter-body {
    min-height: 145px;
    padding: 0;
    color: var(--co-text);
    font-size: .91rem;
    font-weight: 450;
    line-height: 2.25;
    text-align: right;
    overflow-wrap: anywhere;
}
.co.cw .co-files {
    gap: 9px;
    padding-top: 17px;
}
.co.cw .co-files h3 {
    font-size: .8rem;
    font-weight: 750;
}
.co.cw .co-files h3 .co-icon {
    color: var(--co-ink);
}
.co.cw .co-file {
    min-height: 46px;
    padding: 10px 12px;
    border-radius: 10px;
    background: var(--co-soft);
}
.co.cw .co-file:hover {
    background: var(--co-tint);
}
.co.cw .cw-side {
    align-self: start;
    gap: 15px;
    padding: 19px;
    border: 0;
    border-inline-start: 1px solid var(--co-line);
    border-start-start-radius: 0;
    border-end-start-radius: 0;
    border-start-end-radius: var(--cw-radius);
    border-end-end-radius: var(--cw-radius);
    background: var(--co-soft);
}
.co.cw .cw-side-top {
    padding-bottom: 12px;
    border-bottom: 1px solid var(--co-line);
}
.co.cw .cw-side-top h2 {
    font-size: .94rem;
    font-weight: 800;
}
.co.cw .cw-side-top > .cw-kicker {
    padding: 3px 8px;
    border: 1px solid var(--co-line);
    border-radius: 20px;
    background: var(--co-surface);
    font-size: .68rem;
}
.co.cw .cw-tools {
    gap: 7px;
}
.co.cw .cw-tools .co-button {
    min-height: 39px;
    border-radius: 8px;
    background: var(--co-surface);
    font-size: .73rem;
}
.co.cw .cw-tools .co-button:hover {
    background: var(--co-tint);
}
.co.cw .cw-tools .co-primary {
    min-height: 42px;
    background: var(--co-accent);
}
.co.cw .cw-tools .co-primary:hover {
    background: var(--co-accent-hover);
}
.co.cw .cw-tools .co-danger {
    color: var(--co-danger);
    border-color: color-mix(in srgb, var(--co-danger) 24%, var(--co-line));
    background: var(--co-danger-bg);
}
.co.cw .cw-side-section {
    gap: 11px;
    padding-top: 14px;
}
.co.cw .cw-side-section > summary {
    min-height: 36px;
    padding: 2px 0;
    border-radius: 7px;
    font-size: .8rem;
    font-weight: 750;
}
.co.cw .cw-side-section > summary:hover {
    color: var(--co-ink);
}
.co.cw .cw-side-section[open] > summary {
    color: var(--co-ink);
}
.co.cw .cw-side-section .co-input {
    min-height: 39px;
    border-radius: 8px;
    background: var(--co-surface);
    font-size: .77rem;
}
.co.cw .co-detail-status-form .co-button {
    min-width: 88px;
}
.co.cw .cw-help {
    font-size: .71rem;
    line-height: 1.8;
}
.co.cw .cw-side .co-receipt-panel {
    padding-top: 14px;
}


.co.cw .cw-top .co-button {
    min-height: 38px;
    border-radius: 8px;
}
.co.cw .cw-top .co-primary {
    box-shadow: 0 2px 5px rgb(33 103 128 / 12%);
}
.co.cw .cw-top .co-button:focus-visible {
    outline-offset: 3px;
}
@container co (max-width: 880px) {
    .co.cw .cw-workspace {
        grid-template-columns: minmax(0, 1fr);
    }
    .co.cw .cw-side {
        align-self: stretch;
        border-inline-start: 0;
        border-top: 1px solid var(--co-line);
        border-start-start-radius: 0;
        border-end-start-radius: var(--cw-radius);
        border-start-end-radius: 0;
        border-end-end-radius: var(--cw-radius);
    }
}
@container co (max-width: 620px) {
    .co.cw .cw-paper {
        padding: 16px;
    }
    .co.cw .cw-side {
        padding: 16px;
    }
    .co.cw .co-meta {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .co.cw .co-meta > div {
        padding: 9px 10px;
    }
    .co.cw .co-body-area {
        padding: 14px;
    }
}
@container co (max-width: 420px) {
    .co.cw .co-meta {
        grid-template-columns: minmax(0, 1fr);
    }
    .co.cw .cw-tools {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
@media (prefers-reduced-motion: reduce) {
    .co.cw .cw-back {
        transition: none;
    }
}



/* Phase 2 — visual refinement of shared replies and linked letters. */
.co.cw .cw-thread {
    gap: 16px;
    padding: var(--cw-pad);
    border-radius: var(--cw-radius);
    box-shadow: var(--co-shadow);
}
.co.cw .cw-thread-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding-bottom: 12px;
    border-bottom: 1px solid var(--co-line);
}
.co.cw .cw-thread-head h2 {
    position: relative;
    padding-inline-start: 13px;
    font-size: .98rem;
    font-weight: 800;
    line-height: 1.8;
}
.co.cw .cw-thread-head h2::before {
    content: "";
    position: absolute;
    inset-inline-start: 0;
    top: .42em;
    width: 4px;
    height: 18px;
    border-radius: 4px;
    background: var(--co-accent);
}
.co.cw .cw-thread-count {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 27px;
    min-height: 25px;
    padding: 2px 7px;
    border: 1px solid var(--co-line);
    border-radius: 7px;
    background: var(--co-soft);
    color: var(--co-muted);
    font-size: .7rem;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
}
.co.cw .cw-thread-empty {
    display: flex;
    align-items: center;
    gap: 10px;
    min-height: 68px;
    padding: 15px 16px;
    border: 1px dashed var(--co-line);
    border-radius: 11px;
    background: var(--co-soft);
    color: var(--co-muted);
    font-size: .78rem;
    line-height: 1.9;
}
.co.cw .cw-thread-empty::before {
    content: "—";
    display: grid;
    place-items: center;
    flex: 0 0 auto;
    width: 31px;
    height: 31px;
    border: 1px solid var(--co-line);
    border-radius: 9px;
    background: var(--co-surface);
    color: var(--co-muted);
    font-size: .95rem;
    font-weight: 700;
}
.co.cw #co-legacy-replies {
    display: grid;
    gap: 10px;
    padding: 14px;
    border: 1px solid var(--co-line);
    border-radius: 12px;
    background: var(--co-soft);
}
.co.cw #co-legacy-replies > h3 {
    padding-bottom: 9px;
    border-bottom: 1px solid var(--co-line);
    color: var(--co-ink);
    font-size: .82rem;
    font-weight: 800;
}
.co.cw .cw-legacy-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: baseline;
    gap: 6px 12px;
    padding: 12px 13px;
    border: 1px solid var(--co-line);
    border-radius: 10px;
    background: var(--co-surface);
}
.co.cw .cw-legacy-row strong {
    min-width: 0;
    color: var(--co-text);
    font-size: .8rem;
    font-weight: 750;
    overflow-wrap: anywhere;
}
.co.cw .cw-legacy-row time {
    color: var(--co-muted);
    font-size: .69rem;
    font-variant-numeric: tabular-nums;
}
.co.cw .cw-legacy-row p {
    grid-column: 1 / -1;
    margin-top: 2px;
    color: var(--co-text);
    font-size: .8rem;
    line-height: 2;
    overflow-wrap: anywhere;
}
.co.cw > .cw-thread > form.cw-legacy {
    display: grid;
    gap: 10px;
    margin: 0;
    padding: 15px;
    border: 1px solid var(--co-line);
    border-radius: 12px;
    background: var(--co-soft);
}
.co.cw > .cw-thread > form.cw-legacy > label {
    color: var(--co-text);
    font-size: .78rem;
    font-weight: 750;
}
.co.cw > .cw-thread > form.cw-legacy > textarea {
    min-height: 115px;
    padding: 11px 13px;
    border: 1px solid var(--co-line);
    border-radius: 9px;
    background: var(--co-surface);
    color: var(--co-text);
    font-size: .82rem;
    line-height: 1.9;
    resize: vertical;
}
.co.cw > .cw-thread > form.cw-legacy > textarea:focus {
    border-color: var(--co-ink);
    outline: 2px solid var(--co-tint);
    outline-offset: 1px;
}
.co.cw > .cw-thread > form.cw-legacy > .co-button {
    justify-self: end;
    min-height: 39px;
    padding-inline: 15px;
}
.co.cw .cw-thread-list {
    display: grid;
    gap: 9px;
}
.co.cw .cw-thread-row {
    display: grid;
    grid-template-columns: 39px minmax(0, 1fr) auto;
    align-items: center;
    gap: 12px;
    min-width: 0;
    padding: 13px 14px;
    border: 1px solid var(--co-line);
    border-radius: 11px;
    background: var(--co-surface);
    color: var(--co-text);
    text-decoration: none;
    transition: border-color .15s, background .15s, box-shadow .15s;
}
.co.cw .cw-thread-row:hover {
    border-color: var(--co-ink);
    background: var(--co-soft);
    color: var(--co-text);
    box-shadow: var(--co-shadow);
}
.co.cw .cw-thread-row:focus-visible {
    outline: 2px solid var(--co-ink);
    outline-offset: 2px;
}
.co.cw .cw-thread-row.is-unread {
    border-inline-start: 3px solid var(--co-accent);
    background: var(--co-tint);
}
.co.cw .cw-thread-icon {
    width: 39px;
    height: 39px;
    border: 1px solid var(--co-line);
    border-radius: 10px;
    background: var(--co-tint);
    color: var(--co-ink);
}
.co.cw .cw-thread-icon .co-icon {
    width: 19px;
    height: 19px;
}
.co.cw .cw-thread-row:not([data-co-linked-reply]) .cw-thread-icon {
    border-color: transparent;
    background: var(--co-warn-bg);
    color: var(--co-warn);
}
.co.cw .cw-thread-main {
    display: grid;
    gap: 5px;
    min-width: 0;
}
.co.cw .cw-thread-meta {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 5px 8px;
    color: var(--co-muted);
    font-size: .69rem;
    line-height: 1.7;
}
.co.cw .cw-thread-type {
    display: inline-flex;
    align-items: center;
    min-height: 22px;
    padding: 2px 7px;
    border: 1px solid var(--co-line);
    border-radius: 6px;
    background: var(--co-soft);
    color: var(--co-ink);
    font-size: .68rem;
    font-weight: 750;
}
.co.cw .cw-thread-main > strong {
    color: var(--co-text);
    font-size: .84rem;
    font-weight: 800;
    line-height: 1.8;
    overflow-wrap: anywhere;
}
.co.cw .cw-thread-main > small {
    display: block;
    color: var(--co-muted);
    font-size: .72rem;
    line-height: 1.8;
    overflow-wrap: anywhere;
}
.co.cw .cw-thread-end {
    display: flex;
    align-items: center;
    gap: 8px;
    flex: 0 0 auto;
    color: var(--co-muted);
    font-size: .7rem;
}
.co.cw .cw-thread-end time {
    padding: 4px 7px;
    border: 1px solid var(--co-line);
    border-radius: 7px;
    background: var(--co-soft);
    font-size: .68rem;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}
.co.cw .cw-thread-end .co-icon {
    width: 16px;
    height: 16px;
    color: var(--co-ink);
}
@container co (max-width: 620px) {
    .co.cw .cw-thread {
        padding: 16px;
    }
    .co.cw .cw-thread-row {
        grid-template-columns: 34px minmax(0, 1fr);
        align-items: start;
        gap: 8px 10px;
        padding: 11px;
    }
    .co.cw .cw-thread-icon {
        width: 34px;
        height: 34px;
    }
    .co.cw .cw-thread-main {
        gap: 4px;
    }
    .co.cw .cw-thread-end {
        grid-column: 2;
        justify-content: flex-start;
        width: auto;
        padding-inline-start: 0;
        margin-top: 1px;
    }
    .co.cw .cw-thread-end .co-icon {
        display: none;
    }
}
@container co (max-width: 420px) {
    .co.cw .cw-thread {
        padding: 13px;
    }
    .co.cw #co-legacy-replies {
        padding: 10px;
    }
    .co.cw .cw-legacy-row {
        grid-template-columns: minmax(0, 1fr);
        gap: 4px;
        padding: 10px;
    }
    .co.cw .cw-legacy-row p {
        grid-column: auto;
    }
    .co.cw > .cw-thread > form.cw-legacy {
        padding: 11px;
    }
    .co.cw > .cw-thread > form.cw-legacy > .co-button {
        width: 100%;
    }
}
@media (prefers-reduced-motion: reduce) {
    .co.cw .cw-thread-row {
        transition: none;
    }
}



/* Phase 3 — visual refinement of correspondence history and workflow. */
.co.cw .cw-tracking {
    border: 1px solid var(--co-line);
    border-radius: var(--cw-radius);
    background: var(--co-surface);
    box-shadow: var(--co-shadow);
}
.co.cw .cw-tracking-head {
    padding: 20px var(--cw-pad) 13px;
}
.co.cw .cw-tracking-head h2 {
    position: relative;
    padding-inline-start: 13px;
    font-size: .98rem;
    font-weight: 800;
    line-height: 1.8;
}
.co.cw .cw-tracking-head h2::before {
    content: "";
    position: absolute;
    inset-inline-start: 0;
    top: .42em;
    width: 4px;
    height: 18px;
    border-radius: 4px;
    background: var(--co-accent);
}
.co.cw .cw-tracking-head .cw-help {
    margin-top: 3px;
    font-size: .73rem;
}
.co.cw .cw-track-tabs {
    display: flex;
    align-items: stretch;
    gap: 7px;
    padding: 0 var(--cw-pad) 10px;
    border-bottom: 1px solid var(--co-line);
    overflow-x: auto;
    scrollbar-width: thin;
}
.co.cw .cw-track-tabs button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: 0 0 auto;
    gap: 7px;
    min-height: 39px;
    padding: 7px 11px;
    border: 1px solid transparent;
    border-radius: 8px;
    background: transparent;
    color: var(--co-muted);
    font-size: .75rem;
    font-weight: 650;
    line-height: 1.6;
    white-space: nowrap;
    transition: color .15s, background .15s, border-color .15s;
}
.co.cw .cw-track-tabs button .co-icon {
    width: 16px;
    height: 16px;
}
.co.cw .cw-track-tabs button:hover {
    border-color: var(--co-line);
    background: var(--co-soft);
    color: var(--co-text);
}
.co.cw .cw-track-tabs button[aria-selected="true"] {
    border-color: var(--co-line);
    background: var(--co-tint);
    color: var(--co-ink);
    font-weight: 800;
}
.co.cw .cw-track-tabs button span {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 22px;
    min-height: 21px;
    padding: 1px 6px;
    border: 1px solid var(--co-line);
    border-radius: 6px;
    background: var(--co-surface);
    color: var(--co-muted);
    font-size: .67rem;
    font-weight: 750;
    font-variant-numeric: tabular-nums;
}
.co.cw .cw-track-tabs button[aria-selected="true"] span {
    border-color: transparent;
    background: var(--co-accent);
    color: #fff;
}
.co.cw .cw-track-tabs button:focus-visible {
    outline: 2px solid var(--co-ink);
    outline-offset: 2px;
}
.co.cw .cw-track-content {
    min-width: 0;
    padding: 20px var(--cw-pad) 23px;
}
.co.cw .cw-track-content > [data-cw-panel] {
    display: grid;
    gap: 13px;
    min-width: 0;
}
.co.cw .cw-track-content .cw-fallback-title {
    margin: 0;
    color: var(--co-ink);
    font-size: .82rem;
    font-weight: 800;
    line-height: 1.8;
}
.co.cw .cw-tracking:not(.cw-enhanced) [data-cw-panel] + [data-cw-panel] {
    margin-top: 22px;
    padding-top: 18px;
    border-top: 1px solid var(--co-line);
}

/* Event history timeline */
.co.cw #cw-events .co-timeline {
    display: grid;
    gap: 0;
    max-width: 100%;
    padding: 2px 0;
    margin: 0;
    list-style: none;
}
.co.cw #cw-events .co-timeline li {
    position: relative;
    display: grid;
    grid-template-columns: 17px minmax(0, 1fr);
    gap: 11px;
    min-width: 0;
    padding: 0 0 13px;
    overflow-wrap: anywhere;
}
.co.cw #cw-events .co-timeline li:last-child {
    padding-bottom: 0;
}
.co.cw #cw-events .co-timeline li:not(:last-child)::before {
    content: "";
    position: absolute;
    inset-inline-start: 7px;
    top: 17px;
    bottom: 0;
    border-inline-start: 1px solid var(--co-line);
}
.co.cw #cw-events .co-timeline-dot {
    position: relative;
    z-index: 1;
    width: 15px;
    height: 15px;
    margin-top: 13px;
    border: 3px solid var(--co-accent);
    border-radius: 50%;
    background: var(--co-surface);
    box-shadow: 0 0 0 3px var(--co-tint);
}
.co.cw #cw-events .co-timeline li > div:last-child {
    display: grid;
    gap: 7px;
    min-width: 0;
    padding: 12px 14px;
    border: 1px solid var(--co-line);
    border-radius: 11px;
    background: var(--co-soft);
}
.co.cw #cw-events .co-timeline strong {
    color: var(--co-text);
    font-size: .82rem;
    font-weight: 800;
    line-height: 1.8;
}
.co.cw #cw-events .co-timeline small {
    display: inline-flex;
    align-items: center;
    width: fit-content;
    max-width: 100%;
    margin: 0;
    padding: 3px 8px;
    border: 1px solid var(--co-line);
    border-radius: 6px;
    background: var(--co-surface);
    color: var(--co-muted);
    font-size: .68rem;
    line-height: 1.7;
    overflow-wrap: anywhere;
}
.co.cw #cw-events .co-timeline p {
    margin: 0;
    color: var(--co-text);
    font-size: .77rem;
    line-height: 1.95;
    overflow-wrap: anywhere;
}
.co.cw #cw-events .co-timeline p.co-pre {
    padding: 9px 11px;
    border-inline-start: 2px solid var(--co-line);
    border-radius: 7px;
    background: var(--co-surface);
    white-space: pre-wrap;
}
.co.cw #cw-events .co-timeline p a {
    color: var(--co-ink);
    font-weight: 700;
    text-decoration: none;
}
.co.cw #cw-events .co-timeline p a:hover {
    text-decoration: underline;
}
.co.cw #cw-events .co-timeline:empty::after {
    content: "هنوز رویدادی برای این نامه ثبت نشده است.";
    display: block;
    padding: 16px;
    border: 1px dashed var(--co-line);
    border-radius: 10px;
    background: var(--co-soft);
    color: var(--co-muted);
    font-size: .77rem;
}

/* Read receipts and personal action status */
.co.cw #cw-people .co-table-wrap {
    overflow: hidden;
    border: 1px solid var(--co-line);
    border-radius: 11px;
    background: var(--co-surface);
}
.co.cw #cw-people .co-table {
    width: 100%;
    margin: 0;
    border-collapse: separate;
    border-spacing: 0;
}
.co.cw #cw-people .co-table thead {
    background: var(--co-soft);
}
.co.cw #cw-people .co-table th {
    padding: 12px 14px;
    border-bottom: 1px solid var(--co-line);
    color: var(--co-muted);
    font-size: .71rem;
    font-weight: 800;
    text-align: right;
    white-space: nowrap;
}
.co.cw #cw-people .co-table td {
    padding: 12px 14px;
    border-bottom: 1px solid var(--co-line);
    color: var(--co-text);
    font-size: .77rem;
    line-height: 1.8;
    vertical-align: middle;
}
.co.cw #cw-people .co-table tbody tr:last-child td {
    border-bottom: 0;
}
.co.cw #cw-people .co-table tbody tr:hover td {
    background: var(--co-soft);
}
.co.cw #cw-people .co-table td:first-child {
    font-weight: 750;
}
.co.cw #cw-people .co-detail-read {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    max-width: 100%;
    padding: 4px 8px;
    border: 1px solid var(--co-line);
    border-radius: 7px;
    background: var(--co-soft);
    color: var(--co-muted);
    font-size: .7rem;
    line-height: 1.7;
}
.co.cw #cw-people .co-detail-read.is-read {
    border-color: transparent;
    background: var(--co-success-bg);
    color: var(--co-success);
}
.co.cw #cw-people .co-detail-read .co-icon {
    width: 15px;
    height: 15px;
}
.co.cw #cw-people .co-detail-state {
    min-height: 25px;
    padding: 3px 9px;
    border: 1px solid transparent;
    border-radius: 7px;
    font-size: .69rem;
    font-weight: 750;
}

/* Referral cards and their action forms */
.co.cw #cw-referrals .co-referral {
    display: grid;
    gap: 11px;
    min-width: 0;
    padding: 15px 16px;
    border: 1px solid var(--co-line);
    border-inline-start: 3px solid var(--co-ink);
    border-radius: 11px;
    background: var(--co-surface);
    box-shadow: var(--co-shadow);
    scroll-margin-top: 90px;
}
.co.cw #cw-referrals .co-section-heading {
    align-items: center;
    gap: 8px 12px;
}
.co.cw #cw-referrals .co-section-heading > strong {
    min-width: 0;
    color: var(--co-text);
    font-size: .81rem;
    font-weight: 800;
    line-height: 1.8;
    overflow-wrap: anywhere;
}
.co.cw #cw-referrals .co-referral > small {
    display: block;
    color: var(--co-muted);
    font-size: .7rem;
    line-height: 1.9;
    overflow-wrap: anywhere;
}
.co.cw #cw-referrals .co-referral > small a {
    color: var(--co-ink);
    font-weight: 700;
    text-decoration: none;
}
.co.cw #cw-referrals .co-referral > small a:hover {
    text-decoration: underline;
}
.co.cw #cw-referrals .co-referral > p.co-pre {
    margin: 0;
    padding: 10px 12px;
    border: 1px solid var(--co-line);
    border-radius: 8px;
    background: var(--co-soft);
    color: var(--co-text);
    font-size: .77rem;
    line-height: 1.95;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
.co.cw #cw-referrals .co-referral .co-notice {
    margin: 0;
    padding: 11px 12px;
    border: 1px solid var(--co-line);
    border-radius: 9px;
    background: var(--co-success-bg);
    color: var(--co-success);
    font-size: .76rem;
    line-height: 1.9;
}
.co.cw #cw-referrals .co-referral .co-stack {
    display: grid;
    gap: 9px;
    padding-top: 11px;
    border-top: 1px solid var(--co-line);
}
.co.cw #cw-referrals .co-referral .co-input {
    min-height: 39px;
    border-radius: 8px;
    background: var(--co-soft);
    font-size: .77rem;
}
.co.cw #cw-referrals .co-referral textarea.co-input {
    min-height: 90px;
}
.co.cw #cw-referrals .co-referral .co-button {
    justify-self: start;
    min-height: 37px;
    padding: 6px 12px;
    font-size: .74rem;
}
.co.cw #cw-referrals > .co-muted {
    padding: 15px;
    border: 1px dashed var(--co-line);
    border-radius: 10px;
    background: var(--co-soft);
}

/* Preserved letter versions */
.co.cw #cw-versions > .co-muted {
    margin: 0;
    color: var(--co-muted);
    font-size: .74rem;
    line-height: 1.9;
}
.co.cw #cw-versions .co-version {
    display: block;
    min-width: 0;
    padding: 0;
    border: 1px solid var(--co-line);
    border-radius: 11px;
    background: var(--co-surface);
    overflow: hidden;
}
.co.cw #cw-versions .co-version > summary {
    display: flex;
    align-items: center;
    gap: 7px 12px;
    min-height: 49px;
    padding: 10px 14px;
    background: var(--co-soft);
    color: var(--co-text);
    font-size: .78rem;
    font-weight: 800;
    line-height: 1.8;
}
.co.cw #cw-versions .co-version > summary:hover {
    color: var(--co-ink);
}
.co.cw #cw-versions .co-version[open] {
    border-color: var(--co-ink);
}
.co.cw #cw-versions .co-version[open] > summary {
    border-bottom: 1px solid var(--co-line);
    background: var(--co-tint);
    color: var(--co-ink);
}
.co.cw #cw-versions .co-version-content {
    display: grid;
    gap: 10px;
    min-width: 0;
    padding: 15px;
}
.co.cw #cw-versions .co-version-content > strong {
    color: var(--co-text);
    font-size: .85rem;
    font-weight: 800;
    line-height: 1.8;
    overflow-wrap: anywhere;
}
.co.cw #cw-versions .co-version-content > p:not(.co-pre) {
    margin: 0;
    color: var(--co-muted);
    font-size: .73rem;
    line-height: 1.8;
}
.co.cw #cw-versions .co-version-content > p.co-pre {
    margin: 0;
    padding: 12px 13px;
    border: 1px solid var(--co-line);
    border-radius: 9px;
    background: var(--co-soft);
    color: var(--co-text);
    font-size: .79rem;
    line-height: 2;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
.co.cw #cw-versions .co-version-content .co-file {
    margin: 0;
}

/* Small-screen history panels */
@container co (max-width: 620px) {
    .co.cw .cw-tracking-head {
        padding: 16px 16px 10px;
    }
    .co.cw .cw-track-tabs {
        gap: 5px;
        padding: 0 16px 9px;
    }
    .co.cw .cw-track-tabs button {
        min-height: 37px;
        padding: 6px 9px;
        font-size: .72rem;
    }
    .co.cw .cw-track-content {
        padding: 16px;
    }
    .co.cw #cw-people .co-table-wrap {
        overflow: visible;
        border: 0;
        background: transparent;
    }
    .co.cw #cw-people .co-table,
    .co.cw #cw-people .co-table tbody,
    .co.cw #cw-people .co-table tr {
        display: block;
        width: 100%;
    }
    .co.cw #cw-people .co-table thead {
        display: none;
    }
    .co.cw #cw-people .co-table tr {
        margin-bottom: 9px;
        padding: 7px 10px;
        border: 1px solid var(--co-line);
        border-radius: 10px;
        background: var(--co-soft);
    }
    .co.cw #cw-people .co-table tr:last-child {
        margin-bottom: 0;
    }
    .co.cw #cw-people .co-table td {
        display: grid;
        grid-template-columns: minmax(82px, 30%) minmax(0, 1fr);
        gap: 8px;
        padding: 7px 2px;
        border: 0;
        background: transparent;
        text-align: right;
        overflow-wrap: anywhere;
    }
    .co.cw #cw-people .co-table td::before {
        content: attr(data-label);
        color: var(--co-muted);
        font-size: .69rem;
        font-weight: 600;
    }
    .co.cw #cw-events .co-timeline li {
        grid-template-columns: 15px minmax(0, 1fr);
        gap: 9px;
        padding-bottom: 11px;
    }
    .co.cw #cw-events .co-timeline li:not(:last-child)::before {
        inset-inline-start: 6px;
    }
    .co.cw #cw-events .co-timeline-dot {
        width: 13px;
        height: 13px;
        margin-top: 13px;
    }
    .co.cw #cw-events .co-timeline li > div:last-child {
        padding: 11px 12px;
    }
    .co.cw #cw-referrals .co-referral {
        padding: 12px;
    }
    .co.cw #cw-versions .co-version > summary {
        padding: 9px 11px;
        font-size: .74rem;
    }
    .co.cw #cw-versions .co-version-content {
        padding: 12px;
    }
}
@container co (max-width: 420px) {
    .co.cw .cw-track-tabs {
        overflow-x: auto;
        flex-wrap: nowrap;
        scrollbar-width: thin;
    }
    .co.cw .cw-track-tabs button {
        flex: 0 0 auto;
    }
    .co.cw #cw-events .co-timeline li > div:last-child {
        padding: 10px;
    }
    .co.cw #cw-people .co-table td {
        grid-template-columns: minmax(72px, 28%) minmax(0, 1fr);
        gap: 6px;
    }
    .co.cw #cw-referrals .co-referral .co-button {
        width: 100%;
        justify-self: stretch;
    }
}
@media (prefers-reduced-motion: reduce) {
    .co.cw .cw-track-tabs button {
        transition: none;
    }
}


/* Phase 1 — polished letter identity, readable document and clear action rail. */
.co.cw {
    --cw-radius: 16px;
    --cw-pad: clamp(18px, 2.2cqw, 30px);
    --cw-header-wash: #f0f7f8;
    --cw-action-wash: #f2f7f9;
    --cw-blue-bg: #edf5fa;
    --cw-blue-fg: #28658d;
    --cw-green-bg: #eaf6f1;
    --cw-green-fg: #21735f;
    --cw-amber-bg: #fff5e7;
    --cw-amber-fg: #95651d;
    --cw-violet-bg: #f3effb;
    --cw-violet-fg: #7153a1;
}
html[data-app-theme="dark"] .co.cw {
    --cw-header-wash: #1b3039;
    --cw-action-wash: #192a33;
    --cw-blue-bg: #203b4e;
    --cw-blue-fg: #a6d9f4;
    --cw-green-bg: #1e403a;
    --cw-green-fg: #9ad8c4;
    --cw-amber-bg: #453a29;
    --cw-amber-fg: #f3c477;
    --cw-violet-bg: #392f4b;
    --cw-violet-fg: #c4b1f0;
}
.co.cw .cw-top {
    min-height: 48px;
    padding: 5px 8px;
    border: 1px solid var(--co-line);
    border-radius: 12px;
    background: var(--co-surface);
    box-shadow: var(--co-shadow);
}
.co.cw .cw-back {
    min-height: 35px;
    padding: 6px 10px;
    border: 1px solid transparent;
    border-radius: 8px;
    background: var(--co-soft);
    transition: background .16s, border-color .16s, color .16s;
}
.co.cw .cw-back:hover {
    border-color: var(--co-line);
    background: var(--co-tint);
    color: var(--co-ink);
    text-decoration: none;
}
.co.cw .cw-top .co-button {
    min-height: 36px;
    padding: 6px 11px;
    border-radius: 8px;
    font-size: .75rem;
}
.co.cw .cw-top .cw-top-primary {
    box-shadow: 0 3px 9px rgb(23 103 120 / 15%);
}
.co.cw .cw-workspace {
    grid-template-columns: minmax(0, 1.72fr) minmax(265px, .82fr);
    overflow: hidden;
    border-color: var(--co-line);
    border-radius: 16px;
    box-shadow: 0 5px 22px rgb(23 39 55 / 4%);
}
.co.cw .cw-paper {
    padding: clamp(17px, 2cqw, 27px);
}
.co.cw .cw-letter-head {
    position: relative;
    isolation: isolate;
    gap: 18px;
    padding: clamp(17px, 2cqw, 25px);
    border: 1px solid var(--co-line);
    border-radius: 14px;
    background: linear-gradient(125deg, var(--co-surface) 0%, var(--cw-header-wash) 100%);
    overflow: hidden;
}
.co.cw .cw-letter-head::before {
    content: "";
    position: absolute;
    z-index: -1;
    inset-block: 0;
    inset-inline-start: 0;
    width: 4px;
    background: linear-gradient(180deg, var(--co-accent), #319b91);
}
.co.cw .cw-letter-overview {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    min-width: 0;
}
.co.cw .cw-letter-tag {
    display: flex;
    align-items: center;
    gap: 11px;
    min-width: 0;
    flex-wrap: nowrap;
}
.co.cw .cw-letter-ident {
    display: grid;
    gap: 2px;
    min-width: 0;
}
.co.cw .cw-letter-icon {
    width: 46px;
    height: 46px;
    border: 1px solid var(--co-line);
    border-radius: 13px;
    background: var(--cw-blue-bg);
    color: var(--cw-blue-fg);
}
.co.cw .cw-letter-icon .co-icon {
    width: 23px;
    height: 23px;
}
.co.cw .cw-number {
    display: inline-flex;
    align-items: center;
    width: fit-content;
    min-height: 25px;
    margin-top: 2px;
    padding: 2px 9px;
    border: 1px solid var(--co-line);
    border-radius: 7px;
    background: var(--co-surface);
    color: var(--co-text);
    font-size: .75rem;
    font-weight: 800;
    line-height: 1.5;
    direction: ltr;
    unicode-bidi: isolate;
}
.co.cw .cw-tags {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 7px;
    margin-inline-start: auto;
}
.co.cw .cw-tags .co-pill {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    min-height: 28px;
    padding: 4px 10px;
    border: 1px solid var(--co-line);
    border-radius: 8px;
    background: var(--co-surface);
    color: var(--co-muted);
    font-size: .7rem;
    font-weight: 750;
}
.co.cw .cw-tags .co-pill.co-urgent {
    border-color: transparent;
    background: var(--co-danger-bg);
    color: var(--co-danger);
}
.co.cw .cw-tags .co-pill.co-important {
    border-color: transparent;
    background: var(--cw-amber-bg);
    color: var(--cw-amber-fg);
}
.co.cw .cw-letter-status--closed,
.co.cw .cw-letter-status--completed,
.co.cw .cw-letter-status--answered {
    border-color: transparent !important;
    background: var(--co-success-bg) !important;
    color: var(--co-success) !important;
}
.co.cw .cw-letter-status--pending {
    border-color: transparent !important;
    background: var(--co-warn-bg) !important;
    color: var(--co-warn) !important;
}
.co.cw .cw-letter-status--reviewing,
.co.cw .cw-letter-status--sent {
    border-color: transparent !important;
    background: var(--cw-blue-bg) !important;
    color: var(--cw-blue-fg) !important;
}
.co.cw .cw-status-dot,
.co.cw .cw-side-state > span {
    width: 7px;
    height: 7px;
    flex: 0 0 auto;
    border-radius: 50%;
    background: currentColor;
    box-shadow: 0 0 0 3px color-mix(in srgb, currentColor 14%, transparent);
}
.co.cw .cw-letter-title-wrap {
    display: grid;
    gap: 4px;
    min-width: 0;
    padding-top: 2px;
}
.co.cw .cw-subject-label {
    color: var(--co-muted);
    font-size: .7rem;
    font-weight: 750;
}
.co.cw .cw-letter-head h1 {
    max-width: 58ch;
    color: var(--co-text);
    font-size: clamp(1.25rem, 2.2cqw, 1.72rem);
    font-weight: 850;
    line-height: 1.7;
    letter-spacing: -.025em;
}
.co.cw .cw-parent-link {
    border-color: var(--co-line);
    border-radius: 11px;
    background: var(--co-surface);
}
.co.cw .cw-author {
    gap: 10px;
    min-height: 58px;
    padding: 10px 12px;
    border: 1px solid var(--co-line);
    border-radius: 11px;
    background: var(--co-surface);
}
.co.cw .cw-avatar {
    width: 37px;
    height: 37px;
    border: 1px solid var(--co-line);
    background: var(--cw-blue-bg);
    color: var(--cw-blue-fg);
}
.co.cw .cw-author strong {
    color: var(--co-text);
    font-size: .82rem;
    font-weight: 800;
}
.co.cw .cw-author time {
    margin-inline-start: auto;
    padding: 4px 8px;
    border: 1px solid var(--co-line);
    border-radius: 7px;
    background: var(--co-soft);
    color: var(--co-muted);
    font-size: .69rem;
    font-variant-numeric: tabular-nums;
}
.co.cw .co-meta.cw-meta-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 9px;
    padding: 15px 0 0;
    border: 0;
}
.co.cw .cw-meta-card {
    display: grid;
    align-content: start;
    gap: 8px;
    min-width: 0;
    min-height: 86px;
    padding: 11px 12px;
    border: 1px solid var(--co-line);
    border-radius: 11px;
    background: var(--co-surface);
}
.co.cw .cw-meta-card dt {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
    color: var(--co-muted);
    font-size: .7rem;
    font-weight: 700;
}
.co.cw .cw-meta-icon {
    display: grid;
    place-items: center;
    width: 28px;
    height: 28px;
    flex: 0 0 auto;
    border-radius: 8px;
    background: var(--cw-blue-bg);
    color: var(--cw-blue-fg);
}
.co.cw .cw-meta-icon .co-icon {
    width: 15px;
    height: 15px;
}
.co.cw .cw-meta-card--to .cw-meta-icon {
    background: var(--cw-blue-bg);
    color: var(--cw-blue-fg);
}
.co.cw .cw-meta-card--cc .cw-meta-icon {
    background: var(--cw-violet-bg);
    color: var(--cw-violet-fg);
}
.co.cw .cw-meta-card--due .cw-meta-icon {
    background: var(--cw-amber-bg);
    color: var(--cw-amber-fg);
}
.co.cw .cw-meta-card--status .cw-meta-icon {
    background: var(--cw-green-bg);
    color: var(--cw-green-fg);
}
.co.cw .cw-meta-card dd {
    min-width: 0;
    margin: 0;
    color: var(--co-text);
    font-size: .78rem;
    font-weight: 800;
    line-height: 1.85;
    overflow-wrap: anywhere;
}
.co.cw .co-body-area.cw-body-card {
    display: grid;
    gap: 15px;
    min-width: 0;
    margin-top: 17px;
    padding: 18px 19px 20px;
    border: 1px solid var(--co-line);
    border-inline-start: 3px solid var(--co-accent);
    border-radius: 12px;
    background: var(--co-surface);
}
.co.cw .cw-body-heading {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
    padding-bottom: 12px;
    border-bottom: 1px solid var(--co-line);
}
.co.cw .cw-body-icon {
    display: grid;
    place-items: center;
    width: 36px;
    height: 36px;
    flex: 0 0 auto;
    border: 1px solid var(--co-line);
    border-radius: 10px;
    background: var(--cw-green-bg);
    color: var(--cw-green-fg);
}
.co.cw .cw-body-icon .co-icon {
    width: 18px;
    height: 18px;
}
.co.cw .cw-body-heading > div {
    display: grid;
    gap: 1px;
    min-width: 0;
}
.co.cw .cw-body-heading h3 {
    color: var(--co-text);
    font-size: .82rem;
    font-weight: 850;
}
.co.cw .cw-body-caption {
    color: var(--co-muted);
    font-size: .68rem;
}
.co.cw .co-body-area .co-letter-body {
    min-height: 120px;
    padding: 0;
    color: var(--co-text);
    font-size: .9rem;
    font-weight: 450;
    line-height: 2.2;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
.co.cw .co-files.cw-attachments-card {
    display: grid;
    gap: 9px;
    margin-top: 15px;
    padding: 15px;
    border: 1px solid var(--co-line);
    border-radius: 12px;
    background: var(--co-soft);
}
.co.cw .cw-attachments-card h3 {
    display: flex;
    align-items: center;
    gap: 8px;
    color: var(--co-text);
    font-size: .78rem;
    font-weight: 800;
}
.co.cw .cw-attachments-card h3 > .co-icon {
    width: 18px;
    height: 18px;
    color: var(--cw-violet-fg);
}
.co.cw .cw-attachments-card .co-file {
    min-height: 44px;
    border-radius: 9px;
    background: var(--co-surface);
}
.co.cw .cw-attachments-card .co-file:hover {
    border-color: var(--co-accent);
    background: var(--cw-header-wash);
}
.co.cw .cw-side {
    position: relative;
    gap: 15px;
    padding: clamp(17px, 2cqw, 25px);
    border: 0;
    border-inline-start: 1px solid var(--co-line);
    border-start-start-radius: 0;
    border-end-start-radius: 0;
    border-start-end-radius: 0;
    border-end-end-radius: 0;
    background: linear-gradient(160deg, var(--cw-action-wash), var(--co-soft));
}
.co.cw .cw-side-top {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 10px;
    padding-bottom: 13px;
    border-bottom: 1px solid var(--co-line);
}
.co.cw .cw-side-heading {
    display: grid;
    gap: 3px;
    min-width: 0;
}
.co.cw .cw-side-heading h2 {
    color: var(--co-text);
    font-size: .95rem;
    font-weight: 850;
}
.co.cw .cw-side-heading .cw-help {
    font-size: .68rem;
}
.co.cw .cw-side-state {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    flex: 0 0 auto;
    min-height: 28px;
    padding: 4px 9px;
    border: 1px solid var(--co-line);
    border-radius: 8px;
    background: var(--co-surface);
    color: var(--co-muted);
    font-size: .69rem;
    font-weight: 800;
}
.co.cw .cw-side-state.is-open {
    border-color: transparent;
    background: var(--cw-green-bg);
    color: var(--cw-green-fg);
}
.co.cw .cw-side-state.is-closed {
    border-color: transparent;
    background: var(--co-soft);
    color: var(--co-muted);
}
.co.cw .cw-side-state > span {
    width: 6px;
    height: 6px;
}
.co.cw .cw-tools {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 8px;
}
.co.cw .cw-tools .co-button {
    display: flex;
    justify-content: flex-start;
    width: 100%;
    min-height: 42px;
    padding: 8px 11px;
    border-radius: 9px;
    font-size: .75rem;
    text-align: right;
}
.co.cw .cw-tools .co-button .co-icon {
    width: 17px;
    height: 17px;
}
.co.cw .cw-tools .cw-action-primary {
    min-height: 48px;
    justify-content: flex-start;
    gap: 9px;
    border-color: var(--co-accent);
    background: var(--co-accent);
    color: #fff;
    box-shadow: 0 3px 10px rgb(23 103 120 / 13%);
}
.co.cw .cw-tools .cw-action-primary:hover {
    border-color: var(--co-accent-hover);
    background: var(--co-accent-hover);
    color: #fff;
}
.co.cw .cw-tools .cw-action-primary small {
    margin-inline-start: auto;
    color: rgb(255 255 255 / 78%);
    font-size: .65rem;
    font-weight: 550;
}
.co.cw .cw-tools .cw-action-archive {
    background: var(--co-surface);
}
.co.cw .cw-tools .cw-action-danger {
    border-color: color-mix(in srgb, var(--co-danger) 22%, var(--co-line));
    background: var(--co-danger-bg);
    color: var(--co-danger);
}
.co.cw .cw-tools .cw-action-danger:hover {
    border-color: var(--co-danger);
    background: var(--co-danger-bg);
}
.co.cw .cw-side-section {
    padding-top: 15px;
    border-top: 1px solid var(--co-line);
}
.co.cw .cw-side-section > summary {
    min-height: 38px;
    padding: 4px 7px;
    border-radius: 8px;
    color: var(--co-text);
    font-size: .78rem;
    font-weight: 800;
}
.co.cw .cw-side-section > summary:hover {
    background: var(--co-tint);
    color: var(--co-ink);
}
.co.cw .cw-side-section[open] > summary {
    color: var(--co-ink);
}
.co.cw .cw-side-section .co-input {
    border-radius: 9px;
}
.co.cw .co-detail-status-form .co-button {
    min-height: 39px;
}
.co.cw .cw-side .co-receipt-panel {
    border-top-color: var(--co-line);
}
.co.cw .cw-top .co-button:focus-visible,
.co.cw .cw-back:focus-visible,
.co.cw .cw-tools .co-button:focus-visible,
.co.cw .cw-side-section > summary:focus-visible,
.co.cw .co-input:focus-visible {
    outline: 2px solid var(--co-accent);
    outline-offset: 3px;
}
@container co (max-width: 880px) {
    .co.cw .cw-workspace {
        grid-template-columns: minmax(0, 1fr);
    }
    .co.cw .cw-side {
        border-inline-start: 0;
        border-top: 1px solid var(--co-line);
    }
    .co.cw .cw-tools {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .co.cw .cw-tools .cw-action-primary {
        grid-column: 1 / -1;
    }
}
@container co (max-width: 620px) {
    .co.cw .cw-top {
        gap: 7px;
        padding: 6px;
    }
    .co.cw .cw-letter-overview {
        align-items: flex-start;
        flex-direction: column;
    }
    .co.cw .cw-tags {
        margin-inline-start: 0;
        justify-content: flex-start;
        flex-wrap: wrap;
    }
    .co.cw .cw-letter-head {
        padding: 16px;
    }
    .co.cw .cw-author {
        align-items: flex-start;
        flex-wrap: wrap;
    }
    .co.cw .cw-author time {
        flex-basis: 100%;
        margin-inline-start: 47px;
    }
    .co.cw .co-meta.cw-meta-grid {
        gap: 8px;
    }
    .co.cw .cw-meta-card {
        min-height: 78px;
        padding: 10px;
    }
    .co.cw .co-body-area.cw-body-card {
        padding: 14px;
    }
    .co.cw .cw-side {
        padding: 16px;
    }
}
@container co (max-width: 420px) {
    .co.cw .co-meta.cw-meta-grid {
        grid-template-columns: minmax(0, 1fr);
    }
    .co.cw .cw-tools {
        grid-template-columns: minmax(0, 1fr);
    }
    .co.cw .cw-top .cw-top-print {
        margin-inline-start: auto;
    }
}
@media (prefers-reduced-motion: reduce) {
    .co.cw .cw-back,
    .co.cw .cw-tools .co-button {
        transition: none;
    }
}
@media print {
    .co.cw .cw-letter-head {
        border: 0;
        background: #fff !important;
        padding: 0 0 18px !important;
    }
    .co.cw .cw-letter-head::before {
        display: none;
    }
    .co.cw .cw-meta-card,
    .co.cw .cw-body-card,
    .co.cw .cw-attachments-card {
        break-inside: avoid;
    }
}


/* Phase 2 — shared conversation composer and message bubbles. */
.co.cw .cw-legacy {
    display: grid;
    gap: 10px;
    min-width: 0;
}
.co.cw #co-legacy-replies {
    gap: 12px;
    padding: 15px;
    border: 1px solid var(--co-line);
    border-radius: 13px;
    background: var(--co-soft);
}
.co.cw #co-legacy-replies > h3 {
    display: flex;
    align-items: center;
    gap: 8px;
    padding-bottom: 11px;
    border-bottom: 1px solid var(--co-line);
}
.co.cw #co-legacy-replies > h3::before {
    content: "";
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--co-success);
    box-shadow: 0 0 0 4px var(--co-success-bg);
}
.co.cw .cw-legacy-row {
    display: grid;
    gap: 9px;
    width: fit-content;
    max-width: min(88%, 780px);
    min-width: min(250px, 100%);
    margin-inline-end: auto;
    padding: 12px 14px;
    border: 1px solid var(--co-line);
    border-radius: 13px 13px 13px 5px;
    background: var(--co-surface);
    box-shadow: 0 2px 7px rgb(23 39 55 / 3%);
}
.co.cw .cw-legacy-row.is-mine {
    margin-inline-start: auto;
    margin-inline-end: 0;
    border-color: color-mix(in srgb, var(--co-success) 20%, var(--co-line));
    border-radius: 13px 13px 5px 13px;
    background: var(--co-success-bg);
}
.co.cw .cw-legacy-meta {
    display: flex;
    align-items: center;
    gap: 9px;
    min-width: 0;
}
.co.cw .cw-message-avatar {
    display: grid;
    place-items: center;
    width: 31px;
    height: 31px;
    flex: 0 0 auto;
    border: 1px solid var(--co-line);
    border-radius: 9px;
    background: var(--co-soft);
    color: var(--co-ink);
}
.co.cw .cw-message-avatar .co-icon {
    width: 16px;
    height: 16px;
}
.co.cw .cw-message-author {
    display: grid;
    gap: 1px;
    min-width: 0;
}
.co.cw .cw-message-author strong {
    color: var(--co-text);
    font-size: .77rem;
    font-weight: 800;
    overflow-wrap: anywhere;
}
.co.cw .cw-message-author small {
    color: var(--co-muted);
    font-size: .64rem;
}
.co.cw .cw-legacy-meta time {
    margin-inline-start: auto;
    color: var(--co-muted);
    font-size: .65rem;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}
.co.cw .cw-legacy-row > p {
    margin: 0;
    color: var(--co-text);
    font-size: .8rem;
    line-height: 2;
    overflow-wrap: anywhere;
}
.co.cw .cw-reply-composer {
    display: grid;
    gap: 14px;
    min-width: 0;
    margin: 0;
    padding: 17px;
    border: 1px solid var(--co-line);
    border-radius: 14px;
    background: var(--co-surface);
    box-shadow: 0 3px 14px rgb(23 39 55 / 4%);
}
.co.cw .cw-reply-composer-head {
    display: flex;
    align-items: center;
    gap: 11px;
    min-width: 0;
}
.co.cw .cw-reply-composer-icon {
    display: grid;
    place-items: center;
    width: 40px;
    height: 40px;
    flex: 0 0 auto;
    border: 1px solid var(--co-line);
    border-radius: 11px;
    background: var(--cw-green-bg);
    color: var(--cw-green-fg);
}
.co.cw .cw-reply-composer-icon .co-icon {
    width: 19px;
    height: 19px;
}
.co.cw .cw-reply-composer-head > div {
    display: grid;
    gap: 2px;
    min-width: 0;
}
.co.cw .cw-reply-composer-head h3 {
    color: var(--co-text);
    font-size: .84rem;
    font-weight: 850;
}
.co.cw .cw-reply-composer-head p {
    color: var(--co-muted);
    font-size: .69rem;
    line-height: 1.8;
}
.co.cw .cw-reply-composer-badge {
    display: inline-flex;
    align-items: center;
    min-height: 26px;
    margin-inline-start: auto;
    padding: 3px 9px;
    border: 1px solid var(--co-line);
    border-radius: 7px;
    background: var(--co-soft);
    color: var(--co-muted);
    font-size: .67rem;
    font-weight: 750;
    white-space: nowrap;
}
.co.cw .cw-reply-field {
    display: grid;
    gap: 8px;
    min-width: 0;
}
.co.cw .cw-reply-field > label {
    color: var(--co-text);
    font-size: .76rem;
    font-weight: 800;
}
.co.cw .cw-reply-field > textarea {
    width: 100%;
    min-height: 126px;
    padding: 12px 14px;
    border: 1px solid var(--co-line);
    border-radius: 10px;
    background: var(--co-soft);
    color: var(--co-text);
    font: inherit;
    font-size: .82rem;
    line-height: 2;
    resize: vertical;
    transition: border-color .15s, box-shadow .15s, background .15s;
}
.co.cw .cw-reply-field > textarea:focus {
    border-color: var(--co-ink);
    background: var(--co-surface);
    outline: 0;
    box-shadow: 0 0 0 3px var(--co-tint);
}
.co.cw .cw-reply-tools {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    min-width: 0;
}
.co.cw .cw-reply-tools > small {
    color: var(--co-muted);
    font-size: .66rem;
    line-height: 1.7;
    text-align: end;
}
.co.cw .cw-reply-tools .co-emoji-toggle {
    min-height: 34px;
    padding: 5px 9px;
    font-size: .7rem;
}
.co.cw .cw-reply-tools .co-emoji-panel {
    /* In RTL, inline-start is the right edge; keep the panel inside the content column. */
    inset-inline-start: 0;
    inset-inline-end: auto;
    bottom: calc(100% + 8px);
    top: auto;
}
.co.cw .cw-reply-error {
    color: var(--co-danger);
    font-size: .72rem;
}
.co.cw .cw-reply-composer-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding-top: 12px;
    border-top: 1px solid var(--co-line);
}
.co.cw .cw-reply-footnote {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    min-width: 0;
    color: var(--co-muted);
    font-size: .67rem;
    line-height: 1.8;
}
.co.cw .cw-reply-footnote .co-icon {
    width: 15px;
    height: 15px;
    flex: 0 0 auto;
}
.co.cw .cw-reply-composer-foot .co-button {
    min-height: 39px;
    flex: 0 0 auto;
    padding: 7px 13px;
    font-size: .74rem;
}
.co.cw .cw-reply-composer-foot .co-button .co-icon {
    width: 16px;
    height: 16px;
}
@container co (max-width: 620px) {
    .co.cw #co-legacy-replies {
        padding: 12px;
    }
    .co.cw .cw-legacy-row {
        width: 100%;
        max-width: 100%;
        min-width: 0;
        padding: 11px;
    }
    .co.cw .cw-reply-composer {
        padding: 13px;
        gap: 12px;
    }
    .co.cw .cw-reply-composer-head {
        align-items: flex-start;
        flex-wrap: wrap;
    }
    .co.cw .cw-reply-composer-badge {
        margin-inline-start: 51px;
    }
    .co.cw .cw-reply-composer-foot {
        align-items: stretch;
        flex-direction: column;
    }
    .co.cw .cw-reply-composer-foot .co-button {
        width: 100%;
    }
    .co.cw .cw-reply-tools {
        align-items: flex-start;
        flex-direction: column;
    }
    .co.cw .cw-reply-tools > small {
        text-align: start;
    }
}

</style>
