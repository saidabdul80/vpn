<?php

namespace App\Services;

use App\Models\Blocklist;
use App\Models\Server;
use App\Support\Features;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Threat Protection lists. The control plane downloads each source list, merges
 * the lists of a category into one sorted file (minus the admin allow-list),
 * and nodes download that file by its SHA-256 (the "version").
 */
class Blocklists
{
    public const ALLOWLIST_KEY = 'threat_protection.allowlist';

    public const COMPILED_KEY = 'threat_protection.compiled';

    private const DOMAIN_RE = '/^(?=.{4,253}$)([a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/';

    public function __construct(private Settings $settings, private ServerRevisions $revisions) {}

    /** Fetch every enabled list, then recompile. @return array{fetched:int, failed:int, changed:bool} */
    public function refreshAll(): array
    {
        $fetched = $failed = 0;
        foreach (Blocklist::where('enabled', true)->orderBy('id')->get() as $list) {
            $this->fetch($list) ? $fetched++ : $failed++;
        }

        return ['fetched' => $fetched, 'failed' => $failed, 'changed' => $this->compile()];
    }

    /** Download and normalise one source list. Keeps the previous copy if anything fails. */
    public function fetch(Blocklist $list): bool
    {
        try {
            if (! preg_match('#^https://#i', $list->source_url)) {
                throw new \RuntimeException('Source URL must use https.');
            }
            $res = Http::timeout(120)->withHeaders(['User-Agent' => 'ashlab-control-plane'])->get($list->source_url);
            if (! $res->successful()) {
                throw new \RuntimeException('HTTP '.$res->status());
            }
            $body = $res->body();
            if (strlen($body) > (int) config('ashlab.threat_protection.max_download_bytes')) {
                throw new \RuntimeException('List is larger than the allowed size.');
            }
            $domains = $this->parse($body, $list->format);
            if (count($domains) === 0) {
                throw new \RuntimeException('No domains found (wrong format?).');
            }
            $content = implode("\n", $domains)."\n";
            File::ensureDirectoryExists($this->dir('sources'), 0700);
            File::put($this->sourcePath($list), $content);
            $list->forceFill(['entry_count' => count($domains), 'content_sha256' => hash('sha256', $content),
                'fetched_at' => now(), 'last_error' => null])->save();

            return true;
        } catch (Throwable $e) {
            $list->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 500)])->save();

            return false;
        }
    }

    /** @return list<string> sorted unique domains */
    public function parse(string $body, string $format): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $body) as $line) {
            $line = strtolower(trim(explode('#', $line, 2)[0]));
            if ($line === '' || $line[0] === '!') {
                continue;
            }
            if ($format === 'hosts') {
                $parts = preg_split('/\s+/', $line);
                if (count($parts) < 2) {
                    continue;
                }
                $line = $parts[1];
            }
            $line = rtrim(preg_replace('/^\*\./', '', $line), '.');
            if (preg_match(self::DOMAIN_RE, $line) && filter_var($line, FILTER_VALIDATE_IP) === false
                && ! str_ends_with($line, '.localdomain') && ! str_ends_with($line, '.local')) {
                $out[$line] = true;
            }
        }
        $out = array_keys($out);
        sort($out, SORT_STRING);

        return $out;
    }

    /**
     * Merge the stored source lists into one file per category. Bumps every node's
     * revision when a category's content changed. @return bool whether anything changed
     */
    public function compile(): bool
    {
        $allow = $this->allowlist();
        $previous = $this->compiled();
        $compiled = [];
        foreach (array_keys(Features::THREAT_CATEGORIES) as $category) {
            $set = [];
            foreach (Blocklist::where('category', $category)->where('enabled', true)->get() as $list) {
                $path = $this->sourcePath($list);
                if (! is_file($path)) {
                    continue;
                }
                foreach (explode("\n", trim(File::get($path))) as $d) {
                    if ($d !== '') {
                        $set[$d] = true;
                    }
                }
            }
            foreach (array_keys($set) as $d) {
                if ($this->allowed($d, $allow)) {
                    unset($set[$d]);
                }
            }
            if (! $set) {
                continue;
            }
            $domains = array_keys($set);
            sort($domains, SORT_STRING);
            $content = implode("\n", $domains)."\n";
            $version = hash('sha256', $content);
            File::ensureDirectoryExists($this->dir('compiled'), 0700);
            $path = $this->compiledPath($category, $version);
            if (! is_file($path)) {
                File::put($path, $content);
            }
            $compiled[$category] = ['version' => $version, 'entries' => count($domains), 'compiled_at' => now()->toIso8601String()];
        }

        $versions = fn ($c) => array_map(fn ($x) => $x['version'], $c);
        $changed = $versions($compiled) != $versions($previous);
        $this->settings->set(self::COMPILED_KEY, $compiled);
        if ($changed) {
            $this->revisions->bumpMany(Server::where('status', '!=', 'decommissioned')->pluck('id'));
        }
        $this->prune($compiled, $previous);

        return $changed;
    }

    /** @return array<string, array{version:string, entries:int, compiled_at:string}> */
    public function compiled(): array
    {
        return (array) $this->settings->get(self::COMPILED_KEY, []);
    }

    /** For the node desired state. @return list<array{category:string, version:string, entries:int}> */
    public function forNodes(): array
    {
        $out = [];
        foreach ($this->compiled() as $category => $c) {
            $out[] = ['category' => $category, 'version' => $c['version'], 'entries' => (int) $c['entries']];
        }

        return $out;
    }

    /** Path of a compiled file nodes may download, or null. Accepts the current and previous version. */
    public function fileFor(string $category, string $version): ?string
    {
        if (! array_key_exists($category, Features::THREAT_CATEGORIES) || ! preg_match('/^[0-9a-f]{64}$/', $version)) {
            return null;
        }
        $path = $this->compiledPath($category, $version);

        return is_file($path) ? $path : null;
    }

    /** @return list<string> */
    public function allowlist(): array
    {
        return array_values((array) $this->settings->get(self::ALLOWLIST_KEY, []));
    }

    /** @return array{0: list<string>, 1: list<string>} [saved, rejected] */
    public function setAllowlist(string $text): array
    {
        $ok = $bad = [];
        foreach (preg_split('/[\s,]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) as $d) {
            $d = rtrim(preg_replace('/^\*\./', '', $d), '.');
            preg_match(self::DOMAIN_RE, $d) ? $ok[$d] = true : $bad[] = $d;
        }
        $ok = array_keys($ok);
        sort($ok);
        $this->settings->set(self::ALLOWLIST_KEY, $ok);

        return [$ok, $bad];
    }

    /** An allow-listed domain also allows its subdomains. */
    private function allowed(string $domain, array $allow): bool
    {
        foreach ($allow as $a) {
            if ($domain === $a || str_ends_with($domain, '.'.$a)) {
                return true;
            }
        }

        return false;
    }

    private function prune(array $current, array $previous): void
    {
        $keep = [];
        foreach ([$current, $previous] as $set) {
            foreach ($set as $cat => $c) {
                $keep[] = $this->compiledPath($cat, $c['version']);
            }
        }
        foreach (File::glob($this->dir('compiled').'/*.txt') as $f) {
            if (! in_array($f, $keep, true)) {
                File::delete($f);
            }
        }
        // Source copies of deleted lists.
        $ids = Blocklist::pluck('id')->all();
        foreach (File::glob($this->dir('sources').'/*.txt') as $f) {
            if (! in_array((int) basename($f, '.txt'), $ids, true)) {
                File::delete($f);
            }
        }
    }

    public function sourcePath(Blocklist $list): string
    {
        return $this->dir('sources').'/'.$list->id.'.txt';
    }

    private function compiledPath(string $category, string $version): string
    {
        return $this->dir('compiled')."/{$category}-{$version}.txt";
    }

    private function dir(string $sub): string
    {
        return rtrim(config('ashlab.threat_protection.storage_dir'), '/').'/'.$sub;
    }

    /** Totals for the dashboard. */
    public function blockedTotal(): int
    {
        return (int) DB::table('servers')->where('status', '!=', 'decommissioned')->get(['last_health'])
            ->sum(fn ($r) => (int) (json_decode((string) $r->last_health, true)['tp_blocked'] ?? 0));
    }
}
