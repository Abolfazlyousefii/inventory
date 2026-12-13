"""Exercise the isolated sales-followup demo with real Chromium, without an ERP or network.

Usage: python tests/browser/sales-followup-demo.py
Requires Python Playwright and a local Chrome, Edge, or Chromium browser.
Uses CHROMIUM_PATH if supplied, then Playwright Chromium, then installed browsers.
Existing public CSS, fonts, and JS are inlined in memory solely for the test fixture.
"""
from pathlib import Path
import base64
import mimetypes
import os
import re
import shutil
import sys

try:
    from playwright.sync_api import sync_playwright, expect
except ModuleNotFoundError as exc:
    if exc.name != 'playwright':
        raise
    raise SystemExit('Playwright is required. Run: python -m pip install playwright') from None

PUBLIC = Path(__file__).resolve().parents[2] / 'public'


def fixture():
    html = (PUBLIC / 'demos/sales-followup-management.html').read_text(encoding='utf-8')
    deferred = []

    def script(match):
        path = PUBLIC / match[1].removeprefix('../').split('?')[0]
        tag = '<script>' + path.read_text(encoding='utf-8') + '</script>'
        if 'defer' in match[0]:
            deferred.append(tag)
            return ''
        return tag

    def stylesheet(match):
        path = PUBLIC / match[1].removeprefix('../').split('?')[0]
        css = path.read_text(encoding='utf-8')

        def asset(m):
            source = path.parent / m[1].strip('\'"')
            mime = mimetypes.guess_type(str(source))[0] or 'application/octet-stream'
            return f'url(data:{mime};base64,{base64.b64encode(source.read_bytes()).decode()})'

        return '<style>' + re.sub(r'url\(([^)]+)\)', asset, css) + '</style>'

    html = re.sub(r'<script src="([^"]+)"[^>]*></script>', script, html)
    html = re.sub(r'<link rel="stylesheet" href="([^"]+)">', stylesheet, html)
    return html.replace('</body>', ''.join(deferred) + '</body>')


