<?php

namespace Tests\Unit\Telegram;

use App\Domains\Telegram\Runtime\PersonalTelegramMessageLookup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PersonalTelegramMessageLookupTest extends TestCase
{
    public static function messages(): array
    {
        $document = ['_' => 'message', 'id' => 42, 'peer_id' => 100, 'media' => ['_' => 'messageMediaDocument', 'document' => ['_' => 'document']]];

        return [
            'saved document' => [$document, true],
            'raw peer user' => [array_replace($document, ['peer_id' => ['_' => 'peerUser', 'user_id' => 100]]), true],
            'deleted history marker' => [[
                '_' => 'messageService', 'id' => 42, 'peer_id' => 100, 'action' => ['_' => 'messageActionHistoryClear'],
            ], false],
            'empty message' => [['_' => 'messageEmpty', 'id' => 42], false],
            'different chat' => [array_replace($document, ['peer_id' => 200]), false],
            'channel peer' => [array_replace($document, ['peer_id' => ['_' => 'peerChannel', 'channel_id' => 100]]), false],
            'different message' => [array_replace($document, ['id' => 43]), false],
            'ordinary text' => [array_replace($document, ['media' => ['_' => 'messageMediaEmpty']]), false],
            'empty document' => [array_replace($document, ['media' => ['_' => 'messageMediaDocument', 'document' => ['_' => 'documentEmpty']]]), false],
        ];
    }

    #[DataProvider('messages')]
    public function test_only_an_existing_saved_messages_document_is_a_stored_file(array $message, bool $exists): void
    {
        $found = PersonalTelegramMessageLookup::find(['messages' => [$message]], 42, 100);

        $this->assertSame($exists ? $message : null, $found);
    }

    public function test_retirement_absence_requires_exact_explicit_empty_message(): void
    {
        $this->assertFalse(PersonalTelegramMessageLookup::retirementPresence(['messages' => [['_' => 'messageEmpty', 'id' => 42]]], 42, 7));
        $this->assertNull(PersonalTelegramMessageLookup::retirementPresence(['messages' => []], 42, 7));
        $this->assertNull(PersonalTelegramMessageLookup::retirementPresence(['messages' => [['_' => 'messageEmpty', 'id' => 43]]], 42, 7));
        $this->assertNull(PersonalTelegramMessageLookup::retirementPresence(['messages' => [['_' => 'message', 'id' => 42, 'peer_id' => 8]]], 42, 7));
    }
}
