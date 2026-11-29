import assert from 'node:assert/strict';
import test from 'node:test';
import { chatPlaybackId, chatStreamUrl } from '../../resources/js/lib/chatMusic.ts';
import { playbackQueue, nextTrack } from '../../resources/js/lib/mediaQueue.ts';

test('Telegram tracks use distinct playback IDs and the independent stream route', () => {
    assert.notEqual(chatPlaybackId(42), 42);
    assert.equal(chatStreamUrl(chatPlaybackId(42)), '/media/chat-tracks/42/stream');
    const ids = [42, chatPlaybackId(42), chatPlaybackId(43)];
    assert.deepEqual(playbackQueue(ids, -42, false), ids);
    assert.equal(nextTrack(ids, -42, 'off'), -43);
});
