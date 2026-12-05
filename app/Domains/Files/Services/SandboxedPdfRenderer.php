<?php

namespace App\Domains\Files\Services;

use Symfony\Component\Process\Process;

class SandboxedPdfRenderer
{
    public const MAX_PAGES = 100;

    public const MAX_TEXT_BYTES = 524288;

    public function info(string $pdf): int
    {
        $info = $this->run('pdfinfo', ['-enc', 'UTF-8', '-'], $pdf, 32768);
        if (preg_match_all('/^Pages:[ \t]*([0-9]+)[ \t]*$/m', $info, $match) !== 1
            || preg_match_all('/^Encrypted:[ \t]*(.*)$/m', $info, $encrypted) !== 1
            || trim($encrypted[1][0]) !== 'no') {
            throw new \RuntimeException('Unsupported PDF');
        }
        $pages = (int) $match[1][0];
        if ($pages < 1 || $pages > self::MAX_PAGES) {
            throw new \RuntimeException('Unsupported PDF page count');
        }

        return $pages;
    }

    public function page(string $pdf, int $page, int $pixels): string
    {
        $bytes = $this->run('pdftoppm', ['-f', (string) $page, '-l', (string) $page, '-singlefile', '-scale-to', (string) $pixels, '-jpeg', '-jpegopt', 'quality=85', '-'], $pdf, $pixels === 180 ? 256 * 1024 : 4 * 1024 * 1024);
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[2] !== IMAGETYPE_JPEG || $size[0] < 1 || $size[1] < 1 || $size[0] > $pixels || $size[1] > $pixels) {
            throw new \RuntimeException('Invalid raster output');
        }

        return $bytes;
    }

    /** @return list<string> */
    public function text(string $pdf, int $pages): array
    {
        $text = $this->run('pdftotext', ['-f', '1', '-l', (string) $pages, '-enc', 'UTF-8', '-layout', '-', '-'], $pdf, self::MAX_TEXT_BYTES);
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new \RuntimeException('Invalid PDF text');
        }
        $result = explode("\f", $text);
        if (end($result) === '') {
            array_pop($result);
        }
        if (count($result) !== $pages) {
            throw new \RuntimeException('Incomplete PDF text');
        }

        return array_map(fn (string $page): string => trim($page), $result);
    }

    private function run(string $tool, array $arguments, string $input, int $limit): string
    {
        // Fixed executable paths; no shell, user-controlled options, host
        // working directory, app storage, network or inherited app secrets.
        foreach (['/usr/bin/bwrap', '/usr/bin/prlimit', '/usr/bin/'.$tool] as $binary) {
            if (! is_executable($binary)) {
                throw new \RuntimeException('PDF sandbox unavailable');
            }
        }
        $command = [
            '/usr/bin/prlimit', '--as=536870912', '--cpu=8:9', '--fsize=4194304', '--nofile=64', '--core=0', '--',
            '/usr/bin/bwrap', '--unshare-all', '--unshare-user', '--disable-userns', '--die-with-parent', '--new-session', '--cap-drop', 'ALL',
            '--clearenv', '--setenv', 'PATH', '/usr/bin', '--setenv', 'LANG', 'C', '--setenv', 'HOME', '/tmp',
            '--proc', '/proc', '--dev', '/dev', '--size', '16777216', '--tmpfs', '/tmp', '--chdir', '/tmp',
            '--ro-bind', '/usr/bin/'.$tool, '/usr/bin/'.$tool,
            '--ro-bind', '/usr/lib', '/usr/lib',
        ];
        foreach (['/lib', '/lib64', '/usr/lib64', '/usr/share/fonts', '/usr/share/poppler', '/usr/share/fontconfig', '/etc/fonts'] as $directory) {
            if (is_dir($directory)) {
                array_push($command, '--ro-bind', $directory, $directory);
            }
        }
        array_push($command, '--', '/usr/bin/'.$tool, ...$arguments);
        $process = new Process($command, '/', null, $input, 12);
        $stdout = '';
        $stderrBytes = 0;
        try {
            $process->run(function (string $type, string $chunk) use (&$stdout, &$stderrBytes, $limit, $process): void {
                if ($type === Process::OUT) {
                    if (strlen($chunk) > $limit - strlen($stdout)) {
                        throw new \RuntimeException('PDF output exceeds limit');
                    }
                    $stdout .= $chunk;
                    $process->clearOutput();
                } else {
                    $stderrBytes += strlen($chunk);
                    if ($stderrBytes > 32768) {
                        throw new \RuntimeException('PDF diagnostics exceed limit');
                    }
                    $process->clearErrorOutput();
                }
            });
            if (! $process->isSuccessful()) {
                throw new \RuntimeException('PDF sandbox failed');
            }

            return $stdout;
        } finally {
            if ($process->isRunning()) {
                $process->stop(0);
            }
        }
    }
}
