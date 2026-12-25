// Run via GALLERY_BROWSER=1 python3 tests/gallery-uploads.py with Playwright available.
import {createRequire} from 'node:module';
import {readFileSync} from 'node:fs';
import assert from 'node:assert/strict';
const {chromium} = createRequire(import.meta.url)('playwright');
const [site, image, video, png, mp4] = process.argv.slice(2);
assert.equal(new URL(site).hostname, '127.0.0.1');
const browser = await chromium.launch({executablePath:process.env.CHROME || undefined});
try {
    const page = await browser.newPage();
    page.setDefaultTimeout(5000);
    await page.route('**/*', route => new URL(route.request().url()).origin === new URL(site).origin
        ? route.continue() : route.abort());
    await page.goto(site);
    await page.waitForLoadState('networkidle');
    // A new registration and session on the disposable site, not an admin session.
    await page.evaluate(async () => {
        const call = (name, ...args) => new Promise((resolve, reject) => {
            setTimeout(() => reject(Error(name + ' timed out')), 4000);
            window['x_' + name](...args, resolve);
        });
        const form = await call('printRegisterForm');
        const [,a,b] = form.match(/What is (\d+) \+ (\d+)\?/);
        const password = crypto.randomUUID();
        if(await call('addUser', 'photographer', 'photo@example.test', password, String(+a + +b)) !== true) throw Error('registration');
        if(!(await call('login', 'photographer', password) > 0)) throw Error('login');
    });
    await page.reload();
    await page.waitForLoadState('networkidle');
    await page.evaluate(async () => {
        const html = await new Promise((ok, fail) => {
            setTimeout(() => fail(Error('gallery timed out')), 4000);
            x_getGalleryByName('shared', ok);
        });
        const embed = await new Promise((ok, fail) => {
            setTimeout(() => fail(Error('embed timed out')), 4000);
            x_getPageByTitle('Home', ok);
        });
        document.body.innerHTML = html + embed;
    });
    const inputs = page.locator('[data-upload-gallery] input');
    assert.equal(await inputs.count(),2);
    const accept = (await inputs.last().getAttribute('accept')).split(',');
    for(const ext of ['.heic','.heif','.mov','.qt','.m4v','.mp4']) assert.ok(accept.includes(ext), ext);
    await inputs.last().setInputFiles([
        {name:'IMG_0123.HEIC',mimeType:'image/heic',buffer:readFileSync(image)},
        {name:'IMG_0123.MOV',mimeType:'video/quicktime',buffer:readFileSync(video)},
        {name:'trip.png',mimeType:'image/png',buffer:readFileSync(png)},
        {name:'trip.mp4',mimeType:'video/mp4',buffer:readFileSync(mp4)},
        {name:'bad.mp4',mimeType:'video/mp4',buffer:Buffer.from('not a video')}]);
    await page.waitForFunction(() => document.querySelectorAll('video').length === 4);
    assert.equal(await page.locator('.ghotiGalleryItem img[src$=".jpg"]').count(),2);
    assert.equal(await page.locator('video[src$=".mov"]').count(),2);
    assert.equal(await page.locator('a[download$=".mov"]').count(),2);
    assert.equal(await page.locator('.ghotiGalleryItem img[src$=".png"]').count(),2);
    assert.equal(await page.locator('video[src$=".mp4"]').count(),2);
    assert.match(await page.locator('body').innerText(),/Keep this/);
    assert.match(await page.locator('[role=status]').last().innerText(),/4 of 5.*failed/i);
    assert.equal(await page.locator('#ghotiGalleryEditor').count(),0);
    console.log('PASS: browser member uploads, mixed results, both galleries refreshed without admin navigation');

    const id = Number(await page.locator('[data-upload-gallery]').first().getAttribute('data-upload-gallery'));
    const owner = await browser.newContext();
    await owner.route('**/*', route => new URL(route.request().url()).origin === new URL(site).origin
        ? route.continue() : route.abort());
    const editor = await owner.newPage();
    owner.setDefaultTimeout(5000);
    await editor.goto(site);
    await editor.waitForLoadState('networkidle');
    const uid = await editor.evaluate(pw => new Promise((ok, fail) => {
        setTimeout(() => fail(Error('fixture login timed out')), 4000);
        x_login('shell-admin', pw, ok);
    }), process.env.GALLERY_FIXTURE_PASSWORD);
    assert.ok(uid > 0);
    const stale = await owner.newPage();
    for(const tab of [editor, stale]){
        await tab.goto(site);
        await tab.waitForLoadState('networkidle');
        await tab.evaluate(id => galleryEditor(id), id);
        await tab.locator('#galleryAllowUserUploads').waitFor();
        assert.ok(await tab.locator('#galleryAllowUserUploads').isChecked());
    }
    async function save(tab){
        const refreshed = tab.waitForResponse(r => r.request().postData()?.includes('getGalleryEditor'));
        await tab.locator('#galleryEditForm [type=submit]').click();
        await refreshed;
        await tab.waitForLoadState('networkidle');
    }
    await editor.locator('#galleryAllowUserUploads').uncheck();
    await save(editor);
    assert.ok(!await editor.locator('#galleryAllowUserUploads').isChecked());
    await stale.locator('#galleryTitle').fill('Renamed trip');
    await save(stale);
    assert.ok(!await stale.locator('#galleryAllowUserUploads').isChecked(), 'Stale editor restored access');
    console.log('PASS: editor checkbox persists; updating a title cannot undo revocation');
} finally { await browser.close(); }
