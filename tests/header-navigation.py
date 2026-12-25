"""Verify the shared header with real sessions on a disposable SQLite site."""
import json
import os
from pathlib import Path
import re
import runpy
import sqlite3
import tempfile
from urllib.request import Request
from xml.etree import ElementTree

setup = runpy.run_path(str(Path(__file__).with_name('installation-http.py')))


def check(site, themes):
    guest, admin, member = (setup['client']() for _ in range(3))

    def rpc(client, name, *args):
        token = setup['rpc_token'](client.open(site).read().decode())
        body = json.dumps(dict(__ghoti_async=1, fn=name, token=token, args=args)).encode()
        response = json.load(client.open(Request(site, body, {'Content-Type': 'application/json'})))
        assert response['ok'], response
        return response['result']

    assert int(rpc(admin, 'login', 'shell-admin', setup['ADMIN_PASSWORD'])) > 0
    assert rpc(admin, 'saveSiteSettings', {'allowRegister': 1, 'adminVerifiesNewAccounts': 0}) is True
    challenge = re.search(r'What is (\d+) \+ (\d+)\?', rpc(member, 'printRegisterForm'))
    password = os.urandom(16).hex()
    assert rpc(member, 'addUser', 'reader', 'reader@example.test', password, str(sum(map(int, challenge.groups())))) is True
    assert int(rpc(member, 'login', 'reader', password)) > 0
    public = ['Home', 'News']
    private = ['Member notes', 'Staff &amp; friends']
    for client, expected in [(member, public + private), (admin, public + private), (guest, public)]:
        for theme in themes:
            html = client.open(site + '?theme=' + theme).read().decode()
            assert 'css/' + theme + '/' in html, theme
            menu = re.search(r'<div id="ghotiPageMenu">(.*?)</div>', html, re.S).group(1)
            assert menu.count('<ul') == 1 and menu.count('class="nav-item"') == len(expected), (theme, menu)
            assert re.findall(r'class="nav-link ghotiMenu"[^>]*>.*?<span>(.*?)</span>', menu) == expected, theme
            assert 'id="workspace-private"' not in html and 'id="ghotiPrivateMenu"' not in html, theme
            assert 'id="workspace-menu"' in html and 'id="ghotiAdminMenu"' in html, theme
            if client is guest:
                assert all(title not in html for title in private), theme
        assert rpc(client, 'refreshPageMenu').strip() == menu.strip()
    assert rpc(member, 'logout')
    assert 'Member notes' not in rpc(member, 'refreshPageMenu')
    print('PASS: shared navigation, member/admin/guest, refresh and logout:', ', '.join(themes))


def fixture(app):
    database, = app.glob('.ghoti-data/site-*/ghoti.sqlite')
    with sqlite3.connect(database) as db:
        db.executemany('INSERT INTO pages (title, content, groupName, sortOrder) VALUES (?, ?, ?, ?)', [
            ('Staff & friends', 'Team directory', 'private', 4),
            ('News', 'Latest news', 'public', 2),
            ('Member notes', 'Member content', 'private', 3)])
    return [node.text for node in ElementTree.parse(app / 'themes.xml').findall('theme')]


if __name__ == '__main__':
    with tempfile.TemporaryDirectory(prefix='ghoti-nav-') as tmp:
        root = Path(tmp)
        (root / 'sessions').mkdir()
        env = {k: v for k, v in os.environ.items() if not k.startswith('GHOTI_DB_') and k != 'GHOTI_SETUP_KEY'}
        setup['run_cli_setup'](root / 'ghoti', env)
        themes = fixture(root / 'ghoti')
        with setup['test_server'](root, env) as url:
            check(url + 'ghoti/index.php', themes)
