"""Exercise the actual drawer markup, JS and CSS with a mocked HTTP API.

Run: python tests/browser/notification-center.py (Playwright + Chromium required).
No ERP server or database is contacted. The Laravel feature tests cover the API.
"""
import math
import os
import re
from pathlib import Path
from urllib.parse import parse_qs, urlparse

from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[2]
layout = (ROOT / 'resources/views/layouts/app.blade.php').read_text()
panel = re.search(r'<section id="notifPanel".*?</section>', layout, re.S).group()
panel = panel.replace("{{ route('notifications.read-all', [], false) }}", '/notifications/read-all')
panel = panel.replace("{{ route('notifications.index', ['filter' => 'read'], false) }}", '/notifications?filter=read')
panel = panel.replace("{{ route('notifications.index', [], false) }}", '/notifications').replace('@csrf', '')
bell = re.search(r'<button class="app-icon-btn app-notification-btn".*?</button>', layout, re.S).group()


def item(number, read=False):
    return dict(id=number, title=f'اعلان {number}', message='جزئیات اعلان آزمایشی <img src=x onerror=alert(1)>',
                category='مالی', created_at='2026-11-25T08:00:00+00:00', created_at_human='چند لحظه پیش',
                read_at='2026-11-25' if read else None, open_url=f'/notifications/{number}/open',
                read_url=f'/notifications/{number}/read')


def html(history=False):
    # Render a second surface using the same shared data-attribute contract as the Blade page.
    page = panel.replace('id="notifPanel"', '').replace('class="notif-panel"', 'class="notif-center"').replace('role="dialog" aria-modal="true" aria-hidden="true"', '').replace('data-filter="unread"', 'data-filter="read"').replace('data-per-page="6"', 'data-per-page="20"')
    page = re.sub(r'\s+id="[^"]+"', '', page) if history else ''
    return f'''<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="csrf-token" content="mock">
    <link rel="stylesheet" href="/lib/bootstrap.rtl.min.css"><link rel="stylesheet" href="/css/Vazirmatn.css"><link rel="stylesheet" href="/css/admin-theme.css"><link rel="stylesheet" href="/css/app-shell.css"><link rel="stylesheet" href="/css/personnel-leave-actions.css"><link rel="stylesheet" href="/css/sidebar.css"><link rel="stylesheet" href="/css/app-theme.css"></head>
    <body data-notifications-count-url="/notifications/unread-count" data-notifications-latest-url="/notifications/latest"><div class="app-layout"><aside class="app-sidebar"><div class="sidebar-scroll"><div class="sidebar-section-main"><span class="sidebar-personnel-icon"><svg class="sidebar-icon" viewBox="0 0 24 24"></svg><span class="sidebar-correspondence-badge sidebar-personnel-total-badge" data-personnel-total-badge data-count="0" hidden></span></span><span class="sidebar-label">پرسنل و همکاری</span></div><a class="sidebar-sublink sidebar-correspondence-link">مکاتبات اداری<span class="sidebar-correspondence-badge sidebar-correspondence-badge--child" data-correspondence-badge hidden></span></a><a class="sidebar-sublink sidebar-leave-link"><span class="sidebar-leave-label">مرخصی‌های پرسنل</span><span class="sidebar-leave-badge" data-personnel-leave-badge data-count="0" hidden></span></a></div></aside><header style="height:62px;display:flex;justify-content:flex-end;align-items:center;padding:12px">{bell}</header>{page}</div><div id="notificationBackdrop" class="notification-backdrop" aria-hidden="true" hidden></div>{panel}<script src="/js/app-shell.js"></script><script defer src="/js/personnel-leave-actions.js"></script></body></html>'''


