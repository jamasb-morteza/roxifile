<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\StorageCopyData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorageCopyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && preg_match('/^[a-f0-9]{64}$/D', (string) $this->header('X-Roxifile-Offline-Scope')) === 1;
    }

    public function rules(): array
    {
        return [
            'connection_id' => ['required', 'integer', 'min:1'],
            'directory_id' => ['present', 'nullable', 'integer', 'min:1'],
            'request_id' => ['required', 'uuid'],
            'accept_observed' => ['sometimes', 'boolean'],
            'source_directory_id' => ['nullable', 'integer', 'min:1'],
            'tree_fingerprint' => ['required_with:source_directory_id', Rule::prohibitedIf(fn () => ! $this->filled('source_directory_id')), 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'tree_name' => ['required_with:source_directory_id', Rule::prohibitedIf(fn () => ! $this->filled('source_directory_id')), 'string', 'max:128', 'not_regex:/[\x00-\x1f\x7f\/\\\\]/u'],
            'entries' => ['required_without:source_directory_id', Rule::prohibitedIf(fn () => $this->filled('source_directory_id')), 'array', 'list', 'min:1', 'max:20'],
            'entries.*' => ['required', 'array:source_id,name'],
            'entries.*.source_id' => ['required', 'integer', 'min:1', 'distinct'],
            'entries.*.name' => ['required', 'string', 'max:255', 'not_regex:/[\x00-\x1f\x7f\/\\\\]/u'],
        ];
    }

    public function toDto(): StorageCopyData
    {
        return new StorageCopyData($this->integer('connection_id'), $this->integer('directory_id') ?: null, strtolower($this->validated('request_id')), array_map(fn ($entry) => ['source_id' => (int) $entry['source_id'], 'name' => trim($entry['name'])], $this->validated('entries', [])), $this->boolean('accept_observed'), $this->integer('source_directory_id') ?: null, $this->validated('tree_fingerprint'), $this->validated('tree_name'));
    }
}
