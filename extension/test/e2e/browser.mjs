// Drives Chromium with the extension. Run via run.sh (it starts the API and the proxy gateway).
import { chromium } from 'playwright';
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import assert from 'node:assert/strict';

const OUT = process.env.E2E_OUT;
const EXT = process.env.E2E_EXT;
const code = readFileSync(join(OUT, 'code.txt'), 'utf8').trim();
const usage = async () => {
    const r = await (await fetch('http://127.0.0.1:9101/usage')).json();
    const list = Array.isArray(r) ? r : r.counters || [];
    return list.reduce((s, c) => s + (c.rx_bytes || 0) + (c.tx_bytes || 0), 0);
};
const step = (s) => console.log('  - ' + s);
// What the node agent does: fetch the desired state from the API and hand it to the gateway (which reloads every second).
const nodeSync = async () => {
    execFileSync('php', ['artisan', 'tinker', `--execute=require '${join(import.meta.dirname, 'state.php')}';`], { cwd: process.env.E2E_BACKEND });
    await new Promise((r) => setTimeout(r, 1500));
};
// Unique URLs so Chrome's HTTP cache never answers instead of the network.
const fresh = (u) => `${u}${u.includes('?') ? '&' : '?'}e2e=${Date.now()}${Math.random().toString(36).slice(2, 8)}`;

