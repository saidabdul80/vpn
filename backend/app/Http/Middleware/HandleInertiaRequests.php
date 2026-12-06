<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'admin';

    /** The customer area has its own HTML shell; /admin keeps the admin one. */
    public function rootView(Request $request): string
    {
        return $request->is('admin', 'admin/*') ? 'admin' : 'portal';
    }

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => fn () => ($a = $request->user('admin')) && $request->routeIs('admin.*') && ! $request->routeIs('admin.login*', 'admin.mfa*') ? [
                'name' => $a->name,
                'email' => $a->email,
                'roles' => $a->getRoleNames(),
                'can' => $a->getAllPermissions()->pluck('name'),
            ] : null,
            'flash' => fn () => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                // One-time secrets (new access codes, enrollment tokens). Never stored after this response.
                'secret' => $request->session()->get('secret'),
            ],
            'provisioner' => fn () => $request->is('admin', 'admin/*') ? config('ashlab.provisioner.mode') : null,
            // Customer pages show "Pricing" / "Lost your code?" only while billing is on.
            'billing_enabled' => fn () => $request->is('admin', 'admin/*') ? null : app(\App\Services\Billing\Billing::class)->enabled(),
        ];
    }
}