def run(page):
    errors = []
    requests = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.on('request', lambda request: requests.append(request.url) if request.url.startswith(('http:', 'https:')) else None)
    page.set_content(fixture())
    page.evaluate('document.fonts.ready')
    expect(page.locator('#kpis .kpi')).to_have_count(4)
    assert page.locator('#kpis .kpi strong').all_text_contents() == ['۴۸','۱۲','۷','۹']
    assert page.locator('#donut .donut-center strong').inner_text() == '۸۰'
    assert page.locator('#team-list .team-row').count() == 4
    assert 'خارج از تیم' not in page.locator('#seller').inner_text()
    today = page.evaluate('SalesFollowupDemo.TODAY')

    def click(action, scope=''):
        page.locator(f'{scope} [data-action="{action}"]'.strip()).first.click()

    def tab(name):
        page.locator(f'#tabs [data-tab="{name}"]').click()

    def close():
        page.locator('#drawer .drawer-head [data-action="close-drawer"]').click()
        expect(page.locator('#drawer')).not_to_be_visible()

    def form_submit():
        page.locator('#drawer form button[type=submit]').first.click()

    def no_overflow():
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth + 1')

    # The outcome guide describes both charts, distinguishes sample categories
    # from existing ERP fields, and works without a hover-capable pointer.
    guide = page.locator('#outcome-guide')
    summary = guide.locator('summary')
    expect(summary).to_be_visible()
    expect(summary).to_contain_text('راهنمای نتیجه‌ها')
    expect(summary).to_contain_text('دسته‌بندی پیشنهادی')
    expect(guide.locator('dl')).not_to_be_visible()
    summary.focus()
    summary.press('Enter')
    expect(guide.locator('dl')).to_be_visible()
    categories = page.evaluate('SalesFollowupDemo.outcomes')
    rows = guide.locator('[data-outcome-key]')
    assert rows.count() == len(categories) == 6
    for key, outcome in categories.items():
        row = rows.filter(has=page.locator(f'dt[data-key="{key}"]'))
        expect(row.locator('dt')).to_have_text(outcome['label'])
        expect(row.locator('dd')).to_have_text(outcome['description'])
        assert row.locator('.legend-dot').evaluate('(el)=>el.style.getPropertyValue("--chart-color")') == outcome['color']
    expect(guide.locator('.outcome-source')).to_contain_text('داده‌های نمونه')
    expect(guide.locator('.outcome-source')).to_contain_text('متن آزاد')
    expect(guide.locator('.outcome-source')).to_contain_text('تماس، پیام، مراجعه و یادداشت')
    expect(guide.locator('[data-outcome-key=agreed] dd')).to_contain_text('فروش قطعی')
    expect(guide.locator('[data-outcome-key=legacy] dd')).to_contain_text('حدس')
    page.select_option('#period','today')
    expect(guide.locator('dl')).to_be_visible()
    expect(rows).to_have_count(6)
    page.select_option('#period','week')
    summary.press('Space')
    expect(guide.locator('dl')).not_to_be_visible()
    for key, outcome in categories.items():
        expect(page.locator(f'#trend-legend [data-outcome-key="{key}"]')).to_have_attribute('title',outcome['description'])
    no_overflow()

    # Chart tooltip and exact drill-down must describe the same scoped records.
    tooltip = page.locator('#chart-tooltip')
    day = page.locator('#trend .day-bar').nth(4)
    day_value = int(day.get_attribute('data-day'))
    expected_day = page.evaluate('(day) => {const M=SalesFollowupDemo;return M.reportList(M.seed(),"manager",{start:day,end:day}).map(r=>r.id).sort()}', day_value)
    def check_review_breakdown(ids):
        expected = page.evaluate('''(ids)=>{const M=SalesFollowupDemo,counts={};for(const r of M.seed().reports){if(ids.includes(r.id)){const status=M.current(r).review.status;counts[status]=(counts[status]||0)+1;}}return Object.fromEntries(Object.entries(counts).map(([k,v])=>[k,M.num.format(v)]));}''', ids)
        actual = tooltip.locator('[data-review-status]').evaluate_all('(rows)=>Object.fromEntries(rows.map(row=>[row.dataset.reviewStatus,row.querySelector(".tip-value").textContent.trim()]))')
        assert actual == expected, (actual, expected)
        for status in ('pending','clarification','approved','legacy'):
            if status not in expected:
                expect(tooltip.locator(f'[data-review-status="{status}"]')).to_have_count(0)
        assert tooltip.locator('.tip-value').evaluate_all('(values)=>values.every(el=>el.textContent.trim()!=="۰")')
        expect(tooltip.locator('.tip-hint')).to_be_visible()

    def drawer_ids():
        return sorted(page.locator('#drawer .record-row').evaluate_all('(rows)=>rows.map(r=>r.dataset.id)'))
    day.locator('.day-total').hover(position={'x':4,'y':4})
    expect(tooltip).to_be_visible()
    expect(tooltip).to_contain_text('۲۴ ارتباط')
    check_review_breakdown(expected_day)
    day.locator('.day-total').click(position={'x':4,'y':4})
    assert drawer_ids() == expected_day
    expect(tooltip).not_to_be_visible()
    close()
    # All colored pieces of this stack must be independently clickable.
    for key in day.locator('.bar-segment').evaluate_all('(parts)=>parts.map(p=>p.dataset.key)'):
        segment=day.locator(f'.bar-segment[data-key="{key}"]')
        expected_segment=page.evaluate('([day,key]) => {const M=SalesFollowupDemo;return M.reportList(M.seed(),"manager",{start:day,end:day}).filter(r=>(M.current(r).outcome||"legacy")===key).map(r=>r.id).sort()}', [day_value,key])
        name=page.evaluate('(key)=>SalesFollowupDemo.outcomes[key].label',key)
        segment.hover()
        expect(tooltip).to_contain_text(name)
        expect(tooltip).to_contain_text(page.evaluate('(n)=>SalesFollowupDemo.num.format(n)+" ارتباط"',len(expected_segment)))
        check_review_breakdown(expected_segment)
        segment.click()
        assert drawer_ids() == expected_segment
        expect(page.locator('#drawer-title')).to_contain_text(name)
        close()
    # The user's reported Monday/negotiation example has no zero-status rows.
    monday=page.locator('#trend .day-bar').nth(2).locator('[data-key=negotiation]')
    monday.hover()
    expect(tooltip).to_contain_text('۳ ارتباط')
    expect(tooltip).to_contain_text('۳ مشتری یکتا')
    expect(tooltip).to_contain_text('۳۰٪ از ۱۰ ارتباط همان روز')
    expect(tooltip.locator('[data-review-status]')).to_have_count(1)
    expect(tooltip.locator('[data-review-status=approved] .tip-value')).to_have_text('۳')
    for status in ('pending','clarification','legacy'):
        expect(tooltip).not_to_contain_text(page.evaluate('(key)=>SalesFollowupDemo.reviews[key]',status))
    # The painted SVG arcs themselves, not just their legend, are interactive.
    import math
    bounds=page.locator('#donut svg').bounding_box()
    outcomes=page.evaluate('()=>{const M=SalesFollowupDemo,d=M.dashboard(M.seed(),"manager",{...M.range("week"),seller:"all"});return Object.entries(d.outcomes).filter(([k,v])=>k!=="legacy"&&v>0)}')
    offset=0
    for key,count in outcomes:
        angle=math.radians(360*(offset+count/2)/80)
        x=bounds['x']+bounds['width']*(60+47*math.sin(angle))/120
        y=bounds['y']+bounds['height']*(60-47*math.cos(angle))/120
        page.mouse.move(x,y)
        name=page.evaluate('(key)=>SalesFollowupDemo.outcomes[key].label',key)
        expect(tooltip).to_contain_text(name)
        expect(tooltip).to_contain_text(page.evaluate('(n)=>SalesFollowupDemo.num.format(n)+" ارتباط"',count))
        expect(tooltip).to_contain_text(page.evaluate('(n)=>SalesFollowupDemo.num.format(n/80*100)+"٪"',count))
        expected_outcome=page.evaluate('(key)=>{const M=SalesFollowupDemo;return M.reportList(M.seed(),"manager",M.range("week")).filter(r=>(M.current(r).outcome||"legacy")===key).map(r=>r.id).sort()}',key)
        check_review_breakdown(expected_outcome)
        page.mouse.click(x,y)
        assert drawer_ids() == expected_outcome
        close()
        offset+=count
    legend=page.locator('#outcome-legend [data-key=negotiation]')
    legend.focus()
    expect(tooltip).to_contain_text('۳۰ ارتباط')
    legend.press('Enter')
    expect(page.locator('#drawer .record-row')).to_have_count(30)
    close()
    page.locator('#donut-foot [data-key=legacy]').hover()
    expect(tooltip).to_contain_text('۳ ارتباط')
    check_review_breakdown(page.evaluate('()=>{const M=SalesFollowupDemo;return M.reportList(M.seed(),"manager",M.range("week")).filter(r=>!M.current(r).outcome).map(r=>r.id)}'))
    page.locator('#donut-foot [data-key=legacy]').click()
    expect(page.locator('#drawer .record-row')).to_have_count(3)
    close()
    bar=page.locator('#team-list .track[data-id=s1]')
    bar.hover()
    expect(tooltip).to_contain_text('۱۸ مشتری یکتا')
    expected_team=page.evaluate('()=>{const M=SalesFollowupDemo;return M.reportList(M.seed(),"manager",{...M.range("week"),seller:"s1"}).map(r=>r.id).sort()}')
    check_review_breakdown(expected_team)
    bar.click()
    expect(page.locator('#drawer .chart-customer')).to_have_count(18)
    assert drawer_ids() == expected_team
    page.locator('#drawer .chart-customer summary').first.click()
    expect(page.locator('#drawer .chart-customer[open] .record-row').first).to_be_visible()
    close()
    for chart,field,owner in [('team-pending','pendingRows','authorId'),('team-overdue','overdueRows','assignedTo')]:
        target=page.locator(f'#team-list [data-chart="{chart}"][data-id=s1]')
        expected_ids=page.evaluate('([field,owner])=>{const M=SalesFollowupDemo,d=M.dashboard(M.seed(),"manager",M.range("week"));return d[field].filter(r=>r[owner]==="s1").map(r=>r.id).sort()}',[field,owner])
        target.hover()
        expect(tooltip).to_contain_text(page.evaluate('(n)=>SalesFollowupDemo.num.format(n)',len(expected_ids)))
        target.click()
        assert drawer_ids() == expected_ids
        close()
    page.select_option('#seller','s1')
    legend=page.locator('#outcome-legend [data-key=negotiation]')
    legend.hover()
    expected_filtered=page.evaluate('()=>{const M=SalesFollowupDemo;return M.reportList(M.seed(),"manager",{...M.range("week"),seller:"s1"}).filter(r=>M.current(r).outcome==="negotiation").map(r=>r.id).sort()}')
    expect(tooltip).to_contain_text(page.evaluate('(n)=>SalesFollowupDemo.num.format(n)+" ارتباط"',len(expected_filtered)))
    check_review_breakdown(expected_filtered)
    legend.click()
    assert drawer_ids() == expected_filtered
    close()
    page.select_option('#seller','all')
    click('old-overdue','#old-warning')
    expect(page.locator('#queue-results .record-row')).to_have_count(4)
    tab('overview')
    click('all-actions','#overview')
    expect(page.locator('#queue-count')).to_contain_text('۱۹')
    click('queue-more','#queue')
    expect(page.locator('#queue-results .record-row')).to_have_count(19)
    tab('overview')
    page.select_option('#period','today')
    assert page.locator('#trend .day-bar').count() == 1
    page.select_option('#period','month')
    assert page.locator('#trend .day-bar').count() == 30
    empty_day = page.locator('#trend .day-bar').filter(has_not=page.locator('.bar-segment')).first
    empty_day.locator('.day-total').hover(position={'x':4,'y':4})
    expect(tooltip).to_contain_text('موردی برای نمایش نیست')
    expect(tooltip.locator('.tip-value')).to_have_count(0)
    expect(tooltip.locator('[data-review-status]')).to_have_count(0)
    empty_day.locator('.day-total').click(position={'x':4,'y':4})
    expect(page.locator('#drawer .record-row')).to_have_count(0)
    close()
    page.select_option('#period','custom')
    page.fill('#custom-range [name=from]','۱۴۰۵/۱۲/۳۰')
    page.fill('#custom-range [name=to]','۱۴۰۵/۱۲/۳۰')
    page.locator('#custom-range button[type=submit]').click()
    expect(page.locator('#range-error')).not_to_be_empty()
    page.fill('#custom-range [name=from]','۱۴۰۵/۰۹/۱۴')
    page.fill('#custom-range [name=to]','۱۴۰۵/۰۹/۲۰')
    page.locator('#custom-range button[type=submit]').click()
    assert page.locator('#trend .day-bar').count() == 7
    page.locator('#edit-range').click()
    expect(page.locator('#custom-range')).to_be_visible()
    click('cancel-range','#custom-range')
    page.select_option('#period','week')

    # Manager approval is individual; requesting clarification preserves pending count.
    page.select_option('#seller','s1')
    assert page.locator('#kpis .kpi strong').all_text_contents()[0:2] == ['۱۸','۴']
    tab('queue')
    page.select_option('#queue-status','pending')
    first = page.locator('#queue-results .record-row').first
    approval_id = first.get_attribute('data-id')
    first.click()
    expect(page.locator('#drawer .detail-badges')).to_contain_text('منتظر تأیید')
    close()
    expect(page.locator(f'#queue-results [data-id="{approval_id}"]')).to_be_visible()
    page.locator(f'#queue-results [data-id="{approval_id}"]').click()
    page.locator('#drawer [value=approved]').click()
    expect(page.locator('#drawer')).not_to_be_visible()
    expect(page.locator(f'#queue-results [data-id="{approval_id}"]')).to_have_count(0)
    first = page.locator('#queue-results .record-row').first
    clarified_id = first.get_attribute('data-id')
    first.click()
    page.locator('#drawer [value=clarification]').click()
    expect(page.locator('#drawer .form-error')).not_to_be_empty()
    page.fill('#drawer [name=reason]','لطفاً قیمت را روشن کنید')
    page.locator('#drawer [value=clarification]').click()
    expect(page.locator('#drawer')).not_to_be_visible()
    page.select_option('#queue-status','clarification')
    expect(page.locator(f'#queue-results [data-id="{clarified_id}"]')).to_be_visible()

    # Seller sees only own reports, creates revised version and manager sees it immediately.
    page.select_option('#actor','s1')
    expect(page.locator('#new-task')).to_be_visible()
    tab('queue')
    page.select_option('#queue-status','clarification')
    page.locator(f'#queue-results [data-id="{clarified_id}"]').click()
    expect(page.locator('#drawer-body')).to_contain_text('لطفاً قیمت را روشن کنید')
    click('revise','#drawer')
    page.fill('#drawer [name=body]','نسخه اصلاح‌شده برای آزمون')
    page.select_option('#drawer [name=outcome]','quote')
    page.fill('#drawer [name=nextAction]','ارسال قیمت')
    form_submit()
    page.select_option('#actor','manager')
    page.select_option('#seller','s1')
    tab('queue')
    page.select_option('#queue-status','pending')
    page.locator(f'#queue-results [data-id="{clarified_id}"]').click()
    expect(page.locator('#drawer-kicker')).to_contain_text('نسخه ۲')
    page.locator('#drawer .history summary').click()
    expect(page.locator('#drawer .history')).to_contain_text('لطفاً قیمت را روشن کنید')
    page.locator('#drawer [value=approved]').click()

    # Manager calendar is view-only; seller creation, edit, cancellation, completion.
    tab('calendar')
    expect(page.locator('#new-task')).not_to_be_visible()
    assert page.locator('#calendar-body .cell-add').count() == 0
    page.locator('#calendar-body .event').first.click()
    expect(page.locator('#drawer-body')).to_contain_text('مدیر فقط مشاهده می‌کند')
    assert page.locator('#drawer [data-action=task-action]').count() == 0
    close()
    page.select_option('#actor','s1')
    page.locator('#calendar-views [data-view=day]').click()
    click('connection')
    page.locator('#new-task').click()
    page.fill('#drawer [data-customer-search]','نمونه الف')
    assert page.locator('#drawer [name=customerId] option').count() == 2
    page.select_option('#drawer [name=customerId]','s1-c1')
    title = '<img src=x onerror=alert(1)> پیگیری آزمون'
    page.fill('#drawer [name=title]',title)
    page.fill('#drawer [name=time]','18:00')
    form_submit()
    expect(page.locator('#drawer .form-error')).to_contain_text('ارتباط نمونه قطع است')
    expect(page.locator('#drawer [name=title]')).to_have_value(title)
    page.locator('#drawer-connection').click()
    expect(page.locator('#drawer [name=title]')).to_have_value(title)
    form_submit()
    expect(page.locator('#drawer')).not_to_be_visible()
    created = page.locator('#calendar-body .event').filter(has_text=title)
    expect(created).to_have_count(1)
    task_id = created.get_attribute('data-id')
    assert created.locator('img').count() == 0
    created.click()
    page.locator('#drawer [data-op=reschedule]').click()
    page.fill('#drawer [name=date]','۱۴۰۵/۰۹/۲۱')
    page.fill('#drawer [name=time]','10:00')
    page.fill('#drawer [name=reason]','تغییر موعد نمونه')
    form_submit()
    expect(page.locator('#calendar-body .event').filter(has_text=title)).to_have_count(1)
    # Drag is only a proposal; reason is required before actual change.
    page.locator('#calendar-views [data-view=week]').click()
    event = page.locator(f'#calendar-body [data-id="{task_id}"]')
    target = page.locator(f'#calendar-body [data-drop-day="{today+2}"]')
    event.drag_to(target)
    expect(page.locator('#drawer-title')).to_have_text('تأیید تغییر موعد')
    expect(page.locator('#drawer [name=date]')).to_have_value('۱۴۰۵/۰۹/۲۲')
    close()
    expect(page.locator(f'#calendar-body [data-drop-day="{today+1}"] [data-id="{task_id}"]')).to_have_count(1)
    event.drag_to(target)
    page.fill('#drawer [name=reason]','تأیید کشیدن رویداد')
    form_submit()
    expect(page.locator(f'#calendar-body [data-drop-day="{today+2}"] [data-id="{task_id}"]')).to_have_count(1)
    page.locator(f'#calendar-body [data-id="{task_id}"]').click()
    page.locator('#drawer [data-op=complete]').click()
    page.fill('#drawer [name=body]','ارتباط تکمیل شد')
    page.select_option('#drawer [name=outcome]','agreed')
    page.fill('#drawer [name=nextAction]','نیازی به پیگیری نیست')
    form_submit()
    expect(page.locator(f'#calendar-body [data-id="{task_id}"]')).to_have_class(re.compile(r'\bdone\b'))
    page.locator(f'#calendar-body [data-id="{task_id}"]').click()
    expect(page.locator('#drawer .detail-badges')).to_contain_text('منتظر تأیید')
    assert page.locator('#drawer [data-op=complete]').count() == 0
    close()
    page.locator('#calendar-views [data-view=day]').click()
    page.locator('#new-task').click()
    page.select_option('#drawer [name=customerId]','s1-c2')
    page.fill('#drawer [name=title]','لغو آزمون')
    form_submit()
    page.locator('#calendar-body .event').filter(has_text='لغو آزمون').click()
    page.locator('#drawer [data-op=cancel]').click()
    page.fill('#drawer [name=reason]','لغو به درخواست مشتری')
    form_submit()
    expect(page.locator('#calendar-body .event').filter(has_text='لغو آزمون')).to_have_class(re.compile(r'\bcancelled\b'))
    tab('queue')
    page.select_option('#queue-status','pending')
    page.fill('#queue-search','ارتباط تکمیل شد')
    expect(page.locator('#queue-results .record-row')).to_have_count(1)

    # Width and theme checks on manager dashboard and calendar.
    for width in (1504, 1024, 768, 390, 320):
        page.set_viewport_size({'width':width,'height':1011 if width==1504 else 844})
        page.select_option('#actor','manager')
        no_overflow()
        if page.locator('html').get_attribute('data-app-theme') != 'dark':
            page.locator('#appThemeToggle').click()
        expect(page.locator('html')).to_have_attribute('data-app-theme','dark')
        no_overflow()
        if width in (390, 320):
            summary.click()
            expect(guide.locator('dl')).to_be_visible()
            expect(rows).to_have_count(6)
            no_overflow()
            summary.click()
            expect(guide.locator('dl')).not_to_be_visible()
            legend=page.locator('#outcome-legend [data-key=negotiation]')
            legend.hover()
            expect(tooltip).to_be_visible()
            box=tooltip.bounding_box()
            assert box['x']>=0 and box['x']+box['width']<=width and box['y']>=0 and box['y']+box['height']<=844
            legend.click()
            expect(page.locator('#drawer .record-row').first).to_be_visible()
            close()
        page.select_option('#actor','s1')
        page.locator('#calendar-views [data-view=month]').click()
        no_overflow()
        page.locator(f'#calendar-body [data-action=calendar-day][data-day="{today}"]').first.click()
        expect(page.locator('#calendar-body .agenda')).to_be_visible()
        no_overflow()
    assert not errors, errors
    assert not requests, requests
    print('PASS: dashboard, filters, outcome definitions and provenance guide, exact nonzero chart tooltips/drill-down, review versions, calendar, drag confirmation, offline form, XSS escaping, dark mode and responsive layout; no network requests or JS errors.')


