<?php

namespace App\Domains\Files\Jobs;

use App\Domains\Files\Events\WorkspaceNotificationsChanged;
use App\Domains\Files\Notifications\WorkspaceActivityMail;
use App\Domains\Files\Services\WorkspaceNotifications;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\AuthenticationMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DeliverWorkspaceNotification implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $recipient, public readonly string $notification) {}

    public function handle(WorkspaceNotifications $notices, AuthenticationMail $mail): void
    {
        $user = User::query()->find($this->recipient);
        $row = $user === null ? null : $notices->query($user)->whereKey($this->notification)->first();
        if ($row === null || ! $notices->eligible($user, $row->data)) {
            return;
        }
        try {
            event(new WorkspaceNotificationsChanged($user->id));
        } catch (Throwable) {
            Log::warning('Workspace notification broadcast failed.');
        }

        // Opt-in mail for invitation lifecycle only, not every file/comment.
        if (! $user->workspace_email_notifications || ! in_array($row->data['kind'], ['invitation_created', 'invitation_accepted', 'invitation_declined'], true)) {
            return;
        }
        try {
            if (! $mail->available() || $notices->query($user)->whereKey($row->id)->whereNull('email_attempted_at')
                ->update(['email_attempted_at' => now()]) !== 1) {
                return;
            }
            // No repeated SMTP sends after an ambiguous failure. Only a
            // generic message and authenticated workspace index URL leave RoxiFile.
            $fresh = $user->fresh();
            if ($fresh !== null && $fresh->workspace_email_notifications && $notices->eligible($fresh, $row->data)) {
                $mail->send(fn () => $fresh->notifyNow((new WorkspaceActivityMail)->locale(in_array($fresh->locale, ['en', 'fa'], true) ? $fresh->locale : 'en'), ['mail']));
            }
        } catch (Throwable) {
            Log::warning('Workspace notification email delivery failed.');
        }
    }
}
