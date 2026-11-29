<?php

namespace App\Domains\Telegram\Actions;

use App\Domains\Media\Data\SharedChatCopySource;
use App\Domains\Telegram\Runtime\MusicMessageReader;
use App\Domains\Telegram\Runtime\PersonalTelegramRuntimeManager;
use App\Domains\Telegram\Runtime\RoxiRuntime;
use danog\DialogId\DialogId;
use danog\MadelineProto\API;

class DownloadSharedChatTrack
{
    public function __construct(private readonly AuthorizeMusicDiscovery $access, private readonly RoxiRuntime $roxi, private readonly PersonalTelegramRuntimeManager $personal, private readonly MusicMessageReader $reader) {}

    public function handle(SharedChatCopySource $source, string $destination): void
    {
        $account = $this->access->chat($source->owner, $source->accountId, $source->chatId);
        $read = function (callable $dialogs, callable $rpc, callable $peerId, callable $download) use ($source, $destination): void {
            if (! in_array($source->chatId, $dialogs(), true)) {
                throw new \RuntimeException('Shared track is no longer available.');
            }
            $channel = DialogId::isSupergroupOrChannel($source->chatId);
            $result = $rpc($channel ? 'channels.getMessages' : 'messages.getMessages', $channel ? ['channel' => $source->chatId, 'id' => [$source->messageId]] : ['id' => [$source->messageId]]);
            foreach ($result['messages'] ?? [] as $message) {
                $track = $this->reader->track($message, $source->chatId, $peerId);
                if ($track !== null && $track['telegram_message_id'] === $source->messageId && $track['size'] === $source->size && $track['mime_type'] === $source->mime_type) {
                    $download($message['media'], $destination);

                    return;
                }
            }
            throw new \RuntimeException('Shared track is no longer available.');
        };
        if ($account->is_system) {
            $read($this->roxi->getDialogIds(...), $this->roxi->methodCallAsyncRead(...), $this->roxi->client()->getId(...), $this->roxi->downloadToFile(...));

            return;
        }
        $this->personal->musicOperation($account, static function (API $api) use ($read): void {
            $read($api->getDialogIds(...), static function (string $method, array $args) use ($api): array {
                [$namespace,$name] = explode('.', $method);

                return $api->{$namespace}->{$name}(...$args);
            }, $api->getId(...), $api->downloadToFile(...));
        });
    }
}
