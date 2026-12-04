<?php

declare(strict_types=1);

use App\Domains\Files\Actions\ManageWorkspaces;
use App\Domains\Identity\Models\User;
use App\Domains\Telegram\Models\TelegramConnection;
use Illuminate\Contracts\Console\Kernel;
use Tests\Live\ProductionLikeIsolation;

require __DIR__.'/production-like-autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
ProductionLikeIsolation::verify();
if (getenv('ROXI_QA_TRANSPORT') !== 'synthetic') {
    throw new RuntimeException('Synthetic workspace notification fixture required.');
}
$fixture = [];
foreach (['owner', 'recipient'] as $role) {
    $password = bin2hex(random_bytes(24));
    $user = User::factory()->create(['email' => $role.'-'.bin2hex(random_bytes(6)).'@example.test', 'password' => $password, 'workspace_email_notifications' => false]);
    $fixture[$role] = ['userId' => $user->id, 'credentials' => ['email' => $user->email, 'password' => $password]];
}
$owner = User::findOrFail($fixture['owner']['userId']);
$connection = TelegramConnection::factory()->connected()->create(['user_id' => $owner->id, 'encryption_mode' => 'none']);
$fixture['workspace'] = app(ManageWorkspaces::class)->create($owner, ['name' => 'Private notification fixture', 'connection_id' => $connection->id]);
echo json_encode($fixture, JSON_THROW_ON_ERROR);
