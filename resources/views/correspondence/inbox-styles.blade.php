<style>
/* Correspondence inbox only: compact top navigation, no second sidebar. */
.co.co-inbox{gap:14px}
.co .ci-heading{padding:0 2px;gap:12px}.co .ci-heading h1{font-size:clamp(1.25rem,2cqw,1.65rem)}
.co .ci-heading p{margin-top:2px;font-size:.76rem}.co .ci-heading>.co-button{min-height:40px}
.co .ci-panel{padding:18px;gap:14px;overflow:visible}
.co .ci-filters{gap:4px}.co .ci-searchbar{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.co .ci-searchbar>.ci-search-main{flex:1 1 200px;min-width:0}.co .ci-searchbar>.ci-search-scope{flex:0 1 168px;min-width:128px}
.co .ci-searchbar .co-input,.co .ci-searchbar .co-button{min-height:40px;font-size:.8rem}
.co .ci-searchbar .co-search-field>.co-input{background:var(--co-soft);padding-inline-start:37px}.co .ci-searchbar .co-search-field>.co-icon{width:17px;height:17px}
.co .ci-searchbar .co-primary{padding-inline:18px}.co .ci-searchbar .co-quiet{padding-inline:8px}
.co .ci-filters .co-filter-more>summary{min-height:29px;font-size:.75rem}
.co .ci-nav{display:flex;align-items:center;gap:5px;flex-wrap:wrap;border-bottom:1px solid var(--co-line);padding:0 0 7px;min-width:0}
.co .ci-tab{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:38px;padding:7px 13px;border-radius:7px;color:var(--co-muted);background:transparent;text-decoration:none;font-size:.82rem;font-weight:600;white-space:nowrap;line-height:1.55;border:1px solid transparent}
.co .ci-tab .co-icon{width:17px;height:17px}.co .ci-tab:hover{color:var(--co-ink);background:var(--co-soft)}.co .ci-tab.is-active{background:var(--co-tint);color:var(--co-ink);font-weight:750}
.co .ci-more{position:relative;min-width:0}.co .ci-more>summary{min-height:38px}.co .ci-more>summary::after{width:6px;height:6px;margin-inline-start:4px;margin-inline-end:1px}
.co .ci-more-menu{position:absolute;inset-inline-start:0;top:calc(100% + 6px);z-index:5;display:grid;gap:2px;min-width:190px;padding:6px;border:1px solid var(--co-line);border-radius:10px;background:var(--co-surface);box-shadow:0 8px 26px rgb(15 35 48 / 12%)}
.co .ci-more-menu .ci-tab{justify-content:flex-start;padding:8px 10px}.co .ci-more:not([open]) .ci-more-menu{display:none}
.co .ci-overview{display:flex;justify-content:space-between;align-items:center;gap:8px 14px;flex-wrap:wrap;min-width:0}
.co .ci-title{display:flex;align-items:baseline;gap:9px;min-width:0;flex-wrap:wrap}.co .ci-title h2{font-size:.96rem;font-weight:750}.co .ci-title>span{font-size:.74rem;color:var(--co-muted)}
.co .ci-quick{display:flex;gap:5px 7px;align-items:center;flex-wrap:wrap;min-width:0}
.co .ci-quick-link{display:inline-flex;align-items:center;gap:6px;padding:4px 8px;min-height:30px;border:1px solid var(--co-line);border-radius:7px;text-decoration:none;color:var(--co-muted);font-size:.72rem;line-height:1.5}
.co .ci-quick-link:hover{color:var(--co-ink);border-color:var(--co-ink);background:var(--co-soft)}.co .ci-quick-link strong{font-variant-numeric:tabular-nums;font-weight:750;color:var(--co-text)}
.co .ci-attention{background:var(--co-tint);color:var(--co-ink);border-color:transparent}.co .ci-attention strong{color:var(--co-ink)}
.co .ci-reply-label{display:inline-flex;align-items:center;font-size:.69rem;color:var(--co-ink);font-weight:650;line-height:1.55;padding:2px 6px;background:var(--co-soft);border:1px solid var(--co-line);border-radius:5px}
.co .ci-reply-item .co-mail-icon{color:var(--co-ink)}.co .ci-panel .co-mail-row{padding-block:12px;min-height:76px}.co .ci-panel .co-mail-text{gap:3px}
@container co (max-width:700px){
 .co .ci-panel{padding:12px;gap:12px}.co .ci-nav{gap:3px}.co .ci-tab{padding:7px 9px;font-size:.77rem;min-height:38px}.co .ci-tab .co-icon{width:16px;height:16px}
 .co .ci-searchbar>.ci-search-main{flex:1 1 100%}.co .ci-searchbar>.ci-search-scope{flex:1 1 120px}.co .ci-searchbar>.co-primary{flex:0 0 auto}.co .ci-more-menu{inset-inline-start:auto;inset-inline-end:0}
 .co .ci-panel .co-mail-row{min-height:0;padding:12px}.co .ci-overview{align-items:flex-start}
}
@container co (max-width:370px){.co .ci-heading>.co-button{width:auto}.co .ci-tab{gap:4px;padding-inline:6px;font-size:.72rem}.co .ci-tab .co-icon{width:14px;height:14px}.co .ci-quick-link{font-size:.7rem}.co .ci-more-menu{min-width:160px}}
</style>
