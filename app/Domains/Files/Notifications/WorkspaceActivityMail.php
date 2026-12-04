<?php

namespace App\Domains\Files\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class WorkspaceActivityMail extends Notification
{
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Workspace notification'))
            ->line(__('You have new workspace activity. Sign in to view your notifications.'))
            ->action(__('Open workspaces'), route('workspaces.index'));
    }
}
