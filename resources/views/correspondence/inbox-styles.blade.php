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
.co .co-mail-row.ci-compose-option{display:grid;grid-template-columns:minmax(0,1fr) auto;grid-template-areas:none;min-height:60px}
.co .ci-compose-option>.co-mail-main,.co .ci-compose-option>.co-mail-open{grid-area:auto}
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
 .co .ci-kind-link{padding-inline:4px;gap:4px;min-height:36px;font-size:.73rem;white-space:normal;text-align:center}
 .co .ci-kind-link .co-icon{width:14px;height:14px;flex-shrink:0}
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

/* Phase 1 — calm semantic color system for inbox navigation and controls. */
.co.co-inbox {
    --ci-blue:#3f7898; --ci-blue-soft:#eef5f9; --ci-blue-line:#d8e6ef;
    --ci-cyan:#267e88; --ci-cyan-soft:#eaf6f6; --ci-cyan-line:#cfe7e6;
    --ci-violet:#7762a6; --ci-violet-soft:#f3effa; --ci-violet-line:#e2daf0;
    --ci-green:#2e775f; --ci-green-soft:#ecf6f0; --ci-green-line:#d4e9dd;
    --ci-amber:#956b2c; --ci-amber-soft:#fbf4e8; --ci-amber-line:#efe0c4;
    --ci-orange:#a45d30; --ci-orange-soft:#fcf1ea; --ci-orange-line:#f0ddce;
    --ci-slate:#64748b; --ci-slate-soft:#f1f4f7; --ci-slate-line:#dee5eb;
}
html[data-app-theme="dark"] .co.co-inbox {
    --ci-blue:#a6d9f4; --ci-blue-soft:#203b4e; --ci-blue-line:#345366;
    --ci-cyan:#9bd8d9; --ci-cyan-soft:#1e3d40; --ci-cyan-line:#31565a;
    --ci-violet:#c4b1f0; --ci-violet-soft:#392f4b; --ci-violet-line:#514363;
    --ci-green:#9ad8c4; --ci-green-soft:#1e403a; --ci-green-line:#31594e;
    --ci-amber:#f3c477; --ci-amber-soft:#453a29; --ci-amber-line:#5e4d35;
    --ci-orange:#f1b58b; --ci-orange-soft:#453429; --ci-orange-line:#634a37;
    --ci-slate:#c0ccd8; --ci-slate-soft:#303b48; --ci-slate-line:#455261;
}

/* Header accent follows the active mailbox without recoloring the whole page. */
.co .ci-heading .ci-heading-icon {transition:background-color .16s,border-color .16s,color .16s}
.co .ci-heading--inbox .ci-heading-icon {color:var(--ci-blue);background:var(--ci-blue-soft);border-color:var(--ci-blue-line)}
.co .ci-heading--sent .ci-heading-icon {color:var(--ci-cyan);background:var(--ci-cyan-soft);border-color:var(--ci-cyan-line)}
.co .ci-heading--drafts .ci-heading-icon {color:var(--ci-violet);background:var(--ci-violet-soft);border-color:var(--ci-violet-line)}
.co .ci-heading--received .ci-heading-icon {color:var(--ci-amber);background:var(--ci-amber-soft);border-color:var(--ci-amber-line)}
.co .ci-heading--referred .ci-heading-icon {color:var(--ci-green);background:var(--ci-green-soft);border-color:var(--ci-green-line)}
.co .ci-heading--archive .ci-heading-icon {color:var(--ci-slate);background:var(--ci-slate-soft);border-color:var(--ci-slate-line)}
.co .ci-heading--search .ci-heading-icon,.co .ci-heading--default .ci-heading-icon {color:var(--co-ink);background:var(--co-tint);border-color:var(--co-line)}

