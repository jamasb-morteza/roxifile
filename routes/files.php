<?php

use App\Domains\Files\Http\Controllers\AttachTagsController;
use App\Domains\Files\Http\Controllers\BulkAttachTagsController;
use App\Domains\Files\Http\Controllers\BulkChangeFileTagsController;
use App\Domains\Files\Http\Controllers\BulkDeleteFilesController;
use App\Domains\Files\Http\Controllers\BulkMoveFilesController;
use App\Domains\Files\Http\Controllers\BulkRenameFilesController;
use App\Domains\Files\Http\Controllers\CancelFileOperationController;
use App\Domains\Files\Http\Controllers\ConnectionQuotaController;
use App\Domains\Files\Http\Controllers\CopyFileController;
use App\Domains\Files\Http\Controllers\CreateDirectoryController;
use App\Domains\Files\Http\Controllers\CreateTagController;
use App\Domains\Files\Http\Controllers\DeleteDirectoryController;
use App\Domains\Files\Http\Controllers\DeleteFileController;
use App\Domains\Files\Http\Controllers\DeleteTagController;
use App\Domains\Files\Http\Controllers\DetachTagController;
use App\Domains\Files\Http\Controllers\DownloadFileController;
use App\Domains\Files\Http\Controllers\DuplicateFilesController;
use App\Domains\Files\Http\Controllers\EncryptedCollectionController;
use App\Domains\Files\Http\Controllers\EncryptedCopyPlanController;
use App\Domains\Files\Http\Controllers\EncryptedGrantController;
use App\Domains\Files\Http\Controllers\FileRequestController;
use App\Domains\Files\Http\Controllers\FileShareController;
use App\Domains\Files\Http\Controllers\FileVersionController;
use App\Domains\Files\Http\Controllers\ImportDirectoriesController;
use App\Domains\Files\Http\Controllers\ListDirectoriesController;
use App\Domains\Files\Http\Controllers\ListFileOperationsController;
use App\Domains\Files\Http\Controllers\ListFilesController;
use App\Domains\Files\Http\Controllers\ListTagsController;
use App\Domains\Files\Http\Controllers\MoveDirectoryController;
use App\Domains\Files\Http\Controllers\MoveFileController;
use App\Domains\Files\Http\Controllers\OfflinePinMembersController;
use App\Domains\Files\Http\Controllers\OfflineRecoveryAnchorController;
use App\Domains\Files\Http\Controllers\PdfPreviewController;
use App\Domains\Files\Http\Controllers\PersonalOrganizationController;
use App\Domains\Files\Http\Controllers\PrepareDownloadController;
use App\Domains\Files\Http\Controllers\PublicFileRequestController;
use App\Domains\Files\Http\Controllers\PublicFileShareController;
use App\Domains\Files\Http\Controllers\PurgeDirectoryController;
use App\Domains\Files\Http\Controllers\PurgeFileController;
use App\Domains\Files\Http\Controllers\RenameDirectoryController;
use App\Domains\Files\Http\Controllers\RenameFileController;
use App\Domains\Files\Http\Controllers\RestoreDirectoryController;
use App\Domains\Files\Http\Controllers\RestoreFileController;
use App\Domains\Files\Http\Controllers\RetryFileOperationController;
use App\Domains\Files\Http\Controllers\SavedFileSearchController;
use App\Domains\Files\Http\Controllers\SetDirectoryTagsController;
use App\Domains\Files\Http\Controllers\StorageCopyController;
use App\Domains\Files\Http\Controllers\StorageDashboardController;
use App\Domains\Files\Http\Controllers\StoragePlacementController;
use App\Domains\Files\Http\Controllers\StreamDownloadFileController;
use App\Domains\Files\Http\Controllers\TextVersionController;
use App\Domains\Files\Http\Controllers\TusUploadController;
use App\Domains\Files\Http\Controllers\UpdateFileDescriptionController;
use App\Domains\Files\Http\Controllers\UpdateProtectedMetadataController;
use App\Domains\Files\Http\Controllers\UpdateTagController;
use App\Domains\Files\Http\Controllers\UploadFileController;
use App\Domains\Files\Http\Controllers\UploadProtectedGrantCopyController;
use App\Domains\Files\Http\Controllers\WorkspaceController;
use App\Domains\Files\Http\Controllers\WorkspaceNotificationController;
use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Media\Http\Controllers\ChatMusicDiscoveryController;
use App\Domains\Media\Http\Controllers\ChatMusicPlaylistController;
use App\Domains\Media\Http\Controllers\MediaLibraryController;
use App\Domains\Media\Http\Controllers\SetMediaTagsController;
use App\Domains\Media\Http\Controllers\SharedPlaylistController;
use App\Domains\Telegram\Http\Controllers\ConfigureConnectionEncryptionController;
use App\Domains\Telegram\Http\Controllers\ConfirmRoxiProvisioningController;
use App\Domains\Telegram\Http\Controllers\CreateBotConnectionController;
use App\Domains\Telegram\Http\Controllers\CreatePersonalTelegramConnectionController;
use App\Domains\Telegram\Http\Controllers\DeleteTelegramConnectionController;
use App\Domains\Telegram\Http\Controllers\ReconnectPersonalTelegramConnectionController;
use App\Domains\Telegram\Http\Controllers\RegenerateProvisioningCodeController;
use App\Domains\Telegram\Http\Controllers\SetupRoxiStorageChatController;
use App\Domains\Telegram\Http\Controllers\StartInviteConnectionController;
use App\Domains\Telegram\Http\Controllers\StartRoxiProvisioningController;
use App\Domains\Telegram\Http\Controllers\StartTelegramWorkerController;
use App\Domains\Telegram\Http\Controllers\SubmitPersonalTelegramLoginCodeController;
use App\Domains\Telegram\Http\Controllers\SubmitPersonalTelegramLoginPasswordController;
use App\Domains\Telegram\Http\Controllers\TelegramConnectionsPageController;
use App\Domains\Telegram\Http\Controllers\TelegramWorkerStatusController;
use App\Domains\Telegram\Http\Controllers\UpdateBotCredentialsController;
use App\Domains\Telegram\Http\Controllers\UpdateTelegramConnectionController;
use App\Domains\Telegram\Http\Controllers\VerifyTelegramConnectionController;
use App\Http\Middleware\ProtectSharingResponse;
use App\Http\Middleware\RequireEncryptedGrantCandidate;
use App\Http\Middleware\RequireVerifiedSharingAccount;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('s/{token}')->where(['token' => '[a-f0-9]{64}'])->name('public-shares.')->middleware(ProtectSharingResponse::class)->group(function (): void {
    Route::get('/', [PublicFileShareController::class, 'show'])->middleware('throttle:60,1,share-show')->name('show');
    Route::get('quota', [PublicFileShareController::class, 'quota'])->middleware('throttle:30,1,share-quota')->name('quota');
    Route::post('unlock', [PublicFileShareController::class, 'unlock'])->middleware('throttle:8,1,share-unlock')->name('unlock');
    Route::post('files/{file}/prepare', [PublicFileShareController::class, 'prepare'])->whereNumber('file')->middleware('throttle:10,1,share-prepare')->name('prepare');
    Route::get('files/{file}/status', [PublicFileShareController::class, 'status'])->whereNumber('file')->middleware('throttle:60,1,share-status')->name('status');
    Route::post('files/{file}/download', [PublicFileShareController::class, 'download'])->whereNumber('file')->middleware('throttle:20,1,share-download')->name('download');
});

