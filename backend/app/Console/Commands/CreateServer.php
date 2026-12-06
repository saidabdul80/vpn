<?php

namespace App\Console\Commands;

use App\Http\Controllers\Admin\ServerController;
use App\Models\Server;
use Illuminate\Console\Command;

class CreateServer extends Command
{
    protected $signature = 'ashlab:server {hostname : e.g. gb-lon-01} {--country=GB} {--country-name=United Kingdom}
        {--city=London} {--region=eu-west-2} {--token-only : only issue a new enrollment token for an existing server}';

    protected $description = 'Register a VPN server and print its one-time enrollment token';

    public function handle(): int
    {
        $host = $this->argument('hostname');
        if ($this->option('token-only')) {
            $server = Server::where('hostname', $host)->firstOrFail();
            $this->line(ServerController::newEnrollmentToken($server));

            return self::SUCCESS;
        }
        if (! preg_match('/^[a-z]{2}-[a-z]{3}-[0-9]{2}$/', $host) || Server::where('hostname', $host)->exists()) {
            $this->error('Hostname must look like gb-lon-01 and be unique.');

            return self::FAILURE;
        }
        [$server, $token] = ServerController::createServer([
            'hostname' => $host, 'country_code' => $this->option('country'), 'country_name' => $this->option('country-name'),
            'city' => $this->option('city'), 'provider_region' => $this->option('region'),
        ]);
        $this->info("Server {$server->fqdn()} registered (status: provisioning).");
        $this->line("Enrollment token (one-time, {$this->laravel['config']['ashlab.agent.enroll_token_ttl_minutes']} min): $token");

        return self::SUCCESS;
    }
}