const ctx = await chromium.launchPersistentContext(mkdtempSync(join(tmpdir(), 'ashlab-e2e-')), {
    channel: 'chromium',
    headless: true,
    args: [
        `--disable-extensions-except=${EXT}`, `--load-extension=${EXT}`,
        '--host-resolver-rules=MAP gb-lon-01.vpn.ashlabtech.ng 127.0.0.1',
        '--ignore-certificate-errors', // self-signed gateway certificate in the test only
    ],
});
try {
    const sw = ctx.serviceWorkers()[0] || (await ctx.waitForEvent('serviceworker'));
    const id = new URL(sw.url()).host;
    ctx.on('console', (m) => console.log('    [console]', m.text()));
    ctx.on('requestfailed', (r) => console.log('    [failed]', r.url(), r.failure()?.errorText));
    const API = 'http://127.0.0.1:' + (process.env.E2E_API_PORT || '8099');

    step('website: sign in, link the extension, switch the VPN on and off');
    const site = await ctx.newPage();
    await site.setViewportSize({ width: 1280, height: 900 });
    await site.goto(API + '/');
    await site.screenshot({ path: join(OUT, 'site-landing.png'), fullPage: true });
    await site.fill('#code', code);
    await site.click('form button:has-text("Sign in")');
    await site.waitForURL('**/account');
    await site.waitForSelector('text=Connect this browser');
    await site.click('text=Connect this browser');
    await site.waitForSelector('[role="switch"]');
    const linked = await sw.evaluate(() => chrome.storage.local.get(['refresh_token', 'device']));
    assert.ok(linked.refresh_token && linked.device?.platform === 'chrome', 'extension signed in via link');
    await site.waitForSelector('text=this browser');
    await site.click('[role="switch"]');
    await site.waitForSelector('text=On · London');
    await site.screenshot({ path: join(OUT, 'site-account-on.png'), fullPage: true });
    const viaSite = await ctx.newPage();
    const s0 = await usage();
    await viaSite.goto(fresh('https://example.com/'), { waitUntil: 'load' });
    assert.ok((await usage()) > s0 + 500, 'traffic used the gateway after switching on from the website');
    await viaSite.close();
    await site.click('[role="switch"]');
    await site.waitForSelector('text=Chrome uses your normal connection');
    assert.notEqual((await sw.evaluate(() => chrome.proxy.settings.get({}))).levelOfControl, 'controlled_by_this_extension');

    step('another website cannot control the extension');
    const foreign = await ctx.newPage();
    await foreign.goto(fresh('https://example.com/'));
    const answer = await foreign.evaluate(() => new Promise((resolve) => {
        window.addEventListener('message', (e) => e.data?.ashlab === 'extension' && resolve('answered'));
        window.postMessage({ ashlab: 'page', id: 'x', type: 'connect', args: {} }, '*');
        setTimeout(() => resolve('ignored'), 1500);
    }));
    assert.equal(answer, 'ignored');
    await foreign.close();

    await site.close();

    const popup = await ctx.newPage();
    await popup.setViewportSize({ width: 360, height: 600 });
    await popup.goto(`chrome-extension://${id}/src/popup.html`);
    // Still signed in from the website step: sign out so the popup flow starts fresh (frees the device slot).
    await popup.click('#settings-btn');
    await popup.click('#signout');
    await popup.waitForSelector('#view-signin:not([hidden])');

    step('sign in with an access code');
    await popup.fill('#code', 'WRONG-CODE-WRONG-CODE');
    await popup.click('#signin-submit');
    await popup.waitForSelector('#error:not([hidden])');
    assert.match(await popup.textContent('#error'), /Invalid access code/);
    await popup.screenshot({ path: join(OUT, 'popup-signin-error.png') });
    await popup.fill('#code', code);
    await popup.click('#signin-submit');
    await popup.waitForSelector('text=London, United Kingdom');
    assert.equal(await popup.locator('text=Frankfurt').count(), 0, 'WireGuard-only server must not be offered');
    const stored = await sw.evaluate(async () => ({ local: await chrome.storage.local.get(null), session: await chrome.storage.session.get(null) }));
    assert.ok(stored.local.refresh_token && stored.session.access_token);
    assert.ok(!JSON.stringify(stored).includes(code.replaceAll('-', '')) && !JSON.stringify(stored).includes(code), 'access code is not stored');
    await popup.screenshot({ path: join(OUT, 'popup-disconnected.png') });

    step('connect to London');
    await popup.click('text=London, United Kingdom');
    await popup.waitForSelector('text=Connected · London');
    await popup.screenshot({ path: join(OUT, 'popup-connected.png') });
    const settings = await sw.evaluate(async () => ({
        proxy: await chrome.proxy.settings.get({}),
        webrtc: await chrome.privacy.network.webRTCIPHandlingPolicy.get({}),
    }));
    assert.equal(settings.proxy.value.mode, 'pac_script');
    assert.equal(settings.proxy.levelOfControl, 'controlled_by_this_extension');
    assert.match(settings.proxy.value.pacScript.data, /HTTPS gb-lon-01\.vpn\.ashlabtech\.ng:8443/);
    assert.equal(settings.webrtc.value, 'disable_non_proxied_udp');

    step('browser traffic goes through the gateway');
    const page = await ctx.newPage();
    const u0 = await usage();
    await page.goto(fresh('https://example.com/'), { waitUntil: 'load' });
    assert.match(await page.title(), /Example Domain/);
    const u1 = await usage();
    assert.ok(u1 > u0 + 500, `gateway carried the request (${u0} -> ${u1} bytes)`);

    step('excluded sites skip the VPN');
    await popup.click('#settings-btn');
    await popup.fill('#exclusions', 'example.com\nnot a domain');
    await popup.click('#settings-form button');
    await popup.waitForSelector('#invalid:not([hidden])');
    await popup.screenshot({ path: join(OUT, 'popup-settings.png') });
    const u2 = await usage();
    await page.goto(fresh('https://www.example.com/?direct'), { waitUntil: 'load' });
    assert.equal(await usage(), u2, 'excluded site did not use the gateway');
    await popup.fill('#exclusions', '');
    await popup.click('#settings-form button');
    await popup.waitForSelector('#view-main:not([hidden])');

    step('a revoked proxy token is replaced automatically');
    const device = (await sw.evaluate(() => chrome.storage.local.get('device'))).device;
    const statePath = join(OUT, 'proxy-state.json');
    const state = JSON.parse(readFileSync(statePath, 'utf8'));
    state.revoked_subjects = [{ sub: device.id, before: Math.floor(Date.now() / 1000) }];
    writeFileSync(statePath, JSON.stringify(state));
    await new Promise((r) => setTimeout(r, 2200)); // gateway reloads state every second; new token gets a later iat
    const u3 = await usage();
    await page.goto(fresh('https://example.org/'), { waitUntil: 'load' });
    assert.match(await page.title(), /Example Domain/);
    assert.ok((await usage()) > u3, 'request went through the gateway with a fresh token');

    step('Threat Protection blocks listed sites (on by default for malware)');
    await page.goto(fresh('http://blocked-e2e.example/'), { waitUntil: 'load' });
    assert.match(await page.textContent('body'), /Threat Protection/, 'blocked page shown');

    step('switching Threat Protection off takes effect without reconnecting');
    await popup.click('#settings-btn');
    await popup.waitForSelector('#tp:not([hidden]) #tp-options input[value=malware]');
    assert.ok(await popup.isChecked('#tp-options input[value=malware]'));
    await popup.screenshot({ path: join(OUT, 'popup-threat-protection.png') });
    await popup.click('#tp-options input[value=malware]');
    await popup.waitForSelector('text=Off.');
    // What the node agent does: fetch desired state (now listing the revoked token) and hand it to the gateway.
    await nodeSync();
    await page.goto(fresh('http://blocked-e2e.example/'), { waitUntil: 'load' }).catch(() => {});
    assert.doesNotMatch(await page.textContent('body'), /Threat Protection/, 'no longer blocked');
    await popup.click('#tp-options input[value=malware]'); // back on for later users of this code
    await popup.waitForFunction(() => !['', 'Saving…', 'Off.'].includes(document.getElementById('tp-status').textContent));
    assert.match(await popup.textContent('#tp-status'), /^On\./);
    await popup.click('#back');

    step('dedicated IP and Double VPN are offered');
    await popup.reload();
    await popup.waitForSelector('text=Dedicated IP · Paris');
    await popup.waitForSelector('#dvpn:not([hidden]) >> text=London → New York');
    await popup.screenshot({ path: join(OUT, 'popup-privacy.png') });
    await popup.click('text=London → New York');
    await popup.waitForSelector('text=Double VPN · New York');
    const conn = (await sw.evaluate(() => chrome.storage.local.get('connection'))).connection;
    assert.equal(conn.route.id, 'gb-lon-01~us-nyc-01');
    assert.equal(conn.proxy.host, 'gb-lon-01.vpn.ashlabtech.ng');
    await popup.click('text=London, United Kingdom');
    await popup.waitForSelector('text=Connected · London');
    await nodeSync(); // the route token was revoked by the fresh connection
    await page.goto(fresh('https://example.com/'), { waitUntil: 'load' });
    assert.match(await page.title(), /Example Domain/, 'single-hop again after leaving the route');

    step('fail closed when the gateway is down');
    process.kill(Number(readFileSync(join(OUT, 'proxy.pid'), 'utf8')));
    await new Promise((r) => setTimeout(r, 500));
    const err = await page.goto(fresh('https://example.net/')).then(() => null, (e) => e.message);
    assert.ok(err && /ERR_PROXY|ERR_TUNNEL|ERR_CONNECTION/.test(err), `navigation failed instead of leaking: ${err}`);

    step('disconnect restores the normal connection');
    await popup.click('#back').catch(() => {});
    await popup.reload();
    await popup.waitForSelector('#toggle');
    await popup.click('#toggle');
    await popup.waitForSelector('text=Not connected');
    const after = await sw.evaluate(async () => ({
        proxy: await chrome.proxy.settings.get({}), webrtc: await chrome.privacy.network.webRTCIPHandlingPolicy.get({}),
    }));
    assert.notEqual(after.proxy.levelOfControl, 'controlled_by_this_extension');
    assert.notEqual(after.webrtc.levelOfControl, 'controlled_by_this_extension');
    await page.goto(fresh('https://example.com/'), { waitUntil: 'load' });
    assert.match(await page.title(), /Example Domain/);

    step('sign out');
    await popup.click('#settings-btn');
    await popup.click('#signout');
    await popup.waitForSelector('#view-signin:not([hidden])');
    const left = await sw.evaluate(async () => ({ local: await chrome.storage.local.get(null), session: await chrome.storage.session.get(null) }));
    assert.ok(!left.local.refresh_token && !left.session.access_token);
    console.log('E2E PASSED');
} finally {
    await ctx.close();
}
