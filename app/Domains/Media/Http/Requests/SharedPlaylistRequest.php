<?php

namespace App\Domains\Media\Http\Requests;

use App\Domains\Media\Data\SharedPlaylistData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SharedPlaylistRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->email_verified_at !== null && $this->user()->deletion_requested_at === null;
    }

    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'shared-playlists.store', 'shared-playlists.update' => [
                'source_playlist_id' => [$this->isMethod('POST') ? 'required' : 'prohibited', 'integer', 'min:1'],
                'name' => ['required', 'string', 'max:100'],
                'description' => ['nullable', 'string', 'max:500'],
                'visibility' => ['required', Rule::in(['private', 'unlisted', 'public'])],
                'allow_guests' => ['sometimes', 'boolean'],
                'expires_at' => ['nullable', 'date', 'after:now'],
                'may_share' => ['accepted'],
            ],
            'shared-playlists.members.store' => ['email' => ['required', 'email', 'max:255'], 'role' => ['required', Rule::in(['listener', 'collaborator'])]],
            'shared-playlists.entries.store' => [
                'source_playlist_id' => ['required', 'integer', 'min:1'],
                'file_ids' => ['present', 'array', 'list', 'max:1000'], 'file_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
                'chat_track_ids' => ['present', 'array', 'list', 'max:1000'], 'chat_track_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
                'may_share' => ['accepted'],
                'may_share_with_guests' => ['sometimes', 'accepted'],
            ],
            'shared-playlist-extras.copy-permission' => ['allow_copy' => ['required', 'boolean']],
            'shared-playlists.entries.order' => ['entry_ids' => ['present', 'array', 'list', 'max:1000'], 'entry_ids.*' => ['required', 'integer', 'min:1', 'distinct'], 'revision' => ['required', 'integer', 'min:0']],
            'shared-playlists.reaction' => ['following' => ['sometimes', 'boolean'], 'liked' => ['sometimes', 'boolean']],
            'shared-playlists.candidates' => ['source_playlist_id' => ['required', 'integer', 'min:1']],
            default => [],
        };
    }

    public function toDto(): SharedPlaylistData
    {
        return new SharedPlaylistData($this->validated());
    }
}
