import { test } from 'node:test';
import assert from 'node:assert/strict';
import { buildPac, parseExclusions } from '../src/pac.js';

// Minimal PAC runtime. isInNet throws on hostnames to prove we never resolve names locally.
function run(pac, host) {
    const ip = (s) => s.split('.').reduce((a, b) => (a << 8) + Number(b), 0) >>> 0;
    const env = {
        isPlainHostName: (h) => !h.includes('.') && !h.includes(':'),
        dnsDomainIs: (h, d) => h.endsWith(d),
        isInNet: (h, net, mask) => {
            if (!/^\d+\.\d+\.\d+\.\d+$/.test(h)) throw new Error('DNS lookup for ' + h);
            return ((ip(h) & ip(mask)) >>> 0) === ((ip(net) & ip(mask)) >>> 0);
        },
    };
    const fn = new Function(...Object.keys(env), `${pac}; return FindProxyForURL;`)(...Object.values(env));
    return fn(`https://${host}/`, host);
}

const pac = buildPac({ host: 'gb-lon-01.vpn.ashlabtech.ng', port: 8443, bypass: ['vpn.ashlabtech.ng', 'mybank.com'] });
const PROXY = 'HTTPS gb-lon-01.vpn.ashlabtech.ng:8443';

test('public sites go through the HTTPS proxy with no DIRECT fallback', () => {
    for (const h of ['example.com', 'www.google.com', '8.8.8.8', 'EXAMPLE.ORG', '2001:db8::1']) assert.equal(run(pac, h), PROXY, h);
});

test('local and private destinations go direct', () => {
    for (const h of ['localhost', 'printer', 'nas.local', 'app.localhost', '127.0.0.1', '10.1.2.3', '172.20.0.5', '192.168.1.1', '169.254.169.254', '100.64.0.1', '::1'])
        assert.equal(run(pac, h), 'DIRECT', h);
    assert.equal(run(pac, '172.32.0.1'), PROXY);
});

test('bypass list includes subdomains but not lookalikes', () => {
    assert.equal(run(pac, 'vpn.ashlabtech.ng'), 'DIRECT');
    assert.equal(run(pac, 'mybank.com'), 'DIRECT');
    assert.equal(run(pac, 'login.mybank.com'), 'DIRECT');
    assert.equal(run(pac, 'notmybank.com'), PROXY);
    assert.equal(run(pac, 'mybank.com.evil.net'), PROXY);
});

test('hostnames are never resolved by the PAC script', () => {
    assert.doesNotThrow(() => run(pac, 'some-very-private-name.example'));
});

test('exclusions are normalised and junk is rejected', () => {
    const { domains, invalid } = parseExclusions('https://MyBank.com/login\n*.intranet.example.com\nfoo.com:8080, foo.com\nnot a domain\n"/><script>\nlocalhost');
    assert.deepEqual(domains, ['mybank.com', 'intranet.example.com', 'foo.com']);
    assert.deepEqual(invalid, ['not a domain', '"/><script>', 'localhost']);
});

test('PAC is not injectable through the bypass list or proxy host', () => {
    const evil = buildPac({ host: 'a.example', port: 1, bypass: ['x"]; return "DIRECT"; //'] });
    assert.equal(run(evil, 'example.com'), 'HTTPS a.example:1');
    assert.throws(() => buildPac({ host: 'a.example";alert(1)//', port: 1 }));
    assert.throws(() => buildPac({ host: 'a.example', port: 70000 }));
});
