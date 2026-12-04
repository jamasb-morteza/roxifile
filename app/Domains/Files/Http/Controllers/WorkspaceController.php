<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\AccessWorkspace;
use App\Domains\Files\Actions\ManageWorkspaceFolderAccess;
use App\Domains\Files\Actions\ManageWorkspaces;
use App\Domains\Files\Http\Requests\WorkspaceRequest;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class WorkspaceController
{
    public function __construct(private readonly ManageWorkspaces $workspaces, private readonly AccessWorkspace $access, private readonly ManageWorkspaceFolderAccess $folderAccess) {}

    public function index(Request $request): Response
    {
        return Inertia::render('workspaces/Index', $this->workspaces->index($request->user()))->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    public function show(WorkspaceRequest $request, int $workspace): Response
    {
        return Inertia::render('workspaces/Show', [...$this->access->browse($request->user(), $workspace, $request->integer('directory_id') ?: null), 'csrf' => $request->session()->token()])->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    public function store(WorkspaceRequest $request): Response
    {
        return response()->json(['id' => $this->validatedOperation(fn () => $this->workspaces->create($request->user(), $request->validated()))], 201);
    }

    public function update(WorkspaceRequest $request, int $workspace): Response
    {
        $this->workspaces->update($request->user(), $workspace, $request->validated());

        return response()->noContent();
    }

    public function archive(Request $request, int $workspace): Response
    {
        $this->workspaces->archive($request->user(), $workspace);

        return response()->noContent();
    }

    public function member(WorkspaceRequest $request, int $workspace): Response
    {
        $invitation = $this->workspaces->setMember($request->user(), $workspace, $request->validated());

        return $invitation === null ? response()->noContent() : response()->json(['id' => $invitation, 'state' => 'pending'], 202, ['Cache-Control' => 'private, no-store']);
    }

    public function respondToInvitation(WorkspaceRequest $request, int $invitation): Response
    {
        $this->workspaces->respondToInvitation($request->user(), $invitation, $request->validated('decision'));

        return response()->noContent();
    }

    public function revokeInvitation(Request $request, int $workspace, int $invitation): Response
    {
        $this->workspaces->revokeInvitation($request->user(), $workspace, $invitation);

        return response()->noContent();
    }

    public function removeMember(Request $request, int $workspace, int $member): Response
    {
        $this->workspaces->removeMember($request->user(), $workspace, $member);

        return response()->noContent();
    }

    public function comment(WorkspaceRequest $request, int $workspace): Response
    {
        $this->workspaces->comment($request->user(), $workspace, $request->validated('body'));

        return response()->noContent();
    }

    public function read(WorkspaceRequest $request, int $workspace): Response
    {
        $this->workspaces->markRead($request->user(), $workspace, $request->integer('through'));

        return response()->noContent();
    }

    public function folder(WorkspaceRequest $request, int $workspace): Response
    {
        $this->validatedOperation(fn () => $this->access->folder($request->user(), $workspace, $request->integer('directory_id') ?: null, $request->validated('name')));

        return response()->noContent();
    }

    public function folderAccess(Request $request, int $workspace, int $folder): Response
    {
        return response()->json(['rules' => $this->folderAccess->list($request->user(), $workspace, $folder)], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function setFolderAccess(WorkspaceRequest $request, int $workspace, int $folder, int $member): Response
    {
        $this->folderAccess->set($request->user(), $workspace, $folder, $member, $request->validated('maximum_role'));

        return response()->noContent();
    }

    public function folderDestinations(WorkspaceRequest $request, int $workspace, int $folder): Response
    {
        return response()->json($this->access->folderDestinations($request->user(), $workspace, $folder, $request->integer('directory_id') ?: null), 200, ['Cache-Control' => 'private, no-store']);
    }

    public function editFolder(WorkspaceRequest $request, int $workspace, int $folder): Response
    {
        $this->validatedOperation(fn () => $this->access->editFolder($request->user(), $workspace, $folder, $request->validated()));

        return response()->noContent();
    }

    public function trashFolder(Request $request, int $workspace, int $folder): Response
    {
        $this->validatedOperation(fn () => $this->access->trashFolder($request->user(), $workspace, $folder));

        return response()->noContent();
    }

    public function upload(WorkspaceRequest $request, int $workspace): Response
    {
        $operation = $this->validatedOperation(fn () => $this->access->upload($request->user(), $workspace, $request->integer('directory_id') ?: null, $request->file('file')));

        return response()->json(['status' => $operation->status->value], 202);
    }

    public function edit(WorkspaceRequest $request, int $workspace, int $file): Response
    {
        $this->validatedOperation(fn () => $this->access->edit($request->user(), $workspace, $file, $request->validated()));

        return response()->noContent();
    }

    public function trash(Request $request, int $workspace, int $file): Response
    {
        $this->validatedOperation(fn () => $this->access->trash($request->user(), $workspace, $file));

        return response()->noContent();
    }

    public function fileComments(WorkspaceRequest $request, int $workspace, int $file): Response
    {
        return response()->json($this->access->fileComments($request->user(), $workspace, $file, $request->integer('before') ?: null), 200, ['Cache-Control' => 'private, no-store']);
    }

    public function postFileComment(WorkspaceRequest $request, int $workspace, int $file): Response
    {
        return response()->json(['id' => $this->access->postFileComment($request->user(), $workspace, $file,
            $request->validated('body'), $request->integer('parent_id') ?: null)], 201, ['Cache-Control' => 'private, no-store']);
    }

    public function prepare(WorkspaceRequest $request, int $workspace, int $file): Response
    {
        return response()->json($this->validatedOperation(fn () => $this->access->transfer($request->user(), $workspace, $file, $request->boolean('preview'), 'prepare')), 202);
    }

    public function status(WorkspaceRequest $request, int $workspace, int $file): Response
    {
        return response()->json($this->access->transfer($request->user(), $workspace, $file, $request->boolean('preview'), 'status'), 200, ['Cache-Control' => 'private, no-store']);
    }

    public function download(WorkspaceRequest $request, int $workspace, int $file): Response
    {
        return $this->access->transfer($request->user(), $workspace, $file, $request->boolean('preview'), 'download');
    }

    private function validatedOperation(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['workspace' => $exception->getMessage()]);
        }
    }
}
