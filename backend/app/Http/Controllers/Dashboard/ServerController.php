<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Admin\ServerController as ApiServers;
use App\Http\Controllers\Controller;
use App\Models\AccessCode;
use App\Models\ProvisioningRun;
use App\Models\Server;
use App\Services\Audit;
use App\Services\DedicatedIps;
use App\Services\ServerLifecycle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ServerController extends Controller
{
    public function __construct(private ServerLifecycle $lifecycle, private DedicatedIps $dedicated) {}

    public function index(Request $request): Response
    {
        $status = $request->query('status');
        $q = Server::with('city')->orderBy('hostname');
        $status ? $q->where('status', $status) : $q->where('status', '!=', 'decommissioned');

        return Inertia::render('Servers/Index', [
            'servers' => $q->get()->map(fn ($s) => ApiServers::present($s)),
            'filters' => ['status' => $status],
            'statuses' => Server::STATUSES,
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Servers/Create');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules() + [
            'hostname' => ['required', 'regex:/^[a-z]{2}-[a-z]{3}-[0-9]{2}$/', 'unique:servers,hostname'],
            'country_code' => ['required', 'alpha', 'size:2'],
            'country_name' => ['required', 'string', 'max:64'],
            'city' => ['required', 'string', 'max:64'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ], ['hostname.regex' => 'Use the form cc-cty-NN, e.g. gb-lon-01.']);
        [$server, $token] = ApiServers::createServer($data);
        Audit::log($request->user(), 'server.created', $server);

        return redirect()->route('admin.servers.show', $server)
            ->with('success', "Server {$server->hostname} registered.")
            ->with('secret', ['type' => 'enrollment_token', 'items' => [$token], 'server_id' => $server->id]);
    }

    public function show(Server $server): Response
    {
        $server->load('city');

        return Inertia::render('Servers/Show', [
            'server' => ApiServers::present($server) + ['created_at' => $server->created_at],
            'checks' => fn () => $this->lifecycle->checks($server),
            'metrics' => fn () => DB::table('server_metrics')->where('server_id', $server->id)
                ->where('recorded_at', '>=', now()->subHours(6))->orderBy('recorded_at')
                ->get(['recorded_at', 'cpu_percent', 'memory_percent', 'peers_active']),
            'connections_active' => fn () => $server->connections()->where('status', 'active')->count(),
            'runs' => fn () => ProvisioningRun::with('admin:id,name')->where('server_id', $server->id)
                ->orderByDesc('id')->limit(5)->get(),
            'manual_command' => $this->lifecycle->manualCommand($server, null),
            'dedicated' => [
                'enabled' => $server->dedicated,
                'owner' => $server->dedicatedTo ? ['id' => $server->dedicatedTo->id, 'label' => $server->dedicatedTo->label,
                    'code_hint' => $server->dedicatedTo->code_hint, 'status' => $server->dedicatedTo->status] : null,
                'assigned_at' => $server->dedicated_assigned_at,
                'released_at' => $server->dedicated_released_at,
                'cooldown_until' => $server->dedicated_released_at?->copy()->addHours((int) config('ashlab.dedicated_ip.cooldown_hours')),
            ],
            'actions' => ServerLifecycle::ACTIONS,
        ]);
    }

    public function update(Request $request, Server $server): RedirectResponse
    {
        $data = $request->validate($this->rules() + [
            'proxy_enabled' => ['sometimes', 'boolean'],
        ]);
        $server->fill($data)->save();
        Audit::log($request->user(), 'server.updated', $server, array_keys($data));

        return back()->with('success', 'Server updated.');
    }

    /** Dedicated IP: mark/unmark, assign to a code, release. */
    public function dedicated(Request $request, Server $server, string $op): RedirectResponse
    {
        switch ($op) {
            case 'mark':
                $this->dedicated->setDedicated($server, $request->validate(['dedicated' => ['required', 'boolean']])['dedicated'], $request->user());

                return back()->with('success', $server->dedicated
                    ? "{$server->hostname} is now a dedicated server. Shared users were moved off it."
                    : "{$server->hostname} is a shared server again.");
            case 'assign':
                $data = $request->validate(['access_code_id' => ['required', 'integer', 'exists:access_codes,id'], 'force' => ['sometimes', 'boolean']]);
                $code = AccessCode::findOrFail($data['access_code_id']);
                $this->dedicated->assign($server, $code, $request->user(), (bool) ($data['force'] ?? false));

                return back()->with('success', "Dedicated IP {$server->ipv4} assigned to “{$code->label}”.");
            case 'release':
                $this->dedicated->release($server, $request->user());

                return back()->with('success', 'Dedicated IP released.');
        }
        abort(404);
    }

    public function action(Request $request, Server $server, string $action): RedirectResponse
    {
        abort_unless(in_array($action, ServerLifecycle::ACTIONS, true), 404);
        if ($action === 'decommission') {
            $request->validate(['confirm' => ['required', Rule::in([$server->hostname])]],
                ['confirm.in' => 'Type the server name exactly to confirm.']);
        }
        $this->lifecycle->apply($server, $action, $request->user());
        $done = ['verify' => 'verified and live', 'enable' => 'enabled', 'maintenance' => 'in maintenance',
            'disable' => 'disabled', 'decommission' => 'decommissioned'][$action];

        return back()->with('success', "{$server->hostname} is {$done}.");
    }

    public function enrollmentToken(Request $request, Server $server): RedirectResponse
    {
        if ($server->status === 'decommissioned') {
            return back()->with('error', 'Server is decommissioned.');
        }
        $token = ApiServers::newEnrollmentToken($server);
        Audit::log($request->user(), 'server.enrollment_token', $server);

        return back()->with('secret', ['type' => 'enrollment_token', 'items' => [$token], 'server_id' => $server->id]);
    }

    public function provision(Request $request, Server $server): RedirectResponse
    {
        $this->lifecycle->startRun($server, 'provision', $request->user());

        return back()->with('success', 'Provisioning started. Output appears below.');
    }

    private function rules(): array
    {
        return [
            'provider_region' => ['nullable', 'string', 'max:32', 'regex:/^[a-z]{2}-[a-z]+-\d$/'],
            'provider_zone' => ['nullable', 'string', 'max:32', 'regex:/^[a-z]{2}-[a-z]+-\d[a-z]$/'],
            'bundle_id' => ['nullable', 'string', 'max:32', 'regex:/^[a-z0-9_]+$/'],
            'ipv4' => ['nullable', 'ipv4'],
            'capacity_peers' => ['nullable', 'integer', 'min:1', 'max:60000'],
        ];
    }
}
