export function bytes(n) {
    n = Number(n || 0);
    if (n < 1024) return `${n} B`;
    const units = ['KB', 'MB', 'GB', 'TB', 'PB'];
    let i = -1;
    do { n /= 1024; i++; } while (n >= 1024 && i < units.length - 1);
    return `${n.toFixed(n >= 100 ? 0 : 1)} ${units[i]}`;
}

function span(s) {
    const steps = [[31536000, 'year'], [2592000, 'month'], [86400, 'day'], [3600, 'hour'], [60, 'minute']];
    for (const [secs, unit] of steps) {
        if (s >= secs) {
            const v = Math.floor(s / secs);
            return `${v} ${unit}${v === 1 ? '' : 's'}`;
        }
    }
    return `${s} seconds`;
}

export function ago(value) {
    if (!value) return 'never';
    const s = Math.round((Date.now() - new Date(value).getTime()) / 1000);
    if (s < 0) return `in ${span(-s)}`;
    if (s < 45) return 'just now';
    return `${span(s)} ago`;
}

export function dateTime(value) {
    if (!value) return '—';
    return new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}

export function date(value) {
    if (!value) return '—';
    return new Date(value).toLocaleDateString(undefined, { dateStyle: 'medium' });
}

export function number(n) {
    return Number(n || 0).toLocaleString();
}

export function flag(cc) {
    if (!cc || cc.length !== 2) return '';
    return String.fromCodePoint(...[...cc.toUpperCase()].map((c) => 0x1f1a5 + c.charCodeAt(0)));
}

export function can(page, permission) {
    return (page.props.auth?.can || []).includes(permission);
}

const PLATFORMS = { android: 'Android', ios: 'iOS', windows: 'Windows', macos: 'macOS', linux: 'Linux', chrome: 'Chrome' };
export function platform(p) {
    return PLATFORMS[p] || p;
}
