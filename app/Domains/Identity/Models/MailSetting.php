<?php

namespace App\Domains\Identity\Models;

use Illuminate\Database\Eloquent\Model;

class MailSetting extends Model
{
    protected $fillable = ['id', 'host', 'port', 'scheme', 'username', 'password', 'from_address', 'from_name'];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return ['password' => 'encrypted', 'port' => 'integer'];
    }
}
