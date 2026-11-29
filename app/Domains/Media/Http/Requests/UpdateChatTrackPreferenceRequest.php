<?php

namespace App\Domains\Media\Http\Requests;

use App\Domains\Media\Data\UpdateMediaLibraryData;
use Illuminate\Foundation\Http\FormRequest;

class UpdateChatTrackPreferenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'favorite' => ['required_without:rating', 'sometimes', 'boolean'],
            'rating' => ['sometimes', 'nullable', 'integer', 'between:1,10'],
        ];
    }

    public function toDto(): UpdateMediaLibraryData
    {
        return new UpdateMediaLibraryData($this->user()->id, $this->validated());
    }
}