Route::prefix('r/{token}')->where(['token' => '[a-f0-9]{64}'])->name('public-file-requests.')->middleware(ProtectSharingResponse::class)->group(function (): void {
    Route::get('/', [PublicFileRequestController::class, 'show'])->middleware('throttle:60,1,file-request-show')->name('show');
    Route::post('unlock', [PublicFileRequestController::class, 'unlock'])->middleware('throttle:8,1,file-request-unlock')->name('unlock');
    Route::post('submit', [PublicFileRequestController::class, 'submit'])->middleware('throttle:10,1,file-request-submit')->name('submit');
    Route::get('receipts/{receipt}', [PublicFileRequestController::class, 'status'])->where('receipt', '[a-f0-9]{64}')->middleware('throttle:60,1,file-request-status')->name('status');
});

Route::middleware(['auth'])->group(function (): void {
    // ── File manager page ────────────────────────────────────────────
    Route::post('media/chat-playlists', [ChatMusicPlaylistController::class, 'store'])->middleware('throttle:10,1')->name('media.chat-playlists.store');
    Route::post('media/chat-playlists/{playlist}/sync', [ChatMusicPlaylistController::class, 'sync'])->whereNumber('playlist')->middleware('throttle:30,1')->name('media.chat-playlists.sync');
    Route::get('media/chat-playlists/{playlist}/queue', [ChatMusicPlaylistController::class, 'queue'])->whereNumber('playlist')->name('media.chat-playlists.queue');
    Route::get('media/chat-playlists/{playlist}/tracks', [ChatMusicPlaylistController::class, 'tracks'])->whereNumber('playlist')->name('media.chat-playlists.tracks');
    Route::match(['POST', 'DELETE'], 'media/playlists/{playlist}/chat-tracks/{track}', [ChatMusicPlaylistController::class, 'membership'])->whereNumber(['playlist', 'track'])->name('media.playlists.chat-tracks');
    Route::patch('media/chat-tracks/{track}/preference', [ChatMusicPlaylistController::class, 'preference'])->whereNumber('track')->name('media.chat-tracks.preference');
    Route::post('media/chat-tracks/{track}/playback', [ChatMusicPlaylistController::class, 'playback'])->whereNumber('track')->name('media.chat-tracks.playback');
    Route::get('media/chat-tracks/{track}/stream', [ChatMusicPlaylistController::class, 'stream'])->whereNumber('track')->name('media.chat-tracks.stream');
    Route::get('media/chat-discovery/connections', [ChatMusicDiscoveryController::class, 'index'])->name('media.chat-discovery.connections');
    Route::get('media/chat-discovery/connections/{account}/chats', [ChatMusicDiscoveryController::class, 'chats'])->whereNumber('account')->middleware('throttle:10,1')->name('media.chat-discovery.chats');
    Route::put('media/tracks/{file}/tags', [SetMediaTagsController::class, 'file'])->whereNumber('file')->name('media.tracks.tags');
    Route::put('media/chat-tracks/{track}/tags', [SetMediaTagsController::class, 'track'])->whereNumber('track')->name('media.chat-tracks.tags');
    Route::put('media/playlists/{playlist}/tags', [SetMediaTagsController::class, 'playlist'])->whereNumber('playlist')->name('media.playlists.tags');
    Route::prefix('shared-playlists')->middleware([RequireVerifiedSharingAccount::class, ProtectSharingResponse::class])->name('shared-playlists.')->group(function (): void {
        Route::get('/', [SharedPlaylistController::class, 'index'])->name('index');
        Route::post('/', [SharedPlaylistController::class, 'store'])->middleware('throttle:10,1,playlist-create')->name('store');
        Route::get('candidates', [SharedPlaylistController::class, 'candidates'])->middleware('throttle:30,1,playlist-candidates')->name('candidates');
        Route::prefix('{token}')->where(['token' => '[a-f0-9]{64}'])->group(function (): void {
            Route::get('/', [SharedPlaylistController::class, 'show'])->name('show');
            Route::put('/', [SharedPlaylistController::class, 'update'])->name('update');
            Route::delete('/', [SharedPlaylistController::class, 'revoke'])->name('revoke');
            Route::post('members', [SharedPlaylistController::class, 'member'])->middleware('throttle:20,1,playlist-member')->name('members.store');
            Route::delete('members/{member}', [SharedPlaylistController::class, 'removeMember'])->whereNumber('member')->name('members.destroy');
            Route::post('entries', [SharedPlaylistController::class, 'add'])->middleware('throttle:20,1,playlist-add')->name('entries.store');
            Route::delete('entries/unavailable', [SharedPlaylistController::class, 'prune'])->name('entries.prune');
            Route::put('entries/order', [SharedPlaylistController::class, 'order'])->name('entries.order');
            Route::delete('entries/{entry}', [SharedPlaylistController::class, 'remove'])->whereNumber('entry')->name('entries.destroy');
            Route::post('reaction', [SharedPlaylistController::class, 'reaction'])->name('reaction');
            Route::post('clone', [SharedPlaylistController::class, 'clone'])->middleware('throttle:10,1,playlist-clone')->name('clone');
            Route::post('entries/{entry}/prepare', [SharedPlaylistController::class, 'prepare'])->whereNumber('entry')->middleware('throttle:30,1,playlist-prepare')->name('entries.prepare');
            Route::get('entries/{entry}/status', [SharedPlaylistController::class, 'status'])->whereNumber('entry')->middleware('throttle:120,1,playlist-status')->name('entries.status');
            Route::get('entries/{entry}/stream', [SharedPlaylistController::class, 'stream'])->whereNumber('entry')->middleware('throttle:120,1,playlist-stream')->name('entries.stream');
        });
    });
    Route::get('offline/scope', fn (Request $request, OfflineScope $scope) => response()->json($scope->forUser($request->user()))->header('Cache-Control', 'private, no-store'))->middleware('throttle:120,1')->name('offline.scope');
    Route::match(['GET', 'PUT'], 'offline/recovery-anchor/{manifest}', OfflineRecoveryAnchorController::class)->whereUuid('manifest')->middleware('throttle:120,1')->name('offline.recovery-anchor');
    Route::get('offline/pin-members/{kind}/{id}', OfflinePinMembersController::class)->whereIn('kind', ['file', 'folder', 'playlist', 'favorites', 'chat'])->whereNumber('id')->middleware('throttle:120,1')->name('offline.pin-members');
    Route::get('media', [MediaLibraryController::class, 'index'])->name('media.index');
    Route::patch('media/library', [MediaLibraryController::class, 'directory'])->name('media.library');
    Route::post('media/playlists', [MediaLibraryController::class, 'store'])->name('media.playlists.store');
    Route::patch('media/playlists/{playlist}', [MediaLibraryController::class, 'update'])->whereNumber('playlist')->name('media.playlists.update');
    Route::delete('media/playlists/{playlist}', [MediaLibraryController::class, 'destroy'])->whereNumber('playlist')->name('media.playlists.destroy');
    Route::post('media/folders', [MediaLibraryController::class, 'storeFolder'])->name('media.folders.store');
    Route::patch('media/folders/{folder}', [MediaLibraryController::class, 'updateFolder'])->whereNumber('folder')->name('media.folders.update');
    Route::delete('media/folders/{folder}', [MediaLibraryController::class, 'destroyFolder'])->whereNumber('folder')->name('media.folders.destroy');
    Route::patch('media/tracks/{file}', [MediaLibraryController::class, 'track'])->name('media.tracks.update');

    Route::post('media/tracks/{file}/playback', [MediaLibraryController::class, 'playback'])->name('media.tracks.playback');

    Route::prefix('workspace-notifications')->middleware([RequireVerifiedSharingAccount::class, ProtectSharingResponse::class, 'throttle:60,1,workspace-notifications'])->name('workspace-notifications.')->group(function (): void {
        Route::get('/', [WorkspaceNotificationController::class, 'index'])->name('index');
        Route::post('read-all', [WorkspaceNotificationController::class, 'readAll'])->name('read-all');
        Route::post('{notification}/read', [WorkspaceNotificationController::class, 'read'])->whereUuid('notification')->name('read');
        Route::put('preferences', [WorkspaceNotificationController::class, 'preferences'])->name('preferences');
    });

    Route::prefix('workspaces')->middleware(RequireVerifiedSharingAccount::class)->name('workspaces.')->group(function (): void {
        Route::get('/', [WorkspaceController::class, 'index'])->name('index');
        Route::post('/', [WorkspaceController::class, 'store'])->middleware('throttle:10,1,workspace-create')->name('store');
        Route::post('invitations/{invitation}/respond', [WorkspaceController::class, 'respondToInvitation'])->whereNumber('invitation')->middleware(['throttle:30,1,workspace-invitation-response', ProtectSharingResponse::class])->name('invitations.respond');
        Route::prefix('{workspace}')->whereNumber('workspace')->group(function (): void {
            Route::get('/', [WorkspaceController::class, 'show'])->name('show');
            Route::put('/', [WorkspaceController::class, 'update'])->name('update');
            Route::delete('/', [WorkspaceController::class, 'archive'])->name('archive');
            Route::post('members', [WorkspaceController::class, 'member'])->middleware('throttle:20,1,workspace-member')->name('members.store');
            Route::delete('invitations/{invitation}', [WorkspaceController::class, 'revokeInvitation'])->whereNumber('invitation')->middleware(ProtectSharingResponse::class)->name('invitations.destroy');
            Route::delete('members/{member}', [WorkspaceController::class, 'removeMember'])->whereNumber('member')->name('members.destroy');
            Route::post('comments', [WorkspaceController::class, 'comment'])->middleware('throttle:30,1,workspace-comment')->name('comments.store');
            Route::post('read', [WorkspaceController::class, 'read'])->name('read');
            Route::post('folders', [WorkspaceController::class, 'folder'])->name('folders.store');
            Route::get('folders/{folder}/access', [WorkspaceController::class, 'folderAccess'])->whereNumber('folder')->middleware(['throttle:60,1,workspace-folder-access', ProtectSharingResponse::class])->name('folders.access.index');
            Route::put('folders/{folder}/access/{member}', [WorkspaceController::class, 'setFolderAccess'])->whereNumber(['folder', 'member'])->middleware(['throttle:30,1,workspace-folder-access-write', ProtectSharingResponse::class])->name('folders.access.update');
            Route::get('folders/{folder}/destinations', [WorkspaceController::class, 'folderDestinations'])->whereNumber('folder')->middleware(['throttle:60,1,workspace-folder-destinations', ProtectSharingResponse::class])->name('folders.destinations');
            Route::patch('folders/{folder}', [WorkspaceController::class, 'editFolder'])->whereNumber('folder')->middleware(['throttle:30,1,workspace-folder-mutation', ProtectSharingResponse::class])->name('folders.update');
            Route::delete('folders/{folder}', [WorkspaceController::class, 'trashFolder'])->whereNumber('folder')->middleware(['throttle:30,1,workspace-folder-mutation', ProtectSharingResponse::class])->name('folders.destroy');
            Route::post('files', [WorkspaceController::class, 'upload'])->middleware('throttle:20,1,workspace-upload')->name('files.upload');
            Route::patch('files/{file}', [WorkspaceController::class, 'edit'])->whereNumber('file')->name('files.update');
            Route::delete('files/{file}', [WorkspaceController::class, 'trash'])->whereNumber('file')->name('files.destroy');
            Route::get('files/{file}/comments', [WorkspaceController::class, 'fileComments'])->whereNumber('file')->middleware(['throttle:60,1,workspace-file-comments', ProtectSharingResponse::class])->name('files.comments.index');
            Route::post('files/{file}/comments', [WorkspaceController::class, 'postFileComment'])->whereNumber('file')->middleware(['throttle:30,1,workspace-file-comment', ProtectSharingResponse::class])->name('files.comments.store');
            Route::post('files/{file}/prepare', [WorkspaceController::class, 'prepare'])->whereNumber('file')->middleware('throttle:20,1,workspace-prepare')->name('files.prepare');
            Route::get('files/{file}/status', [WorkspaceController::class, 'status'])->whereNumber('file')->middleware('throttle:120,1,workspace-status')->name('files.status');
            Route::post('files/{file}/download', [WorkspaceController::class, 'download'])->whereNumber('file')->middleware('throttle:30,1,workspace-download')->name('files.download');
        });
    });
    Route::middleware([RequireVerifiedSharingAccount::class, ProtectSharingResponse::class])->group(function (): void {
        Route::get('file-requests', [FileRequestController::class, 'index'])->name('file-requests.index');
        Route::post('file-requests', [FileRequestController::class, 'store'])->middleware('throttle:10,1,file-request-create')->name('file-requests.store');
        Route::put('file-requests/{fileRequest}', [FileRequestController::class, 'update'])->whereNumber('fileRequest')->name('file-requests.update');
        Route::delete('file-requests/{fileRequest}', [FileRequestController::class, 'revoke'])->whereNumber('fileRequest')->name('file-requests.revoke');
        Route::get('file-requests/{fileRequest}/submissions', [FileRequestController::class, 'submissions'])->whereNumber('fileRequest')->name('file-requests.submissions');
    });
    // Isolated review candidate: middleware denies all non-test environments.
    Route::prefix('encrypted-collections')->name('encrypted-collections.')
        ->middleware([RequireEncryptedGrantCandidate::class, RequireVerifiedSharingAccount::class, RequirePassword::using('password.confirm', 300), 'throttle:60,1,encrypted-collections'])
        ->group(function (): void {
            Route::get('manage', [EncryptedCollectionController::class, 'page'])->name('manage');
            Route::get('/', [EncryptedCollectionController::class, 'index'])->name('index');
            Route::post('/', [EncryptedCollectionController::class, 'store'])->name('store');
            Route::get('{collection}', [EncryptedCollectionController::class, 'show'])->whereUuid('collection')->name('show');
            Route::post('{collection}/members', [EncryptedCollectionController::class, 'invite'])->whereUuid('collection')->name('invite');
            Route::post('{collection}/entries', [EncryptedCollectionController::class, 'add'])->whereUuid('collection')->name('add');
            Route::delete('{collection}/{kind}/{target}', [EncryptedCollectionController::class, 'retire'])->whereUuid(['collection', 'target'])->whereIn('kind', ['member', 'entry'])->name('retire-item');
            Route::delete('{collection}', [EncryptedCollectionController::class, 'retire'])->whereUuid('collection')->name('retire');
        });

    Route::prefix('encrypted-grants')->name('encrypted-grants.')
        ->middleware([RequireEncryptedGrantCandidate::class, RequireVerifiedSharingAccount::class, RequirePassword::using('password.confirm', 300)])
        ->group(function (): void {
            Route::get('manage', [EncryptedGrantController::class, 'page'])->name('manage');
            Route::get('source/{file}', [EncryptedGrantController::class, 'source'])->whereNumber('file')->middleware('throttle:30,1,encrypted-grant-source')->name('source');
            Route::post('library-copy', UploadProtectedGrantCopyController::class)->middleware('throttle:10,1,encrypted-grant-copy')->name('library-copy');
            Route::get('destinations', [EncryptedGrantController::class, 'destinations'])->middleware('throttle:30,1,encrypted-grant-destinations')->name('destinations');
            Route::get('received', [EncryptedGrantController::class, 'received'])->middleware('throttle:60,1,encrypted-grant-received')->name('received');
            Route::get('/', [EncryptedGrantController::class, 'index'])->middleware('throttle:60,1,encrypted-grant-list')->name('index');
            Route::post('/', [EncryptedGrantController::class, 'store'])->middleware('throttle:10,1,encrypted-grant-create')->name('store');
            Route::post('{grant}/reissue/{batch}', [EncryptedGrantController::class, 'reissue'])->whereUuid('grant')->whereUuid('batch')->middleware('throttle:10,1,encrypted-grant-create')->name('reissue');
            Route::delete('{grant}', [EncryptedGrantController::class, 'revoke'])->whereUuid('grant')->middleware('throttle:30,1,encrypted-grant-revoke')->name('revoke');
            Route::post('{grant}/challenge/{operation}', [EncryptedGrantController::class, 'challenge'])->whereUuid('grant')->whereIn('operation', ['prepare', 'status', 'key', 'download'])->middleware('throttle:60,1,encrypted-grant-challenge')->name('challenge');
            Route::post('{grant}/access/{operation}', [EncryptedGrantController::class, 'access'])->whereUuid('grant')->whereIn('operation', ['prepare', 'status', 'key', 'download'])->middleware('throttle:60,1,encrypted-grant-access')->name('access');
        });

    Route::get('shares', [FileShareController::class, 'index'])->middleware(ProtectSharingResponse::class)->name('shares.index');
    Route::post('shares', [FileShareController::class, 'store'])->middleware(['throttle:20,1', ProtectSharingResponse::class])->name('shares.store');
    Route::put('shares/{share}', [FileShareController::class, 'update'])->whereNumber('share')->middleware(ProtectSharingResponse::class)->name('shares.update');
    Route::delete('shares/{share}', [FileShareController::class, 'revoke'])->whereNumber('share')->middleware(ProtectSharingResponse::class)->name('shares.revoke');
    Route::get('shares/{share}/activity', [FileShareController::class, 'activity'])->whereNumber('share')->middleware(ProtectSharingResponse::class)->name('shares.activity');
    Route::get('files', ListFilesController::class)->middleware(ProtectSharingResponse::class)->name('files.index');
    Route::get('encrypted-copy-plans', [EncryptedCopyPlanController::class, 'index'])->middleware([ProtectSharingResponse::class, 'throttle:60,1,encrypted-copy-read'])->name('encrypted-copy-plans.index');
    Route::post('encrypted-copy-plans', [EncryptedCopyPlanController::class, 'store'])->middleware([ProtectSharingResponse::class, 'throttle:10,1,encrypted-copy-create'])->name('encrypted-copy-plans.store');
    Route::get('encrypted-copy-plans/tree/{directory}', [EncryptedCopyPlanController::class, 'tree'])->whereNumber('directory')->middleware([ProtectSharingResponse::class, 'throttle:20,1,encrypted-copy-tree'])->name('encrypted-copy-plans.tree');
    Route::post('encrypted-copy-plans/tree', [EncryptedCopyPlanController::class, 'storeTree'])->middleware([ProtectSharingResponse::class, 'throttle:10,1,encrypted-copy-create'])->name('encrypted-copy-plans.store-tree');
    Route::post('encrypted-copy-plans/{batch}/{index}/copy', [EncryptedCopyPlanController::class, 'copyPlaintext'])->whereUuid('batch')->whereNumber('index')->middleware([ProtectSharingResponse::class, 'throttle:20,1,encrypted-copy-upload'])->name('encrypted-copy-plans.copy');
    Route::get('encrypted-copy-plans/{batch}', [EncryptedCopyPlanController::class, 'show'])->whereUuid('batch')->middleware([ProtectSharingResponse::class, 'throttle:60,1,encrypted-copy-read'])->name('encrypted-copy-plans.show');
    Route::post('encrypted-copy-plans/{batch}/{index}/upload', [EncryptedCopyPlanController::class, 'upload'])->whereUuid('batch')->whereNumber('index')->middleware([ProtectSharingResponse::class, 'throttle:20,1,encrypted-copy-upload'])->name('encrypted-copy-plans.upload');
    Route::post('encrypted-copy-plans/{batch}/{index}/tus', [EncryptedCopyPlanController::class, 'registerTus'])->whereUuid('batch')->whereNumber('index')->middleware([ProtectSharingResponse::class, 'throttle:20,1,encrypted-copy-upload'])->name('encrypted-copy-plans.register-tus');
    Route::post('encrypted-copy-plans/{batch}/{index}/observe', [EncryptedCopyPlanController::class, 'observe'])->whereUuid('batch')->whereNumber('index')->middleware([ProtectSharingResponse::class, 'throttle:20,1,encrypted-copy-observe'])->name('encrypted-copy-plans.observe');
    Route::get('encrypted-copy-plans/{batch}/{index}/observed-bytes', [EncryptedCopyPlanController::class, 'observedBytes'])->whereUuid('batch')->whereNumber('index')->middleware([ProtectSharingResponse::class, 'throttle:30,1,encrypted-copy-observe-read'])->name('encrypted-copy-plans.observed-bytes');
    Route::post('encrypted-copy-plans/{batch}/{index}/verify', [EncryptedCopyPlanController::class, 'verify'])->whereUuid('batch')->whereNumber('index')->middleware([ProtectSharingResponse::class, 'throttle:20,1,encrypted-copy-verify'])->name('encrypted-copy-plans.verify');
    Route::post('encrypted-copy-plans/{batch}/cancel', [EncryptedCopyPlanController::class, 'cancel'])->whereUuid('batch')->middleware([ProtectSharingResponse::class, 'throttle:10,1,encrypted-copy-cancel'])->name('encrypted-copy-plans.cancel');
    Route::get('storage-copies', [StorageCopyController::class, 'index'])->middleware([ProtectSharingResponse::class, 'throttle:60,1,storage-copy-read'])->name('storage-copies.index');
    Route::get('storage-copies/tree/{directory}', [StorageCopyController::class, 'tree'])->whereNumber('directory')->middleware([ProtectSharingResponse::class, 'throttle:20,1,storage-copy-tree'])->name('storage-copies.tree');
    Route::post('storage-copies', [StorageCopyController::class, 'store'])->middleware([ProtectSharingResponse::class, 'throttle:10,1,storage-copy-write'])->name('storage-copies.store');
    Route::post('storage-copies/plans/{batch}/advance', [StorageCopyController::class, 'advance'])->whereUuid('batch')->middleware([ProtectSharingResponse::class, 'throttle:10,1,storage-copy-advance'])->name('storage-copies.advance');
    Route::post('storage-copies/plans/{batch}/cancel', [StorageCopyController::class, 'cancelTree'])->whereUuid('batch')->middleware([ProtectSharingResponse::class, 'throttle:10,1,storage-copy-cancel-tree'])->name('storage-copies.cancel-tree');
    Route::post('storage-copies/{operation}/verify', [StorageCopyController::class, 'verify'])->whereNumber('operation')->middleware([ProtectSharingResponse::class, 'throttle:20,1,storage-copy-verify'])->name('storage-copies.verify');
    Route::post('storage-copies/{operation}/relocate', [StorageCopyController::class, 'relocate'])->whereNumber('operation')->middleware([ProtectSharingResponse::class, 'throttle:10,1,storage-copy-relocate'])->name('storage-copies.relocate');
    Route::post('storage-copies/{operation}/review', [StorageCopyController::class, 'review'])->whereNumber('operation')->middleware([ProtectSharingResponse::class, 'throttle:10,1,storage-copy-review'])->name('storage-copies.review');
    Route::post('storage-copies/{operation}/retire', [StorageCopyController::class, 'retire'])->whereNumber('operation')->middleware([ProtectSharingResponse::class, 'throttle:10,1,storage-copy-retire'])->name('storage-copies.retire');
    Route::get('storage-placement', [StoragePlacementController::class, 'index'])->middleware([ProtectSharingResponse::class, 'throttle:30,1,storage-placement'])->name('storage-placement.index');
    Route::put('storage-placement', [StoragePlacementController::class, 'update'])->middleware([ProtectSharingResponse::class, 'throttle:20,1,storage-placement-update'])->name('storage-placement.update');
    Route::get('storage-dashboard', StorageDashboardController::class)->middleware([ProtectSharingResponse::class, 'throttle:20,1,storage-dashboard'])->name('storage-dashboard');
    Route::put('storage-dashboard/connections/{telegramConnection}/quota', ConnectionQuotaController::class)->middleware([ProtectSharingResponse::class, 'throttle:20,1,connection-quota'])->name('storage-dashboard.connection-quota');
    Route::get('file-organizer', [PersonalOrganizationController::class, 'index'])->middleware([ProtectSharingResponse::class, 'throttle:60,1'])->name('file-organizer.index');
    Route::post('file-organizer', [PersonalOrganizationController::class, 'store'])->middleware([ProtectSharingResponse::class, 'throttle:120,1'])->name('file-organizer.store');
    Route::get('saved-file-searches', [SavedFileSearchController::class, 'index'])->name('saved-file-searches.index');
    Route::post('saved-file-searches', [SavedFileSearchController::class, 'store'])->name('saved-file-searches.store');
    Route::put('saved-file-searches/{view}', [SavedFileSearchController::class, 'update'])->whereNumber('view')->name('saved-file-searches.update');
    Route::delete('saved-file-searches/{view}', [SavedFileSearchController::class, 'destroy'])->whereNumber('view')->name('saved-file-searches.destroy');

    // ── Directories ──────────────────────────────────────────────────
    Route::get('directories', ListDirectoriesController::class)->name('directories.index');
    Route::post('directories', CreateDirectoryController::class)->name('directories.store');
    Route::post('directories/import', ImportDirectoriesController::class)->middleware('throttle:10,1')->name('directories.import');
    Route::put('directories/{directory}/tags', SetDirectoryTagsController::class)->name('directories.tags.update');
    Route::patch('directories/{directory}/rename', RenameDirectoryController::class)->name('directories.rename');
    Route::patch('directories/{directory}/move', MoveDirectoryController::class)->name('directories.move');
    Route::delete('directories/{directory}', DeleteDirectoryController::class)->name('directories.destroy');
    Route::post('directories/{directory}/restore', RestoreDirectoryController::class)->name('directories.restore')->withTrashed();
    Route::delete('directories/{directory}/purge', PurgeDirectoryController::class)->name('directories.purge')->withTrashed();

    // ── Files ────────────────────────────────────────────────────────
    Route::prefix('files/tus')->name('files.tus.')->group(function (): void {
        Route::get('/', [TusUploadController::class, 'index'])->middleware('throttle:30,1,tus-list')->name('index');
        Route::options('/', [TusUploadController::class, 'options'])->name('options');
        Route::options('{upload}', [TusUploadController::class, 'options'])->whereUuid('upload')->name('resource-options');
        Route::post('register', [TusUploadController::class, 'register'])->middleware('throttle:20,1,tus-create')->name('register');
        Route::post('/', [TusUploadController::class, 'store'])->middleware('throttle:20,1,tus-create')->name('store');
        Route::match(['HEAD'], '{upload}', [TusUploadController::class, 'head'])->whereUuid('upload')->middleware('throttle:120,1,tus-head')->name('head');
        Route::patch('{upload}', [TusUploadController::class, 'patch'])->whereUuid('upload')->middleware('throttle:1200,1,tus-patch')->name('patch');
        Route::post('{upload}/retry', [TusUploadController::class, 'retry'])->whereUuid('upload')->middleware('throttle:10,1,tus-retry')->name('retry');
        Route::delete('{upload}', [TusUploadController::class, 'destroy'])->whereUuid('upload')->middleware('throttle:60,1,tus-delete')->name('destroy');
    });
    Route::post('files/upload', UploadFileController::class)->middleware('throttle:20,1')->name('files.upload');
    Route::post('files/{file}/prepare-download', PrepareDownloadController::class)->middleware('throttle:30,1')->name('files.prepare-download');
    Route::get('files/{file}/stream-download', StreamDownloadFileController::class)->middleware('throttle:30,1')->name('files.stream-download');
    Route::post('file-operations/{operation}/retry', RetryFileOperationController::class)->middleware('throttle:20,1')->name('file-operations.retry');
    Route::post('file-operations/{operation}/cancel', CancelFileOperationController::class)->name('file-operations.cancel');
    Route::get('file-operations', ListFileOperationsController::class)->name('file-operations.index');
    Route::post('files/{file}/text-edits', [TextVersionController::class, 'store'])->middleware([ProtectSharingResponse::class, 'throttle:20,1'])->name('files.text-edits.store');
    Route::post('files/{file}/text-edits/{operation}/publish', [TextVersionController::class, 'publish'])->whereNumber('operation')->middleware([ProtectSharingResponse::class, 'throttle:20,1'])->name('files.text-edits.publish');
    Route::get('files/{file}/duplicates', [DuplicateFilesController::class, 'index'])->middleware([ProtectSharingResponse::class, 'throttle:30,1'])->name('files.duplicates.index');
    Route::post('files/{file}/duplicates', [DuplicateFilesController::class, 'store'])->middleware([ProtectSharingResponse::class, 'throttle:10,1'])->name('files.duplicates.store');
    Route::get('files/{file}/versions', [FileVersionController::class, 'index'])->middleware(ProtectSharingResponse::class)->name('files.versions.index');
    Route::post('files/{file}/versions', [FileVersionController::class, 'update'])->middleware([ProtectSharingResponse::class, 'throttle:20,1'])->name('files.versions.update');
    Route::post('files/{file}/copy', CopyFileController::class)->middleware('throttle:20,1')->name('files.copy');
    Route::get('files/{file}/download', DownloadFileController::class)->name('files.download');
    Route::get('files/{file}/pdf-preview', PdfPreviewController::class)->middleware([ProtectSharingResponse::class, 'throttle:30,1,pdf-preview'])->name('files.pdf-preview');
    Route::patch('files/{file}/protected-metadata', UpdateProtectedMetadataController::class)->middleware(ProtectSharingResponse::class)->name('files.protected-metadata');
    Route::patch('files/{file}/rename', RenameFileController::class)->name('files.rename');
    Route::patch('files/{file}/move', MoveFileController::class)->name('files.move');
    Route::patch('files/{file}/description', UpdateFileDescriptionController::class)->name('files.description');
    Route::delete('files/{file}', DeleteFileController::class)->name('files.destroy');
    Route::post('files/{file}/restore', RestoreFileController::class)->name('files.restore')->withTrashed();
    Route::delete('files/{file}/purge', PurgeFileController::class)->name('files.purge')->withTrashed();

    Route::post('files/bulk/tags', BulkAttachTagsController::class)->name('files.bulk-tags');
    Route::patch('files/bulk/tags', BulkChangeFileTagsController::class)->name('files.bulk-tags.change');
    Route::post('files/bulk/rename', BulkRenameFilesController::class)->middleware('throttle:20,1')->name('files.bulk-rename');
    Route::post('files/bulk/move', BulkMoveFilesController::class)->name('files.bulk-move');
    Route::post('files/bulk/delete', BulkDeleteFilesController::class)->name('files.bulk-delete');

    // ── Tags ─────────────────────────────────────────────────────────
    Route::get('tags', ListTagsController::class)->name('tags.index');
    Route::post('tags', CreateTagController::class)->name('tags.store');
    Route::patch('tags/{tag}', UpdateTagController::class)->name('tags.update');
    Route::delete('tags/{tag}', DeleteTagController::class)->name('tags.destroy');
    Route::post('files/{file}/tags', AttachTagsController::class)->name('files.tags.attach');
    Route::delete('files/{file}/tags/{tag}', DetachTagController::class)->name('files.tags.detach');

    // ── Telegram connections ─────────────────────────────────────────
    Route::get('telegram/connections', TelegramConnectionsPageController::class)->middleware(ProtectSharingResponse::class)->name('telegram.connections');
    Route::post('telegram/connections/roxi', StartRoxiProvisioningController::class)->middleware('throttle:6,1')->name('telegram.roxi.start');
    Route::post('telegram/connections/invite', StartInviteConnectionController::class)->middleware('throttle:6,1')->name('telegram.invite.start');
    Route::post('telegram/connections/bot', CreateBotConnectionController::class)->middleware('throttle:6,1')->name('telegram.bot.start');
    Route::post('telegram/connections/personal', CreatePersonalTelegramConnectionController::class)->middleware('throttle:6,1,telegram-personal-login:')->name('telegram.personal.start');
    Route::patch('telegram/connections/{connection}', UpdateTelegramConnectionController::class)->name('telegram.connections.update');
    Route::post('telegram/connections/{connection}/encryption', ConfigureConnectionEncryptionController::class)
        ->middleware([ProtectSharingResponse::class, RequirePassword::using('password.confirm', 300), 'throttle:6,1,vault-encryption'])->name('telegram.connections.encryption');
    Route::delete('telegram/connections/{connection}', DeleteTelegramConnectionController::class)->name('telegram.connections.destroy');
    Route::post('telegram/connections/{connection}/provisioning-code', RegenerateProvisioningCodeController::class)
        ->name('telegram.connections.regenerate-code');
    Route::post('telegram/connections/{connection}/provisioning-confirmation', ConfirmRoxiProvisioningController::class)
        ->middleware('throttle:6,1')->name('telegram.connections.confirm-provisioning');
    Route::post('telegram/connections/{connection}/verify', VerifyTelegramConnectionController::class)
        ->middleware('throttle:6,1')->name('telegram.connections.verify');
    Route::post('telegram/connections/{connection}/storage-chat', SetupRoxiStorageChatController::class)
        ->middleware('throttle:6,1')->name('telegram.connections.setup-chat');
    Route::patch('telegram/connections/{connection}/credentials', UpdateBotCredentialsController::class)
        ->name('telegram.connections.credentials');
    Route::post('telegram/connections/{connection}/personal-login/code', SubmitPersonalTelegramLoginCodeController::class)
        ->middleware('throttle:6,1,telegram-personal-login:')->name('telegram.personal.login-code');
    Route::post('telegram/connections/{connection}/personal-login/password', SubmitPersonalTelegramLoginPasswordController::class)
        ->middleware('throttle:6,1,telegram-personal-login:')->name('telegram.personal.login-password');
    Route::post('telegram/connections/{connection}/personal-reconnect', ReconnectPersonalTelegramConnectionController::class)
        ->middleware('throttle:6,1,telegram-personal-login:')->name('telegram.personal.reconnect');

    Route::get('telegram/worker-status', TelegramWorkerStatusController::class)->name('telegram.worker-status');
    Route::post('telegram/worker/start', StartTelegramWorkerController::class)
        ->middleware(['can:start-telegram-worker', 'throttle:6,1'])
        ->name('telegram.worker.start');
});

require __DIR__.'/shared-copies.php';
