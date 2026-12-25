"""Real sessions and multipart requests on a disposable SQLite site. Requires PHP CLI, ImageMagick 7 with HEIC encoding and ffmpeg with x264, x265 and ProRes."""
import json
import os
import struct
import zlib
from pathlib import Path
import re
import runpy
import subprocess
import tempfile
import urllib.error
import urllib.request

setup = runpy.run_path(str(Path(__file__).with_name('installation-http.py')))


class Session:
    def __init__(self, url):
        self.client = setup['client']()
        self.url = url
        self.token = setup['rpc_token'](self.client.open(url).read().decode())

    def rpc(self, name, *args):
        payload = dict(__ghoti_async=1, token=self.token, fn=name, args=args)
        req = urllib.request.Request(self.url, json.dumps(payload).encode(), {'Content-Type': 'application/json'})
        result = json.load(self.client.open(req))
        assert result['ok'], result
        return result['result']

    def login(self, name, password):
        assert int(self.rpc('login', name, password)) > 0
        self.token = setup['rpc_token'](self.client.open(self.url).read().decode())


    def upload(self, gallery, name, data, csrf=True):
        fields = {'__ghoti_async': 1, 'fn': 'uploadPhoto', 'args[0]': gallery, 'token': self.token if csrf else 'invalid'}
        boundary = os.urandom(16).hex()
        body = ''.join(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'
                       for key, value in fields.items()).encode()
        body += (f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="{name}"\r\n'
                 'Content-Type: application/octet-stream\r\n\r\n').encode() + data + f'\r\n--{boundary}--\r\n'.encode()
        req = urllib.request.Request(self.url, body, {'Content-Type': 'multipart/form-data; boundary=' + boundary})
        try:
            return json.load(self.client.open(req))['result']
        except urllib.error.HTTPError as error:
            assert not csrf and error.code == 403
            return 'csrf rejected'


def media(app, ext):
    path = app.parent / ('sample.' + ext)
    subprocess.run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'color=c=blue:s=32x32:d=0.2',
                    '-threads', '1', '-frames:v', '1', str(path)], check=True)
    return path.read_bytes()


def apple_media(app, ext, codec=None, fragmented=False):
    path = app.parent / ('apple.' + ext)
    if codec is None:
        subprocess.run(['magick', '-limit', 'thread', '1', '-size', '96x64', 'gradient:blue-red', str(path)], check=True)
    else:
        source = 'sine=duration=0.2' if codec == 'aac' else 'color=c=red:s=96x64:d=0.2'
        flags = {'libx265': ['-x265-params', 'pools=none:log-level=error', '-tag:v', 'hvc1'],
                 'prores_ks': ['-profile:v', '2', '-pix_fmt', 'yuv422p10le']}.get(codec, [])
        if fragmented:
            flags = flags + ['-movflags', 'frag_keyframe+empty_moov']
        subprocess.run(['ffmpeg', '-y', '-v', 'error', '-f', 'lavfi', '-i', source, '-threads', '1',
                        '-c', codec, *flags, '-f', 'ipod' if ext == 'm4v' else ext, str(path)], check=True)
    return path.read_bytes()