/* Mailbox tabs: one quiet pastel identity per destination. */
.co .ci-nav {gap:5px;padding:5px;border:1px solid var(--co-line);border-radius:11px;background:var(--co-soft)}
.co .ci-tab {--ci-tab-ink:var(--co-ink);--ci-tab-soft:var(--co-tint);--ci-tab-line:var(--co-line);min-height:37px;padding:7px 12px;border-radius:8px;border-color:transparent}
.co .ci-tab--inbox {--ci-tab-ink:var(--ci-blue);--ci-tab-soft:var(--ci-blue-soft);--ci-tab-line:var(--ci-blue-line)}
.co .ci-tab--sent {--ci-tab-ink:var(--ci-cyan);--ci-tab-soft:var(--ci-cyan-soft);--ci-tab-line:var(--ci-cyan-line)}
.co .ci-tab--drafts {--ci-tab-ink:var(--ci-violet);--ci-tab-soft:var(--ci-violet-soft);--ci-tab-line:var(--ci-violet-line)}
.co .ci-tab--received {--ci-tab-ink:var(--ci-amber);--ci-tab-soft:var(--ci-amber-soft);--ci-tab-line:var(--ci-amber-line)}
.co .ci-tab--referred {--ci-tab-ink:var(--ci-green);--ci-tab-soft:var(--ci-green-soft);--ci-tab-line:var(--ci-green-line)}
.co .ci-tab--archive {--ci-tab-ink:var(--ci-slate);--ci-tab-soft:var(--ci-slate-soft);--ci-tab-line:var(--ci-slate-line)}
.co .ci-tab--search {--ci-tab-ink:var(--ci-blue);--ci-tab-soft:var(--ci-blue-soft);--ci-tab-line:var(--ci-blue-line)}
.co .ci-tab:not(.is-active) .co-icon {color:var(--ci-tab-ink);opacity:.88}
.co .ci-tab.is-active {background:var(--ci-tab-soft);color:var(--ci-tab-ink);border-color:var(--ci-tab-line);box-shadow:inset 0 1px 0 rgb(255 255 255 / 45%)}
.co .ci-tab.is-active .co-icon {color:var(--ci-tab-ink)}
.co .ci-tab--inbox.is-active,.co .ci-tab--sent.is-active,.co .ci-tab--drafts.is-active,
.co .ci-tab--received.is-active,.co .ci-tab--referred.is-active,.co .ci-tab--archive.is-active {
    background:var(--ci-tab-soft);color:var(--ci-tab-ink);border-color:var(--ci-tab-line)
}
.co .ci-tab:focus-visible {outline:2px solid var(--ci-tab-ink);outline-offset:2px}

/* Search and advanced filters gain a little depth, not extra visual weight. */
.co .ci-searchbar .co-search-field {border:1px solid var(--co-line);border-radius:9px;background:var(--co-soft);transition:border-color .15s,box-shadow .15s,background-color .15s}
.co .ci-searchbar .co-search-field:focus-within {border-color:var(--ci-blue);background:var(--co-surface);box-shadow:0 0 0 3px var(--ci-blue-soft)}
.co .ci-searchbar .co-search-field>.co-icon {color:var(--ci-blue)}
.co .ci-searchbar .ci-search-submit {box-shadow:0 2px 7px rgb(33 103 128 / 13%)}
.co .ci-filter-disclosure>summary.ci-filter-toggle {border:1px solid var(--ci-amber-line);background:var(--ci-amber-soft);color:var(--ci-amber)}
.co .ci-filter-disclosure>summary.ci-filter-toggle:hover,.co .ci-filter-disclosure[open]>summary.ci-filter-toggle {border-color:var(--ci-amber);background:var(--ci-amber-soft);color:var(--ci-amber)}
.co .ci-filter-toggle>.co-icon {color:var(--ci-amber)}
.co .ci-filter-count {border:1px solid var(--ci-amber-line);background:var(--co-surface);color:var(--ci-amber)}
.co .ci-filter-options {border-color:var(--ci-amber-line);background:linear-gradient(135deg,var(--ci-amber-soft),var(--co-soft) 55%)}
.co .ci-filter-heading h2 {color:var(--ci-amber)}
.co .ci-filter-actions .ci-filter-clear {color:var(--ci-orange)}

