<?php

namespace App\Domains\Media\Http\Requests;

use App\Domains\Media\Data\UpdateMediaLibraryData;
use Illuminate\Foundation\Http\FormRequest;

class RecordChatPlaybackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'event_id' => ['required', 'uuid'],
            'listened_ms' => ['sometimes', 'integer', 'between:0,86400000'],
        ];
    }

    public function toDto(): UpdateMediaLibraryData
    {
        return new UpdateMediaLibraryData($this->user()->id, $this->validated());
    }
}
