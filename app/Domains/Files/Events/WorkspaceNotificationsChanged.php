<?php

namespace App\Domains\Files\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

final class WorkspaceNotificationsChanged implements ShouldBroadcastNow
{
    public function __construct(private readonly int $recipient) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('workspace-notifications.'.$this->recipient)];
    }

    public function broadcastAs(): string
    {
        return 'workspace.notifications.changed';
    }

    public function broadcastWith(): array
    {
        return ['refresh' => true];
    }
}
