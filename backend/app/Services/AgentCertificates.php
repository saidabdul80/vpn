<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Private CA for node agent client certificates (mTLS). nginx verifies the
 * chain; the application additionally pins each server's certificate by its
 * SHA-256 fingerprint, so the certificate subject is informational only.
 */
class AgentCertificates
{
    public function init(): array
    {
        $certPath = config('ashlab.agent.ca_cert');
        $keyPath = config('ashlab.agent.ca_key');
        if (File::exists($certPath) || File::exists($keyPath)) {
            throw new RuntimeException("Agent CA already exists at $certPath");
        }
        File::ensureDirectoryExists(dirname($keyPath), 0700);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $csr = openssl_csr_new(['commonName' => 'Ashlab Agent CA', 'organizationName' => 'Ashlab Tech'], $key, ['digest_alg' => 'sha256']);
        $cnf = $this->config("basicConstraints=critical,CA:TRUE,pathlen:0\nkeyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash");
        $cert = openssl_csr_sign($csr, null, $key, 3650, ['digest_alg' => 'sha256', 'config' => $cnf, 'x509_extensions' => 'ext'], random_int(1, PHP_INT_MAX));
        @unlink($cnf);
        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem);
        File::put($keyPath, $keyPem);
        chmod($keyPath, 0600);
        File::put($certPath, $certPem);

        return ['cert' => $certPath, 'fingerprint' => $this->fingerprint($certPem)];
    }

    /** @return array{pem:string, fingerprint:string, not_after:int} */
    public function signCsr(string $csrPem, string $commonName): array
    {
        $csr = @openssl_csr_get_public_key($csrPem) ? $csrPem : null;
        if ($csr === null) {
            throw new RuntimeException('Invalid CSR');
        }
        $pub = openssl_pkey_get_details(openssl_csr_get_public_key($csrPem));
        if (($pub['type'] ?? null) !== OPENSSL_KEYTYPE_EC && ($pub['bits'] ?? 0) < 2048) {
            throw new RuntimeException('CSR key too weak');
        }
        $caCert = file_get_contents(config('ashlab.agent.ca_cert'));
        $caKey = openssl_pkey_get_private(file_get_contents(config('ashlab.agent.ca_key')));
        if ($caCert === false || $caKey === false) {
            throw new RuntimeException('Agent CA not initialised (php artisan ashlab:agent-ca)');
        }
        $cnf = $this->config("basicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=clientAuth");
        $days = (int) config('ashlab.agent.client_cert_days', 30);
        $cert = openssl_csr_sign($csrPem, $caCert, $caKey, $days, ['digest_alg' => 'sha256', 'config' => $cnf, 'x509_extensions' => 'ext'], random_int(1, PHP_INT_MAX));
        @unlink($cnf);
        if ($cert === false) {
            throw new RuntimeException('Could not sign CSR');
        }
        openssl_x509_export($cert, $pem);
        $info = openssl_x509_parse($pem);

        return ['pem' => $pem, 'fingerprint' => $this->fingerprint($pem), 'not_after' => (int) $info['validTo_time_t'], 'cn_requested' => $commonName];
    }

    public function caPem(): string
    {
        return (string) file_get_contents(config('ashlab.agent.ca_cert'));
    }

    public function fingerprint(string $pem): string
    {
        $fp = openssl_x509_fingerprint($pem, 'sha256');
        if ($fp === false) {
            throw new RuntimeException('Invalid certificate');
        }

        return strtolower($fp);
    }

    private function config(string $ext): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ashlab-ossl');
        file_put_contents($path, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\n$ext\n");

        return $path;
    }
}
