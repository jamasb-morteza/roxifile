<?php

namespace App\Domains\Identity\Services;

use App\Domains\Identity\Models\MailSetting;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

class AuthenticationMail
{
    public function settings(): ?MailSetting
    {
        return Schema::hasTable('mail_settings') ? MailSetting::query()->find(1) : null;
    }

    public function available(): bool
    {
        return $this->settings() !== null || ! in_array(config('mail.default'), ['log', 'array'], true)
            || (app()->environment('testing') && config('mail.default') === 'array');
    }

    /** Apply the saved transport only while sending, including under Octane. */
    public function send(callable $callback): mixed
    {
        $settings = $this->settings();
        if ($settings === null) {
            return $callback();
        }

        $previous = [
            'mail.default' => config('mail.default'),
            'mail.from' => config('mail.from'),
            'mail.mailers.roxi_smtp' => config('mail.mailers.roxi_smtp'),
        ];

        Mail::purge('roxi_smtp');
        config([
            'mail.default' => 'roxi_smtp',
            'mail.from' => ['address' => $settings->from_address, 'name' => $settings->from_name],
            'mail.mailers.roxi_smtp' => [
                'transport' => 'smtp',
                'scheme' => $settings->scheme,
                'host' => $settings->host,
                'port' => $settings->port,
                'username' => $settings->username,
                'password' => $settings->password,
                'timeout' => 10,
                'require_tls' => $settings->scheme === 'smtp',
            ],
        ]);

        try {
            return $callback();
        } finally {
            Mail::purge('roxi_smtp');
            config($previous);
        }
    }
}
