<style>
/* Inbox only: blue actions and a muted personnel rose accent. */
.co.co-inbox{gap:14px;--ci-rose:#924c66;--ci-rose-soft:#faf0f4;--ci-rose-line:#ead6de}
html[data-app-theme="dark"] .co.co-inbox{--ci-rose:#e7aec3;--ci-rose-soft:#3c2b36;--ci-rose-line:#59404e}
.co .ci-heading{padding:0 2px;gap:12px}
.co .ci-heading-main{display:flex;align-items:center;gap:11px;min-width:0}
.co .ci-heading-icon{display:grid;place-items:center;flex:none;width:46px;height:46px;border:1px solid var(--ci-rose-line);border-radius:13px;background:var(--ci-rose-soft);color:var(--ci-rose)}
.co .ci-heading-icon .co-icon{width:24px;height:24px}
.co .ci-heading h1{font-size:clamp(1.25rem,2cqw,1.65rem)}
.co .ci-heading p{margin-top:2px;font-size:.76rem}.co .ci-heading>.co-button{min-height:40px}
.co .ci-panel{padding:16px;gap:14px;overflow:visible}
.co .ci-filters{position:relative;gap:0;--ci-search-width:92px;--ci-filter-width:124px;--ci-control-height:40px;--ci-control-gap:8px}
.co .ci-searchbar{display:grid;grid-template-columns:minmax(0,1fr) var(--ci-filter-width) var(--ci-search-width);align-items:center;gap:var(--ci-control-gap)}
.co .ci-searchbar>.ci-search-main{grid-column:1;min-width:0}
.co .ci-searchbar>.ci-search-submit{grid-column:3;width:100%;padding-inline:8px}
.co .ci-searchbar .co-input,.co .ci-searchbar .co-button{height:var(--ci-control-height);min-height:var(--ci-control-height);font-size:.8rem}
.co .ci-searchbar .co-search-field>.co-input{background:var(--co-soft);padding-inline-start:37px}.co .ci-searchbar .co-search-field>.co-icon{width:17px;height:17px}
.co .ci-filter-disclosure{min-width:0}
.co .ci-filter-disclosure>summary.ci-filter-toggle{position:absolute;inset-block-start:0;inset-inline-end:calc(var(--ci-search-width) + var(--ci-control-gap));width:var(--ci-filter-width);height:var(--ci-control-height);min-height:var(--ci-control-height);padding:6px 9px;gap:5px;font-size:.8rem;color:var(--co-ink)}
.co .ci-filter-toggle>.co-icon{width:16px;height:16px}
.co .ci-filter-toggle::after{margin-inline-start:2px;margin-inline-end:0;width:6px;height:6px}
.co .ci-filter-disclosure[open]>summary.ci-filter-toggle{background:var(--ci-rose-soft);border-color:var(--ci-rose-line);color:var(--ci-rose)}
.co .ci-filter-count{font-size:.68rem;line-height:1.6;min-width:17px;padding:0 4px;border-radius:20px;background:var(--ci-rose-soft);color:var(--ci-rose);font-variant-numeric:tabular-nums}
.co .ci-filter-options{display:grid;gap:9px;min-width:0;margin-top:8px;padding:11px 12px;background:var(--co-soft);border:1px solid var(--co-line);border-radius:10px}
.co .ci-filter-heading{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px}
.co .ci-filter-heading h2{color:var(--ci-rose);font-size:.77rem;font-weight:700}
.co .ci-filter-actions{display:flex;flex-wrap:wrap;gap:12px;font-size:.73rem}
.co .ci-filter-actions a{color:var(--co-ink);text-decoration:none}.co .ci-filter-actions a:hover{text-decoration:underline}
.co .ci-filter-options>p{font-size:.74rem}
.co .ci-filters .co-filter-grid{grid-template-columns:repeat(7,minmax(0,1fr));gap:8px;padding:0;border:0;border-radius:0;background:transparent}
.co .ci-filter-options label{gap:4px;font-size:.72rem;color:var(--co-muted);font-weight:550}
.co .ci-filter-options .co-input{min-height:36px;font-size:.75rem;padding:6px 8px;border-radius:7px}
.co .ci-nav{display:flex;align-items:center;gap:5px;flex-wrap:wrap;border-bottom:1px solid var(--co-line);padding:0 0 9px;min-width:0}
.co .ci-tab{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:38px;padding:7px 12px;border-radius:8px;color:var(--co-muted);background:transparent;text-decoration:none;font-size:.8rem;font-weight:600;white-space:nowrap;line-height:1.55;border:1px solid transparent;transition:background .15s,color .15s,border-color .15s}
.co .ci-tab .co-icon{width:17px;height:17px}.co .ci-tab:hover{color:var(--co-ink);background:var(--co-tint)}
.co .ci-tab.is-active{background:var(--ci-rose-soft);color:var(--ci-rose);border-color:var(--ci-rose-line);font-weight:750}
.co .ci-overview{display:flex;justify-content:space-between;align-items:center;gap:8px 14px;flex-wrap:wrap;min-width:0}
.co .ci-title{display:flex;align-items:baseline;gap:9px;min-width:0;flex-wrap:wrap}.co .ci-title h2{font-size:.96rem;font-weight:750}.co .ci-title>span{font-size:.74rem;color:var(--co-muted)}
.co .ci-quick{display:flex;gap:5px 7px;align-items:center;flex-wrap:wrap;min-width:0}
.co .ci-quick-link{display:inline-flex;align-items:center;gap:5px;padding:4px 8px;min-height:30px;border:1px solid var(--co-line);border-radius:7px;text-decoration:none;color:var(--co-muted);font-size:.72rem;line-height:1.5}
.co .ci-quick-link .co-icon{width:14px;height:14px}
.co .ci-quick-link:hover{color:var(--co-ink);border-color:var(--co-ink);background:var(--co-soft)}.co .ci-quick-link strong{font-variant-numeric:tabular-nums;font-weight:750;color:var(--co-text)}
.co .ci-attention{background:var(--co-tint);color:var(--co-ink);border-color:transparent}.co .ci-attention strong{color:var(--co-ink)}
.co .ci-reply-label{display:inline-flex;align-items:center;font-size:.69rem;color:var(--co-ink);font-weight:650;line-height:1.55;padding:2px 6px;background:var(--co-soft);border:1px solid var(--co-line);border-radius:5px}
.co .ci-reply-item .co-mail-icon{color:var(--co-ink)}.co .ci-panel .co-mail-row{padding-block:12px;min-height:76px}.co .ci-panel .co-mail-text{gap:3px}
.co .ci-kind-nav{display:inline-flex;align-self:flex-start;align-items:center;gap:3px;padding:3px;border:1px solid var(--co-line);border-radius:9px;background:var(--co-soft);max-width:100%;flex-wrap:wrap}
.co .ci-kind-link{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:32px;padding:4px 11px;border:1px solid transparent;border-radius:6px;color:var(--co-muted);text-decoration:none;font-size:.76rem;font-weight:600;white-space:nowrap;line-height:1.55}
.co .ci-kind-link .co-icon{width:15px;height:15px}
.co .ci-kind-link strong{font-size:.72rem;font-variant-numeric:tabular-nums;font-weight:700}
.co .ci-kind-link:hover{background:var(--co-tint);color:var(--co-ink)}
.co .ci-kind-link.is-active{background:var(--co-tint);color:var(--co-ink);border-color:var(--co-line)}
.co .ci-kind-link[data-ci-kind-filter="cc"].is-active{background:var(--ci-rose-soft);color:var(--ci-rose);border-color:var(--ci-rose-line)}
.co .ci-kind-link:focus-visible{outline:2px solid var(--co-ink);outline-offset:2px}
.co .ci-copy-label{display:inline-flex;align-items:center;white-space:nowrap;color:var(--ci-rose);background:var(--ci-rose-soft);border:1px solid var(--ci-rose-line);border-radius:5px;font-size:.69rem;font-weight:650;padding:2px 6px;line-height:1.55}
.co .ci-copy-item .co-mail-icon{color:var(--ci-rose);background:var(--ci-rose-soft)}
.co .ci-request-status{max-width:22rem}
.co .ci-request-feedback:empty{display:none}
.co .ci-request-feedback:not(:empty){padding:8px 12px;border:1px solid var(--co-line);border-radius:8px;color:var(--co-text);background:var(--co-soft)}
.co .ci-request-results[aria-busy="true"]{opacity:.55}
.co.ci-request-form>.hr{width:100%;max-width:none;margin:0}
.co.ci-request-form .hr-button:not(.hr-secondary):not(.hr-danger){color:#fff;background:var(--co-accent);border-color:var(--co-accent)}
.co.ci-request-form .hr-button:not(.hr-secondary):not(.hr-danger):hover{background:var(--co-accent-hover);border-color:var(--co-accent-hover)}
@container co (max-width:1120px){
 .co .ci-filters .co-filter-grid{grid-template-columns:repeat(4,minmax(0,1fr))}
}
@container co (max-width:700px){
 .co .ci-panel{padding:12px;gap:12px}.co .ci-nav{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:5px}.co .ci-tab{padding:7px 5px;font-size:.75rem;min-height:40px;white-space:normal;text-align:center}.co .ci-tab .co-icon{width:16px;height:16px}
 .co .ci-filters{--ci-filter-width:112px;--ci-search-width:80px}
 .co .ci-filters .co-filter-grid{grid-template-columns:repeat(2,minmax(0,1fr))}
 .co .ci-panel .co-mail-row{min-height:0;padding:12px}.co .ci-overview{align-items:flex-start}
 .co .ci-kind-nav{align-self:stretch;display:grid;grid-template-columns:repeat(3,minmax(0,1fr))}
 .co .ci-kind-link{padding-inline:4px;gap:4px;min-height:36px;font-size:.73rem}
 .co .ci-kind-link .co-icon{width:14px;height:14px}
}
@container co (max-width:420px){
 .co .ci-heading>.co-button{width:auto}.co .ci-heading-icon{width:38px;height:38px}.co .ci-heading-icon .co-icon{width:21px;height:21px}
 .co .ci-heading-main{gap:8px}.co .ci-heading h1{font-size:1.2rem}.co .ci-nav{grid-template-columns:repeat(2,minmax(0,1fr))}
 .co .ci-tab{gap:5px;padding-inline:6px;font-size:.75rem}.co .ci-quick-link{font-size:.7rem}.co .ci-filter-options{padding:9px}
 .co .ci-searchbar{grid-template-columns:minmax(0,1fr) minmax(0,1fr)}
 .co .ci-searchbar>.ci-search-main{grid-column:1/-1}
 .co .ci-searchbar>.ci-search-submit{grid-column:2;grid-row:2}
 .co .ci-filter-disclosure>summary.ci-filter-toggle{inset-block-start:calc(var(--ci-control-height) + var(--ci-control-gap));inset-inline-start:0;inset-inline-end:auto;width:calc((100% - var(--ci-control-gap))/2)}
}
@container co (max-width:300px){.co .ci-filters .co-filter-grid{grid-template-columns:minmax(0,1fr)}}
</style>
