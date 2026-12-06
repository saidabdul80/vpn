<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Blocklist;
use App\Models\DoubleVpnRoute;
use App\Models\Server;
use App\Services\Audit;
use App\Services\Blocklists;
use App\Services\ServerRevisions;
use App\Support\Features;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Threat Protection lists and Double VPN routes. */
class PrivacyController extends Controller
{
    public function __construct(private Blocklists $blocklists, private ServerRevisions $revisions) {}

    public function index(): Response
    {
        return Inertia::render('Privacy/Index', [
            'lists' => Blocklist::orderBy('category')->orderBy('id')->get(),
            'categories' => Features::THREAT_CATEGORIES,
            'compiled' => $this->blocklists->compiled(),
            'allowlist' => implode("\n", $this->blocklists->allowlist()),
            'blocked_total' => $this->blocklists->blockedTotal(),
            'routes' => DoubleVpnRoute::with(['entry.city', 'exit.city'])->orderBy('id')->get()->map(fn (DoubleVpnRoute $r) => [
                'id' => $r->id, 'active' => $r->active, 'public_id' => $r->publicId(),
                'entry' => ['id' => $r->entry->id, 'hostname' => $r->entry->hostname, 'city' => $r->entry->city?->name, 'status' => $r->entry->status, 'ipv4' => $r->entry->ipv4],
                'exit' => ['id' => $r->exit->id, 'hostname' => $r->exit->hostname, 'city' => $r->exit->city?->name, 'status' => $r->exit->status],
                'usable' => DoubleVpnRoute::usable()->whereKey($r->id)->exists(),
            ]),
            'servers' => Server::with('city')->where('status', '!=', 'decommissioned')->where('dedicated', false)->orderBy('hostname')
                ->get()->map(fn ($s) => ['id' => $s->id, 'hostname' => $s->hostname, 'city' => $s->city?->name]),
        ]);
    }

    public function storeList(Request $request): RedirectResponse
    {
        $list = Blocklist::create($this->validateList($request));
        Audit::log($request->user(), 'blocklist.created', $list);
        $ok = $this->blocklists->fetch($list);
        $this->blocklists->compile();

        return back()->with($ok ? 'success' : 'error', $ok ? "List added with {$list->fresh()->entry_count} domains." : 'List added, but downloading it failed: '.$list->fresh()->last_error);
    }

    public function updateList(Request $request, Blocklist $blocklist): RedirectResponse
    {
        $data = $request->has('source_url') ? $this->validateList($request) : $request->validate(['enabled' => ['required', 'boolean']]);
        $urlChanged = isset($data['source_url']) && $data['source_url'] !== $blocklist->source_url;
        $blocklist->fill($data)->save();
        Audit::log($request->user(), 'blocklist.updated', $blocklist, array_keys($data));
        if ($urlChanged || ($blocklist->enabled && ! $blocklist->fetched_at)) {
            $this->blocklists->fetch($blocklist);
        }
        $this->blocklists->compile();

        return back()->with('success', 'List updated. Nodes pick up the change within a minute.');
    }

    public function destroyList(Request $request, Blocklist $blocklist): RedirectResponse
    {
        $blocklist->delete();
        Audit::log($request->user(), 'blocklist.deleted', null, ['name' => $blocklist->name]);
        $this->blocklists->compile();

        return back()->with('success', 'List removed.');
    }

    public function refresh(Request $request): RedirectResponse
    {
        @set_time_limit(600);
        $r = $this->blocklists->refreshAll();
        Audit::log($request->user(), 'blocklist.refreshed', null, $r);

        return back()->with($r['failed'] ? 'error' : 'success',
            "Downloaded {$r['fetched']} list(s)".($r['failed'] ? ", {$r['failed']} failed (previous copies kept)" : '').'. '.($r['changed'] ? 'Nodes are updating.' : 'No changes.'));
    }

    public function allowlist(Request $request): RedirectResponse
    {
        $text = (string) $request->validate(['allowlist' => ['nullable', 'string', 'max:20000']])['allowlist'];
        [$saved, $rejected] = $this->blocklists->setAllowlist($text);
        $this->blocklists->compile();
        Audit::log($request->user(), 'blocklist.allowlist_updated', null, ['count' => count($saved)]);

        return back()->with($rejected ? 'error' : 'success', $rejected
            ? 'Saved '.count($saved).' domain(s). Not valid domains, skipped: '.implode(', ', array_slice($rejected, 0, 5))
            : 'Allow-list saved ('.count($saved).' domains).');
    }

    public function storeRoute(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'entry_server_id' => ['required', 'integer', Rule::exists('servers', 'id')->where('dedicated', false)],
            'exit_server_id' => ['required', 'integer', 'different:entry_server_id', Rule::exists('servers', 'id')->where('dedicated', false),
                Rule::unique('double_vpn_routes')->where('entry_server_id', $request->integer('entry_server_id'))],
        ], ['exit_server_id.unique' => 'That route already exists.', 'exit_server_id.different' => 'Entry and exit must be different servers.']);
        $route = DoubleVpnRoute::create($data + ['active' => true]);
        $this->revisions->bump($route->exit_server_id);
        Audit::log($request->user(), 'double_vpn_route.created', $route);
        $entry = Server::find($route->entry_server_id);

        return back()->with('success', 'Route created.'.($entry->ipv4 ? '' : ' The entry server has no public IP yet, so the exit node cannot accept it until it does.'));
    }

    public function updateRoute(Request $request, DoubleVpnRoute $route): RedirectResponse
    {
        $route->update($request->validate(['active' => ['required', 'boolean']]));
        $this->revisions->bump($route->exit_server_id);
        Audit::log($request->user(), 'double_vpn_route.updated', $route, ['active' => $route->active]);

        return back()->with('success', $route->active ? 'Route enabled.' : 'Route disabled.');
    }

    public function destroyRoute(Request $request, DoubleVpnRoute $route): RedirectResponse
    {
        $route->delete();
        $this->revisions->bump($route->exit_server_id);
        Audit::log($request->user(), 'double_vpn_route.deleted', null, ['entry' => $route->entry_server_id, 'exit' => $route->exit_server_id]);

        return back()->with('success', 'Route deleted.');
    }

    private function validateList(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'category' => ['required', Rule::in(array_keys(Features::THREAT_CATEGORIES))],
            'source_url' => ['required', 'url:https', 'max:500'],
            'format' => ['required', Rule::in(['domains', 'hosts'])],
            'licence' => ['nullable', 'string', 'max:64'],
            'enabled' => ['sometimes', 'boolean'],
        ]);
    }
}