/* Quick filters communicate urgency and meaning through small color chips. */
.co .ci-quick-link {--ci-chip-ink:var(--co-muted);--ci-chip-soft:var(--co-surface);--ci-chip-line:var(--co-line);min-height:31px;padding:4px 9px;border-color:var(--ci-chip-line);background:var(--ci-chip-soft);color:var(--ci-chip-ink);transition:background-color .15s,border-color .15s,color .15s}
.co .ci-quick-link--unread {--ci-chip-ink:var(--ci-blue);--ci-chip-soft:var(--ci-blue-soft);--ci-chip-line:var(--ci-blue-line)}
.co .ci-quick-link--urgent {--ci-chip-ink:var(--ci-rose);--ci-chip-soft:var(--ci-rose-soft);--ci-chip-line:var(--ci-rose-line)}
.co .ci-quick-link--pending {--ci-chip-ink:var(--ci-amber);--ci-chip-soft:var(--ci-amber-soft);--ci-chip-line:var(--ci-amber-line)}
.co .ci-quick-link--near {--ci-chip-ink:var(--ci-orange);--ci-chip-soft:var(--ci-orange-soft);--ci-chip-line:var(--ci-orange-line)}
.co .ci-quick-link--payouts {--ci-chip-ink:var(--ci-green);--ci-chip-soft:var(--ci-green-soft);--ci-chip-line:var(--ci-green-line)}
.co .ci-quick-link .co-icon {color:var(--ci-chip-ink)}
.co .ci-quick-link strong {display:inline-grid;place-items:center;min-width:18px;min-height:18px;padding:0 5px;border-radius:6px;background:color-mix(in srgb,var(--ci-chip-ink) 10%,transparent);color:var(--ci-chip-ink)}
.co .ci-quick-link:hover {border-color:var(--ci-chip-ink);background:var(--ci-chip-soft);color:var(--ci-chip-ink)}

/* Document-kind tabs keep the same language as the mailbox colors. */
.co .ci-kind-link {--ci-kind-ink:var(--co-ink);--ci-kind-soft:var(--co-tint);--ci-kind-line:var(--co-line)}
.co .ci-kind-link--all {--ci-kind-ink:var(--ci-cyan);--ci-kind-soft:var(--ci-cyan-soft);--ci-kind-line:var(--ci-cyan-line)}
.co .ci-kind-link--letter {--ci-kind-ink:var(--ci-blue);--ci-kind-soft:var(--ci-blue-soft);--ci-kind-line:var(--ci-blue-line)}
.co .ci-kind-link--to {--ci-kind-ink:var(--ci-green);--ci-kind-soft:var(--ci-green-soft);--ci-kind-line:var(--ci-green-line)}
.co .ci-kind-link--cc {--ci-kind-ink:var(--ci-violet);--ci-kind-soft:var(--ci-violet-soft);--ci-kind-line:var(--ci-violet-line)}
.co .ci-kind-link--advance {--ci-kind-ink:var(--ci-amber);--ci-kind-soft:var(--ci-amber-soft);--ci-kind-line:var(--ci-amber-line)}
.co .ci-kind-link--expense {--ci-kind-ink:var(--ci-orange);--ci-kind-soft:var(--ci-orange-soft);--ci-kind-line:var(--ci-orange-line)}
.co .ci-kind-link:not(.is-active) .co-icon {color:var(--ci-kind-ink);opacity:.9}
.co .ci-kind-link.is-active {border-color:var(--ci-kind-line);background:var(--ci-kind-soft);color:var(--ci-kind-ink);box-shadow:inset 0 1px 0 rgb(255 255 255 / 45%)}
.co .ci-kind-link.is-active .co-icon,.co .ci-kind-link.is-active strong {color:var(--ci-kind-ink)}
.co .ci-kind-link.is-active strong {padding:1px 5px;border-radius:5px;background:color-mix(in srgb,var(--ci-kind-ink) 11%,transparent)}
.co .ci-kind-link--all.is-active,.co .ci-kind-link--letter.is-active,.co .ci-kind-link--to.is-active,.co .ci-kind-link--cc.is-active {border-color:var(--ci-kind-line);background:var(--ci-kind-soft);color:var(--ci-kind-ink)}
.co .ci-kind-link:focus-visible {outline:2px solid var(--ci-kind-ink);outline-offset:2px}

