<?php
// Write the gateway state file the way the node agent would (DesiredState for gb-lon-01), plus the e2e blocklist.
$server = App\Models\Server::where('hostname', 'gb-lon-01')->first();
$state = app(App\Services\DesiredState::class)->build($server);
$out = getenv('E2E_OUT');
file_put_contents($out.'/proxy-state.json', json_encode(['server_id' => 'gb-lon-01'] + $state['proxy']
    + ['blocklist_files' => ['malware' => $out.'/malware.txt']]));
echo "state written\n";
