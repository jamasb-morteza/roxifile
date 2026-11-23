<?php

namespace App\Domains\Telegram\Models;

use Database\Factories\TelegramWorkerSettingsFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[UseFactory(TelegramWorkerSettingsFactory::class)]
class TelegramWorkerSettings extends Model
{
    /** @use HasFactory<TelegramWorkerSettingsFactory> */
    use HasFactory;

    protected $table = 'telegram_worker_settings';

    protected $guarded = ['id'];

    protected $hidden = ['proxy_username', 'proxy_password'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'proxy_username' => 'encrypted',
            'proxy_password' => 'encrypted',
            'proxy_port' => 'integer',
        ];
    }

    /** @return array<string, mixed>|null */
    public function proxyConfig(): ?array
    {
        if (! $this->proxy_type || ! $this->proxy_host || ! $this->proxy_port) {
            return null;
        }

        return array_filter([
            'type' => $this->proxy_type,
            'host' => $this->proxy_host,
            'port' => $this->proxy_port,
            'username' => $this->proxy_username,
            'password' => $this->proxy_password,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }
}
