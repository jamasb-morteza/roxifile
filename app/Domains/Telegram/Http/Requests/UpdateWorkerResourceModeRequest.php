<?php

namespace App\Domains\Telegram\Http\Requests;

use App\Domains\Telegram\Data\UpdateWorkerResourceModeData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateWorkerResourceModeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('administer-telegram-connections') ?? false;
    }

    public function rules(): array
    {
        return ['mode' => ['required', 'string', Rule::in(['manual', 'adaptive'])]];
    }

    public function toDto(): UpdateWorkerResourceModeData
    {
        return new UpdateWorkerResourceModeData($this->validated('mode'));
    }
}
