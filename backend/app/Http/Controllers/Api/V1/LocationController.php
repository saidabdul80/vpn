<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Server;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LocationController extends Controller
{
    /** Countries → cities → servers. Only verified, healthy servers are listed. */
    public function index(): JsonResponse
    {
        $servers = Server::available()->with('city.country')->get();
        $countries = $servers->groupBy(fn ($s) => $s->city->country_code)->map(function ($byCountry) {
            $country = $byCountry->first()->city->country;

            return [
                'code' => $country->code,
                'name' => $country->name,
                'cities' => $byCountry->groupBy('city_id')->map(fn ($byCity) => [
                    'id' => $byCity->first()->city->id,
                    'name' => $byCity->first()->city->name,
                    'lat' => $byCity->first()->city->lat,
                    'lng' => $byCity->first()->city->lng,
                    'servers' => $byCity->map(fn (Server $s) => $this->serverJson($s))->values(),
                ])->values(),
            ];
        })->sortBy('name')->values();

        return response()->json(['data' => $countries]);
    }

    /** Ranked candidates for automatic selection; clients refine with latency probes. */
    public function recommended(Request $request): JsonResponse
    {
        $data = $request->validate(['country' => ['nullable', 'string', 'size:2'], 'city_id' => ['nullable', 'integer']]);
        $q = Server::available()->with('city.country');
        if (! empty($data['country'])) {
            $q->whereHas('city', fn ($c) => $c->where('country_code', strtoupper($data['country'])));
        }
        if (! empty($data['city_id'])) {
            $q->where('city_id', $data['city_id']);
        }
        $list = $q->get()->filter(fn (Server $s) => $s->loadRatio() < 0.95)
            ->sortBy(fn (Server $s) => $s->loadRatio())->take(5)
            ->map(fn (Server $s) => $this->serverJson($s))->values();

        return response()->json(['data' => $list]);
    }

    private function serverJson(Server $s): array
    {
        $load = $s->loadRatio();

        return [
            'id' => $s->hostname,
            'hostname' => $s->fqdn(),
            'country' => $s->city->country_code,
            'city' => $s->city->name,
            'load' => $load < 0.5 ? 'low' : ($load < 0.8 ? 'medium' : 'high'),
            'features' => array_values(array_filter([
                'wireguard',
                $s->proxy_enabled ? 'browser_proxy' : null,
            ])),
            'probe' => ['host' => $s->fqdn(), 'port' => $s->proxy_port],
        ];
    }
}
