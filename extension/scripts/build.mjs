// Package the extension into dist/ashlab-vpn-<version>.zip.
//   node scripts/build.mjs                     production (API https://vpn.ashlabtech.ng)
//   node scripts/build.mjs --api http://127.0.0.1:8099 --out dist-test   local testing build (unpacked dir)
import { cpSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const arg = (n) => { const i = process.argv.indexOf(n); return i > 0 ? process.argv[i + 1] : null; };
const api = arg('--api');
const out = join(root, arg('--out') || 'dist');
const manifest = JSON.parse(readFileSync(join(root, 'manifest.json'), 'utf8'));

rmSync(out, { recursive: true, force: true });
const dir = join(out, 'unpacked');
mkdirSync(dir, { recursive: true });
for (const p of ['manifest.json', 'src', 'icons']) cpSync(join(root, p), join(dir, p), { recursive: true });

if (api) {
    const u = new URL(api);
    const cfg = join(dir, 'src/config.js');
    writeFileSync(cfg, readFileSync(cfg, 'utf8').replace(/API_BASE = '[^']+'/, `API_BASE = '${u.origin}'`));
    const m = JSON.parse(readFileSync(join(dir, 'manifest.json'), 'utf8'));
    m.content_security_policy.extension_pages = m.content_security_policy.extension_pages.replace('https://vpn.ashlabtech.ng', u.origin);
    m.content_scripts[0].matches = [`${u.origin}/*`];
    m.name += ' (test)';
    writeFileSync(join(dir, 'manifest.json'), JSON.stringify(m, null, 2));
}
if (!api) {
    execFileSync('zip', ['-qr', join(out, `ashlab-vpn-${manifest.version}.zip`), '.'], { cwd: dir });
}
console.log(`built ${api ? 'test build for ' + api : 'v' + manifest.version} in ${out}`);
