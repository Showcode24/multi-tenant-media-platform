<?php

namespace App\Console\Commands;

use App\Models\StreamSession;
use Illuminate\Console\Command;

class ProvidersPruneSessions extends Command
{
    protected $signature = 'providers:prune-sessions {--days= : Keep this many days (default services.xtream.sessions.keep_days)}';

    protected $description = 'Delete old stream session statistics';

    public function handle(): int
    {
        $days = max(1, (int) ($this->option('days') ?: config('services.xtream.sessions.keep_days', 30)));
        $n = StreamSession::where('started_at', '<', now()->subDays($days))->delete();
        $this->info("Deleted {$n} stream sessions older than {$days} days.");

        return self::SUCCESS;
    }
}