@container co (max-width:700px) {
    .co .ci-nav {padding:4px;border-radius:10px}
    .co .ci-tab {min-height:39px;padding-inline:5px}
}
@media (prefers-reduced-motion:reduce) {
    .co .ci-heading .ci-heading-icon,.co .ci-tab,.co .ci-quick-link,.co .ci-searchbar .co-search-field {transition:none}
}


.ci-infinite-status{display:flex;align-items:center;justify-content:center;flex-wrap:wrap;gap:8px;min-height:42px;padding:9px 8px;color:var(--co-muted);font-size:.75rem}
.ci-infinite-loading{display:inline-flex;align-items:center;justify-content:center;gap:8px}
.ci-infinite-spinner{width:15px;height:15px;flex:none;border:2px solid var(--co-line);border-top-color:var(--co-accent);border-radius:50%;animation:ci-infinite-spin .75s linear infinite}
.ci-infinite-end{color:var(--co-muted);font-size:.73rem}
.ci-infinite-sentinel{display:block;width:100%;height:1px;pointer-events:none}
.co .ci-load-more{display:inline-flex;align-items:center;justify-content:center;min-height:32px;padding:5px 12px;border:1px solid var(--co-line);border-radius:8px;background:var(--co-soft);color:var(--co-ink);font-size:.73rem;font-weight:650;text-decoration:none;transition:background .15s,border-color .15s}
.co .ci-load-more:hover{border-color:var(--co-accent);background:var(--co-tint);color:var(--co-ink)}
.co .ci-load-more[aria-disabled="true"]{opacity:.55;pointer-events:none}
@keyframes ci-infinite-spin{to{transform:rotate(360deg)}}
@media (prefers-reduced-motion:reduce){.ci-infinite-spinner{animation:none}}


/* Final polish — semantic lifecycle badges, empty state and mobile mail cards. */
.co .co-status {
    display:inline-flex;align-items:center;width:fit-content;max-width:100%;
    min-height:24px;padding:2px 8px;border:1px solid var(--co-line);border-radius:7px;
    background:var(--co-soft);color:var(--co-muted);font-size:.72rem;font-weight:700;
    line-height:1.55;overflow-wrap:anywhere;
}
.co .co-status-pending,.co .co-status-awaiting_payment {
    color:var(--ci-amber);background:var(--ci-amber-soft);border-color:var(--ci-amber-line);
}
.co .co-status-reviewing {
    color:var(--ci-cyan);background:var(--ci-cyan-soft);border-color:var(--ci-cyan-line);
}
.co .co-status-answered,.co .co-status-completed,.co .co-status-approved,.co .co-status-paid {
    color:var(--ci-green);background:var(--ci-green-soft);border-color:var(--ci-green-line);
}
.co .co-status-sent,.co .co-status-submitted,.co .co-status-read {
    color:var(--ci-blue);background:var(--ci-blue-soft);border-color:var(--ci-blue-line);
}
.co .co-status-closed,.co .co-status-cancelled {
    color:var(--ci-slate);background:var(--ci-slate-soft);border-color:var(--ci-slate-line);
}
.co .co-status-rejected {
    color:var(--ci-rose);background:var(--ci-rose-soft);border-color:var(--ci-rose-line);
}
.co .co-status-needs_revision {
    color:var(--ci-orange);background:var(--ci-orange-soft);border-color:var(--ci-orange-line);
}
.co .co-status-draft {
    color:var(--ci-violet);background:var(--ci-violet-soft);border-color:var(--ci-violet-line);
}

