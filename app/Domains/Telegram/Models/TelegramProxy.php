<?php

namespace App\Domains\Telegram\Models;

use Database\Factories\TelegramProxyFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $name
 * @property string $type
 * @property string $host
 * @property int $port
 * @property string|null $username
 * @property string|null $password
 */
#[UseFactory(TelegramProxyFactory::class)]
class TelegramProxy extends Model
{
    /** @use HasFactory<TelegramProxyFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected $hidden = ['username', 'password'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['port' => 'integer', 'username' => 'encrypted', 'password' => 'encrypted'];
    }

    /** @return array{type: string, host: string, port: int, username?: string, password?: string} */
    public function proxyConfig(): array
    {
        return array_filter([
            'type' => $this->type, 'host' => $this->host, 'port' => $this->port,
            'username' => $this->username, 'password' => $this->password,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }
}