def check(site, app):
    admin, member, visitor = (Session(site) for _ in range(3))
    admin.login('shell-admin', setup['ADMIN_PASSWORD'])
    assert admin.rpc('saveSiteSettings', {'allowRegister': 1, 'adminVerifiesNewAccounts': 0}) is True
    challenge = re.search(r'What is (\d+) \+ (\d+)\?', member.rpc('printRegisterForm'))
    password = os.urandom(16).hex()
    assert member.rpc('addUser', 'contributor', 'member@example.test', password, str(sum(map(int, challenge.groups())))) is True
    member.login('contributor', password)
    closed = int(admin.rpc('addGallery', 'private', 'Read only', ''))
    shared = int(admin.rpc('addGallery', 'shared', 'Trip', '', 1))
    assert 'galleryAllowUserUploads' in admin.rpc('getGalleryEditor', shared), 'Missing gallery permission checkbox'
    assert 'data-upload-gallery' not in member.rpc('getGalleryById', closed)
    assert 'data-upload-gallery' not in visitor.rpc('getGalleryById', shared)
    member_view = member.rpc('getGalleryByName', 'shared')
    assert 'data-upload-gallery' in member_view
    accept = re.search(r'accept="([^"]+)"', member_view).group(1).split(',')
    assert {'.heic', '.heif', '.mov', '.qt', '.mp4', '.m4v', 'image/heic', 'video/quicktime'} <= set(accept)
    assert '.tiff' not in accept and '.bmp' not in accept
    assert member.rpc('editGallery', closed, 'private', 'Changed', '', 1) == 'Admin access required.'
    assert admin.rpc('savePageByTitle', 'Home', '<p>Keep this</p>[gallery:shared]') is True
    assert 'data-upload-gallery' in member.rpc('getPageByTitle', 'Home')
    if os.getenv('GALLERY_BROWSER'):
        media(app, 'png')
        media(app, 'mp4')
        apple_media(app, 'heic')
        apple_media(app, 'mov', 'libx265')
        subprocess.run(['node', str(Path(__file__).with_suffix('.mjs')), site,
                        str(app.parent / 'apple.heic'), str(app.parent / 'apple.mov'),
                        str(app.parent / 'sample.png'), str(app.parent / 'sample.mp4')], check=True, timeout=40,
                       env=dict(os.environ, GALLERY_FIXTURE_PASSWORD=setup['ADMIN_PASSWORD']))
        return
    assert admin.rpc('saveSiteSettings', {'allowRegister': 0}) is True
    assert 'data-upload-gallery' in member.rpc('getGalleryById', shared)
    png, mp4, webm = (media(app, ext) for ext in ('png', 'mp4', 'webm'))
    assert member.upload(shared, 'test.png', png, False) == 'csrf rejected'
    for who, gallery in [(member, closed), (visitor, shared)]:
        for name, data in [('test.png', png), ('clip.mp4', mp4)]:
            assert not who.upload(gallery, name, data).startswith('files/')
    for name, data in [('bad.png', b'text'), ('bad.mp4', png), ('bad.webm', mp4), ('bad.jpg', png),
                       ('bad.mp4', mp4[:64]), ('bad.php', png), ('bad.svg', b'<svg/>')]:
        assert not member.upload(shared, name, data).startswith('files/'), name
    assert not list((app / 'files/gallery' / str(shared)).glob('*'))
    # Insert a valid PNG text chunk to ensure public images drop private metadata.
    note = b'tEXtComment\x00private-location'
    png = png[:-12] + struct.pack('>I', len(note)-4) + note + struct.pack('>I', zlib.crc32(note)) + png[-12:]
    paths = []
    for name, data in [('trip.PNG', png), ('movie.mp4', mp4), ('movie.webm', webm)]:
        stored = member.upload(shared, name, data)
        assert re.fullmatch(r'files/gallery/%d/[a-f0-9]{32}\.%s' % (shared, name.split('.')[-1].lower()), stored), stored
        content = (app / stored).read_bytes()
        if name.endswith('PNG'):
            assert content.startswith(b'\x89PNG') and b'private-location' not in content, 'Image metadata survived'
        else:
            assert content == data
        paths.append(stored)
    view = visitor.rpc('getGalleryById', shared)
    assert view.count('<video controls') == 2 and view.count('<img ') == 1 and all(path in view for path in paths)
    assert member.rpc('deletePhoto', 1) is False
    assert member.rpc('addGalleryVideo', shared, 'movie.mp4') == 'Admin access required.'
    assert member.rpc('addPhoto', shared, 'https://example.test/photo.png') == 'Admin access required.'
    assert admin.upload(closed, 'admin.png', png).startswith('files/gallery/')
    assert admin.rpc('editGallery', shared, 'shared', 'Trip', '', 0) is True
    assert not member.upload(shared, 'disabled.mp4', mp4).startswith('files/')
    assert 'data-upload-gallery' not in member.rpc('getGalleryById', shared)
    assert admin.rpc('editGallery', shared, 'shared', 'Trip', '', 1) is True
    assert 'data-upload-gallery' in member.rpc('getGalleryById', shared)
    assert member.rpc('movePhoto', 1, 1) is False
    assert member.rpc('setPhotoCaption', 1, 'changed') is False
    assert member.rpc('deleteGallery', shared) is False
    for ext in ('jpg', 'webp', 'gif', 'avif'):
        path = member.upload(shared, 'trip.' + ext, media(app, ext))
        assert path.startswith('files/gallery/'), (ext, path)
        paths.append(path)
    heic = apple_media(app, 'heic')
    assert not visitor.upload(shared, 'IMG.HEIC', heic).startswith('files/')
    assert not member.upload(closed, 'IMG.HEIC', heic).startswith('files/')
    for who, ext in [(member, 'HEIC'), (member, 'heif'), (admin, 'heic'), (admin, 'tiff'), (admin, 'bmp')]:
        data = heic if ext.lower() in ('heic', 'heif') else apple_media(app, ext)
        stored = who.upload(shared, 'IMG_0123.' + ext, data)
        assert stored.startswith('files/gallery/') and stored.endswith('.jpg'), (ext, stored)
        assert subprocess.check_output(['magick', 'identify', '-format', '%m %wx%h', str(app / stored)]) == b'JPEG 96x64'
        paths.append(stored)
    mov = apple_media(app, 'mov', 'libx265')
    for name, data in [('IMG.MOV', mov), ('mac.qt', apple_media(app, 'mov', 'libx264')),
                       ('edit.mov', apple_media(app, 'mov', 'prores_ks')),
                       ('clip.M4V', apple_media(app, 'm4v', 'libx264')), ('clip.mp4', apple_media(app, 'mp4', 'libx265'))]:
        stored = member.upload(shared, name, data)
        assert stored.startswith('files/gallery/') and stored.endswith('.' + name.split('.')[-1].lower()), (name, stored)
        assert (app / stored).read_bytes() == data
        view = visitor.rpc('getGalleryById', shared)
        assert stored + '?download=1' in view and re.search(r'<video [^>]*' + re.escape(stored), view)
        paths.append(stored)
    fragment = apple_media(app, 'mp4', 'libx264', fragmented=True)
    stored = admin.upload(shared, 'fragment.mp4', fragment)
    assert stored.endswith('.mp4') and (app / stored).read_bytes() == fragment
    paths.append(stored)
    assert not admin.upload(shared, 'empty.mp4', fragment.replace(b'trun', b'free')).startswith('files/')
    cluster = webm.index(b'\x1f\x43\xb6\x75') + 4
    block = webm.index(b'\xa3', cluster)
    assert webm[block+1] & 128 and webm[block+2] == 0x81
    mdat = fragment.index(b'mdat') - 4
    size = struct.unpack_from('>I', fragment, mdat)[0]
    # Keep the atom well formed but remove one byte of the last sample.
    short = fragment[:mdat] + struct.pack('>I', size-1) + fragment[mdat+4:mdat+size-1]
    offset = fragment.index(b'trun') + 12
    assert fragment[offset-5] & 1
    invalid = [('cluster.webm', webm[:cluster]),
               ('wrong-track.webm', webm[:block+2] + b'\x82' + webm[block+3:]),
               ('short.mp4', short),
               ('offset.mp4', fragment[:offset] + bytes(4) + fragment[offset+4:])]
    accepted = [name for name, data in invalid if admin.upload(shared, name, data).startswith('files/')]
    assert not accepted, accepted
    # Expand the MOV's reserved wide atom into a 64-bit mdat header without shifting samples.
    start = mov.index(b'wide') - 4
    size = struct.unpack_from('>I', mov, start + 8)[0]
    assert mov[start+12:start+16] == b'mdat'
    extended = mov[:start] + struct.pack('>I4sQ', 1, b'mdat', size + 8) + mov[start+16:]
    stored = admin.upload(shared, 'extended.mov', extended)
    assert stored.endswith('.mov') and (app / stored).read_bytes() == extended
    paths.append(stored)
    overflow = extended[:start+8] + struct.pack('>Q', 2**32 + size + 8) + extended[start+16:]
    assert not admin.upload(shared, 'overflow.mov', overflow).startswith('files/')
    assert not admin.upload(shared, 'metadata.mov', mov.replace(b'trak', b'free')).startswith('files/')
    for atom in (b'stsd', b'stsz', b'stco'):
        assert atom in mov
        assert not admin.upload(shared, 'broken.mov', mov.replace(atom, b'free')).startswith('files/'), atom
    pos = mov.index(b'stco') + 12
    assert not admin.upload(shared, 'offset.mov', mov[:pos] + bytes(4) + mov[pos+4:]).startswith('files/')
    for name, data in [('bad.heic', png), ('bad.heif', heic[:64]), ('bad.mov', mov[:96]),
                       ('bad.m4v', heic), ('sound.mov', apple_media(app, 'mov', 'aac')),
                       ('photo.tiff', apple_media(app, 'tiff'))]:
        result = member.upload(shared, name, data)
        assert not result.startswith('files/') and 'limit reached' not in result, (name, result)
    print('PASS: HEIC/HEIF conversion, MOV/QT, M4V, MP4 (H.264, HEVC, ProRes), download and rejection checks')
    if os.getenv('GALLERY_TEST_LARGE'):
        assert 'too large' in member.upload(shared, 'oversize.mp4', mp4 + bytes(13 * 1024 * 1024))
    limit = 'Upload limit reached. Try again later.'
    for _ in range(31):
        if member.upload(shared, 'invalid.jpg', b'invalid') == limit:
            break
    else:
        raise AssertionError('Upload limit not enforced')
    assert member.upload(shared, 'limited.mp4', mp4) == limit
    assert admin.rpc('deleteGallery', shared) is True
    assert not any((app / path).exists() for path in paths)


if __name__ == '__main__':
    with tempfile.TemporaryDirectory(prefix='gallery-http-') as tmp:
        root = Path(tmp)
        app = root / 'ghoti'
        (root / 'sessions').mkdir()
        env = {k: v for k, v in os.environ.items() if not k.startswith('GHOTI_DB_') and k != 'GHOTI_SETUP_KEY'}
        setup['run_cli_setup'](app, env)
        with setup['test_server'](root, env) as url:
            check(url + 'ghoti/index.php', app)
    if not os.getenv('GALLERY_BROWSER'):
        print('PASS: gallery upload permissions, CSRF, persistence, mixed uploads, validation, rendering and cleanup')
