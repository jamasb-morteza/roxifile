<?php

namespace App\Domains\Telegram\Models;

use Database\Factories\TelegramWorkerSettingsFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** @property int|null $telegram_proxy_id */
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
            'telegram_proxy_id' => 'integer',
        ];
    }

    /** Must be called in a transaction. The database sequence is not the singleton ID. */
    public static function lockedSingleton(): self
    {
        static::query()->insertOrIgnore(['id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return static::query()->lockForUpdate()->findOrFail(1);
    }

    /** @return array<string, mixed>|null */
    public function proxyConfig(): ?array
    {
        if ($this->telegram_proxy_id !== null) {
            return TelegramProxy::query()->findOrFail($this->telegram_proxy_id)->proxyConfig();
        }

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
