<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\StoragePlacementData;
use App\Domains\Files\Enums\FileType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoragePlacementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && preg_match('/^[a-f0-9]{64}$/D', (string) $this->header('X-Roxifile-Offline-Scope')) === 1;
    }

    public function rules(): array
    {
        return [
            'revision' => ['required', 'integer', 'min:0', 'max:2147483646'],
            'rules' => ['present', 'array', 'list', 'max:20'],
            'rules.*' => ['required', 'array:name,encryption_mode,file_type,directory_id,min_bytes,max_bytes,destinations'],
            'rules.*.name' => ['required', 'string', 'max:80'],
            'rules.*.encryption_mode' => ['required', Rule::in(['none', 'contents', 'contents_and_metadata'])],
            'rules.*.file_type' => ['present', 'nullable', Rule::enum(FileType::class)],
            'rules.*.directory_id' => ['present', 'nullable', 'integer', 'min:1'],
            'rules.*.min_bytes' => ['present', 'nullable', 'integer', 'min:0', 'max:9007199254740991'],
            'rules.*.max_bytes' => ['present', 'nullable', 'integer', 'min:0', 'max:9007199254740991'],
            'rules.*.destinations' => ['required', 'array', 'list', 'min:1', 'max:5'],
            'rules.*.destinations.*' => ['required', 'integer', 'min:1'],
        ];
    }

    public function toDto(): StoragePlacementData
    {
        return new StoragePlacementData($this->integer('revision'), $this->validated('rules'));
    }
}
