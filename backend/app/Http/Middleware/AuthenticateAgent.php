<?php

namespace App\Http\Middleware;

use App\Models\Server;
use App\Services\AgentCertificates;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Authenticates node agents. nginx terminates mTLS against the agent CA and
 * forwards the verification result and the client certificate; this
 * middleware only trusts those headers from the local proxy (with a shared
 * secret) and pins the certificate to a server by SHA-256 fingerprint.
 */
class AuthenticateAgent
{
    public function __construct(private AgentCertificates $certs) {}

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('ashlab.agent.proxy_secret');
        // Optional source check. On HestiaCP, Apache's mod_remoteip rewrites REMOTE_ADDR to the real
        // client IP, so leave ASHLAB_AGENT_TRUSTED_PROXIES empty there and rely on the nginx-only secret.
        $trusted = config('ashlab.agent.trusted_proxies', []);
        $fromProxy = $trusted === [] || in_array($request->server('REMOTE_ADDR'), $trusted, true);
        $secretOk = $secret !== '' && hash_equals($secret, (string) $request->header('X-Ashlab-Proxy-Secret'));

        if (! $fromProxy || ! $secretOk || $request->header('X-SSL-Client-Verify') !== 'SUCCESS') {
            return $this->deny();
        }
        try {
            $pem = urldecode((string) $request->header('X-SSL-Client-Cert'));
            $fp = $this->certs->fingerprint($pem);
        } catch (Throwable) {
            return $this->deny();
        }
        $server = Server::where('agent_cert_fingerprint', $fp)->where('status', '!=', 'decommissioned')->first();
        if (! $server) {
            return $this->deny();
        }
        $request->attributes->set('server', $server);

        return $next($request);
    }

    private function deny(): Response
    {
        return response()->json(['message' => 'Node not authenticated.'], 401);
    }
}
