#!/usr/bin/env python3
"""Local overlap evidence (P1A), step 2: real parallel HTTP requests.

Local development sites only (a loopback wp-env with the API gate open).
Reads setup.php's JSON and prints JSON results.

  python run.py same-day <fixture.json> <base_url> <first> <last>
      For each participant first..last (1-based): read today's version from
      both the native API and the website form, then release a native submit
      and a website form submit for the same day at the same moment (a thread
      barrier). Records each request's wall-clock start and end, so the report
      can show the two requests overlapped.

  python run.py cap-pair <fixture.json> <base_url> <participant> <round>
      One participant, two native submits for two different days (d001 and
      today, d038), each with a fresh request ID, released together.

Nothing here is part of the plugin. It sends only synthetic fixture data to
the given loopback URL.
"""

import json
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request


def soap(tag):
    return ("S — Scripture\nJohn 1:14 ({t})\n\nO — Observation\nThe Word became flesh ({t}).\n\n"
            "A — Application\nBe present with my family ({t}).\n\nP — Prayer\nLord, help me ({t}).").format(t=tag)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


OPENER = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect)  # No proxy discovery.


def http(method, url, headers=None, body=None):
    req = urllib.request.Request(url, data=body, method=method, headers=headers or {})
    try:
        with OPENER.open(req, timeout=30) as r:
            return r.status, dict(r.headers), r.read().decode('utf-8', 'replace')
    except urllib.error.HTTPError as e:
        return e.code, dict(e.headers), e.read().decode('utf-8', 'replace')


def native(base, p, method, route, data=None):
    headers = {'Authorization': 'Bearer ' + p['bearer']}
    body = None
    if data is not None:
        headers['Content-Type'] = 'application/json'
        body = json.dumps(data).encode()
    return http(method, base + '/wp-json/jlife-mobile/v1/' + route, headers, body)


def page_base(base, fx, p):
    _, _, html = http('GET', base + '/today/', {'Cookie': fx['cookie_name'] + '=' + p['cookie']})
    marker = 'name="jl_base" value="'
    i = html.find(marker)
    return html[i + len(marker): i + len(marker) + 64] if i >= 0 else None


def timed(fn, out, key, gate):
    gate.wait()
    start = time.time()
    status, headers, text = fn()
    out[key] = {'start': start, 'end': time.time(), 'status': status, 'location': headers.get('Location', ''), 'text': text}


def same_day(fx, base, first, last):
    results = []
    for n in range(first, last + 1):
        p = fx['participants'][n - 1]
        day = json.loads(native(base, p, 'GET', 'today')[2])
        web_base = page_base(base, fx, p)
        native_text = soap('native %d' % n)
        web_text = soap('web %d' % n)
        form = urllib.parse.urlencode({
            'jl_action': 'submit', 'jl_text': web_text, 'jl_day': day['day_key'],
            'jl_campaign': str(fx['campaign_id']), '_jlife_soap': p['soap_nonce'][day['day_key']], 'jl_base': web_base,
        }).encode()
        out, gate = {}, threading.Barrier(2)
        jobs = [
            threading.Thread(target=timed, args=(lambda: native(base, p, 'POST', 'submit', {
                'campaign_id': fx['campaign_id'], 'day_key': day['day_key'], 'version': day['version'], 'text': native_text}),
                out, 'native', gate)),
            threading.Thread(target=timed, args=(lambda: http('POST', base + '/today/', {
                'Cookie': fx['cookie_name'] + '=' + p['cookie'], 'Content-Type': 'application/x-www-form-urlencoded'}, form),
                out, 'web', gate)),
        ]
        for j in jobs:
            j.start()
        for j in jobs:
            j.join()
        nat, web = out['native'], out['web']
        nat_body = json.loads(nat['text']) if nat['text'].startswith('{') else {}
        results.append({
            'participant': n,
            'user_id': p['user_id'],
            'same_version_seen': day['version'] == web_base,
            'overlap_ms': round((min(nat['end'], web['end']) - max(nat['start'], web['start'])) * 1000, 1),
            'native': {'status': nat['status'], 'code': nat_body.get('code', 'ok' if nat['status'] == 200 else ''),
                       'ms': round((nat['end'] - nat['start']) * 1000, 1),
                       'conflict_day_has_web_text': ('(web %d)' % n) in json.dumps(nat_body.get('data', {}).get('day', {}))},
            'web': {'status': web['status'], 'ms': round((web['end'] - web['start']) * 1000, 1),
                    'redirect': web['location'].split('?')[-1] if web['location'] else '',
                    'recovery_shows_web_text': ('(web %d)' % n) in web['text'] and 'readonly' in web['text']},
        })
    return results


def cap_pair(fx, base, n, rnd):
    p = fx['participants'][n - 1]
    d001 = json.loads(native(base, p, 'GET', 'day?day_key=d001')[2])
    d038 = json.loads(native(base, p, 'GET', 'today')[2])
    out, gate = {}, threading.Barrier(2)
    jobs = [
        threading.Thread(target=timed, args=(lambda: native(base, p, 'POST', 'day/submit', {
            'campaign_id': fx['campaign_id'], 'day_key': 'd001', 'version': d001['version'],
            'text': soap('native cap d001 r%d' % rnd), 'request_id': 'cap-%s-d001-r%04d' % (fx['run'], rnd)}), out, 'd001', gate)),
        threading.Thread(target=timed, args=(lambda: native(base, p, 'POST', 'submit', {
            'campaign_id': fx['campaign_id'], 'day_key': 'd038', 'version': d038['version'],
            'text': soap('native cap d038 r%d' % rnd), 'request_id': 'cap-%s-d038-r%04d' % (fx['run'], rnd)}), out, 'd038', gate)),
    ]
    for j in jobs:
        j.start()
    for j in jobs:
        j.join()
    a, b = out['d001'], out['d038']
    code = lambda r: (json.loads(r['text']).get('code') if r['status'] != 200 else 'ok')
    return {
        'round': rnd,
        'overlap_ms': round((min(a['end'], b['end']) - max(a['start'], b['start'])) * 1000, 1),
        'd001': {'status': a['status'], 'code': code(a), 'ms': round((a['end'] - a['start']) * 1000, 1)},
        'd038': {'status': b['status'], 'code': code(b), 'ms': round((b['end'] - b['start']) * 1000, 1)},
    }


LOOPBACK = ('localhost', '127.0.0.1', '::1')


def loopback_only(base):
    """Refuse any base URL that is not plain HTTP(S) on this machine's loopback."""
    url = urllib.parse.urlsplit(base)
    host = (url.hostname or '').lower()
    if url.scheme not in ('http', 'https') or url.username or url.password or not (host in LOOPBACK or host.endswith('.localhost')):
        sys.exit('Refused: the base URL must be a loopback address (localhost, 127.0.0.1 or ::1).')


def main():
    if len(sys.argv) < 4:
        sys.exit(__doc__)
    mode, fixture, base = sys.argv[1], sys.argv[2], sys.argv[3].rstrip('/')
    loopback_only(base)  # Before the fixture (sessions, cookies) is read or anything is sent.
    with open(fixture, encoding='utf-8') as f:
        fx = json.load(f)
    if mode == 'same-day':
        print(json.dumps(same_day(fx, base, int(sys.argv[4]), int(sys.argv[5])), indent=1))
    elif mode == 'cap-pair':
        print(json.dumps(cap_pair(fx, base, int(sys.argv[4]), int(sys.argv[5]))))
    else:
        sys.exit('unknown mode')


if __name__ == '__main__':
    main()
