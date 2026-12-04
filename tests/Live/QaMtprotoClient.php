<?php

namespace Tests\Live;

interface QaMtprotoClient
{
    public function upload(callable $read, int $size, string $mime, string $name, callable $progress): array;

    public function send(array $arguments): array;

    public function messages(int $chat, array $ids): array;

    public function edit(int $chat, int $id, string $caption): void;

    public function download(array $media, string $path): void;

    public function delete(int $chat, array $ids): void;
}
