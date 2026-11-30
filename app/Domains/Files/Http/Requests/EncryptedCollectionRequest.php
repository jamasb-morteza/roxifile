<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\EncryptedGrantData;
use Illuminate\Foundation\Http\FormRequest;

class EncryptedCollectionRequest extends FormRequest
{
    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'encrypted-collections.store' => ['kind' => ['required', 'in:folder,workspace,playlist'], 'label' => ['required', 'string', 'max:100'], 'root_id' => ['nullable', 'integer', 'min:1']],
            'encrypted-collections.invite' => ['user_id' => ['required', 'integer', 'min:1'], 'role' => ['required', 'in:reader,contributor']],
            'encrypted-collections.add' => ['file_id' => ['required', 'integer', 'min:1'], 'source_playlist_id' => ['nullable', 'integer', 'min:1']],
            default => [],
        };
    }

    public function toDto(): EncryptedGrantData
    {
        return new EncryptedGrantData($this->validated());
    }
}
