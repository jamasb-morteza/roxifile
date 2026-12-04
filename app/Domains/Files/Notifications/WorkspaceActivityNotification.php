<?php

namespace App\Domains\Files\Notifications;

use Illuminate\Notifications\Notification;

final class WorkspaceActivityNotification extends Notification
{
    public const TYPE = 'workspace.activity';

    public function __construct(private readonly string $kind, private readonly int $workspace, private readonly ?int $invitation = null) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return self::TYPE;
    }

    public function toDatabase(object $notifiable): array
    {
        // IDs are internal authorization context, never returned to the client.
        return ['kind' => $this->kind, 'workspace' => $this->workspace, 'invitation' => $this->invitation];
    }
}
