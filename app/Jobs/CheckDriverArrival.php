<?php

namespace App\Jobs;

use App\Services\WhatsApp\ArrivalWatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Checks whether a driver is within the merchant's ETA minutes of their next stop. */
class CheckDriverArrival implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $driverId)
    {
        $this->onConnection(config('whatsapp.queue_connection'));
        $this->onQueue(config('whatsapp.queue'));
        $this->afterCommit();
    }

    public function handle(ArrivalWatcher $watcher): void
    {
        $watcher->check($this->driverId);
    }
}