def browser_options(chromium):
    # Use an explicitly selected executable first; never silently ignore a bad path.
    explicit = os.environ.get('CHROMIUM_PATH')
    if explicit:
        path = Path(explicit).expanduser()
        if not path.is_file():
            raise SystemExit(f'CHROMIUM_PATH does not point to an existing browser executable: {path}')
        return {'executable_path': str(path)}

    # The regular Playwright browser may be installed without the headless shell.
    # Using its actual executable avoids relying on the separately downloaded shell.
    bundled = Path(chromium.executable_path)
    if bundled.is_file():
        return {'executable_path': str(bundled)}

    candidates = []
    if sys.platform == 'win32':
        for name in ('LOCALAPPDATA', 'ProgramFiles', 'ProgramFiles(x86)', 'ProgramW6432'):
            if root := os.environ.get(name):
                candidates.extend(Path(root) / relative for relative in (
                    'Google/Chrome/Application/chrome.exe',
                    'Microsoft/Edge/Application/msedge.exe',
                    'Chromium/Application/chrome.exe',
                ))
    elif sys.platform == 'darwin':
        for root in (Path('/Applications'), Path.home() / 'Applications'):
            candidates.extend(root / relative for relative in (
                'Google Chrome.app/Contents/MacOS/Google Chrome',
                'Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
                'Chromium.app/Contents/MacOS/Chromium',
            ))
    for name in ('chrome', 'msedge', 'google-chrome', 'google-chrome-stable',
                 'microsoft-edge', 'microsoft-edge-stable', 'chromium', 'chromium-browser'):
        if path := shutil.which(name):
            candidates.append(Path(path))
    for path in candidates:
        if path.is_file():
            return {'executable_path': str(path)}
    raise SystemExit('No Chrome, Edge or Chromium executable was found. Install a supported browser, or set CHROMIUM_PATH to an existing browser executable. The Playwright browser download is optional if a local browser is available.')


if __name__ == '__main__':
    with sync_playwright() as playwright:
        launch_options = browser_options(playwright.chromium)
        print(f'Browser: {launch_options["executable_path"]}', flush=True)
        browser = playwright.chromium.launch(headless=True, **launch_options)
        page = browser.new_page(viewport={'width':1504,'height':1011}, locale='fa-IR', timezone_id='Asia/Tehran', reduced_motion='reduce')
        page.set_default_timeout(5000)
        try:
            run(page)
        finally:
            browser.close()
