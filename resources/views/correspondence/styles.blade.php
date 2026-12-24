<style>
/* Correspondence workspace. All selectors are local to the correspondence views. */
.co {
    --co-surface:var(--app-surface,#fff); --co-soft:var(--app-surface-soft,#f7f9fb);
    --co-line:var(--app-border,#e1e7eb); --co-text:var(--app-text,#1d2939);
    --co-muted:var(--app-muted,#667785); --co-accent:#216780; --co-accent-hover:#195369;
    --co-ink:#205e76; --co-tint:#edf5f8; --co-danger:#ac332d; --co-danger-bg:#fff0ee;
    --co-warn:#875b15; --co-warn-bg:#fff5e3; --co-success:#28704d; --co-success-bg:#eaf6ef;
    --co-radius:14px; --co-shadow:0 2px 6px rgb(23 39 55 / 3%);
    display:grid; gap:20px; width:100%; min-width:0; max-width:1440px; margin:0 auto;
    color:var(--co-text); font-size:.875rem; line-height:1.75; container:co / inline-size;
}
html[data-app-theme="dark"] .co {
    --co-accent:#28698f; --co-accent-hover:#245b79; --co-ink:#a6d9f4; --co-tint:#203b4e;
    --co-danger:var(--app-danger,#ffa3ac); --co-danger-bg:var(--app-danger-soft,#442d39);
    --co-warn:var(--app-warning,#f3c477); --co-warn-bg:var(--app-warning-soft,#443a2a);
    --co-success:var(--app-success,#9ad8b3); --co-success-bg:var(--app-success-soft,#234239);
    --co-shadow:none; color-scheme:dark;
}
.co *, .co *::before,.co *::after{box-sizing:border-box}
.co h1,.co h2,.co h3,.co p,.co dl,.co dd{margin:0}
.co h1,.co h2,.co h3{color:var(--co-text);line-height:1.5}
.co h1{font-size:clamp(1.45rem,2.4vw,1.9rem);font-weight:800;letter-spacing:-.025em}
.co h2{font-size:1.05rem;font-weight:750}.co h3{font-size:.92rem;font-weight:700}
.co a{color:var(--co-ink)}.co .co-muted{color:var(--co-muted)}
.co .co-icon{flex:0 0 auto;vertical-align:middle;display:inline-block}
.co .co-heading,.co .co-section-heading,.co .co-document-top{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;min-width:0}
.co .co-heading{padding:4px 0 2px}.co .co-heading p{color:var(--co-muted);margin-top:5px;font-size:.84rem}
.co .co-eyebrow{display:block;color:var(--co-muted);font-size:.76rem;margin-bottom:3px;font-weight:500}
.co .co-button{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:42px;padding:8px 15px;border:1px solid var(--co-line);border-radius:9px;color:var(--co-text);background:var(--co-surface);text-decoration:none;font:inherit;font-weight:650;font-size:.82rem;line-height:1.6;cursor:pointer;white-space:normal;max-width:100%;text-align:center;transition:background .15s,border-color .15s,color .15s}
.co .co-button:hover{background:var(--co-soft);color:var(--co-ink);border-color:var(--co-ink);text-decoration:none}
.co .co-primary,.co .co-primary:visited{background:var(--co-accent);color:#fff;border-color:var(--co-accent)}
.co .co-primary:hover{background:var(--co-accent-hover);color:#fff;border-color:var(--co-accent-hover)}
.co .co-danger{color:var(--co-danger)}.co .co-danger:hover{background:var(--co-danger-bg);color:var(--co-danger);border-color:var(--co-danger)}
.co .co-quiet{background:transparent;border-color:transparent;color:var(--co-muted)}
.co .co-small{min-height:35px;padding:5px 10px;font-size:.77rem}
.co :focus-visible{outline:2px solid var(--co-ink);outline-offset:3px}
.co .co-panel{background:var(--co-surface);border:1px solid var(--co-line);border-radius:var(--co-radius);padding:22px;display:grid;gap:16px;min-width:0;box-shadow:var(--co-shadow)}
.co .co-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}
.co .co-stat{display:flex;align-items:center;gap:12px;padding:16px;background:var(--co-surface);border:1px solid var(--co-line);border-radius:12px;color:var(--co-text);text-decoration:none;min-width:0;transition:border-color .15s,background .15s}
.co .co-stat:hover{border-color:var(--co-ink);background:var(--co-soft)}
.co .co-stat>div{display:grid;gap:2px;min-width:0}.co .co-stat strong{font-size:1.55rem;font-weight:800;line-height:1.25;font-variant-numeric:tabular-nums}
.co .co-stat>div>span{font-size:.77rem;color:var(--co-muted)}
.co .co-stat-icon,.co .co-block-icon,.co .co-empty-icon{display:grid;place-items:center;flex:none;width:42px;height:42px;border-radius:11px;background:var(--co-tint);color:var(--co-ink)}
.co .co-stat-urgent .co-stat-icon{color:var(--co-danger);background:var(--co-danger-bg)}
.co .co-stat-pending .co-stat-icon{color:var(--co-warn);background:var(--co-warn-bg)}
.co .co-stat-near .co-stat-icon{color:var(--co-muted);background:var(--co-soft)}
.co .co-workspace{display:grid;grid-template-columns:185px minmax(0,1fr);align-items:start;gap:14px;min-width:0}
.co .co-tabs{display:grid;gap:4px;padding:10px;background:var(--co-surface);border:1px solid var(--co-line);border-radius:var(--co-radius);min-width:0}
.co .co-nav-caption{font-size:.73rem;color:var(--co-muted);padding:8px 10px 4px}
.co .co-tabs a{display:flex;align-items:center;gap:9px;padding:10px 10px;border-radius:8px;color:var(--co-muted);font-weight:600;text-decoration:none;font-size:.8rem;line-height:1.6;min-height:44px}
.co .co-tabs .co-icon{width:18px;height:18px}.co .co-tabs a:hover{color:var(--co-text);background:var(--co-soft)}
.co .co-tabs a.is-active{background:var(--co-tint);color:var(--co-ink);font-weight:750}
.co .co-inbox-panel{padding:20px;gap:16px}.co .co-section-heading p{color:var(--co-muted);font-size:.77rem;margin-top:3px}
.co .co-filters{display:grid;gap:6px;min-width:0}.co .co-searchbar{display:flex;align-items:end;gap:8px;min-width:0}.co .co-searchbar>label{flex:1;min-width:0}
.co .co-search-field{display:block;position:relative;min-width:0}.co .co-search-field>.co-icon{position:absolute;inset-inline-start:12px;top:50%;transform:translateY(-50%);color:var(--co-muted);pointer-events:none}
.co .co-search-field>.co-input{padding-inline-start:40px}
.co label{display:grid;gap:6px;min-width:0;font-size:.82rem;font-weight:650;margin:0;color:var(--co-text)}
.co .co-input{width:100%;min-width:0;min-height:44px;border:1px solid var(--co-line);border-radius:9px;background:var(--co-surface);color:var(--co-text);font:inherit;font-weight:400;padding:10px 12px;line-height:1.55}
.co .co-input::placeholder{color:var(--co-muted);opacity:1}.co .co-input:focus{border-color:var(--co-ink);outline:2px solid var(--co-tint);outline-offset:1px}
.co textarea{resize:vertical}.co .co-grid,.co .co-filter-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;min-width:0}
.co .co-filter-grid{grid-template-columns:repeat(3,minmax(0,1fr));padding:14px;border:1px solid var(--co-line);background:var(--co-soft);border-radius:10px}
.co details{min-width:0}.co summary{list-style:none;cursor:pointer;color:var(--co-text);font-weight:650;display:flex;align-items:center;gap:8px;min-height:44px;line-height:1.6}
.co summary::-webkit-details-marker{display:none}.co summary::marker{content:''}
.co summary::after{content:'';flex:none;width:8px;height:8px;border-right:1.5px solid currentColor;border-bottom:1.5px solid currentColor;transform:rotate(45deg);margin-inline-start:auto;margin-inline-end:3px;margin-top:-3px;color:var(--co-muted)}
.co details[open]>summary::after{transform:rotate(225deg);margin-top:3px}.co summary .co-muted{font-weight:400;font-size:.73rem;margin-inline-start:auto;text-align:end;overflow-wrap:anywhere}
.co .co-disclosure{border:1px solid var(--co-line);border-radius:11px;padding:0 15px;background:var(--co-surface)}
.co .co-disclosure>summary{padding:10px 0}.co .co-disclosure[open]{padding-bottom:15px}.co .co-disclosure[open]>summary{border-bottom:1px solid var(--co-line);margin-bottom:14px}
.co .co-filter-more{border:0;padding:0;background:transparent}.co .co-filter-more>summary{width:max-content;max-width:100%;font-size:.79rem;min-height:36px;color:var(--co-ink);padding:4px 2px}
.co .co-filter-more>summary .co-icon{width:17px;height:17px}.co .co-filter-more[open]{padding:0}.co .co-filter-more[open]>summary{margin-bottom:6px;border:0}.co .co-filter-more>p{margin-bottom:8px;font-size:.8rem}
.co .co-mail-list{min-width:0;border:1px solid var(--co-line);border-radius:12px;overflow:hidden}
.co .co-mail-head,.co .co-mail-row{display:grid;grid-template-columns:minmax(0,2.25fr) minmax(0,1fr) minmax(0,1fr) minmax(0,1.15fr) 22px;align-items:center;gap:12px;padding:12px 14px;min-width:0}
.co .co-mail-head{background:var(--co-soft);color:var(--co-muted);font-size:.72rem;font-weight:650;border-bottom:1px solid var(--co-line)}
.co .co-mail-items{list-style:none;margin:0;padding:0}.co .co-mail-item{margin:0;padding:0;border-bottom:1px solid var(--co-line)}.co .co-mail-item:last-child{border-bottom:0}
.co .co-mail-row{position:relative;padding-block:17px;min-height:94px;color:var(--co-text);text-decoration:none;transition:background .15s;overflow-wrap:anywhere}
.co .co-mail-row:hover{background:var(--co-soft);color:var(--co-text)}.co .co-mail-row:focus-visible{outline-offset:-3px}
.co .co-mail-main{display:flex;align-items:flex-start;gap:10px;min-width:0}.co .co-mail-icon{display:grid;place-items:center;width:34px;height:34px;flex:none;border-radius:9px;background:var(--co-soft);color:var(--co-muted);margin-top:2px}.co .co-mail-icon .co-icon{width:18px;height:18px}
.co .co-mail-text{display:grid;gap:4px;min-width:0}.co .co-letter-link{font-size:.86rem;font-weight:650;line-height:1.8;min-width:0;color:var(--co-text);overflow-wrap:anywhere}
.co .co-mail-sub{display:flex;flex-wrap:wrap;align-items:center;gap:4px 9px;color:var(--co-muted);font-size:.71rem;line-height:1.6;min-width:0}.co .co-mail-sub bdi{overflow-wrap:anywhere}
.co .co-unread .co-mail-row{background:var(--co-tint);box-shadow:inset -3px 0 var(--co-accent)}.co .co-unread .co-mail-row:hover{box-shadow:inset -3px 0 var(--co-ink),inset 0 0 0 1px var(--co-ink)}
.co .co-unread .co-letter-link{font-weight:800}.co .co-unread .co-mail-icon{background:var(--co-surface);color:var(--co-ink)}
.co .co-unread-label{display:inline-flex;align-items:center;gap:4px;color:var(--co-ink);font-weight:650;white-space:nowrap}.co .co-dot{width:6px;height:6px;border-radius:50%;background:currentColor;flex:none}
.co .co-mail-sender,.co .co-mail-date,.co .co-mail-status{min-width:0;font-size:.78rem;line-height:1.7}.co .co-mail-date{color:var(--co-muted)}.co .co-mail-date small{display:block;margin-top:4px;color:var(--co-muted);font-size:.7rem}
.co .co-mail-status{display:grid;justify-items:start;gap:5px}.co .co-status{font-size:.76rem;color:var(--co-text);font-weight:550}.co .co-status-completed,.co .co-status-answered{color:var(--co-success)}
.co .co-pill{display:inline-flex;align-items:center;justify-content:center;max-width:100%;padding:3px 8px;border-radius:6px;font-size:.73rem;font-weight:600;background:var(--co-soft);color:var(--co-muted);line-height:1.5;overflow-wrap:anywhere}
.co .co-urgent{background:var(--co-danger-bg);color:var(--co-danger)}.co .co-important{background:var(--co-warn-bg);color:var(--co-warn)}
.co .co-directive{background:#faf0f4;color:#924c66;border:1px solid #ead6de}
.co .co-directive-hint{color:#924c66;font-size:.73rem;font-weight:500}
html[data-app-theme="dark"] .co .co-directive{background:#3c2b36;color:#e7aec3;border-color:#59404e}
html[data-app-theme="dark"] .co .co-directive-hint{color:#e7aec3}
.co .co-mail-open{display:grid;place-items:center;color:var(--co-muted)}.co .co-mail-open .co-icon{width:18px;height:18px}.co .co-mail-row:hover .co-mail-open{color:var(--co-ink)}
.co .co-mobile-label{display:none}.co .co-sr-only{position:absolute!important;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap;padding:0;margin:-1px;border:0}
.co .co-empty{min-height:280px;display:grid;align-content:center;justify-items:center;gap:10px;text-align:center;padding:24px 12px;border:1px dashed var(--co-line);border-radius:12px}.co .co-empty-icon{width:58px;height:58px;border-radius:16px;margin-bottom:4px}.co .co-empty-icon .co-icon{width:28px;height:28px}.co .co-empty p{color:var(--co-muted);font-size:.84rem}.co .co-empty .co-button{margin-top:4px}
.co .co-pagination{display:flex;justify-content:center;min-width:0}.co .co-pagination .pagination{margin:0;flex-wrap:wrap;justify-content:center;gap:3px}.co .co-pagination svg{width:18px;height:18px}.co .co-pagination nav{max-width:100%}
/* Compose */
.co.co-compose-page{max-width:960px}.co .co-compose{gap:22px;padding:26px}.co .co-compose-section{display:grid;gap:15px;min-width:0}.co .co-compose-section+.co-compose-section{padding-top:22px;border-top:1px solid var(--co-line)}.co .co-block-title{display:flex;gap:11px;align-items:center;min-width:0}.co .co-block-title p,.co .co-aside-title p{color:var(--co-muted);font-size:.77rem;margin-top:2px}.co .co-block-icon{width:38px;height:38px;border-radius:9px}
.co .co-recipient-stack{display:grid;gap:10px;min-width:0}.co .co-picker{padding:0 14px;border:1px solid var(--co-line);border-radius:11px;background:var(--co-surface)}
.co .co-picker>summary{padding:10px 0}.co .co-picker[open]>.co-picker-inner{display:grid;gap:12px;padding:12px 0 14px;border-top:1px solid var(--co-line)}
.co .co-picker-tools{display:flex;align-items:center;flex-wrap:wrap;gap:6px}.co .co-picker-tools input{flex:1 1 155px}.co .co-picker-tools button{flex:none}
.co .co-people{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;max-height:232px;overflow:auto;overscroll-behavior:contain;padding:2px;align-content:start;scrollbar-width:thin}
.co label.co-person{display:flex;align-items:center;gap:9px;border:1px solid var(--co-line);padding:9px;border-radius:8px;min-width:0;font-weight:500;cursor:pointer;overflow-wrap:anywhere}
.co label.co-person[hidden]{display:none!important}.co label.co-person:hover{background:var(--co-soft)}.co label.co-person:has(input:checked){background:var(--co-tint);border-color:var(--co-ink)}.co .co-person>span{min-width:0}.co .co-person strong{font-weight:650;font-size:.8rem;display:block}.co .co-person small{display:block;color:var(--co-muted);font-size:.71rem;font-weight:400}
.co input[type=checkbox]{accent-color:var(--co-accent);width:17px;height:17px;flex:none;margin:0;cursor:pointer}.co .co-editor{min-height:250px;line-height:2.1}
.co .co-attachment-editor{padding:17px;background:var(--co-soft);border:1px dashed var(--co-line);border-radius:11px}.co input[type=file]{padding:8px;max-width:100%;font-size:.77rem}.co input[type=file]::file-selector-button{border:1px solid var(--co-line);border-radius:6px;background:var(--co-soft);color:var(--co-text);font:inherit;margin-inline-end:8px;padding:6px 9px;cursor:pointer}
.co .co-attachment-editor>small{font-size:.74rem}.co [data-co-file-list]:empty{display:none}
.co .co-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap;min-width:0}.co .co-actions form{margin:0;min-width:0}.co .co-form-actions{border-top:1px solid var(--co-line);padding-top:18px}.co .co-form-actions>a:last-child{margin-inline-start:auto}.co .co-delete-draft{justify-self:end}
.co .co-notice{background:var(--co-tint);border:1px solid var(--co-line);border-radius:10px;padding:12px 15px;color:var(--co-text);font-size:.82rem;overflow-wrap:anywhere}
.co.co-reply-compose{max-width:880px;gap:14px}
.co.co-reply-compose .co-compose{gap:16px;padding:20px}
.co.co-reply-compose .co-compose-section{gap:11px}
.co.co-reply-compose .co-compose-section+.co-compose-section{padding-top:16px}
.co.co-reply-compose .co-editor{min-height:150px;line-height:1.9;resize:vertical}
.co .co-reply-recipient{display:flex;align-items:center;gap:10px;padding:10px 12px;border:1px solid var(--co-line);border-radius:10px;background:var(--co-soft);min-width:0}
.co .co-reply-avatar{display:grid;place-items:center;flex:none;width:38px;height:38px;border-radius:10px;background:var(--co-tint);color:var(--co-ink)}
.co .co-reply-recipient-text{display:grid;gap:1px;flex:1;min-width:0;overflow-wrap:anywhere}
.co .co-reply-recipient-text small{color:var(--co-muted);font-size:.72rem;line-height:1.5}
.co .co-reply-recipient-text strong{font-size:.88rem;font-weight:700}
.co .co-reply-fixed{display:inline-flex;align-items:center;gap:4px;white-space:nowrap;color:var(--co-ink);font-size:.73rem}
.co .co-reply-fixed .co-icon{width:15px;height:15px}
.co .co-reply-blocked{padding:9px 12px;border:1px solid var(--co-line);border-radius:8px;color:var(--co-danger);background:var(--co-danger-bg);font-size:.79rem}
.co.co-reply-compose .co-button:disabled{opacity:.5;cursor:not-allowed}
.co.co-reply-compose .co-attachment-editor{padding:12px}
@container co (max-width:600px){.co.co-reply-compose .co-compose{padding:13px;gap:13px}.co .co-reply-recipient{padding:9px;gap:8px}.co .co-reply-avatar{width:32px;height:32px}}
/* Document */
.co .co-detail-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(280px,320px);gap:16px;align-items:start;min-width:0}.co .co-detail-grid:not(:has(>.co-detail-aside)){grid-template-columns:minmax(0,1fr)}
.co .co-document{padding:28px;gap:22px}.co .co-document-top{align-items:flex-start;padding-bottom:18px;border-bottom:1px solid var(--co-line)}.co .co-document-top>div:first-child{min-width:0;flex:1 1 250px}.co .co-document-top h2{font-size:clamp(1.2rem,2.1vw,1.6rem);overflow-wrap:anywhere;font-weight:800}.co .co-number{display:block;font-size:.8rem;color:var(--co-muted);text-align:right;margin-top:5px;unicode-bidi:isolate;overflow-wrap:anywhere}
.co .co-meta{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px 18px;padding:16px;background:var(--co-soft);border:1px solid var(--co-line);border-radius:11px}.co .co-meta>div{min-width:0}.co .co-meta dt{font-size:.73rem;color:var(--co-muted);font-weight:500}.co .co-meta dd{font-size:.85rem;color:var(--co-text);font-weight:650;overflow-wrap:anywhere;margin-top:3px}
.co .co-body-area{display:grid;gap:10px;min-width:0}.co .co-body-area h3{font-size:.78rem;color:var(--co-muted);font-weight:600}.co .co-letter-body,.co .co-pre{white-space:pre-wrap;overflow-wrap:anywhere}.co .co-letter-body{font-size:.96rem;line-height:2.3;min-height:175px;color:var(--co-text);padding:4px 0 16px}
.co .co-files{display:grid;gap:8px;border-top:1px solid var(--co-line);padding-top:16px;min-width:0}.co .co-files h3{display:flex;align-items:center;gap:7px}.co .co-files h3 .co-icon{width:17px;height:17px;color:var(--co-muted)}.co .co-files h3 .co-muted{font-size:.75rem;font-weight:500}.co .co-files>p{font-size:.81rem}
.co .co-file{display:flex!important;align-items:center;flex-wrap:wrap;gap:8px;padding:10px 12px;background:var(--co-soft);border:1px solid var(--co-line);border-radius:9px;color:var(--co-text);text-decoration:none;font-size:.8rem;overflow-wrap:anywhere;min-width:0;margin:3px 0}.co a.co-file:hover{border-color:var(--co-ink);color:var(--co-ink)}.co .co-file>strong{flex:1;min-width:0}.co .co-file>small{color:var(--co-muted);direction:ltr;unicode-bidi:isolate}.co .co-file>.co-icon{color:var(--co-ink);width:18px;height:18px}.co .co-file>span:last-child{color:var(--co-ink)}
.co .co-document-actions{padding-top:18px;border-top:1px solid var(--co-line)}
.co .co-detail-aside,.co .co-action-grid,.co .co-history{display:grid;gap:10px;min-width:0;align-content:start}.co .co-aside-title{padding:3px 2px 4px}.co .co-detail-aside>.co-panel{padding:16px;gap:11px}.co .co-detail-aside .co-people{grid-template-columns:minmax(0,1fr)}.co .co-detail-aside .co-actions>.co-button{width:100%}.co .co-detail-aside .co-actions>label{width:100%}
.co .co-grow{flex:1;min-width:0}.co .co-stack{display:grid;gap:10px;min-width:0}.co .co-stack>.co-button{justify-self:start}
.co .co-history{gap:8px}.co .co-fold{display:block;padding:0 16px}.co .co-fold>summary{min-height:52px;padding:12px 0}.co .co-fold>summary>.co-icon{width:18px;height:18px;color:var(--co-ink)}.co .co-fold[open]>.co-fold-body{padding:14px 0 16px;border-top:1px solid var(--co-line);display:grid;gap:12px;min-width:0}.co .co-fold-body>p{font-size:.82rem}
.co .co-referral,.co .co-version{display:grid;gap:10px;padding:14px;border:1px solid var(--co-line);border-radius:10px;background:var(--co-soft);min-width:0;overflow-wrap:anywhere}.co .co-version{display:block}.co .co-version>summary{min-height:34px}.co .co-version-content{display:grid;gap:8px;padding-top:12px}.co .co-referral{scroll-margin-top:100px}
.co .co-table-wrap{overflow:auto;min-width:0}.co .co-table{width:100%;border-collapse:collapse;font-size:.82rem;text-align:right;color:var(--co-text)}.co .co-table th,.co .co-table td{padding:10px 12px;border-bottom:1px solid var(--co-line);vertical-align:middle}.co .co-table th{color:var(--co-muted);font-weight:600;background:var(--co-soft);white-space:nowrap}.co .co-table tbody tr:last-child td{border-bottom:0}
.co .co-timeline{list-style:none;padding:0;margin:0}.co .co-timeline li{position:relative;display:grid;grid-template-columns:14px minmax(0,1fr);gap:12px;padding:0 0 20px;overflow-wrap:anywhere}.co .co-timeline li:not(:last-child)::before{content:'';position:absolute;inset-inline-start:6px;top:13px;bottom:0;border-inline-start:1px solid var(--co-line)}.co .co-timeline li:last-child{padding-bottom:0}.co .co-timeline-dot{width:13px;height:13px;border:3px solid var(--co-ink);border-radius:50%;background:var(--co-surface);margin-top:6px;z-index:1}.co .co-timeline small{display:block;color:var(--co-muted);font-size:.76rem;margin-top:3px}.co .co-timeline p{margin-top:6px}
/* Use the actual content width, not the viewport: the ERP has its own sidebar. */
@container co (max-width:1120px){
    .co .co-workspace{grid-template-columns:minmax(0,1fr);gap:10px}.co .co-tabs{display:flex;flex-wrap:wrap;gap:4px;padding:7px}.co .co-nav-caption{display:none}.co .co-tabs a{padding:8px 12px;min-height:40px;flex:none;white-space:normal}
    .co .co-detail-grid{grid-template-columns:minmax(0,1fr) minmax(250px,290px)}
}
@container co (max-width:900px){
    .co .co-detail-grid{grid-template-columns:minmax(0,1fr)}.co .co-detail-aside .co-people{grid-template-columns:repeat(2,minmax(0,1fr))}.co .co-detail-aside .co-actions>.co-button{width:auto}.co .co-detail-aside .co-actions>label{width:auto}
    .co .co-stats{grid-template-columns:repeat(2,minmax(0,1fr))}.co .co-stat{padding:12px}
}
@container co (max-width:700px){
    .co .co-inbox-panel,.co .co-document,.co .co-compose{padding:16px}.co .co-mail-head{display:none}.co .co-mail-list{border:0;border-radius:0;overflow:visible}.co .co-mail-items{display:grid;gap:9px}.co .co-mail-item,.co .co-mail-item:last-child{border:1px solid var(--co-line);border-radius:11px;overflow:hidden}
    .co .co-mail-row{grid-template-columns:minmax(0,1fr) minmax(0,1fr) 22px;gap:10px 12px;min-height:0;padding:13px}.co .co-mail-main{grid-column:1/3;grid-row:1}.co .co-mail-open{grid-column:3;grid-row:1}.co .co-mail-sender{grid-column:1;grid-row:2}.co .co-mail-status{grid-column:2/4;grid-row:2;justify-items:end;text-align:end}.co .co-mail-date{grid-column:1/-1;grid-row:3;padding-top:8px;border-top:1px solid var(--co-line);display:flex;align-items:baseline;gap:4px 8px;flex-wrap:wrap}.co .co-mobile-label{display:block;color:var(--co-muted);font-size:.71rem}.co .co-mail-date small{margin:0}.co .co-mail-date .co-mobile-label{display:inline}
    .co .co-filter-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.co .co-tabs a{font-size:.77rem;padding:8px}.co .co-tabs .co-icon{width:16px;height:16px}
}
@container co (max-width:420px){
    .co .co-stat{padding:10px;gap:8px}.co .co-stat-icon{width:32px;height:32px;border-radius:8px}.co .co-stat-icon .co-icon{width:17px;height:17px}.co .co-stat strong{font-size:1.2rem}.co .co-stat>div>span{font-size:.71rem}
    .co .co-heading{gap:10px}.co .co-heading h1{font-size:1.45rem}.co .co-heading>.co-button{width:100%}.co .co-searchbar{flex-wrap:wrap}.co .co-searchbar>label{flex:1 1 100%}.co .co-searchbar>.co-primary{flex:1}.co .co-filter-grid,.co .co-grid,.co .co-meta,.co .co-people,.co .co-detail-aside .co-people{grid-template-columns:minmax(0,1fr)}.co .co-filter-grid{padding:10px}.co .co-mail-icon{width:30px;height:30px}.co .co-mail-main{gap:8px}.co .co-form-actions>.co-primary,.co .co-document-actions>.co-primary{flex:1 1 100%}.co .co-form-actions>a:last-child{margin-inline-start:0}.co .co-form-actions>button:not(.co-primary),.co .co-form-actions>a{flex:1}.co .co-picker{padding-inline:10px}.co .co-attachment-editor{padding:12px}.co .co-mail-row{gap:9px 8px}.co .co-document-actions form{flex:1}.co .co-document-actions form>button{width:100%}
}
@media(prefers-reduced-motion:reduce){.co *,.co *::before,.co *::after{transition:none!important;scroll-behavior:auto!important}}
@media print{
    .co.co-detail{display:block;color:#000!important;container-type:normal;max-width:none}.co .co-no-print{display:none!important}.co .co-detail-grid{display:block!important}.co .co-document{padding:0!important;box-shadow:none!important;border:0!important;background:white!important;color:black!important}.co .co-document *{color:black!important;background:transparent!important}.co .co-document .co-meta{border:1px solid #ddd}.co .co-letter-body{min-height:0;padding:0!important}.co .co-file{break-inside:avoid}.co .co-meta{break-inside:avoid}.co .co-files{break-inside:auto}
}
/* Sender-only first-opening receipts; use existing light/dark tokens. */
.co .co-receipt-inline{display:inline-flex;align-items:center;gap:5px;flex-wrap:wrap;font-size:.72rem;font-weight:550;line-height:1.7;min-width:0;justify-self:start}
.co .co-receipt-inline .co-icon,.co .co-receipt-person-status .co-icon{width:16px;height:16px}
.co .co-receipt-all{color:var(--co-success)}.co .co-receipt-some{color:var(--co-ink)}.co .co-receipt-none,.co .co-receipt-empty{color:var(--co-muted)}
.co .co-receipt-panel{display:grid;gap:12px;border:1px solid var(--co-line);border-radius:12px;padding:16px;min-width:0;background:var(--co-surface)}
.co .co-receipt-heading{display:flex;align-items:center;justify-content:space-between;gap:10px}.co .co-receipt-heading>div{min-width:0}.co .co-receipt-heading h3{font-size:.92rem}.co .co-receipt-heading p{font-size:.75rem;color:var(--co-muted);margin-top:3px}
.co .co-receipt-symbol{display:grid;place-items:center;width:35px;height:35px;border-radius:10px;background:var(--co-soft);flex:none}.co .co-receipt-symbol.co-receipt-all{background:var(--co-success-bg)}.co .co-receipt-symbol.co-receipt-some{background:var(--co-tint)}
.co .co-receipt-progress{display:block;width:100%;height:5px;border:0;border-radius:10px;overflow:hidden;background:var(--co-line);color:var(--co-success);appearance:none;-webkit-appearance:none}.co .co-receipt-progress::-webkit-progress-bar{background:var(--co-line)}.co .co-receipt-progress::-webkit-progress-value{background:var(--co-success);border-radius:10px}.co .co-receipt-progress::-moz-progress-bar{background:var(--co-success);border-radius:10px}
.co .co-receipt-list{list-style:none;padding:0;margin:0;max-height:232px;overflow:auto;min-width:0;scrollbar-width:thin;scrollbar-color:var(--co-line) transparent}
.co .co-receipt-person{display:flex;align-items:center;gap:10px;padding:10px 0;border-bottom:1px solid var(--co-line);min-width:0}.co .co-receipt-person:last-child{border-bottom:0;padding-bottom:2px}
.co .co-receipt-avatar{display:grid;place-items:center;flex:none;width:31px;height:31px;background:var(--co-soft);border-radius:50%;color:var(--co-muted)}.co .co-receipt-avatar .co-icon{width:17px;height:17px}
.co .co-receipt-name{flex:1;min-width:0;overflow-wrap:anywhere}.co .co-receipt-name strong{display:block;font-size:.8rem;font-weight:650}.co .co-receipt-name small,.co .co-receipt-person-status small{display:block;color:var(--co-muted);font-size:.7rem;font-weight:400}
.co .co-receipt-person-status{font-size:.73rem;font-weight:550;text-align:end;flex:none;max-width:50%;overflow-wrap:anywhere}.co .co-receipt-person-status>span{display:inline-flex;align-items:center;justify-content:flex-end;gap:4px;flex-wrap:wrap}.co .co-receipt-note{font-size:.72rem;color:var(--co-muted);border-top:1px solid var(--co-line);padding-top:9px}
@container co (max-width:420px){.co .co-receipt-panel{padding:12px}.co .co-receipt-person{gap:7px}.co .co-receipt-avatar{display:none}.co .co-receipt-person-status{font-size:.69rem;max-width:48%}}
/* Compose card visual system — scoped to correspondence forms. */
.co .co-compose-section+.co-compose-section{padding-top:0;border-top:0}
.co .co-compose{display:grid;gap:14px;padding:0}
.co .co-compose-card{display:grid;gap:16px;min-width:0;padding:21px;background:var(--co-surface);border:1px solid var(--co-line);border-radius:14px;box-shadow:var(--co-shadow)}
.co .co-compose-card .co-block-title{gap:12px;align-items:center}
.co .co-compose-card .co-block-title h2{font-size:1rem;font-weight:780;letter-spacing:-.01em}
.co .co-compose-card .co-block-title p{font-size:.76rem;line-height:1.75;margin-top:3px}
.co .co-compose-card .co-block-icon{width:44px;height:44px;border:1px solid var(--co-line);border-radius:13px;background:var(--co-compose-icon-bg,var(--co-tint));color:var(--co-compose-icon-fg,var(--co-ink));box-shadow:inset 0 1px 0 rgb(255 255 255 / 55%)}
.co .co-compose-card .co-block-icon .co-icon{width:21px;height:21px;stroke-width:1.8}
.co .co-compose-card--recipients{--co-compose-icon-bg:#edf5fb;--co-compose-icon-fg:#28658d}
.co .co-compose-card--content{--co-compose-icon-bg:#eaf6f3;--co-compose-icon-fg:#21735f}
.co .co-compose-card--settings{--co-compose-icon-bg:#fff5e7;--co-compose-icon-fg:#95651d}
.co .co-compose-card--attachments{--co-compose-icon-bg:#f3effb;--co-compose-icon-fg:#7153a1}
.co .co-compose-card--settings{display:block;padding:0 20px;overflow:hidden}
.co .co-compose-card--settings>summary{display:flex;align-items:center;gap:12px;min-height:76px;padding:13px 0}
.co .co-compose-card--settings>summary::after{margin-inline-start:auto}
.co .co-compose-summary-copy{display:grid;gap:2px;min-width:0}
.co .co-compose-summary-copy strong{font-size:.9rem;font-weight:750}
.co .co-compose-summary-copy small{font-size:.74rem;color:var(--co-muted);font-weight:400}
.co .co-compose-card--settings[open]{padding-bottom:18px}
.co .co-compose-card--settings[open]>summary{border-bottom:1px solid var(--co-line);margin-bottom:16px}
.co .co-compose-card--settings .co-grid{padding-inline:2px}
.co .co-compose-card--attachments{background:var(--co-surface);border:1px solid var(--co-line);border-style:solid;padding:21px}
.co .co-compose-card--attachments .co-attachment-editor{background:var(--co-soft)}
.co .co-compose-actions{padding:13px 16px;border:1px solid var(--co-line);border-radius:12px;background:var(--co-soft);gap:9px}
.co .co-form-actions{border-top:0;padding-top:13px}
.co .co-compose-actions>a:last-child{margin-inline-start:auto}
.co .co-picker>summary{min-height:48px}
.co .co-picker>summary .co-muted{display:inline-flex;align-items:center;justify-content:center;min-height:25px;padding:2px 9px;border:1px solid var(--co-line);border-radius:99px;background:var(--co-soft);font-size:.7rem;white-space:nowrap}
.co .co-compose-card--recipients .co-picker{background:var(--co-soft);border-color:transparent}
.co .co-compose-card--recipients .co-picker[open]{background:var(--co-surface);border-color:var(--co-line)}
.co .co-compose-card--recipients .co-picker-inner{padding-inline:2px}
.co .co-compose-card--recipients .co-picker-tools .co-small{background:var(--co-soft)}
.co .co-compose-card--content .co-editor{min-height:250px}
html[data-app-theme="dark"] .co .co-compose-card--recipients{--co-compose-icon-bg:#203b4e;--co-compose-icon-fg:#a6d9f4}
html[data-app-theme="dark"] .co .co-compose-card--content{--co-compose-icon-bg:#1e403a;--co-compose-icon-fg:#9ad8c4}
html[data-app-theme="dark"] .co .co-compose-card--settings{--co-compose-icon-bg:#453a29;--co-compose-icon-fg:#f3c477}
html[data-app-theme="dark"] .co .co-compose-card--attachments{--co-compose-icon-bg:#392f4b;--co-compose-icon-fg:#c4b1f0}
@container co (max-width:700px){.co .co-compose{gap:10px}.co .co-compose-card{padding:16px;gap:13px}.co .co-compose-card--settings{padding:0 15px}.co .co-compose-card--settings[open]{padding-bottom:14px}.co .co-compose-card--settings>summary{min-height:66px}.co .co-compose-card--attachments{padding:16px}.co .co-compose-actions{padding:11px}}


/* Compose refinement v3 — restrained editorial hierarchy and accessible upload control. */
.co.co-compose-page{max-width:1120px;gap:17px}
.co .co-compose-hero{position:relative;display:flex;align-items:center;justify-content:space-between;gap:18px;padding:20px 24px;min-width:0;border:1px solid var(--co-line);border-radius:16px;background:linear-gradient(115deg,var(--co-surface) 0%,var(--co-soft) 100%);box-shadow:var(--co-shadow);overflow:hidden}
.co .co-compose-hero::before{content:"";position:absolute;inset-block:0;inset-inline-start:0;width:4px;background:var(--co-accent)}
.co .co-compose-hero-main{display:flex;align-items:center;gap:15px;min-width:0}
.co .co-compose-hero-icon{display:grid;place-items:center;flex:none;width:54px;height:54px;border:1px solid var(--co-line);border-radius:15px;background:var(--co-tint);color:var(--co-ink)}
.co .co-compose-hero-icon .co-icon{width:26px;height:26px;stroke-width:1.65}
.co .co-compose-hero-copy{display:grid;gap:2px;min-width:0}
.co .co-compose-hero-copy .co-eyebrow{font-size:.72rem;font-weight:650;letter-spacing:.025em;color:var(--co-ink)}
.co .co-compose-hero-copy h1{font-size:clamp(1.35rem,2.1vw,1.7rem);font-weight:820;line-height:1.4;letter-spacing:-.03em}
.co .co-compose-hero-copy p{font-size:.79rem;color:var(--co-muted);line-height:1.7}
.co .co-compose-state{display:inline-flex;align-items:center;gap:7px;flex:none;margin-inline-start:8px;padding:6px 11px;border:1px solid var(--co-line);border-radius:99px;background:var(--co-surface);color:var(--co-muted);font-size:.72rem;font-weight:650;white-space:nowrap}
.co .co-compose-state>span{width:7px;height:7px;border-radius:50%;background:var(--co-success);box-shadow:0 0 0 3px var(--co-success-bg)}
.co .co-compose-back{flex:none;min-height:40px;padding-inline:13px;background:var(--co-surface)}
.co .co-compose{gap:14px;padding:0}
.co .co-compose-card{position:relative;gap:17px;padding:22px 24px;border-radius:15px;border-color:var(--co-line);background:var(--co-surface);box-shadow:0 4px 16px rgb(23 39 55 / 3%);overflow:hidden}
.co .co-compose-card::after{content:"";position:absolute;inset-block:0;inset-inline-start:0;width:3px;background:var(--co-card-accent,var(--co-line));opacity:.9}
.co .co-compose-card--recipients{--co-card-accent:#4b88ad}
.co .co-compose-card--content{--co-card-accent:#2b8a78}
.co .co-compose-card--settings{--co-card-accent:#c18c3e}
.co .co-compose-card--attachments{--co-card-accent:#8068ae}
.co .co-compose-card .co-block-title{gap:12px;align-items:center}
.co .co-compose-card .co-block-title h2{font-size:.98rem;font-weight:800;letter-spacing:-.015em}
.co .co-compose-card .co-block-title p{font-size:.75rem;line-height:1.75;margin-top:3px}
.co .co-compose-card .co-block-icon{width:43px;height:43px;border:1px solid var(--co-line);border-radius:12px;background:var(--co-compose-icon-bg,var(--co-tint));color:var(--co-compose-icon-fg,var(--co-ink));box-shadow:none}
.co .co-compose-card .co-block-icon .co-icon{width:20px;height:20px;stroke-width:1.7}
.co .co-compose-card--recipients{--co-compose-icon-bg:#edf5fb;--co-compose-icon-fg:#28658d}
.co .co-compose-card--content{--co-compose-icon-bg:#eaf6f3;--co-compose-icon-fg:#21735f}
.co .co-compose-card--settings{--co-compose-icon-bg:#fff5e7;--co-compose-icon-fg:#95651d}
.co .co-compose-card--attachments{--co-compose-icon-bg:#f3effb;--co-compose-icon-fg:#7153a1}
.co .co-section-step{display:inline-flex;align-items:center;justify-content:center;flex:none;min-width:34px;height:27px;margin-inline-start:auto;padding:2px 8px;border:1px solid var(--co-line);border-radius:7px;background:var(--co-soft);color:var(--co-muted);font-size:.69rem;font-weight:750;font-variant-numeric:tabular-nums;letter-spacing:.04em}
.co .co-compose-card--settings{display:block;padding:0 22px;overflow:hidden}
.co .co-compose-card--settings>summary{display:flex;align-items:center;gap:12px;min-height:74px;padding:13px 0}
.co .co-compose-card--settings>summary::after{margin-inline-start:8px}
.co .co-compose-card--settings[open]{padding-bottom:18px}
.co .co-compose-card--settings[open]>summary{border-bottom:1px solid var(--co-line);margin-bottom:16px}
.co .co-compose-card--settings .co-grid{padding-inline:2px}
.co .co-compose-card--attachments{background:var(--co-surface);border:1px solid var(--co-line);padding:22px 24px}
.co .co-compose-card--attachments .co-attachment-editor{background:var(--co-soft)}
.co .co-compose-card--recipients .co-picker{padding-inline:13px;border:1px solid var(--co-line);border-radius:11px;background:var(--co-soft);transition:border-color .15s,background .15s}
.co .co-compose-card--recipients .co-picker:hover{border-color:color-mix(in srgb,var(--co-ink) 35%,var(--co-line))}
.co .co-compose-card--recipients .co-picker[open]{background:var(--co-surface);border-color:var(--co-ink)}
.co .co-compose-card--recipients .co-picker>summary{display:flex;align-items:center;gap:11px;min-height:68px;padding:9px 0}
.co .co-picker-symbol{display:grid;place-items:center;flex:none;width:36px;height:36px;border-radius:10px;background:var(--co-surface);border:1px solid var(--co-line);color:var(--co-ink)}
.co .co-picker-symbol .co-icon{width:18px;height:18px}
.co .co-picker-summary{display:grid;gap:1px;min-width:0}
.co .co-picker-summary strong{font-size:.82rem;font-weight:750;color:var(--co-text)}
.co .co-picker-summary>small{font-size:.7rem;font-weight:400;color:var(--co-muted)}
.co .co-compose-card--recipients .co-picker>summary .co-muted{display:inline-flex;align-items:center;justify-content:center;min-height:27px;margin-inline-start:auto;padding:3px 10px;border:1px solid var(--co-line);border-radius:99px;background:var(--co-surface);font-size:.68rem;white-space:nowrap}
.co .co-compose-card--recipients .co-picker[open]>summary .co-muted{background:var(--co-tint);border-color:transparent;color:var(--co-ink)}
.co .co-compose-card--recipients .co-picker-inner{padding-inline:2px}
.co .co-compose-card--recipients .co-picker-tools .co-small{background:var(--co-soft)}
.co .co-compose-card--content .co-compose-field{display:grid;gap:8px;min-width:0}
.co .co-field-label{display:flex;align-items:center;gap:8px;font-size:.81rem;font-weight:750;color:var(--co-text)}
.co .co-required-mark{display:inline-flex;align-items:center;min-height:19px;padding:1px 6px;border-radius:5px;background:var(--co-danger-bg);color:var(--co-danger);font-size:.62rem;font-weight:650}
.co .co-compose-card--content .co-input{min-height:49px;padding:12px 14px;border-color:var(--co-line);border-radius:10px;background:var(--co-soft);font-size:.86rem;transition:border-color .15s,box-shadow .15s,background .15s}
.co .co-compose-card--content .co-input:focus{background:var(--co-surface);border-color:var(--co-ink);outline:0;box-shadow:0 0 0 3px var(--co-tint)}
.co .co-compose-card--content .co-editor{min-height:230px;padding:15px 16px;line-height:2.15;resize:vertical}
.co .co-field-hint{display:block;color:var(--co-muted);font-size:.7rem;font-weight:400;line-height:1.7}
.co .co-compose-card--content .co-field-hint{margin-top:-2px}
.co .co-compose-card--attachments .co-block-title{margin-bottom:1px}
.co .co-upload-wrap{position:relative;min-width:0}
.co .co-upload-input{position:absolute!important;width:1px!important;height:1px!important;padding:0!important;margin:-1px!important;overflow:hidden!important;clip:rect(0,0,0,0)!important;white-space:nowrap!important;border:0!important}
.co .co-upload-zone{display:flex!important;align-items:center;gap:13px;min-width:0;min-height:92px;margin:0;padding:16px 18px;border:1.5px dashed var(--co-line);border-radius:12px;background:var(--co-soft);cursor:pointer;transition:border-color .15s,background .15s,box-shadow .15s}
.co .co-upload-zone:hover,.co .co-upload-input:focus-visible+.co-upload-zone{border-color:var(--co-ink);background:var(--co-tint);box-shadow:0 0 0 3px var(--co-tint)}
.co .co-upload-symbol{display:grid;place-items:center;flex:none;width:43px;height:43px;border-radius:12px;background:var(--co-surface);border:1px solid var(--co-line);color:var(--co-ink)}
.co .co-upload-symbol .co-icon{width:21px;height:21px}
.co .co-upload-copy{display:grid;gap:2px;min-width:0;flex:1}
.co .co-upload-copy strong{font-size:.8rem;font-weight:750;color:var(--co-text)}
.co .co-upload-copy small{font-size:.7rem;color:var(--co-muted);font-weight:400}
.co .co-upload-action{display:inline-flex;align-items:center;justify-content:center;flex:none;min-height:36px;padding:6px 13px;border:1px solid var(--co-line);border-radius:8px;background:var(--co-surface);color:var(--co-ink);font-size:.74rem;font-weight:700}
.co .co-upload-selected{display:grid;gap:7px;min-width:0}
.co .co-upload-selected:empty{display:none}
.co .co-upload-selected .co-file{margin:0!important;background:var(--co-soft);border-color:var(--co-line);border-radius:9px;padding:9px 12px;font-size:.75rem}
.co .co-compose-actions{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:14px 18px;border:1px solid var(--co-line);border-radius:13px;background:var(--co-surface);box-shadow:0 4px 14px rgb(23 39 55 / 3%)}
.co .co-form-actions{border-top:0;padding-top:14px}
.co .co-compose-footer-copy{display:flex;align-items:center;gap:10px;min-width:0}
.co .co-compose-footer-icon{display:grid;place-items:center;flex:none;width:34px;height:34px;border:1px solid var(--co-line);border-radius:9px;background:var(--co-soft);color:var(--co-muted)}
.co .co-compose-footer-icon .co-icon{width:17px;height:17px}
.co .co-compose-footer-copy>span:last-child{display:grid;gap:1px;min-width:0}
.co .co-compose-footer-copy strong{font-size:.73rem;font-weight:750;color:var(--co-text)}
.co .co-compose-footer-copy small{font-size:.67rem;color:var(--co-muted);font-weight:400}
.co .co-compose-footer-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.co .co-compose-footer-actions .co-primary{min-width:140px;min-height:44px;box-shadow:0 3px 8px rgb(33 103 128 / 15%)}
.co .co-compose-footer-actions .co-draft-action{background:var(--co-soft);border-color:var(--co-line)}
.co .co-compose-footer-actions .co-cancel-action{color:var(--co-muted);border-color:transparent;background:transparent}
.co .co-compose-footer-actions .co-cancel-action:hover{background:var(--co-soft);color:var(--co-text)}
.co .co-reply-recipient-section{gap:14px}
html[data-app-theme="dark"] .co .co-compose-hero{background:linear-gradient(115deg,var(--co-surface),var(--co-soft))}
html[data-app-theme="dark"] .co .co-compose-hero-icon{background:var(--co-tint);border-color:var(--co-line)}
html[data-app-theme="dark"] .co .co-compose-card--recipients{--co-compose-icon-bg:#203b4e;--co-compose-icon-fg:#a6d9f4}
html[data-app-theme="dark"] .co .co-compose-card--content{--co-compose-icon-bg:#1e403a;--co-compose-icon-fg:#9ad8c4}
html[data-app-theme="dark"] .co .co-compose-card--settings{--co-compose-icon-bg:#453a29;--co-compose-icon-fg:#f3c477}
html[data-app-theme="dark"] .co .co-compose-card--attachments{--co-compose-icon-bg:#392f4b;--co-compose-icon-fg:#c4b1f0}
@container co (max-width:900px){
    .co.co-compose-page{max-width:100%}
    .co .co-compose-hero{padding:17px 19px}
    .co .co-compose-card{padding:18px}
    .co .co-compose-card--settings{padding:0 18px}
    .co .co-compose-card--attachments{padding:18px}
}
@container co (max-width:650px){
    .co .co-compose-hero{align-items:flex-start;flex-direction:column;padding:15px;gap:12px}
    .co .co-compose-hero-main{gap:10px;flex-wrap:wrap}
    .co .co-compose-hero-icon{width:43px;height:43px;border-radius:11px}
    .co .co-compose-hero-icon .co-icon{width:21px;height:21px}
    .co .co-compose-state{margin-inline-start:0;margin-inline-end:auto}
    .co .co-compose-back{align-self:flex-start}
    .co .co-compose-card{padding:15px;gap:13px}
    .co .co-compose-card--settings{padding:0 15px}
    .co .co-compose-card--settings[open]{padding-bottom:14px}
    .co .co-compose-card--settings>summary{min-height:65px}
    .co .co-compose-card--attachments{padding:15px}
    .co .co-compose-card--recipients .co-picker>summary{min-height:62px;gap:8px}
    .co .co-picker-symbol{width:32px;height:32px}
    .co .co-compose-card--recipients .co-picker>summary .co-muted{font-size:.63rem;padding-inline:7px}
    .co .co-upload-zone{min-height:82px;padding:12px;gap:9px}
    .co .co-upload-symbol{width:36px;height:36px}
    .co .co-upload-copy strong{font-size:.73rem}
    .co .co-upload-copy small{font-size:.65rem}
    .co .co-upload-action{min-height:33px;padding:5px 9px;font-size:.68rem}
    .co .co-compose-actions{align-items:stretch;flex-direction:column;padding:12px;gap:11px}
    .co .co-compose-footer-actions{display:grid;grid-template-columns:repeat(2,minmax(0,1fr))}
    .co .co-compose-footer-actions .co-primary{grid-column:1/-1}
    .co .co-compose-footer-actions .co-cancel-action{margin:0}
    .co .co-compose-footer-copy small{font-size:.65rem}
}
@container co (max-width:390px){
    .co .co-compose-state{width:100%;margin:0}
    .co .co-section-step{min-width:29px;height:24px;padding-inline:6px}
    .co .co-picker-summary>small{display:none}
    .co .co-upload-zone{flex-wrap:wrap}
    .co .co-upload-copy{flex-basis:calc(100% - 55px)}
    .co .co-upload-action{margin-inline-start:48px}
    .co .co-compose-footer-actions{grid-template-columns:minmax(0,1fr)}
    .co .co-compose-footer-actions .co-primary{grid-column:auto}
}


/* Compose finishing touches and accessible emoji insertion. */
.co .co-compose-card .co-block-title>div{flex:1;min-width:0}
.co .co-compose-card--content .co-editor{
    height:300px;
    min-height:240px;
    max-height:70vh;
    line-height:1.9;
    direction:rtl;
    text-align:right;
    overflow-wrap:anywhere;
}
.co.co-reply-compose .co-compose-card--content .co-editor{height:230px;min-height:180px}
.co .co-body-toolbar{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;min-width:0}
.co .co-body-toolbar>.co-field-label{min-width:0}
.co .co-emoji-control{position:relative;display:inline-flex;flex:none}
.co .co-emoji-toggle{
    display:inline-flex;align-items:center;justify-content:center;gap:7px;
    min-height:36px;padding:6px 11px;border:1px solid var(--co-line);
    border-radius:9px;background:var(--co-soft);color:var(--co-ink);
    font:inherit;font-size:.74rem;font-weight:700;line-height:1.5;cursor:pointer;
    transition:border-color .15s,background .15s,box-shadow .15s;
}
.co .co-emoji-toggle .co-icon{width:17px;height:17px}
.co .co-emoji-toggle:hover{border-color:var(--co-ink);background:var(--co-tint)}
.co .co-emoji-toggle:focus-visible,.co .co-emoji-close:focus-visible,.co .co-emoji-option:focus-visible{
    outline:2px solid var(--co-ink);outline-offset:2px;
}
.co .co-emoji-panel{
    position:absolute;inset-block-start:calc(100% + 8px);inset-inline-start:0;inset-inline-end:auto;z-index:30;
    display:grid;gap:10px;width:min(320px,calc(100vw - 64px));padding:12px;
    border:1px solid var(--co-line);border-radius:12px;background:var(--co-surface);
    box-shadow:0 12px 30px rgb(23 39 55 / 14%);
}
.co .co-emoji-panel[hidden]{display:none!important}
.co .co-emoji-panel-head{display:flex;align-items:center;justify-content:space-between;gap:10px;min-width:0}
.co .co-emoji-panel-head>div{display:grid;gap:2px;min-width:0}
.co .co-emoji-panel-head strong{font-size:.77rem;font-weight:750;color:var(--co-text)}
.co .co-emoji-panel-head small{font-size:.68rem;font-weight:400;color:var(--co-muted)}
.co .co-emoji-close{
    display:grid;place-items:center;flex:none;width:29px;height:29px;
    border:1px solid var(--co-line);border-radius:8px;background:var(--co-soft);
    color:var(--co-muted);font:inherit;font-size:1.1rem;line-height:1;cursor:pointer;
}
.co .co-emoji-grid{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:5px}
.co .co-emoji-option{
    display:grid;place-items:center;min-width:0;min-height:39px;padding:3px;
    border:1px solid transparent;border-radius:8px;background:var(--co-soft);
    color:var(--co-text);font-family:inherit;font-size:1.2rem;line-height:1;cursor:pointer;
    transition:background .12s,border-color .12s,transform .12s;
}
.co .co-emoji-option:hover{border-color:var(--co-line);background:var(--co-tint);transform:translateY(-1px)}
html[data-app-theme="dark"] .co .co-emoji-toggle{background:var(--co-soft);border-color:var(--co-line);color:var(--co-ink)}
html[data-app-theme="dark"] .co .co-emoji-panel{box-shadow:0 12px 30px rgb(0 0 0 / 28%)}
@container co (max-width:650px){
    .co .co-compose-card--content .co-editor{height:240px;min-height:200px;max-height:60vh}
    .co .co-emoji-panel{width:min(320px,calc(100vw - 56px))}
}
@container co (max-width:390px){
    .co .co-emoji-grid{grid-template-columns:repeat(5,minmax(0,1fr))}
    .co .co-emoji-toggle{min-height:34px;padding-inline:9px}
}


/* Searchable emoji picker — shared by the composer and conversation replies. */
.co .co-emoji-search {
    width: 100%;
    min-width: 0;
    min-height: 37px;
    padding: 8px 10px;
    border: 1px solid var(--co-line);
    border-radius: 8px;
    background: var(--co-soft);
    color: var(--co-text);
    font: inherit;
    font-size: .73rem;
    line-height: 1.6;
}
.co .co-emoji-search::placeholder {
    color: var(--co-muted);
    opacity: .85;
}
.co .co-emoji-search:focus {
    border-color: var(--co-ink);
    outline: 2px solid var(--co-tint);
    outline-offset: 1px;
}
.co .co-emoji-option[hidden] {
    display: none !important;
}
.co .co-emoji-empty {
    margin: 0;
    padding: 9px 10px;
    border: 1px dashed var(--co-line);
    border-radius: 8px;
    background: var(--co-soft);
    color: var(--co-muted);
    font-size: .7rem;
    text-align: center;
}
.co .co-emoji-empty[hidden] {
    display: none !important;
}

</style>
