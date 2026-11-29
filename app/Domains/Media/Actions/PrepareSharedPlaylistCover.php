<?php

namespace App\Domains\Media\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class PrepareSharedPlaylistCover
{
    public function handle(UploadedFile $file): string
    {
        if (! function_exists('imagecreatefromstring')) {
            throw ValidationException::withMessages(['cover' => __('Artwork processing is not available on this server.')]);
        }
        $bytes = file_get_contents($file->getRealPath());
        $info = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
        if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] < 1 || $info[1] < 1 || $info[0] > 3000 || $info[1] > 3000) {
            throw ValidationException::withMessages(['cover' => __('Choose a JPEG, PNG or WebP image up to 3000 pixels per side.')]);
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw ValidationException::withMessages(['cover' => __('The artwork image is invalid.')]);
        }
        $scale = min(1, 600 / max($info[0], $info[1]));
        $width = max(1, (int) round($info[0] * $scale));
        $height = max(1, (int) round($info[1] * $scale));
        $output = imagecreatetruecolor($width, $height);
        imagefill($output, 0, 0, imagecolorallocate($output, 255, 255, 255));
        imagecopyresampled($output, $image, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);
        ob_start();
        try {
            imagejpeg($output, null, 82);
            $jpeg = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (! is_string($jpeg) || $jpeg === '' || strlen($jpeg) > 512 * 1024) {
            throw ValidationException::withMessages(['cover' => __('The artwork image is invalid.')]);
        }

        return base64_encode($jpeg);
    }
}