with sync_playwright() as playwright:
    browser = playwright.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH') or '/usr/bin/chromium', args=['--no-sandbox'])
    page = browser.new_page(viewport={'width': 1366, 'height': 768})
    items = [item(i) for i in range(120, 0, -1)]
    fail = {'read_all': False, 'list': False}
    correspondence = {'count': 2}
    leave_count = {'count': 0}
    errors = []
    decisions = []
    decision_failure = {'status': 200}
    page.on('pageerror', lambda error: errors.append(str(error)))

    def route_request(route):
        url = urlparse(route.request.url)
        path = url.path
        query = parse_qs(url.query)
        count = lambda: sum(not i['read_at'] for i in items)
        if path == '/notifications/unread-count':
            route.fulfill(json={'count': count(), 'correspondence_count': correspondence['count'], 'unseen_leave_count': leave_count['count']})
        elif path == '/notifications/latest':
            if fail['list']:
                route.fulfill(status=500, json={'message': 'failed'})
                return
            filter_name = query.get('filter', ['unread'])[0]
            rows = [i for i in items if bool(i['read_at']) == (filter_name == 'read')] if filter_name != 'all' else items
            limit = int(query.get('per_page', ['6'])[0])
            last = max(1, math.ceil(len(rows) / limit))
            number = min(last, int(query.get('page', ['1'])[0]))
            route.fulfill(json={'items': rows[(number-1)*limit:number*limit], 'count': count(), 'correspondence_count': correspondence['count'], 'unseen_leave_count': leave_count['count'], 'total': len(rows), 'page': number, 'last_page': last})
        elif path == '/personnel/leaves/42/decision':
            assert route.request.method == 'POST'
            decisions.append(route.request.post_data or '')
            status = decision_failure['status']
            if status == 200:
                for row in items:
                    if (row.get('decision') or {}).get('entry_id') == 42:
                        row.pop('decision')
            route.fulfill(status=status, json={'ok': status == 200, 'message': 'اطلاعات تغییر کرده است.'})
        elif path == '/notifications/read-all':
            assert route.request.method == 'POST'
            assert route.request.headers['x-csrf-token'] == 'mock'
            if fail['read_all']:
                route.fulfill(status=500, json={'message': 'failed'})
                return
            for row in items:
                row['read_at'] = '2026-11-25'
            route.fulfill(json={'ok': True, 'count': count()})
        elif re.fullmatch(r'/notifications/\d+/read', path):
            assert route.request.method == 'POST'
            next(i for i in items if i['id'] == int(path.split('/')[2]))['read_at'] = '2026-11-25'
            route.fulfill(json={'ok': True, 'count': count(), 'url': '/notifications?filter=read'})
        elif path in ('/', '/notifications'):
            route.fulfill(content_type='text/html', body=html(query.get('filter') == ['read']))
        elif path.startswith(('/css/', '/js/', '/lib/', '/fonts/')) and (ROOT / 'public' / path.lstrip('/')).is_file():
            route.fulfill(path=str(ROOT / 'public' / path.lstrip('/')))
        else:
            route.fulfill(status=404, body='')

    page.route('**/*', route_request)
    page.goto('http://127.0.0.1:8765/')
    expect(page.locator('#notifBadge')).to_have_text('۱۲۰')
    expect(page.locator('[data-correspondence-badge]')).to_have_text('۲')
    expect(page.locator('[data-personnel-total-badge]')).to_have_text('۲')
    expect(page.locator('[data-personnel-total-badge]')).to_be_visible()
    expect(page.locator('[data-personnel-leave-badge]')).to_be_hidden()
    page.locator('#notifBell').click()
    expect(page.locator('#notifList .notif-card')).to_have_count(6)
    expect(page.locator('#notificationBackdrop')).to_be_visible()
    assert page.locator('.app-layout').evaluate('(e) => e.inert')
    expect(page.locator('#notifUnreadText')).to_have_text('۱۲۰ خوانده‌نشده')
    assert page.locator('#notifList img').count() == 0, 'Notification content must be escaped'
    for width, height in [(1366, 768), (390, 844), (320, 568), (844, 390)]:
        page.set_viewport_size({'width': width, 'height': height})
        box = page.locator('#notifPanel').bounding_box()
        assert box['x'] >= 0 and box['x'] + box['width'] <= width + 1, (width, box)
        assert box['y'] + box['height'] <= height + 1, (height, box)
        assert page.locator('#notifList').evaluate('(e) => e.scrollWidth <= e.clientWidth + 1')
    page.set_viewport_size({'width': 390, 'height': 844})
    page.locator('#notifPanel [data-notification-step="1"]').click()
    expect(page.locator('#notifList form').first).to_have_attribute('data-notification-id', '114')
    page.locator('#notifList form').first.locator('button').click()
    page.wait_for_url('**/notifications?filter=read')
    expect(page.locator('#notifBadge')).to_have_text('۱۱۹')
    expect(page.locator('.notif-center .notif-card')).to_have_count(1)
    page.locator('#notifBell').click()
    expect(page.locator('#notifList form')).to_have_count(6)
    fail['read_all'] = True
    page.locator('#notifReadAllBtn').click()
    expect(page.locator('#notifPanel [data-notification-error]')).to_be_visible()
    expect(page.locator('#notifBadge')).to_have_text('۱۱۹')
    fail['read_all'] = False
    page.locator('#notifReadAllBtn').click()
    expect(page.locator('#notifBadge')).to_be_hidden()
    expect(page.locator('#notifList .notif-empty > span:last-child')).to_have_text('همه اعلان‌ها را خوانده‌اید.')
    expect(page.locator('.notif-center .notif-card')).to_have_count(20)
    expect(page.locator('#notifUnreadText')).to_have_text('۰ خوانده‌نشده')
    assert len(items) == 120 and all(i['read_at'] for i in items)
    leave_count['count'] = 3
    page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    expect(page.locator('[data-personnel-leave-badge]')).to_be_visible()
    expect(page.locator('[data-personnel-leave-badge]')).to_have_text('۳')
    expect(page.locator('[data-personnel-total-badge]')).to_have_text('۵')
    expect(page.locator('.sidebar-leave-link svg')).to_have_count(0)
    label_box = page.locator('.sidebar-leave-label').bounding_box()
    badge_box = page.locator('[data-personnel-leave-badge]').bounding_box()
    assert badge_box['x'] + badge_box['width'] <= label_box['x'] + 1

    correspondence['count'] = 105
    page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    expect(page.locator('[data-correspondence-badge]')).to_have_text('۹۹+')
    expect(page.locator('[data-personnel-total-badge]')).to_have_text('۹۹+')

    correspondence['count'] = 0
    page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    expect(page.locator('[data-correspondence-badge]')).to_have_attribute('hidden', '')
    expect(page.locator('[data-personnel-total-badge]')).to_have_text('۳')

    leave_count['count'] = 120
    page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    expect(page.locator('[data-personnel-leave-badge]')).to_have_text('۹۹+')
    expect(page.locator('[data-personnel-total-badge]')).to_have_text('۹۹+')

    leave_count['count'] = 0
    page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    expect(page.locator('[data-personnel-leave-badge]')).to_have_attribute('hidden', '')
    expect(page.locator('[data-personnel-total-badge]')).to_have_attribute('hidden', '')
    items.insert(0, item(121))
    page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    expect(page.locator('#notifBadge')).to_have_text('۱')
    expect(page.locator('#notifList form')).to_have_count(1)
    expect(page.locator('#notifList form')).to_have_attribute('data-notification-id', '121')
    fail['list'] = True
    page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    expect(page.locator('#notifPanel [data-notification-error]')).to_be_visible()
    fail['list'] = False
    page.locator('#notifPanel [data-notification-retry]').click()
    expect(page.locator('#notifPanel [data-notification-error]')).to_be_hidden()
    page.keyboard.press('Escape')
    expect(page.locator('#notifPanel')).to_be_hidden()
    expect(page.locator('#notificationBackdrop')).to_be_hidden()
    assert not page.locator('.app-layout').evaluate('(e) => e.inert')
    # Actionable leave notices must remain one visual card with sibling forms.
    leave = item(122)
    leave.update(title='درخواست مرخصی', category='پرسنل', message='درخواست همکار برای بررسی شما', decision={'entry_id': 42, 'version': 1, 'url': '/personnel/leaves/42/decision'})
    items.insert(0, leave)
    page.locator('#notifBell').click()
    card = page.locator('#notifList .notif-decision-card')
    expect(card).to_have_count(1)
    expect(card.locator('form')).to_have_count(2)
    expect(card.locator('[data-personnel-decision] form')).to_have_count(0)
    expect(card.get_by_role('button', name='تأیید درخواست', exact=True)).to_be_visible()
    assert page.locator('#notifList [data-personnel-decision]').count() == 1
    reject = card.get_by_role('button', name='رد درخواست', exact=True)
    reject.click()
    reason = card.locator('textarea')
    expect(reason).to_be_focused()
    card.get_by_role('button', name='ثبت رد درخواست').click()
    assert not decisions, 'Blank rejection submitted'
    expect(card.locator('[data-leave-feedback]')).to_contain_text('علت رد')
    reason.fill('امکان جایگزینی ندارم')
    card.get_by_role('button', name='انصراف').click()
    expect(reason).to_be_hidden()
    expect(reject).to_be_focused()
    reject.click()
    expect(reason).to_have_value('')
    reason.fill('امکان جایگزینی ندارم')
    # Ensure an unrelated arriving notice does not erase the open rejection draft.
    items.insert(0, item(123))
    page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    expect(page.locator('#notifBadge')).to_have_text('۳')
    expect(reason).to_have_value('امکان جایگزینی ندارم')
    expect(reason).to_be_focused()
    for width in (320, 390, 1366):
        page.set_viewport_size({'width': width, 'height': 844})
        assert card.evaluate('(e) => e.scrollWidth <= e.clientWidth + 1')
    decision_failure['status'] = 409
    card.get_by_role('button', name='ثبت رد درخواست').click()
    expect(card.locator('[data-leave-feedback]')).to_contain_text('اطلاعات تغییر کرده است.')
    expect(reason).to_have_value('امکان جایگزینی ندارم')
    decision_failure['status'] = 200
    card.get_by_role('button', name='ثبت رد درخواست').click()
    expect(card).to_have_count(0)
    assert len(decisions) == 2 and 'reject' in decisions[-1] and 'امکان جایگزینی ندارم' in decisions[-1]
    # A new current approver notification can be approved in place, exactly once.
    leave = item(124)
    leave.update(category='پرسنل', title='تأیید مرخصی', decision={'entry_id': 42, 'version': 2, 'url': '/personnel/leaves/42/decision'})
    items.insert(0, leave)
    page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    expect(card).to_have_count(1)
    card.get_by_role('button', name='تأیید درخواست', exact=True).evaluate('(button) => { button.click(); button.click(); }')
    expect(card).to_have_count(0)
    assert len(decisions) == 3 and 'approve' in decisions[-1]
    assert not errors, errors
    browser.close()
    print('PASS: real Chromium drawer, responsive layout (4 viewports), exact counts, pagination, history, read-one/read-all, new arrivals, retry, escaping, keyboard dismissal, inline leave approval/rejection and draft preservation (mock API).')
