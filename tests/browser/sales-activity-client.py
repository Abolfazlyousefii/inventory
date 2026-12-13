"""Client-only regression using intercepted fixture responses, not Laravel or production records.
Run from the checkout with Playwright and an installed Chromium/Chrome/Edge.
"""
import html
import json
import os
import shutil
from pathlib import Path
from urllib.parse import urlparse, parse_qs
from playwright.sync_api import sync_playwright, expect

ROOT = Path(__file__).resolve().parents[2]
BASE = 'http://127.0.0.1:8765'

def panel(mode='outcomes'):
    tip = html.escape(json.dumps({'heading':'مذاکره' if mode=='outcomes' else 'در انتظار مالی','context':'۱۴۰۵/۰۹/۲۰','color':'#4278df','metrics':[{'count':3,'label':'ارتباط'},{'count':2,'label':'مشتری یکتا'}],'share':{'part':3,'total':10,'unit':'ارتباط'},'breakdown':[{'count':0,'label':'منتظر تأیید'},{'count':3,'label':'تأییدشده','tone':'approved'}]},ensure_ascii=False),quote=True)
    bucket = 'negotiation' if mode=='outcomes' else 'pre_finance'
    return f'''<div id="sf-panel" data-sf-refresh-url="/commercial/sales-activity?mode={mode}" data-sf-fetched="۱۲:۰۰"><span id="sf-freshness">آخرین دریافت</span><p id="sf-request-error" hidden></p>
      <form data-sf-filter action="/commercial/sales-activity"><input name="q"><button>اعمال</button></form>
      <div class="sf-mode-switch"><a data-sf-nav href="/commercial/sales-activity?mode=documents">وضعیت اسناد فروش</a></div>
      <div class="sf-kpis">{''.join('<div class="sf-kpi"><strong>۳</strong>مشتری</div>' for _ in range(4))}</div>
      <div class="sf-charts"><article class="sf-panel"><h2>{mode}</h2><a id="segment" data-sf-open data-sf-tip="{tip}" href="/commercial/sales-activity/details?mode={mode}&amp;slice=trend&amp;day=2026-12-11&amp;bucket={bucket}">جزئیات</a></article><article class="sf-panel">نمودار حلقه‌ای</article></div></div>'''

def document(mode):
    return f'''<!doctype html><html dir="rtl" lang="fa"><head><meta charset="utf-8"><meta name="csrf-token" content="fixture"><link rel="stylesheet" href="/css/sales-activity.css"></head><body><main class="sf-page" data-sf-root>{panel(mode)}<dialog id="sf-drawer" class="sf-drawer"><button data-sf-close>بستن</button><div id="sf-drawer-body"></div></dialog><div class="sf-tooltip" id="sf-tooltip" hidden></div></main><script src="/js/customer-followups.js"></script><script src="/js/sales-activity.js"></script></body></html>'''

requested=[]

def serve(route):
    url=urlparse(route.request.url); path=url.path; query=parse_qs(url.query); requested.append((path,query))
    if path.startswith(('/css/','/js/')):
        f=ROOT/'public'/path.lstrip('/')
        route.fulfill(status=200,content_type='text/css' if path.endswith('.css') else 'application/javascript',body=f.read_text(encoding='utf-8'));return
    if path.endswith('/details'):
        route.fulfill(status=200,content_type='text/html',body='<div data-sf-fragment><p id="slice">'+html.escape(query['bucket'][0])+'</p><form data-cf-form action="/save"><textarea name="reason"></textarea><button type="submit">ثبت</button><p data-cf-message></p></form></div>');return
    if path=='/save':
        route.fulfill(status=422,content_type='application/json',body=json.dumps({'message':'validation error'}));return
    mode=query.get('mode',['outcomes'])[0]; fragment=route.request.headers.get('x-requested-with')=='XMLHttpRequest'
    route.fulfill(status=200,content_type='text/html',body=panel(mode) if fragment else document(mode))

with sync_playwright() as pw:
    paths=[os.environ.get('CHROMIUM_PATH'),shutil.which('chromium'),shutil.which('google-chrome'),str(Path(os.environ.get('PROGRAMFILES','C:/Program Files'))/'Google/Chrome/Application/chrome.exe'),str(Path(os.environ.get('PROGRAMFILES(X86)','C:/Program Files (x86)'))/'Microsoft/Edge/Application/msedge.exe')]
    executable=next((x for x in paths if x and Path(x).is_file()),None)
    browser=pw.chromium.launch(headless=True,**({'executable_path':executable} if executable else {}))
    page=browser.new_page(viewport={'width':1360,'height':800});errors=[];page.on('pageerror',lambda e: errors.append(str(e)));page.route(BASE+'/**',serve)
    page.add_init_script('const sfSetInterval=window.setInterval;window.setInterval=(cb,ms,...a)=>{if(ms===45000)window.__sfRefresh=cb;return sfSetInterval(cb,ms,...a)};')
    page.goto(BASE+'/commercial/sales-activity');page.locator('#segment').hover();expect(page.locator('#sf-tooltip')).to_be_visible();expect(page.locator('#sf-tooltip')).to_contain_text('تأییدشده');expect(page.locator('#sf-tooltip')).not_to_contain_text('منتظر تأیید');expect(page.locator('#sf-tooltip')).to_contain_text('۳۰٪')
    page.locator('#segment').click();expect(page.locator('#slice')).to_have_text('negotiation');assert requested[-1][1]['day']==['2026-12-11']
    page.locator('textarea').fill('keep draft');before=len(requested);page.evaluate('window.__sfRefresh()');page.wait_for_timeout(150);assert len(requested)==before
    page.get_by_role('button',name='ثبت',exact=True).click();expect(page.locator('[data-cf-message]')).to_have_text('validation error');expect(page.locator('textarea')).to_have_value('keep draft')
    page.locator('[data-sf-close]').click();page.locator('[data-sf-nav]').click();expect(page.locator('.sf-panel h2')).to_have_text('documents');page.locator('#segment').click();expect(page.locator('#slice')).to_have_text('pre_finance');page.locator('[data-sf-close]').click()
    page.set_viewport_size({'width':375,'height':800});assert page.evaluate('document.documentElement.scrollWidth <= innerWidth');assert not errors,errors
    browser.close()
print('Client browser fixture passed: exact requests, zero suppression, mode switching, retained drafts, mobile width')
