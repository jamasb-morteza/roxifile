<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Vite;

class SecurityPreflightCommand extends Command
{
    protected $signature = 'security:preflight';

    protected $description = 'Read-only configuration checks before a production deployment (not a security certification)';

    public function handle(): int
    {
        $url = (string) config('app.url');
        $appHost = parse_url($url, PHP_URL_HOST);
        $bridge = (string) config('telegram.worker.upload_bridge_address');
        $bridgeUrl = (string) config('telegram.worker.upload_bridge_url');
        $reverbApps = config('reverb.apps.apps', []);
        $environmentFile = app()->environmentFilePath();

        $checks = [
            'Production environment' => config('app.env') === 'production',
            'Debug disabled' => config('app.debug') === false,
            'HTTPS application URL' => parse_url($url, PHP_URL_SCHEME) === 'https' && is_string($appHost) && $appHost !== '',
            'Application key configured' => filled(config('app.key')),
            'Secure session cookies' => config('session.secure') === true,
            'HttpOnly session cookies' => config('session.http_only') === true,
            'SameSite Lax or Strict' => in_array(config('session.same_site'), ['lax', 'strict'], true),
            'Session data encryption enabled' => config('session.encrypt') === true,
            'Explicit trusted proxy allowlist' => is_array(config('trustedproxy.proxies')) && ! in_array('*', config('trustedproxy.proxies'), true),
            'CSP enforcement enabled' => config('web-security.csp_mode') === 'enforce',
            'Built assets, no hot development server' => ! Vite::isRunningHot() && is_file(public_path('build/manifest.json')),
            'Loopback Telegram stream bridge' => preg_match('~\\A(?:127\\.0\\.0\\.1|\\[::1\\]):[0-9]+\\z~D', $bridge) === 1
                && in_array(parse_url($bridgeUrl, PHP_URL_HOST), ['127.0.0.1', '[::1]'], true),
            'Explicit Reverb browser origin hosts' => $this->hasExplicitOrigins($reverbApps, $appHost),
            'Candidate gate closed' => config('encrypted-sharing.test_candidate') === false,
            'Private environment file (or external environment)' => ! file_exists($environmentFile)
                || (is_file($environmentFile) && ! is_link($environmentFile) && (fileperms($environmentFile) & 0077) === 0),
        ];

        foreach ($checks as $label => $passed) {
            $passed ? $this->info('PASS '.$label) : $this->error('FAIL '.$label);
        }

        $this->warn('Manual verification still required: actual TLS and proxy ingress, listeners/firewalls, browser CSP, backups, logs, key management and independent security review.');
        $this->line('No configuration, database records or services were changed. This does not open the candidate gate.');

        return in_array(false, $checks, true) ? self::FAILURE : self::SUCCESS;
    }

    private function hasExplicitOrigins(mixed $apps, mixed $host): bool
    {
        if (! is_array($apps) || $apps === [] || ! is_string($host) || $host === '') {
            return false;
        }
        foreach ($apps as $app) {
            $origins = is_array($app) ? ($app['allowed_origins'] ?? null) : null;
            if (! is_array($origins) || ! in_array($host, $origins, true)) {
                return false;
            }
            foreach ($origins as $origin) {
                if (! is_string($origin) || $origin === '' || str_contains($origin, '*')) {
                    return false;
                }
            }
        }

        return true;
    }
}
