<?php

namespace App\Domains\Identity\Http\Controllers\Settings;

use App\Domains\Identity\Models\MailSetting;
use App\Domains\Identity\Services\AuthenticationMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class MailSettingsController
{
    public function index(AuthenticationMail $mail): Response
    {
        $settings = $mail->settings();

        return Inertia::render('settings/Mail', [
            'settings' => $settings?->only(['host', 'port', 'scheme', 'username', 'from_address', 'from_name']),
            'hasPassword' => filled($settings?->password),
            'available' => $mail->available(),
            'environmentMailer' => config('mail.default'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'host' => ['required', 'string', 'max:253', 'regex:/^[a-zA-Z0-9.:-]+$/'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'scheme' => ['required', Rule::in(['smtp', 'smtps'])],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:4096'],
            'clear_password' => ['sometimes', 'boolean'],
            'from_address' => ['required', 'email:rfc', 'max:255'],
            'from_name' => ['required', 'string', 'max:255'],
        ]);
        $clear = $data['clear_password'] ?? false;
        unset($data['clear_password']);
        if ($clear) {
            $data['password'] = null;
        } elseif (blank($data['password'] ?? null)) {
            unset($data['password']);
        }
        MailSetting::query()->updateOrCreate(['id' => 1], $data);

        return back();
    }

    public function destroy(): RedirectResponse
    {
        MailSetting::query()->whereKey(1)->delete();

        return back();
    }

    public function test(Request $request, AuthenticationMail $mail): RedirectResponse
    {
        if (! $mail->available()) {
            throw ValidationException::withMessages(['mail' => __('Email delivery is not configured.')]);
        }

        try {
            $mail->send(fn () => Mail::raw('RoxiFile SMTP delivery test.', fn ($message) => $message->to($request->user()->email)->subject('RoxiFile SMTP test')));
        } catch (TransportExceptionInterface) {
            throw ValidationException::withMessages(['mail' => __('Email delivery failed. Check the SMTP settings.')]);
        }

        return back();
    }
}