/* Helpful, actionable empty state for filtered mailboxes. */
.co .ci-empty-state {
    min-height:260px;gap:12px;padding:30px 18px;border-style:solid;border-color:var(--co-line);
    background:linear-gradient(145deg,var(--co-soft),var(--co-surface) 68%);
}
.co .ci-empty-state .ci-empty-icon {
    width:58px;height:58px;margin:0 0 2px;border:1px solid var(--ci-blue-line);
    background:var(--ci-blue-soft);color:var(--ci-blue);
}
.co .ci-empty-copy {display:grid;justify-items:center;gap:5px;max-width:440px}
.co .ci-empty-copy h3 {font-size:.94rem;font-weight:800}
.co .ci-empty-copy p {color:var(--co-muted);font-size:.78rem;line-height:1.9}
.co .ci-empty-action {min-height:36px;margin-top:3px;padding:6px 12px;font-size:.75rem}

/* Infinite-scroll feedback is visible only in its active state. */
.co .ci-infinite-status {min-height:48px;padding:11px 8px}
.co .ci-infinite-end {
    display:inline-flex;align-items:center;gap:8px;padding:5px 11px;
    border:1px solid var(--ci-green-line);border-radius:999px;
    background:var(--ci-green-soft);color:var(--ci-green);font-size:.7rem;font-weight:700;
}
.co .ci-infinite-end::before {
    content:"";width:6px;height:6px;flex:none;border-radius:50%;background:currentColor;
}
.co .ci-infinite-loading[hidden],.co .ci-infinite-end[hidden],.co .ci-load-more[hidden] {
    display:none !important;
}

/* Mobile: preserve the same information, but make every row a readable card. */
@container co (max-width:700px) {
    .co .ci-mobile-mail-card {
        overflow:hidden;border:1px solid var(--co-line);border-radius:12px;
        background:var(--co-surface);box-shadow:0 2px 8px rgb(23 39 55 / 3%);
    }
    .co .ci-mobile-mail-card .co-mail-row {
        grid-template-columns:minmax(0,1.1fr) minmax(0,1fr) 24px;
        align-items:start;gap:10px 11px;padding:13px;
    }
    .co .ci-mobile-mail-card .co-mail-main {grid-column:1/3;grid-row:1}
    .co .ci-mobile-mail-card .co-mail-open {
        grid-column:3;grid-row:1;width:29px;height:29px;
        border:1px solid var(--co-line);border-radius:8px;background:var(--co-soft);
    }
    .co .ci-mobile-mail-card .co-mail-sender {
        display:flex;align-items:baseline;flex-wrap:wrap;gap:4px 6px;
        grid-column:1;grid-row:2;font-size:.73rem;overflow-wrap:anywhere;
    }
    .co .ci-mobile-mail-card .co-mail-status {
        display:flex;align-items:center;justify-content:flex-start;flex-wrap:wrap;gap:5px;
        grid-column:2/4;grid-row:2;text-align:start;
    }
    .co .ci-mobile-mail-card .co-mail-date {
        grid-column:1/-1;grid-row:3;display:flex;align-items:baseline;flex-wrap:wrap;
        gap:4px 8px;padding-top:8px;border-top:1px solid var(--co-line);
    }
    .co .ci-mobile-mail-card .co-mail-date small {margin:0}
    .co .ci-mobile-mail-card .co-status,.co .ci-mobile-mail-card .co-pill {font-size:.68rem}
    .co .ci-mobile-mail-card .co-mail-row:hover {background:var(--co-soft)}
}
@container co (max-width:420px) {
    .co .ci-mobile-mail-card .co-mail-row {
        grid-template-columns:minmax(0,1fr) 24px;gap:8px 10px;padding:11px;
    }
    .co .ci-mobile-mail-card .co-mail-main {grid-column:1;grid-row:1}
    .co .ci-mobile-mail-card .co-mail-open {grid-column:2;grid-row:1}
    .co .ci-mobile-mail-card .co-mail-sender {grid-column:1/-1;grid-row:2}
    .co .ci-mobile-mail-card .co-mail-status {grid-column:1/-1;grid-row:3;justify-content:flex-start}
    .co .ci-mobile-mail-card .co-mail-date {grid-column:1/-1;grid-row:4}
    .co .ci-empty-state {min-height:220px;padding:22px 13px}
}

</style>
