<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PrivateLoggingTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function channels(): array
    {
        return [
            'single' => ['single'],
            'daily' => ['daily'],
            'monthly' => ['monthly'],
            'tts' => ['elevenlabs_tts'],
        ];
    }

    #[DataProvider('channels')]
    public function test_file_channels_create_private_logs_even_with_permissive_umask(string $channel): void
    {
        $directory = sys_get_temp_dir().'/roxifile-log-test-'.bin2hex(random_bytes(12));
        mkdir($directory, 0700);
        $previous = umask(0000);
        try {
            $config = config('logging.channels.'.$channel);
            $config['path'] = $directory.'/fixture.log';
            $config['level'] = 'warning';
            $logger = Log::build($config);
            $logger->warning('Synthetic private log fixture.');
            $files = File::files($directory);
            $this->assertCount(1, $files);
            $this->assertSame(0600, $files[0]->getPerms() & 0777);
            $this->assertStringContainsString('Synthetic private log fixture.', File::get($files[0]->getPathname()));
        } finally {
            umask($previous);
            File::deleteDirectory($directory);
        }
    }
}
