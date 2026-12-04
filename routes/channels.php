<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('workspace-notifications.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id && $user->hasVerifiedEmail() && $user->deletion_requested_at === null;
});
