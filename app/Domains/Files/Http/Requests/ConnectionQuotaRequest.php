<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Data\ConnectionQuotaData;
use Illuminate\Foundation\Http\FormRequest;

class ConnectionQuotaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ($this->user()?->can('manage', $this->route('telegramConnection')) ?? false)
            && preg_match('/^[a-f0-9]{64}$/D', (string) $this->header('X-Roxifile-Offline-Scope')) === 1;
    }

    public function rules(): array
    {
        return [
            'limit_bytes' => ['present', 'nullable', 'integer', 'min:1', 'max:9007199254740991'],
            'warning_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'revision' => ['required', 'integer', 'min:0', 'max:2147483646'],
        ];
    }

    public function toDto(): ConnectionQuotaData
    {
        return new ConnectionQuotaData(
            $this->validated('limit_bytes') === null ? null : $this->integer('limit_bytes'),
            $this->integer('warning_percent'),
            $this->integer('revision'),
        );
    }
}
