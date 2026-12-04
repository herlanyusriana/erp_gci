<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\MaterialIssueFifoOverride;
use App\Services\MaterialIssueFifoService;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MaterialIssueFifoOverrideUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public string $connection = 'database';

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public readonly array $payload) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('issue-out-monitoring')];
    }

    public function broadcastAs(): string
    {
        return 'fifo-override.updated';
    }

    /**
     * @return array{override: array<string, mixed>}
     */
    public function broadcastWith(): array
    {
        return ['override' => $this->payload];
    }

    public static function fromModel(MaterialIssueFifoOverride $override): self
    {
        return new self(app(MaterialIssueFifoService::class)->serializeOverride($override));
    }
}
