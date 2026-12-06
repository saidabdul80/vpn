// PAC script generation. Pure functions so they can be unit-tested in Node.

const DOMAIN_RE = /^(?=.{1,253}$)(\*\.)?([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/;
export const MAX_EXCLUSIONS = 200;

/**
 * Normalise user-entered exclusions ("https://Example.com/path", "*.bank.com") to bare lowercase domains.
 * Returns { domains, invalid }.
 */
export function parseExclusions(text) {
    const domains = [];
    const invalid = [];
    for (const line of String(text || '').split(/[\n,]+/)) {
        const raw = line.trim();
        if (!raw) continue;
        let d = raw.toLowerCase();
        d = d.replace(/^[a-z][a-z0-9+.-]*:\/\//, '').replace(/[/?#].*$/, '').replace(/:\d+$/, '').replace(/\.$/, '');
        if (d.startsWith('*.')) d = d.slice(2);
        if (DOMAIN_RE.test(d) && d.includes('.')) {
            if (!domains.includes(d)) domains.push(d);
        } else {
            invalid.push(raw);
        }
    }
    return { domains: domains.slice(0, MAX_EXCLUSIONS), invalid };
}

/**
 * The PAC script. Local and private destinations go direct; every other request goes to the
 * HTTPS proxy with no DIRECT fallback, so if the proxy is unreachable requests fail instead of
 * leaking (browser kill switch). Private-range checks run only on IP literals: isInNet() on a
 * hostname would trigger a local DNS lookup and leak the name.
 */
export function buildPac({ host, port, bypass = [] }) {
    if (!/^[a-z0-9.-]+$/i.test(host) || !(port > 0 && port < 65536)) throw new Error('invalid proxy address');
    const list = JSON.stringify(bypass.map((d) => String(d).toLowerCase()));
    const proxy = JSON.stringify(`HTTPS ${host}:${port}`);
    return `function FindProxyForURL(url, host) {
  host = host.toLowerCase();
  if (isPlainHostName(host) || host === "localhost" || dnsDomainIs(host, ".localhost") || dnsDomainIs(host, ".local") || host === "::1" || host === "[::1]") return "DIRECT";
  if (/^\\d{1,3}(\\.\\d{1,3}){3}$/.test(host) && (isInNet(host, "127.0.0.0", "255.0.0.0") || isInNet(host, "10.0.0.0", "255.0.0.0") ||
      isInNet(host, "172.16.0.0", "255.240.0.0") || isInNet(host, "192.168.0.0", "255.255.0.0") || isInNet(host, "169.254.0.0", "255.255.0.0") ||
      isInNet(host, "100.64.0.0", "255.192.0.0"))) return "DIRECT";
  var bypass = ${list};
  for (var i = 0; i < bypass.length; i++) {
    if (host === bypass[i] || dnsDomainIs(host, "." + bypass[i])) return "DIRECT";
  }
  return ${proxy};
}`;
}
