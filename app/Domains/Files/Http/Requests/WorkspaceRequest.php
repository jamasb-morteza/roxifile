<?php

namespace App\Domains\Files\Http\Requests;

use App\Domains\Files\Actions\ManageWorkspaceFolderAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WorkspaceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'workspaces.store', 'workspaces.update' => [
                'name' => ['required', 'string', 'max:100'],
                'description' => ['nullable', 'string', 'max:500'],
                'connection_id' => ['required', 'integer', 'min:1'],
                'directory_id' => [$this->isMethod('POST') ? 'nullable' : 'prohibited', 'integer', 'min:1'],
            ],
            'workspaces.invitations.respond' => ['decision' => ['required', Rule::in(['accept', 'decline'])]],
            'workspaces.members.store' => ['email' => ['required', 'email', 'max:255'], 'role' => ['required', Rule::in(['viewer', 'downloader', 'uploader', 'editor', 'manager'])]],
            'workspaces.folders.store' => ['directory_id' => ['nullable', 'integer', 'min:1'], 'name' => ['required', 'string', 'max:128']],
            'workspaces.folders.access.update' => ['maximum_role' => ['present', 'nullable', Rule::in(ManageWorkspaceFolderAccess::MAXIMUM_ROLES)]],
            'workspaces.folders.destinations' => ['directory_id' => ['nullable', 'integer', 'min:1'], 'page' => ['sometimes', 'integer', 'min:1']],
            'workspaces.folders.update' => [
                'name' => ['required_without:directory_id', 'prohibits:directory_id', 'string', 'max:128'],
                'directory_id' => ['required_without:name', 'prohibits:name', 'integer', 'min:1'],
            ],
            'workspaces.files.upload' => ['directory_id' => ['nullable', 'integer', 'min:1'], 'file' => ['required', 'file', 'max:'.(int) config('telegram.storage.max_upload_kib', 204800)]],
            'workspaces.files.update' => ['name' => ['sometimes', 'required', 'string', 'max:255'], 'description' => ['sometimes', 'nullable', 'string', 'max:2000'], 'directory_id' => ['sometimes', 'nullable', 'integer', 'min:1']],
            'workspaces.comments.store' => ['body' => ['required', 'string', 'max:2000']],
            'workspaces.files.comments.index' => ['before' => ['nullable', 'integer', 'min:1']],
            'workspaces.files.comments.store' => ['body' => ['required', 'string', 'max:2000'], 'parent_id' => ['nullable', 'integer', 'min:1']],
            'workspaces.read' => ['through' => ['required', 'integer', 'min:0']],
            'workspaces.show' => ['directory_id' => ['nullable', 'integer', 'min:1']],
            default => ['preview' => ['sometimes', 'boolean']],
        };
    }
}
