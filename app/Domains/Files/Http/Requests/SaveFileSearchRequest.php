<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Actions\SearchFiles;
use App\Domains\Files\Data\SavedFileSearchData;
use App\Domains\Files\Enums\FileType;
use App\Domains\Files\Rules\SavedFileConditions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveFileSearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'kind' => ['required', Rule::in(['smart_folder', 'saved_search'])],
            'filters' => ['present', 'array:q,file_type,mime_type,tag_ids,tag_mode,telegram_connection_id,created_after,created_before,min_size,max_size,directory_id,scope,sort,direction,description,condition_mode,conditions'],
            'filters.condition_mode' => ['nullable', Rule::in(['all', 'any'])],
            'filters.conditions' => ['nullable', 'array', 'list', 'max:20'],
            'filters.conditions.*' => ['required', 'array', new SavedFileConditions],
            'filters.q' => ['nullable', 'string', 'max:255'],
            'filters.description' => ['nullable', 'string', 'max:255'],
            'filters.file_type' => ['nullable', Rule::enum(FileType::class)],
            'filters.mime_type' => ['nullable', 'string', 'max:255'],
            'filters.tag_ids' => ['nullable', 'array', 'list', 'max:20'],
            'filters.tag_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'filters.tag_mode' => ['nullable', Rule::in(['any', 'all', 'none'])],
            'filters.telegram_connection_id' => ['nullable', 'integer', 'min:1'],
            'filters.directory_id' => ['nullable', 'integer', 'min:1'],
            'filters.scope' => ['nullable', Rule::in(['folder', 'all'])],
            'filters.created_after' => ['nullable', 'date_format:Y-m-d'],
            'filters.created_before' => ['nullable', 'date_format:Y-m-d', ...($this->filled('filters.created_after') ? ['after_or_equal:filters.created_after'] : [])],
            'filters.min_size' => ['nullable', 'integer', 'min:0', 'max:9007199254740991'],
            'filters.max_size' => ['nullable', 'integer', 'min:0', 'max:9007199254740991', ...($this->filled('filters.min_size') ? ['gte:filters.min_size'] : [])],
            'filters.sort' => ['nullable', Rule::in(SearchFiles::SORTS)],
            'filters.direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ];
    }

    public function toDto(): SavedFileSearchData
    {
        return new SavedFileSearchData($this->validated('name'), $this->validated('kind'), $this->validated('filters'));
    }
}
