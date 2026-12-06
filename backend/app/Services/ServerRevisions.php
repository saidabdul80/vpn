<?php

namespace App\Services;

use App\Models\Server;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Tracks each server's desired-state revision; agents long-poll on it. */
class ServerRevisions
{
    public function bump(Server|int $server): int
    {
        $id = $server instanceof Server ? $server->id : $server;
        DB::table('servers')->where('id', $id)->increment('desired_revision');
        $rev = (int) DB::table('servers')->where('id', $id)->value('desired_revision');
        Cache::forever($this->key($id), $rev);

        return $rev;
    }

    /** @param iterable<int> $serverIds */
    public function bumpMany(iterable $serverIds): void
    {
        foreach (collect($serverIds)->unique() as $id) {
            $this->bump((int) $id);
        }
    }

    public function current(int $serverId): int
    {
        return (int) Cache::rememberForever($this->key($serverId),
            fn () => (int) DB::table('servers')->where('id', $serverId)->value('desired_revision'));
    }

    private function key(int $id): string
    {
        return "ashlab:server-rev:$id";
    }
}
