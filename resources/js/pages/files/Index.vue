<script setup lang="ts">
import OfflinePinButton from '@/components/OfflinePinButton.vue';
import { Head, Link, router, useHttp, usePage, usePoll } from '@inertiajs/vue3';
import { useLocalization } from '@/composables/useLocalization';
import {
    ArrowDown,
    Share2,
    ArrowUp,
    ChevronLeft,
    ChevronRight,
    CloudDownload,
    Download,
    File as FileIcon,
    FileAudio,
    FileImage,
    FileText,
    FileVideo,
    Folder,
    FolderPlus,
    Star,
    Pin,
    FolderInput,
    FileArchive,
    Pencil,
    LayoutGrid,
    List,
    ListCollapse,
    Search,
    SlidersHorizontal,
    ArrowDownUp,
    Tags,
    Trash2,
    TriangleAlert,
    Upload,
    X,
} from '@lucide/vue';
import type { AcceptableValue } from 'reka-ui';
import {
    computed,
    onBeforeUnmount,
    onMounted,
    ref,
    shallowReactive,
    shallowRef,
    watch,
} from 'vue';
import ConnectionVault from '@/components/ConnectionVault.vue';
import TusTransferManager from '@/components/TusTransferManager.vue';
import { collectTusStaging } from '@/lib/tusStaging';
import { createTusIngress, withTusReceiptLock, sameTusScope, tusCiphertextHeader, TusIngressError, type TusReceipt } from '@/lib/tusIngress';
import { createTusRecovery, TUS_RECOVERY_OPFS_THRESHOLD } from '@/lib/tusRecovery';
import { validScope, requireOfflineWrite, browserAccountScope, browserInstance, offlineScopeHeaders, type OfflineScope } from '@/lib/browserStorageAccount';
import { useTusUpload, tusModeEnabled, browserTransferError, type TusBrowserRow, type TusUploadMode, type TusUploadModes } from '@/lib/tusUploadQueue';
import BrowserDownloads from '@/components/BrowserDownloads.vue';
import LanguageSelector from '@/components/LanguageSelector.vue';
import {
    availableBrowserCopyIds,
    browserAccount,
    browserLogoutEpoch,
    onBrowserCopiesChanged,
    resolveBrowserCopy,
    selectedDownloadDriver,
} from '@/lib/browserDownloads';
import MediaViewer from '@/components/MediaViewer.vue';
import { galleryEligible, thumbnailEligible, textPreviewable, readPreviewBytes, makeThumbnail, THUMBNAIL_BATCH, THUMBNAIL_SOURCE_BYTES } from '@/lib/filePreview';
import {
    downloadToBrowser,
    preparedDownloadUrl,
    browserOriginal,
} from '@/lib/browserDownloadTransfer';
import {
    downloadMediaBatch,
    type MediaDownloadProgress,
} from '@/lib/mediaDownloads';
import type { TranslationKey } from '@/lib/localization.js';
import {
    decryptFile,
    decryptFileStream,
    encryptFile,
    decryptMetadata,
    encryptMetadata,
    encryptedSize,
    stageDownload,
} from '@/lib/contentsEncryption';
import type {
    MetadataEnvelope,
    ProtectedMetadata,
    StagedFile,
    VaultEnvelope,
} from '@/lib/contentsEncryption';
import {
    filterProtectedFiles,
    unlockFileMetadata,
} from '@/lib/contentsEncryption';
import type { ProtectedFileEntry } from '@/lib/contentsEncryption';
import { toast } from 'vue-sonner';
import Heading from '@/components/Heading.vue';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { createUploadTracker, uploadRetryMode } from '@/lib/uploadTracker';
import { useTelegramEvents } from '@/composables/useTelegramEvents';
import * as directoriesRoutes from '@/routes/directories';
import { index as fileRequestsIndex } from '@/routes/file-requests';
import { index as workspacesIndex } from '@/routes/workspaces';
import { change as changeBulkTags } from '@/routes/files/bulk-tags';
import { update as updateDirectoryTags } from '@/routes/directories/tags';
import * as filesRoutes from '@/routes/files';
import * as operationRoutes from '@/routes/file-operations';
import * as encryptedPlanRoutes from '@/routes/encrypted-copy-plans';
import * as filesTags from '@/routes/files/tags';
import { index as tagsIndexRoute } from '@/routes/tags';
import { connections as telegramConnections } from '@/routes/telegram';
import EntryMenu from './EntryMenu.vue';
import StoragePlacementPreview from '@/components/StoragePlacementPreview.vue';
import type { PlacementDecision, PlacementMode } from '@/lib/storagePlacement';
import AddToCollection from '@/components/AddToCollection.vue';
import { usePersonalOrganization } from '@/composables/usePersonalOrganization';
import { canOrganizeFile, emptyOrganization, type Organization, type OrganizationCommand } from '@/lib/personalOrganization';
import { defaultFileManagerView, readFileManagerView, writeFileManagerView, optionalColumns, selectFileRange, nextEntry, type OptionalColumn, type EntryKey } from '@/lib/fileManagerView';
import FileShareDialog from '@/components/FileShareDialog.vue';
import FileVersionHistory from '@/components/FileVersionHistory.vue';
import FileTextEditor from '@/components/FileTextEditor.vue';
import FileArchivePreview from '@/components/FileArchivePreview.vue';
import DuplicateCleanup from '@/components/DuplicateCleanup.vue';
import StorageCopies from '@/components/StorageCopies.vue';
import { encryptedStorageCopySupported, prepareEncryptedStorageCopy, blobDigest, runEncryptedCopyBatch, compareResumedEncryptedCopy, observedMigrationSnapshot } from '@/lib/encryptedStorageCopy';
import { zipPreviewable } from '@/lib/zipArchive';
import { textEditable } from '@/lib/textEditor';
import type { ShareTarget } from '@/lib/fileShares';
import SavedFileViews from '@/components/SavedFileViews.vue';
import { savedFileFilters, type SavedFileView } from '@/lib/savedFileViews';
import { folderPlanFromFiles, folderPlanFromEntries, type FolderImportPlan } from '@/lib/folderImport';
import { buildZipCollection, readZipEntry, ZIP_COLLECTION_MAX_BYTES, ZIP_COLLECTION_MAX_FILES, type ZipEntry } from '@/lib/zipCollection';

type Tag = {
    id: number;
    name: string;
    color?: string | null;
    icon?: string | null;
    aliases?: string[];
};

type FileEntry = ProtectedFileEntry & {
    version_info?: { version: number; current: boolean } | null;
    encryption_header: string | null;
    encryption_mode: string;
    connection_id: number | null;
    id: number;
    uuid: string;
    name: string;
    mime_type: string;
    file_type: string;
    size: number;
    status: string;
    description: string | null;
    flagged: boolean;
    created_at: string | null;
    updated_at: string | null;
    deleted_at: string | null;
    directory_id: number | null;
    tags: Tag[];
    telegram: {
        account: string | null;
        connection: string | null;
        method: string | null;
        chat_id: number | null;
        message_id: number | null;
    };
};

type DirectoryEntry = {
    id: number;
    parent_id: number | null;
    name: string;
    path: string;
    updated_at: string | null;
    purging: boolean;
    tags: Tag[];
};

type Breadcrumb = { id: number | null; name: string; path: string };

type Connection = {
    id: number;
    name: string;
    method: string;
    encryption_mode: string;
    vault_envelope: VaultEnvelope | null;
};

type Props = {
    organization?: Organization;
    document_preview_enabled?: boolean;
    saved_views?: SavedFileView[];
    active_saved_view?: SavedFileView | null;
    saved_view_unavailable?: boolean;
    max_upload_bytes: number;
    directory: { id: number; name: string; path: string } | null;
    breadcrumbs: Breadcrumb[];
    directories: DirectoryEntry[];
    connections: Connection[];
    vault_connections: Connection[];
    filter_connections: {
        id: number;
        name: string;
        chat_title: string | null;
        avatar_url: string | null;
    }[];
    tus_transfers_enabled?: boolean;
    tus_admission_paused?: boolean;
    tus_upload_modes?: TusUploadModes;
    operations: {
        operation_id: number;
        file_id: number | null;
        file_name: string;
        operation: string;
        status: string;
        progress: number;
        can_retry_operation: boolean;
        error: string | null;
        attempts: number;
        cancel_requested: boolean;
        created_at: string | null;
        completed_at: string | null;
    }[];
    selected_file?: FileEntry | null;
    files: {
        data: FileEntry[];
        current_page: number;
        last_page: number;
        total: number;
    };
    filters: {
        q: string | null;
        file_type: string | null;
        tag_ids: number[];
        tag_mode?: 'any' | 'all' | 'none';
        sort: string;
        direction: string;
        trash: boolean;
        duplicates_only?: boolean;
        mime_type: string | null;
        description?: string | null;
        min_size?: number | null;
        max_size?: number | null;
        telegram_connection_id: number | null;
        created_after: string | null;
        created_before: string | null;
        scope: 'folder' | 'all';
    };
    workerStatus: {
        running: boolean;
        roxi_connected: boolean;
        flagged_files?: number;
    } | null;
};

const props = defineProps<Props>();
const shareOpen = ref(false);
const shareTarget = ref<ShareTarget | null>(null);
function shareEntry(
    entry: FileEntry | DirectoryEntry,
    kind: 'file' | 'directory',
): void {
    if (
        kind === 'file' &&
        ((entry as FileEntry).encryption_header !== null ||
            (entry as FileEntry).metadata_protected ||
            availableConnections.value.some(
                (connection) =>
                    connection.id === (entry as FileEntry).connection_id &&
                    connection.encryption_mode !== 'none',
            ) ||
            (entry as FileEntry).status !== 'uploaded')
    ) {
        toast.error(
            t('Some files are unavailable or encrypted and cannot be shared.'),
        );
        return;
    }
    shareTarget.value =
        kind === 'directory'
            ? { kind: 'folder', name: entry.name, directory_id: entry.id }
            : { kind: 'files', name: entry.name, file_ids: [entry.id] };
    shareOpen.value = true;
}
function shareSelected(): void {
    if (
        !selectedIds.value.length ||
        selectedIds.value.length > 100 ||
        privateConnection.value
    )
        return;
    shareTarget.value = {
        kind: 'files',
        name: t('Selected files'),
        file_ids: [...selectedIds.value],
    };
    shareOpen.value = true;
}
const browserSaves = new Map<number, AbortController>();
const bulkOfflineRequest = shallowRef<AbortController>();
const bulkOfflineProgress = ref<MediaDownloadProgress>();

// ── Listing navigation & filters ────────────────────────────────────

const activeSavedView = computed(() => props.active_saved_view ?? null);
const search = ref(props.filters.q ?? '');
const descriptionFilter = ref(props.filters.description ?? '');
const minimumSize = ref<number | null>(props.filters.min_size ?? null);
const maximumSize = ref<number | null>(props.filters.max_size ?? null);
const draftDescription = ref('');
const draftMinSize = ref<number | null>(null);
const draftMaxSize = ref<number | null>(null);
const mimeFilter = ref(props.filters.mime_type ?? '');
const connectionFilter = ref(
    props.filters.telegram_connection_id
        ? String(props.filters.telegram_connection_id)
        : '',
);
const createdAfter = ref(props.filters.created_after ?? '');
const createdBefore = ref(props.filters.created_before ?? '');
const searchEverywhere = ref(props.filters.scope === 'all');
const duplicatesOnly = ref(!!props.filters.duplicates_only);
watch(() => props.filters.duplicates_only, value => { duplicatesOnly.value = !!value; });
const filtersOpen = ref(false);
const draftChatFilter = ref('');
const draftTypeFilter = ref('all');
const draftTagFilter = ref('all');
type TagMode = 'any' | 'all' | 'none';
const serverTagIds = ref<number[]>(props.filters.tag_ids.map(Number));
const serverTagMode = ref<TagMode>(props.filters.tag_mode ?? 'any');
const draftTagIds = ref<number[]>([]);
const draftTagMode = ref<TagMode>('any');
const draftMimeFilter = ref('');
const draftCreatedAfter = ref('');
const draftCreatedBefore = ref('');
const draftSearchEverywhere = ref(false);
const draftDuplicatesOnly = ref(false);
let searchTimer: ReturnType<typeof setTimeout> | undefined;

// ── Filters (state carried in URL query params, spec §19) ──────────

const tagOptions = ref<Tag[]>([]);
const tagFilter = ref<string>('all');
const typeFilter = ref<string>(props.filters.file_type ?? 'all');
const gridSortColumns = [
    { value: 'name', label: 'Name' },
    { value: 'file_type', label: 'Type' },
    { value: 'size', label: 'Size' },
    { value: 'created_at', label: 'Created' },
    { value: 'updated_at', label: 'Updated' },
] as const;
type SortColumn = (typeof gridSortColumns)[number]['value'];
const activeFilterCount = computed(
    () =>
        [
            connectionFilter.value !== '',
            typeFilter.value !== 'all',
            privateConnection.value
                ? tagFilter.value !== 'all'
                : serverTagIds.value.length > 0,
            mimeFilter.value !== '',
            descriptionFilter.value !== '',
            minimumSize.value !== null,
            maximumSize.value !== null,
            createdAfter.value !== '',
            createdBefore.value !== '',
            searchEverywhere.value,
            duplicatesOnly.value,
        ].filter(Boolean).length,
);

function syncDraftFilters(): void {
    draftChatFilter.value = connectionFilter.value;
    draftTypeFilter.value = typeFilter.value;
    draftTagFilter.value = tagFilter.value;
    draftTagIds.value = [...serverTagIds.value];
    draftTagMode.value = serverTagMode.value;
    draftMimeFilter.value = mimeFilter.value;
    draftDescription.value = descriptionFilter.value;
    draftMinSize.value = minimumSize.value;
    draftMaxSize.value = maximumSize.value;
    draftCreatedAfter.value = createdAfter.value;
    draftCreatedBefore.value = createdBefore.value;
    draftSearchEverywhere.value = searchEverywhere.value;
    draftDuplicatesOnly.value = duplicatesOnly.value;
}
watch(filtersOpen, (open) => {
    if (open) syncDraftFilters();
});
function updateDraftChat(value: AcceptableValue): void {
    draftChatFilter.value = value === 'all' ? '' : String(value ?? '');
    if (draftChatFilter.value !== connectionFilter.value) {
        draftTagFilter.value = 'all';
        draftTagIds.value = [];
        draftTagMode.value = 'any';
        draftTypeFilter.value = 'all';
        draftMimeFilter.value = '';
        draftDuplicatesOnly.value = false;
        draftDescription.value = '';
        draftMinSize.value = null;
        draftMaxSize.value = null;
    }
}
function applyFilters(): void {
    if (
        draftMinSize.value !== null &&
        draftMaxSize.value !== null &&
        draftMinSize.value > draftMaxSize.value
    ) {
        toast.error(t('Minimum size must not exceed maximum size.'));
        return;
    }
    if (draftChatFilter.value !== connectionFilter.value) {
        resetFileSelectionForChatChange();
        connectionFilter.value = draftChatFilter.value;
        const connection = availableConnections.value.find(
            (item) => item.id === Number(connectionFilter.value),
        );
        if (connection?.encryption_mode === 'contents_and_metadata') {
            connectionId.value = connection.id;
        }
    }
    typeFilter.value = draftTypeFilter.value;
    tagFilter.value = draftTagFilter.value;
    serverTagIds.value = [...draftTagIds.value];
    serverTagMode.value = draftTagMode.value;
    mimeFilter.value = draftMimeFilter.value;
    descriptionFilter.value = draftDescription.value;
    minimumSize.value = draftMinSize.value;
    maximumSize.value = draftMaxSize.value;
    createdAfter.value = draftCreatedAfter.value;
    createdBefore.value = draftCreatedBefore.value;
    searchEverywhere.value = draftSearchEverywhere.value;
    duplicatesOnly.value = !privateConnection.value && !props.filters.trash && draftDuplicatesOnly.value;
    filtersOpen.value = false;
    visit({ page: 1 });
}
function clearDraftFilters(): void {
    draftChatFilter.value = '';
    draftTypeFilter.value = 'all';
    draftTagFilter.value = 'all';
    draftTagIds.value = [];
    draftTagMode.value = 'any';
    draftMimeFilter.value = '';
    draftDescription.value = '';
    draftMinSize.value = null;
    draftMaxSize.value = null;
    draftCreatedAfter.value = '';
    draftCreatedBefore.value = '';
    draftSearchEverywhere.value = false;
    draftDuplicatesOnly.value = false;
    applyFilters();
}
const preferencePage = usePage();
const preferenceAccount = computed(() => Number(preferencePage.props.auth.user?.id));
function loadViewPreferences() {
    try { return readFileManagerView(window.localStorage, preferenceAccount.value); }
    catch { return defaultFileManagerView(); }
}
const viewPreferences = ref(loadViewPreferences());
const view = computed(() => viewPreferences.value.view);
const viewSettingsOpen = ref(false);
const columnLabels = {chat:'Chat',file_type:'Type',size:'Size',created_at:'Created',updated_at:'Updated'} as const;
function persistView(): void {
    try { writeFileManagerView(window.localStorage, preferenceAccount.value, viewPreferences.value); } catch { /* optional preferences */ }
}
function setView(mode: 'list' | 'grid'): void {
    contextEntry.value = null;
    viewPreferences.value.view = mode;
    persistView();
}
function setColumn(column: OptionalColumn, checked: boolean): void {
    const columns = new Set(viewPreferences.value.columns);
    if (checked) columns.add(column); else columns.delete(column);
    viewPreferences.value.columns = optionalColumns.filter(value => columns.has(value));
    persistView();
}
function setDensity(compact: boolean): void {
    viewPreferences.value.density = compact ? 'compact' : 'comfortable';
    persistView();
}
function resetViewPreferences(): void {
    viewPreferences.value = defaultFileManagerView();
    persistView();
}
function showColumn(column: OptionalColumn): boolean {
    return viewPreferences.value.columns.includes(column);
}
watch(preferenceAccount, () => { viewPreferences.value = loadViewPreferences(); viewSettingsOpen.value = false; }, {flush:'sync'});

function visit(overrides: Record<string, unknown> = {}): void {
    router.get(
        filesRoutes.index.url(),
        {
            directory_id: props.directory?.id,
            q: privateConnection.value ? undefined : search.value || undefined,
            mime_type: privateConnection.value
                ? undefined
                : mimeFilter.value || undefined,
            telegram_connection_id: connectionFilter.value || undefined,
            description: privateConnection.value
                ? undefined
                : descriptionFilter.value || undefined,
            min_size: privateConnection.value
                ? undefined
                : (minimumSize.value ?? undefined),
            max_size: privateConnection.value
                ? undefined
                : (maximumSize.value ?? undefined),
            created_after: createdAfter.value || undefined,
            created_before: createdBefore.value || undefined,
            scope: searchEverywhere.value ? 'all' : 'folder',
            sort: props.filters.sort,
            direction: props.filters.direction,
            trash: props.filters.trash || undefined,
            duplicates_only: !privateConnection.value && !props.filters.trash && duplicatesOnly.value ? 1 : undefined,
            tag_ids:
                !privateConnection.value && serverTagIds.value.length
                    ? serverTagIds.value
                    : undefined,
            tag_mode:
                !privateConnection.value && serverTagIds.value.length
                    ? serverTagMode.value
                    : undefined,
            file_type:
                !privateConnection.value && typeFilter.value !== 'all'
                    ? typeFilter.value
                    : undefined,
            ...overrides,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

function resetFileSelectionForChatChange(): void {
    clearTimeout(searchTimer);
    duplicatesOnly.value = false;
    search.value = '';
    previewOpen.value = false;
    detailsFile.value = null;
    descriptionDraft.value = '';
    tagDraft.value = '';
    bulkTagDraft.value = '';
    bulkReplacementDraft.value = '';
    bulkTagError.value = '';
    bulkTagOpen.value = false;
    bulkRenameOpen.value = false;
    bulkRenameForm.entries = [];
    bulkMoveIds.value = [];
    moveDialogGeneration++;
    moveOpen.value = false;
    selectedIds.value = [];
    renameOpen.value = false;
    renameTarget.value = null;
    renameForm.name = '';
}

function setChatFilter(value: AcceptableValue): void {
    resetFileSelectionForChatChange();
    tagFilter.value = 'all';
    serverTagIds.value = [];
    serverTagMode.value = 'any';
    typeFilter.value = 'all';
    mimeFilter.value = '';
    descriptionFilter.value = '';
    minimumSize.value = null;
    maximumSize.value = null;
    connectionFilter.value = value === 'all' ? '' : String(value ?? '');
    const connection = availableConnections.value.find(
        (item) => item.id === Number(connectionFilter.value),
    );
    if (connection?.encryption_mode === 'contents_and_metadata')
        connectionId.value = connection.id;
    visit({ page: 1 });
}

async function refreshTagOptions(): Promise<void> {
    try {
        const response = await fetch(tagsIndexRoute.url(), {
            headers: { Accept: 'application/json' },
        });

        if (response.ok) {
            const body = (await response.json()) as {
                tags: Tag[];
            };
            tagOptions.value = body.tags;
        }
    } catch {
        tagOptions.value = [];
    }
}
onMounted(refreshTagOptions);

function onSearchInput(): void {
    clearTimeout(searchTimer);
    if (!privateConnection.value) searchTimer = setTimeout(() => visit(), 350);
}

function openDirectory(id: number | null): void {
    if (activeSavedView.value) {
        router.get(
            filesRoutes.index.url(),
            { directory_id: id ?? undefined },
            { preserveState: false },
        );
        return;
    }
    if (id !== null && serverTagIds.value.length > 0) {
        serverTagIds.value = [];
        serverTagMode.value = 'any';
    }
    searchEverywhere.value = false;
    visit({ directory_id: id ?? undefined, page: 1 });
}

function sortByColumn(column: SortColumn): void {
    const direction =
        props.filters.sort === column
            ? props.filters.direction === 'asc'
                ? 'desc'
                : 'asc'
            : column === 'name' || column === 'file_type'
              ? 'asc'
              : 'desc';
    visit({ sort: column, direction, page: 1 });
}

function columnSortDirection(column: SortColumn): 'asc' | 'desc' | null {
    return props.filters.sort === column
        ? props.filters.direction === 'asc'
            ? 'asc'
            : 'desc'
        : null;
}

function toggleTrash(): void {
    duplicatesOnly.value = false;
    visit({
        trash: props.filters.trash ? undefined : 1,
        directory_id: undefined,
        page: 1,
    });
}

function changePage(page: number): void {
    if (activeSavedView.value) {
        router.get(
            filesRoutes.index.url(),
            { saved_search_id: activeSavedView.value.id, page },
            { preserveState: true, preserveScroll: true },
        );
        return;
    }
    visit({ page });
}

usePoll(30_000, {
    only: [
        'files',
        'directories',
        'operations',
        'workerStatus',
        'active_saved_view',
        'saved_view_unavailable',
    ],
});

// ── Uploads (spec §20-23, §35) ──────────────────────────────────────

type UploadCard = {
    connectionId: number;
    directoryId: number | null;
    abort: AbortController;
    operationId?: number;
    canRetryOperation?: boolean;
    needsReview?: boolean;
    key: number;
    name: string;
    progress: number;
    status: 'uploading' | 'processing' | 'done' | 'failed';
    error?: string;
    file: globalThis.File;
    encryptionMode?: string;
    tus?: boolean;
    tusId?: string;
    archiveScope?: string;
};

type LocalTus = TusBrowserRow & {
    receipt: TusReceipt;
    source?: Blob;
    staged?: StagedFile;
    connectionId?: number;
    reconnect?: boolean;
};
const localTus = shallowReactive(new Map<string, LocalTus>());
const tusRevision = ref(0);
const tusBrowserRows = computed(() => Object.fromEntries(
    Array.from(localTus, ([id, row]) => [id, { phase: row.phase, error: row.error, retryAt: row.retryAt }]),
));
const visibleUploadCards = computed(() => uploadCards.value.filter(card => !card.tusId));
const uploadCards = ref<UploadCard[]>([]);
const uploadTracker = createUploadTracker();
let uploadKey = 0;
let uploading = false;

const availableConnections = computed(() => [
    ...props.connections,
    ...props.vault_connections.filter(
        (vault) =>
            !props.connections.some((connection) => connection.id === vault.id),
    ),
]);
const connectionId = ref<number>(
    props.filters.telegram_connection_id ??
        (props.connections.length === 1 ? props.connections[0].id : 0),
);
watch(
    () => props.filters.telegram_connection_id,
    (chatId) => {
        connectionId.value =
            chatId ??
            (props.connections.length === 1 ? props.connections[0].id : 0);
    },
);
const selectedConnection = computed(() =>
    availableConnections.value.find(
        (connection) => connection.id === connectionId.value,
    ),
);
const vaultUserId = Number(usePage().props.auth.user.id);
let logoutEpoch = browserLogoutEpoch(vaultUserId);
const sessionUserId = computed(() => Number(usePage().props.auth.user?.id));
const uploadPage = usePage();
const uploadScope = validScope(uploadPage.props.offlineScope) ? { ...uploadPage.props.offlineScope } : null;
let uploadDisposed = false;
let tusTask: Promise<void> | null = null;
let uploadEpoch = browserAccount() === vaultUserId ? browserLogoutEpoch(vaultUserId) : null;
const uploadScopeRevoked = ref(false);
const uploadScopeReady = ref(false);
function checkUploadScope(scope: OfflineScope) {
    if (uploadDisposed || uploadScopeRevoked.value || sessionUserId.value !== vaultUserId ||
        !sameTusScope(scope, uploadPage.props.offlineScope)) throw new Error('Upload account scope changed');
    requireOfflineWrite(vaultUserId);
    if (browserInstance() !== scope.instance || browserAccountScope(vaultUserId) !== scope.account) throw new Error('Upload account scope changed');
    const epoch = browserLogoutEpoch(vaultUserId);
    if (uploadEpoch === null && epoch !== null) uploadEpoch = epoch;
    if (epoch === null || epoch !== uploadEpoch) throw new Error('Upload account scope changed');
}
function isUploadScopeActive(): boolean {
    try {
        if (!uploadScope) return false;
        checkUploadScope(uploadScope);
        return true;
    } catch { return false; }
}
function scopedTus() {
    if (!uploadScope) throw new Error('Upload account scope unavailable');
    const scope = uploadScope;
    const check = () => checkUploadScope(scope);
    check();
    return {
        client: createTusIngress({scope, cookie: () => document.cookie, check}),
        recovery: createTusRecovery(scope, check),
    };
}
function patchLocalTus(id: string, patch: Partial<LocalTus>) {
    const row = localTus.get(id);
    if (row) localTus.set(id, {...row, ...patch});
}
function stopScopedUploads() {
    uploadScopeRevoked.value = true;
    uploadScopeReady.value = false;
    for (const card of uploadCards.value) card.abort.abort();
    uploadForm.cancel();
    uploadForm.file = null;
    uploadForm.protected_metadata = null;
    for (const row of localTus.values()) void row.staged?.dispose();
    localTus.clear();
    uploadCards.value = [];
    pendingUploadFiles.value = [];
    pendingFolderImport.value = null;
    folderImportRequest.value?.abort();
    uploadDestinationOpen.value = false;
}
const vaultKeys = shallowReactive(new Map<number, CryptoKey>());
const vaultGenerations = new Map<number, number>();
const downloadAborts = new Set<AbortController>();
const exportedDownloads = new Set<() => void>();
const privateConnection = computed(() =>
    activeSavedView.value
        ? undefined
        : availableConnections.value.find(
              (item) =>
                  item.id === Number(connectionFilter.value) &&
                  item.encryption_mode === 'contents_and_metadata',
          ),
);
const savableConnections = computed(() =>
    props.filter_connections.filter(
        (item) =>
            !props.vault_connections.some(
                (vault) =>
                    vault.id === item.id &&
                    vault.encryption_mode === 'contents_and_metadata',
            ),
    ),
);
const currentSavedFilters = computed(
    () =>
        activeSavedView.value?.filters ??
        savedFileFilters(props.filters, props.directory?.id ?? null),
);
watch(
    () =>
        activeSavedView.value
            ? JSON.stringify(activeSavedView.value.filters)
            : null,
    (next, previous) => {
        if (!next || next === previous) return;
        duplicatesOnly.value = false;
        const rules = activeSavedView.value!.filters;
        search.value = rules.q ?? '';
        descriptionFilter.value = rules.description ?? '';
        minimumSize.value = rules.min_size;
        maximumSize.value = rules.max_size;
        typeFilter.value = rules.file_type ?? 'all';
        mimeFilter.value = rules.mime_type ?? '';
        connectionFilter.value =
            rules.telegram_connection_id === null
                ? ''
                : String(rules.telegram_connection_id);
        createdAfter.value = rules.created_after ?? '';
        createdBefore.value = rules.created_before ?? '';
        serverTagIds.value = [...rules.tag_ids];
        serverTagMode.value = rules.tag_mode;
        searchEverywhere.value = rules.scope === 'all';
    },
);

const privateCatalog = ref<FileEntry[]>([]);
const metadataLoading = ref(false);
const metadataError = ref('');
let catalogGeneration = 0;
let catalogAbort: AbortController | undefined;
let catalogKey: CryptoKey | undefined;
let catalogConnectionId: number | undefined;
const displayedTagOptions = computed(() =>
    privateConnection.value
        ? [
              ...new Set(
                  privateCatalog.value.flatMap((file) =>
                      file.tags.map((tag) => tag.name),
                  ),
              ),
          ]
              .sort()
              .map((name, id): Tag => ({ id, name }))
        : tagOptions.value,
);
const draftTagOptions = computed(() => {
    if (draftChatFilter.value === connectionFilter.value) {
        return displayedTagOptions.value;
    }
    const connection = availableConnections.value.find(
        (item) => item.id === Number(draftChatFilter.value),
    );
    return connection?.encryption_mode === 'contents_and_metadata'
        ? []
        : tagOptions.value;
});
const fileListing = computed(() => {
    if (!privateConnection.value || !vaultKeys.has(privateConnection.value.id))
        return props.files;
    const data = filterProtectedFiles(
        privateCatalog.value,
        search.value,
        tagFilter.value,
        typeFilter.value,
        mimeFilter.value,
    );
    const direction = props.filters.direction === 'asc' ? 1 : -1;
    const sort = props.filters.sort as keyof FileEntry;
    data.sort(
        (a, b) =>
            direction *
            (typeof a[sort] === 'number' && typeof b[sort] === 'number'
                ? Number(a[sort]) - Number(b[sort])
                : String(a[sort] ?? '').localeCompare(String(b[sort] ?? ''))),
    );
    return { data, total: data.length, current_page: 1, last_page: 1 };
});
async function loadPrivateCatalog(): Promise<void> {
    const generation = ++catalogGeneration;
    catalogAbort?.abort();
    metadataError.value = '';
    metadataLoading.value = false;
    const connection = privateConnection.value;
    const key = connection ? vaultKeys.get(connection.id) : undefined;
    if (key !== catalogKey || connection?.id !== catalogConnectionId)
        privateCatalog.value = [];
    catalogKey = key;
    catalogConnectionId = connection?.id;
    if (!connection || !key || sessionUserId.value !== vaultUserId) {
        privateCatalog.value = [];
        return;
    }
    const abort = new AbortController();
    catalogAbort = abort;
    metadataLoading.value = true;
    try {
        const files: FileEntry[] = [];
        let lastPage = 1;
        for (let page = 1; page <= lastPage; page++) {
            const response = await fetch(
                filesRoutes.index.url({
                    query: {
                        telegram_connection_id: connection.id,
                        directory_id: props.directory?.id,
                        scope: searchEverywhere.value ? 'all' : 'folder',
                        trash: props.filters.trash ? 1 : undefined,
                        description: privateConnection.value
                            ? undefined
                            : descriptionFilter.value || undefined,
                        min_size: privateConnection.value
                            ? undefined
                            : (minimumSize.value ?? undefined),
                        max_size: privateConnection.value
                            ? undefined
                            : (maximumSize.value ?? undefined),
                        created_after: createdAfter.value || undefined,
                        created_before: createdBefore.value || undefined,
                        per_page: 100,
                        page,
                    },
                }),
                {
                    headers: { Accept: 'application/json' },
                    signal: abort.signal,
                },
            );
            if (!response.ok)
                throw new Error(
                    'Could not load protected files. Retry or reload the page.',
                );
            const body = (await response.json()) as { files: Props['files'] };
            lastPage = body.files.last_page;
            for (const file of body.files.data) {
                abort.signal.throwIfAborted();
                files.push(
                    await unlockFileMetadata(file, key, {
                        userId: vaultUserId,
                        connectionId: connection.id,
                    }),
                );
            }
        }
        if (
            generation === catalogGeneration &&
            vaultKeys.get(connection.id) === key
        )
            privateCatalog.value = files;
    } catch {
        if (!abort.signal.aborted && generation === catalogGeneration) {
            privateCatalog.value = [];
            metadataError.value =
                'Protected metadata could not be authenticated or loaded. No readable fallback was used. Retry after unlocking again.';
        }
    } finally {
        if (generation === catalogGeneration) metadataLoading.value = false;
    }
}
watch(
    [
        () => props.files.data,
        () => privateConnection.value?.id,
        () =>
            privateConnection.value
                ? vaultKeys.get(privateConnection.value.id)
                : undefined,
        searchEverywhere,
    ],
    () => {
        void loadPrivateCatalog();
    },
    { immediate: true },
);
function unlockConnection(key: CryptoKey): void {
    const connection = selectedConnection.value;
    if (!connection || sessionUserId.value !== vaultUserId) {
        toast.error(
            'The account changed. Reload before unlocking this connection.',
        );
        return;
    }
    vaultKeys.set(connection.id, key);
    if (
        connection.encryption_mode === 'contents_and_metadata' &&
        connectionFilter.value !== String(connection.id)
    ) {
        setChatFilter(String(connection.id));
    }
}
async function saveProtectedMetadata(
    file: FileEntry,
    changes: Partial<ProtectedMetadata>,
): Promise<boolean> {
    const key =
        file.connection_id === null
            ? undefined
            : vaultKeys.get(file.connection_id);
    if (
        sessionUserId.value !== vaultUserId ||
        !file.metadata_unlocked ||
        !key ||
        file.connection_id === null ||
        !file.protected_metadata
    ) {
        toast.error(
            'Unlock this connection and authenticate its metadata before editing.',
        );
        return false;
    }
    const id = file.connection_id;
    const generation = vaultGenerations.get(id) ?? 0;
    const abort = new AbortController();
    downloadAborts.add(abort);
    try {
        const previousMetadata = file.protected_metadata;
        const original = await decryptMetadata(
            previousMetadata,
            key,
            { userId: vaultUserId, connectionId: id },
            file.storage_name,
        );
        const value: ProtectedMetadata = {
            ...original,
            name: file.name,
            mime: file.mime_type,
            description: file.description ?? '',
            tags: file.tags.map((tag) => tag.name),
            ...changes,
        };
        const envelope = await encryptMetadata(
            value,
            key,
            { userId: vaultUserId, connectionId: id },
            file.storage_name,
        );
        if (
            (vaultGenerations.get(id) ?? 0) !== generation ||
            sessionUserId.value !== vaultUserId
        )
            return false;
        const response = await fetch(
            filesRoutes.protectedMetadata({ file: file.id }).url,
            {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify({
                    protected_metadata: envelope,
                    previous_metadata: previousMetadata,
                }),
                signal: abort.signal,
            },
        );
        if (!response.ok)
            throw new Error(
                response.status === 409
                    ? 'Metadata changed elsewhere. Reload and unlock before editing again.'
                    : 'Could not save encrypted metadata. Try again.',
            );
        if (
            (vaultGenerations.get(id) ?? 0) !== generation ||
            sessionUserId.value !== vaultUserId
        )
            return false;
        if (privateConnection.value?.id === id) {
            catalogGeneration++;
            catalogAbort?.abort();
            metadataLoading.value = false;
        }
        file.protected_metadata = envelope;
        file.name = value.name;
        file.description = value.description;
        file.tags = value.tags.map((name, index) => ({ id: index, name }));
        privateCatalog.value = privateCatalog.value.map((item) =>
            item.id === file.id ? file : item,
        );
        toast.success('Encrypted metadata saved');
        return true;
    } catch (error) {
        if (!abort.signal.aborted)
            toast.error(
                error instanceof Error
                    ? error.message
                    : 'Encrypted metadata could not be saved.',
            );
        return false;
    } finally {
        downloadAborts.delete(abort);
    }
}

function lockVault(id: number): void {
    if(encryptedCopySources.value.some(file=>file.connection_id===id)||Object.values(encryptedCopyDestinations.value).includes(id)||encryptedPlan.value?.entries.some(entry=>entry.source_connection_id===id||entry.connection_id===id)||mixedTree.value?.files.some(file=>file.source_connection_id===id))closeEncryptedCopy();
    vaultKeys.delete(id);
    for (const [receiptId,row] of localTus) if (row.connectionId === id) void pauseTus(receiptId);
    if (previewFile.value?.connection_id === id) previewOpen.value = false;
    if (
        availableConnections.value.find((item) => item.id === id)
            ?.encryption_mode === 'contents_and_metadata'
    ) {
        catalogGeneration++;
        catalogKey = undefined;
        catalogConnectionId = undefined;
        catalogAbort?.abort();
        privateCatalog.value = [];
        detailsFile.value = null;
        descriptionDraft.value = '';
        tagDraft.value = '';
        renameOpen.value = false;
        renameTarget.value = null;
        renameForm.name = '';
        previewOpen.value = false;
        previewFile.value = null;
        moveOpen.value = false;
        moveTarget.value = null;
        copyForm.name = '';
        bulkTagDraft.value = '';
        bulkReplacementDraft.value = '';
        bulkTagError.value = '';
        bulkTagOpen.value = false;
        bulkRenameOpen.value = false;
        bulkRenameForm.entries = [];
        bulkMoveIds.value = [];
        moveDialogGeneration++;
        search.value = '';
        tagFilter.value = 'all';
        serverTagIds.value = [];
        serverTagMode.value = 'any';
        selectedIds.value = [];
        for (const card of uploadCards.value.filter(
            (item) => item.connectionId === id,
        )) {
            card.abort.abort();
            if (activeUpload === card.key) uploadForm.cancel();
        }
        uploadCards.value = uploadCards.value.filter(
            (card) => card.connectionId !== id,
        );
    }
    vaultGenerations.set(id, (vaultGenerations.get(id) ?? 0) + 1);
    for (const card of uploadCards.value) {
        if (card.connectionId === id && card.status === 'uploading') {
            card.abort.abort();
            if (activeUpload === card.key) uploadForm.cancel();
            card.status = 'failed';
            card.error = 'Vault locked. Unlock and retry.';
        }
    }
    for (const abort of downloadAborts) abort.abort();
    for (const release of exportedDownloads) release();
}

onBeforeUnmount(() => {
    uploadDisposed = true;
    window.removeEventListener('online', reconnectTusUploads);
    window.removeEventListener('offline', disconnectTusUploads);
    stopScopedUploads();
    for (const id of vaultKeys.keys()) lockVault(id);
    for (const abort of downloadAborts) abort.abort();
    for (const card of uploadCards.value) card.abort.abort();
    uploadForm.cancel();
    catalogAbort?.abort();
    catalogGeneration++;
});
watch(
    [() => usePage().props.auth.user?.id, () => uploadPage.props.offlineScope],
    ([id, scope]) => {
        if (Number(id) !== vaultUserId || (uploadScope && !sameTusScope(uploadScope, scope))) {
            stopScopedUploads();
            previewOpen.value = false;
            for (const abort of downloadAborts) abort.abort();
            for (const key of vaultKeys.keys()) lockVault(key);
        }
    },
    { flush: 'sync' },
);

const canUpload = computed(
    () =>
        sessionUserId.value === vaultUserId &&
        props.connections.some(
            (connection) => connection.id === connectionId.value,
        ),
);
const maxUploadBytes = computed(() =>
    Math.min(
        props.max_upload_bytes,
        props.connections.find(
            (connection) => connection.id === connectionId.value,
        )?.method === 'bot'
            ? 20 * 1024 * 1024
            : props.max_upload_bytes,
    ),
);

const fileInput = ref<HTMLInputElement | null>(null);
const placementInput = ref<HTMLInputElement|null>(null);
const placementFiles = shallowRef<globalThis.File[]>([]);
const placementDirectory = ref<number|null>(null);
const placementScope = ref<string|null>(null);
function closePlacement():void { placementFiles.value=[];placementScope.value=null; }
watch([sessionUserId,uploadScopeRevoked,()=>props.directory?.id,()=>props.filters.telegram_connection_id,()=>props.filters.trash,activeSavedView],closePlacement,{flush:'sync'});
function pickPlacement(event:Event):void {
    const input=event.target as HTMLInputElement;
    const files=Array.from(input.files??[]);input.value='';
    closePlacement();
    if(!folderImportAllowed()||!isUploadScopeActive()||!uploadScope||!files.length)return;
    if(files.length>100){toast.error(t('Placement supports up to 100 files per batch.'));return;}
    placementDirectory.value=props.directory?.id??null;placementScope.value=uploadScope.account;placementFiles.value=files;
}
function enqueuePlacement(files:globalThis.File[],decisions:PlacementDecision[],mode:PlacementMode):void {
    if(!folderImportAllowed()||!isUploadScopeActive()||!uploadScope||placementScope.value!==uploadScope.account||
        placementDirectory.value!==(props.directory?.id??null)||files.length!==placementFiles.value.length||
        files.some((file,i)=>file!==placementFiles.value[i])||decisions.length!==files.length)return;
    const cards:UploadCard[]=[];
    for(const [index,file] of files.entries()){
        const decision=decisions[index];
        const connection=props.connections.find(c=>c.id===decision?.connectionId);
        if(!connection||decision.index!==index||connection.encryption_mode!==mode||
            (mode!=='none'&&!vaultKeys.has(connection.id))||
            decision.bytes!==(mode==='none'?file.size:encryptedSize(file.size))||
            decision.bytes>Math.min(props.max_upload_bytes,connection.method==='bot'?20*1024**2:Infinity)){
            toast.error(t('Upload destination changed. Select the file again.'));return;
        }
        cards.push({connectionId:connection.id,directoryId:placementDirectory.value,encryptionMode:mode,
            archiveScope:uploadScope.account,tus:useTusUpload(props.tus_upload_modes,connection,uploadScope,file.size),
            abort:new AbortController(),key:++uploadKey,name:file.name,progress:0,status:'uploading',file});
    }
    uploadCards.value.push(...cards);closePlacement();void processUploadQueue();
}

const folderInput = ref<HTMLInputElement | null>(null);
const folderImportRequest = shallowRef<AbortController>();
const pendingFolderImport = shallowRef<{ plan: FolderImportPlan; parentId: number | null } | null>(null);
const folderImportBusy = ref(false);
watch([() => props.directory?.id, () => props.filters.telegram_connection_id, () => props.filters.trash], () => {
    folderImportRequest.value?.abort();
    if (pendingFolderImport.value) {
        pendingFolderImport.value = null;
        uploadDestinationOpen.value = false;
    }
});
const uploadDestinationOpen = ref(false);
const uploadDestinationId = ref<number | null>(null);
const pendingUploadFiles = ref<globalThis.File[]>([]);
const isCombinedView = computed(() => !props.filters.telegram_connection_id);
const selectedChatName = computed(() => {
    const chat = props.filter_connections.find(
        (item) => item.id === props.filters.telegram_connection_id,
    );
    return chat?.chat_title || chat?.name || '';
});
function fileChatName(file: FileEntry): string {
    const chat = props.filter_connections.find(
        (item) => item.id === file.connection_id,
    );
    return (
        chat?.chat_title ||
        chat?.name ||
        file.telegram.connection ||
        t('Unknown chat')
    );
}
function openUploadPicker(): void {
    if (activeSavedView.value || props.filters.trash || folderImportBusy.value) return;
    pendingFolderImport.value = null;
    if (isCombinedView.value && props.connections.length > 1) {
        pendingUploadFiles.value = [];
        uploadDestinationId.value = null;
        uploadDestinationOpen.value = true;
        return;
    }
    fileInput.value?.click();
}
function confirmUploadDestination(): void {
    if (!uploadDestinationId.value) return;
    connectionId.value = uploadDestinationId.value;
    uploadDestinationOpen.value = false;
    const folder = pendingFolderImport.value;
    pendingFolderImport.value = null;
    const files = pendingUploadFiles.value;
    pendingUploadFiles.value = [];
    if (folder) {
        void importFolderPlan(folder.plan, folder.parentId);
        return;
    }
    if (files.length) {
        enqueueUploads(files, true);
    } else {
        fileInput.value?.click();
    }
}
const dragging = ref(false);

function folderImportAllowed(): boolean {
    return !activeSavedView.value && !props.filters.trash && !uploadDisposed &&
        !uploadScopeRevoked.value && sessionUserId.value === vaultUserId;
}

function requestFolderImport(plan: FolderImportPlan, parentId: number | null): void {
    if (!folderImportAllowed() || folderImportBusy.value || parentId !== (props.directory?.id ?? null)) return;
    if (isCombinedView.value && props.connections.length > 1) {
        pendingUploadFiles.value = [];
        pendingFolderImport.value = {plan, parentId};
        uploadDestinationId.value = null;
        uploadDestinationOpen.value = true;
        return;
    }
    void importFolderPlan(plan, parentId);
}

function onFolderPicked(event: Event): void {
    const input = event.target as HTMLInputElement;
    try {
        if (input.files?.length) requestFolderImport(folderPlanFromFiles(Array.from(input.files)), props.directory?.id ?? null);
    } catch {
        toast.error(t('Invalid or oversized folder structure.'));
    } finally {
        input.value = '';
    }
}

async function importFolderPlan(plan: FolderImportPlan, parentId: number | null): Promise<void> {
    if (!folderImportAllowed() || folderImportBusy.value || !canUpload.value || parentId !== (props.directory?.id ?? null)) return;
    const connection = selectedConnection.value;
    if (!connection || connection.encryption_mode === 'contents_and_metadata') {
        toast.error(t('Folder import is unavailable for protected metadata.'));
        return;
    }
    if (connection.encryption_mode !== 'none' && !vaultKeys.has(connection.id)) {
        toast.error(t('Unlock the selected connection before uploading.'));
        return;
    }
    const request = new AbortController();
    folderImportRequest.value = request;
    folderImportBusy.value = true;
    const stillCurrent = () => folderImportAllowed() && !request.signal.aborted &&
        (props.directory?.id ?? null) === parentId && selectedConnection.value?.id === connection.id &&
        selectedConnection.value?.encryption_mode === connection.encryption_mode &&
        (connection.encryption_mode === 'none' || vaultKeys.has(connection.id));
    try {
        const response = await fetch(directoriesRoutes.importMethod.url(), {
            method: 'POST',
            headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrfToken()},
            body: JSON.stringify({parent_id: parentId, paths: plan.paths}),
            signal: request.signal,
        });
        if (!response.ok) throw new Error('Folder import failed');
        const body = await response.json() as {directories: {path: string; id: number}[]};
        if (!stillCurrent()) return;
        const ids = new Map(body.directories.map(item => [item.path, item.id]));
        if (plan.paths.some(path => !Number.isSafeInteger(ids.get(path)) || ids.get(path)! < 1)) throw new Error('Folder mapping incomplete');
        const destinations = new Map(plan.files.map(item => [item.file, item.directory === null ? parentId : ids.get(item.directory)!]));
        enqueueUploads(plan.files.map(item => item.file), true, destinations);
        refetch();
        toast.success(t('Folder structure imported'));
    } catch {
        if (stillCurrent()) toast.error(t('Could not import folders'));
    } finally {
        if (folderImportRequest.value === request) {
            folderImportRequest.value = undefined;
            folderImportBusy.value = false;
        }
    }
}


// Archive extraction is always tied to its source folder and plaintext chat,
// never the currently selected chat or a mutable upload picker.
async function enqueueArchivePlan(plan: FolderImportPlan, source: {id:number;directory_id:number|null;connection_id:number|null}, signal: AbortSignal): Promise<number> {
    const id = source.connection_id;
    const parentId = source.directory_id;
    const currentConnection = () => props.connections.find(connection => connection.id === id && connection.encryption_mode === 'none');
    const check = () => {
        signal.throwIfAborted();
        if (archiveFileId.value !== source.id || !folderImportAllowed() || !isUploadScopeActive() || !currentConnection()) throw new Error('Archive destination unavailable');
    };
    check();
    const connection = currentConnection()!;
    const archiveScope = offlineScopeHeaders(vaultUserId)['X-Roxifile-Offline-Scope'];
    if (!archiveScope) throw new Error('Archive account scope unavailable');
    const max = Math.min(props.max_upload_bytes, connection.method === 'bot' ? 20 * 1024 * 1024 : props.max_upload_bytes);
    if (plan.files.some(item => item.file.size > max)) throw new Error('Extracted file exceeds upload limit');
    let ids = new Map<string, number>();
    if (plan.paths.length) {
        const response = await fetch(directoriesRoutes.importMethod.url(), {
            method:'POST', headers:{Accept:'application/json','Content-Type':'application/json','X-XSRF-TOKEN':csrfToken(),'X-Roxifile-Offline-Scope':archiveScope},
            body:JSON.stringify({parent_id:parentId,paths:plan.paths}),signal,redirect:'error',
        });
        if(!response.ok) throw new Error('Folder import failed');
        const result = await response.json() as {directories:{path:string;id:number}[]};
        ids = new Map(result.directories.map(item=>[item.path,item.id]));
        if(plan.paths.some(path=>!Number.isSafeInteger(ids.get(path)) || ids.get(path)!<1))throw new Error('Folder mapping incomplete');
    }
    check();
    const destinations = new Map(plan.files.map(item=>[item.file,item.directory===null?parentId:ids.get(item.directory)!]));
    if([...destinations.values()].some(value=>value!==null&&(!Number.isSafeInteger(value)||value<1)))throw new Error('Invalid destination mapping');
    const cards = plan.files.map(({file})=>({
        connectionId:connection.id,directoryId:destinations.get(file)!,encryptionMode:'none',archiveScope,
        tus:useTusUpload(props.tus_upload_modes,connection,uploadScope,file.size),
        abort:new AbortController(),key:++uploadKey,name:file.name,progress:0,status:'uploading' as const,file,
    }));
    check();
    uploadCards.value.push(...cards);
    void processUploadQueue();
    refetch();
    toast.success(t('Archive extraction queued'));
    return cards.length;
}

function enqueueUploads(
    list: FileList | globalThis.File[] | null,
    destinationChosen = false,
    directories?: Map<globalThis.File, number | null>,
): void {
    if (activeSavedView.value) return;
    if (
        list &&
        list.length &&
        isCombinedView.value &&
        props.connections.length > 1 &&
        !destinationChosen
    ) {
        pendingFolderImport.value = null;
        pendingUploadFiles.value = Array.from(list);
        uploadDestinationId.value = null;
        uploadDestinationOpen.value = true;
        return;
    }
    if (!list || !canUpload.value) {
        if (!canUpload.value) {
            toast.error(
                'Open Storage Chats and connect a Telegram group or channel before uploading.',
            );
        }

        return;
    }

    for (const file of Array.from(list)) {
        if (
            (selectedConnection.value?.encryption_mode !== 'none'
                ? encryptedSize(file.size)
                : file.size) > maxUploadBytes.value
        ) {
            toast.error(
                `${file.name}: maximum upload size is ${formatSize(maxUploadBytes.value)}.`,
            );
            continue;
        }
        if (tusModeEnabled(props.tus_upload_modes, selectedConnection.value, file.size)) {
            try { if (!uploadScope) throw new Error('Missing scope'); checkUploadScope(uploadScope); }
            catch { toast.error(t('Browser upload recovery storage unavailable')); continue; }
        }
        uploadCards.value.push({
            connectionId: connectionId.value,
            directoryId: directories?.has(file) ? directories.get(file)! : (props.directory?.id ?? null),
            encryptionMode: selectedConnection.value?.encryption_mode,
            tus: useTusUpload(props.tus_upload_modes, selectedConnection.value, uploadScope, file.size),
            abort: new AbortController(),
            key: ++uploadKey,
            name: file.name,
            progress: 0,
            status: 'uploading',
            file,
        });
    }

    processUploadQueue();
}

// JSON endpoint — standalone HTTP, not an Inertia visit.
const uploadForm = useHttp({
    file: null as globalThis.File | null,
    connection_id: 0,
    directory_id: null as number | null,
    encrypted: false,
    plaintext_mime: null as string | null,
    protected_metadata: null as MetadataEnvelope | null,
});

let activeUpload: number | null = null;
async function processUploadQueue(): Promise<void> {
    if (uploadDisposed || uploadScopeRevoked.value || sessionUserId.value !== vaultUserId) return;
    const next = uploadCards.value.find((c) => c.status === 'uploading');

    if (!next || uploading) {
        return;
    }

    if (next.archiveScope && (!isUploadScopeActive() || browserAccountScope(vaultUserId) !== next.archiveScope)) {
        next.status = 'failed';
        next.error = t('Transfer no longer available');
        void processUploadQueue();
        return;
    }
    uploading = true;
    activeUpload = next.key;
    if (next.tus) {
        const task = runTusCard(next);
        tusTask = task;
        try { await task; }
        finally {
            if (tusTask === task) tusTask = null;
            activeUpload = null;
            uploading = false;
            if (!uploadDisposed) void processUploadQueue();
        }
        return;
    }
    let staged: StagedFile | undefined;
    const connection = props.connections.find(
        (item) => item.id === next.connectionId,
    );
    const encrypted = connection?.encryption_mode !== 'none';
    const protectedMetadata =
        connection?.encryption_mode === 'contents_and_metadata';
    const storageName = protectedMetadata
        ? crypto.randomUUID()
        : next.file.name;
    let metadata: MetadataEnvelope | null = null;
    try {
        if (!connection)
            throw new Error('The selected connection is no longer available.');
        if (next.encryptionMode !== connection.encryption_mode)
            throw new Error(t('Upload destination changed. Select the file again.'));
        if (encrypted) {
            const key = vaultKeys.get(next.connectionId);
            if (!key)
                throw new Error(
                    'Unlock the selected connection before uploading.',
                );
            if (protectedMetadata)
                metadata = await encryptMetadata(
                    {
                        name: next.file.name,
                        mime: next.file.type || 'application/octet-stream',
                        tags: [],
                        description: '',
                    },
                    key,
                    { userId: vaultUserId, connectionId: next.connectionId },
                    storageName,
                );
            staged = await encryptFile(
                next.file,
                key,
                { userId: vaultUserId, connectionId: next.connectionId },
                next.abort.signal,
            );
        }
        next.abort.signal.throwIfAborted();
    } catch (error) {
        await staged?.dispose();
        next.status = 'failed';
        next.error =
            error instanceof Error ? error.message : 'Local encryption failed.';
        uploading = false;
        activeUpload = null;
        void processUploadQueue();
        return;
    }
    uploadForm.file = next.file;
    if (staged)
        uploadForm.file = new globalThis.File([staged.file], storageName, {
            type: 'application/octet-stream',
        });
    uploadForm.encrypted = encrypted;
    uploadForm.protected_metadata = metadata;
    uploadForm.plaintext_mime =
        encrypted && !protectedMetadata
            ? next.file.type || 'application/octet-stream'
            : null;
    uploadForm.connection_id = next.connectionId;
    uploadForm.directory_id = next.directoryId;

    uploadForm.post(filesRoutes.upload.url(), {
        ...(next.archiveScope ? {headers: {'X-Roxifile-Offline-Scope': next.archiveScope}} : {}),
        onSuccess: (response) => {
            const result = response as { operation_id: number; status: string };
            uploadTracker.attach(next, result.operation_id);
            uploadTracker.record(
                {
                    ...result,
                    progress: result.status === 'completed' ? 100 : 0,
                },
                uploadCards.value,
            );
            refetch();
        },
        onError: (errors) => {
            next.status = 'failed';
            next.error =
                errors.file ?? errors.connection_id ?? 'Upload failed.';
        },
        onProgress: (progress) => {
            if (progress?.percentage !== undefined) {
                next.progress = Math.round(progress.percentage);
            }
        },
        onFinish: () => {
            void staged?.dispose();
            uploadForm.file = null;
            uploadForm.protected_metadata = null;
            activeUpload = null;
            uploading = false;
            processUploadQueue();
        },
    });
}

async function runTusCard(card: UploadCard): Promise<void> {
    let staged: StagedFile | undefined;
    let registrationStarted = false;
    const signal = card.abort.signal;
    let receiptId = card.tusId;
    try {
        const {client,recovery} = scopedTus();
        let row = receiptId ? localTus.get(receiptId) : undefined;
        if (receiptId && !row) throw new Error('Missing local transfer');
        if (!row) {
            if (props.tus_admission_paused) throw new TusIngressError(503, true);
            const connection = props.connections.find(item => item.id === card.connectionId);
            if (!connection || connection.encryption_mode !== card.encryptionMode ||
                !useTusUpload(props.tus_upload_modes,connection,uploadScope,card.file.size))
                throw new Error(t('Upload destination changed. Select the file again.'));
            const mode = connection.encryption_mode as TusUploadMode;
            const protectedMetadata = mode === 'contents_and_metadata';
            const name = protectedMetadata ? crypto.randomUUID() : card.file.name;
            let metadata: MetadataEnvelope | null = null;
            if (mode !== 'none') {
                const key = vaultKeys.get(connection.id);
                if (!key) throw new Error(t('Upload destination changed. Select the file again.'));
                if (protectedMetadata) metadata = await encryptMetadata({
                    name:card.file.name, mime:card.file.type || 'application/octet-stream', tags:[], description:'',
                },key,{userId:vaultUserId,connectionId:connection.id},name);
                if (!uploadScope) throw new Error('Missing upload scope');
                const scope = uploadScope;
                staged = await encryptFile(card.file,key,{userId:vaultUserId,connectionId:connection.id},signal,
                    {scope,check:()=>checkUploadScope(scope)});
            }
            signal.throwIfAborted();
            const source = staged?.file ?? card.file;
            registrationStarted = true;
            const receipt = await client.create(source,{
                connectionId:connection.id, directoryId:card.directoryId, filename:name, mode,
                metadata, plaintextMime:mode === 'contents' ? card.file.type || 'application/octet-stream' : null,
            },signal);
            receiptId = receipt.id;
            card.tusId = receiptId;
            row = {receipt,source,staged,connectionId:connection.id,phase:'uploading'};
            localTus.set(receiptId,row);
            staged = undefined;
            // Do not retain the plaintext File once encrypted registration is done.
            if (receipt.encrypted) {
                card.file = new File([], 'protected');
                card.name = '';
            }
            tusRevision.value++;
            try {
                // Keep the receipt even if the user pauses the slower
                // ciphertext copy. Exact source reselection remains required
                // if that copy cannot be committed.
                await recovery.save(receipt);
                if (receipt.encrypted) {
                    const persisted = await recovery.save(receipt,source,signal);
                    if (persisted && (persisted !== source || source.size > TUS_RECOVERY_OPFS_THRESHOLD)) {
                        // Only switch after the verified OPFS pointer commits.
                        // Dispose releases the staging locks. An adopted source
                        // remains in place; a copied staging source is deleted.
                        checkUploadScope(uploadScope!);
                        const oldStage = row.staged;
                        row = {...row,source:persisted,staged:undefined};
                        patchLocalTus(receiptId,{source:persisted,staged:undefined});
                        await oldStage?.dispose();
                    }
                }
            } catch {
                if (!signal.aborted) {
                    patchLocalTus(receiptId,{error:'Browser upload recovery storage unavailable'});
                    toast.warning(t('Browser upload recovery storage unavailable'));
                }
            }
        }
        if (!receiptId || !row) throw new Error('Missing local transfer');
        if (!uploadScope) throw new Error('Missing scope');
        checkUploadScope(uploadScope);
        let source = row.source;
        if (!source && row.receipt.encrypted) {
            patchLocalTus(receiptId,{phase:'checking'});
            source = await recovery.source(row.receipt,signal);
        }
        signal.throwIfAborted();
        if (!source) {
            patchLocalTus(receiptId,{phase:'source_required'});
            card.status = 'failed';
            return;
        }
        if (row.receipt.encrypted) {
            const header = await tusCiphertextHeader(source);
            const id = Number(new DataView(header.buffer,header.byteOffset,header.byteLength).getBigUint64(48));
            card.connectionId = id;
            patchLocalTus(receiptId,{connectionId:id});
            if (!vaultKeys.has(id)) {
                patchLocalTus(receiptId,{phase:'paused',error:'Unlock the selected connection before resuming.'});
                card.status = 'failed';
                return;
            }
        }
        signal.throwIfAborted();
        patchLocalTus(receiptId,{source,phase:'uploading',reconnect:false});
        await withTusReceiptLock(uploadScope.account,receiptId,signal,async () => {
            await client.resume(row!.receipt,source!,signal,offset => {
                card.progress = Math.floor(offset / row!.receipt.length * 100);
            }, until => patchLocalTus(receiptId!,{phase:until ? 'backpressure' : 'uploading',retryAt:until ?? undefined}));
            // Only browser ingress completed. Telegram status stays server-owned.
            card.status = 'done';
            await releaseTus(receiptId!);
        });
        tusRevision.value++;
        if (!uploadDisposed && !uploadScopeRevoked.value) toast.success(t('Browser upload complete; waiting for Telegram'));
    } catch (error) {
        card.status = 'failed';
        if (receiptId && localTus.has(receiptId)) {
            const current = localTus.get(receiptId)!;
            const paused = signal.aborted;
            const reconnect = current.reconnect || (!paused && error instanceof TypeError && !navigator.onLine);
            patchLocalTus(receiptId,{
                phase:paused || reconnect ? 'paused' : 'failed', reconnect,
                ...(error instanceof Error && error.message === 'Upload source does not match' ? {source:undefined} : {}),
                error:paused ? undefined : error instanceof Error && error.message === 'Upload source does not match'
                    ? 'Upload source does not match the original file.'
                    : browserTransferError(error instanceof TusIngressError ? error.status : undefined),
            });
            tusRevision.value++;
            if (!paused && !reconnect && !uploadDisposed && !uploadScopeRevoked.value) toast.error(t('Browser transfer needs attention'));
        } else if (!signal.aborted) {
            card.error = error instanceof TusIngressError && error.admissionPaused
                ? t('New resumable uploads are paused. Refresh before selecting a new file.')
                : registrationStarted ? t('Upload registration not confirmed. Check Transfer Manager before starting again.')
                : t('Upload destination changed. Select the file again.');
        }
    } finally {
        await staged?.dispose();
        if (card.tusId) {
            uploadCards.value = uploadCards.value.filter(item => item.key !== card.key);
            // The online event may arrive before the previous abort settles.
            if (localTus.get(card.tusId)?.reconnect && navigator.onLine) resumeTus(card.tusId);
        }
    }
}
async function releaseTus(id: string) {
    const row = localTus.get(id);
    if (!row) return;
    localTus.delete(id);
    await row.staged?.dispose();
    try { await scopedTus().recovery.remove(row.receipt); }
    catch {
        if (!uploadDisposed) toast.warning(t('Browser upload recovery storage unavailable'));
    }
}
let checkingRecovery = false;
let lastRecoverySweep = 0;
async function sweepTusRecovery(rows: {id:string}[], truncated: boolean) {
    if (checkingRecovery || truncated || !uploadScope || uploadDisposed || uploadScopeRevoked.value || Date.now() - lastRecoverySweep < 60000) return;
    checkingRecovery = true;
    lastRecoverySweep = Date.now();
    const seen = new Set(rows.map(row => row.id));
    const abort = new AbortController();
    try {
        const {client} = scopedTus();
        // Bound each sweep. HEAD 410 explicitly retires the receipt.
        // A 404 can also mean the feature was disabled; only discard such
        // a receipt after its server-issued expiry. Other conflicts retain it.
        for (const [id,row] of [...localTus].filter(([id]) => !seen.has(id) && !uploadCards.value.some(card => card.tusId === id)).slice(0,8)) {
            try {
                await withTusReceiptLock(uploadScope.account,id,abort.signal,async () => {
                    try {
                        if (await client.head(row.receipt,abort.signal) === row.receipt.length) await releaseTus(id);
                    } catch (error) {
                        if (error instanceof TusIngressError && (error.status === 410 ||
                            (error.status === 404 && row.receipt.expiresAt && Date.parse(row.receipt.expiresAt) <= Date.now()))) await releaseTus(id);
                    }
                });
            } catch { /* another tab or scope change: leave recovery alone */ }
        }
    } finally { checkingRecovery = false; }
}
let lastStagingSweep = 0;
function sweepTusStaging() {
    if (!uploadScope || !isUploadScopeActive() || Date.now()-lastStagingSweep < 15*60*1000) return;
    lastStagingSweep = Date.now();
    const scope = uploadScope;
    void collectTusStaging({scope,check:()=>checkUploadScope(scope)},async name=>
        (await scopedTus().recovery.referencedStages()).has(name)).catch(()=>{});
}
async function restoreTus() {
    if (!props.tus_transfers_enabled || !uploadScope || uploadScopeRevoked.value) return;
    try {
        const receipts = await scopedTus().recovery.list();
        // The list has verified the authenticated scope. GC failure must not
        // prevent receipt recovery.
        sweepTusStaging();
        for (const receipt of receipts) {
            checkUploadScope(uploadScope);
            if (!localTus.has(receipt.id)) localTus.set(receipt.id,{
                receipt,phase:receipt.encrypted ? 'paused' : 'source_required',
            });
        }
    } catch {
        // Monitoring remains usable without local recovery storage.
    }
}
function resumeTus(id: string, source?: File) {
    const row = localTus.get(id);
    if (!row || uploadDisposed || !uploadScope ||
        ['queued','uploading','checking','backpressure'].includes(row.phase) ||
        uploadCards.value.some(card => card.tusId === id)) return;
    try { checkUploadScope(uploadScope); } catch { return; }
    patchLocalTus(id,{...(source ? {source} : {}),phase:'queued',error:undefined,reconnect:false});
    uploadCards.value.push({
        connectionId:row.connectionId ?? 0,directoryId:null,abort:new AbortController(),
        key:++uploadKey,name:'',progress:0,status:'uploading',file:new File([], 'resume'),
        tus:true,tusId:id,
    });
    void processUploadQueue();
}
async function pauseTus(id: string, reconnect = false) {
    const card = uploadCards.value.find(item => item.tusId === id);
    if (!card || !localTus.has(id)) return;
    patchLocalTus(id,{phase:'paused',reconnect,error:undefined,retryAt:undefined});
    card.abort.abort();
    if (activeUpload === card.key) await tusTask;
    else uploadCards.value = uploadCards.value.filter(item => item.key !== card.key);
}
function disconnectTusUploads() {
    for (const [id,row] of localTus) if (['uploading','checking','backpressure'].includes(row.phase)) void pauseTus(id,true);
}
function reconnectTusUploads() {
    for (const [id,row] of localTus) if (row.reconnect && row.phase === 'paused') resumeTus(id);
}
function onTusSnapshot(rows: {id:string; received:number; length:number; encrypted:boolean}[], truncated: boolean) {
    sweepTusStaging();
    for (const item of rows) {
        const row = localTus.get(item.id);
        if (row && item.received === item.length && item.length === row.receipt.length &&
            item.encrypted === row.receipt.encrypted &&
            !uploadCards.value.some(card => card.tusId === item.id) && uploadScope) {
            void withTusReceiptLock(uploadScope.account,item.id,new AbortController().signal,()=>releaseTus(item.id)).catch(()=>{});
        }
    }
    void sweepTusRecovery(rows,truncated).catch(() => {});
}
onMounted(() => {
    uploadScopeReady.value = isUploadScopeActive();
    void restoreTus();
    window.addEventListener('online',reconnectTusUploads);
    window.addEventListener('offline',disconnectTusUploads);
});

function retryUpload(card: UploadCard): void {
    // Registration has no idempotency key: never replay an uncertain POST.
    if (card.tus) return;
    const retryMode = uploadRetryMode(card);
    if (retryMode === 'blocked') return;
    if (retryMode === 'operation' && card.operationId !== undefined) {
        controlOperation(card.operationId, 'retry');
        return;
    }

    uploadAgainFromBrowser(card);
}

function uploadAgainFromBrowser(card: UploadCard): void {
    if (card.tus) return;
    card.operationId = undefined;
    card.canRetryOperation = undefined;
    card.needsReview = false;
    card.status = 'uploading';
    card.abort = new AbortController();
    card.progress = 0;
    card.error = undefined;
    processUploadQueue();
}

function dismissUpload(card: UploadCard): void {
    if (card.tus && (card.tusId || activeUpload === card.key)) return;
    card.abort.abort();
    if (activeUpload === card.key) uploadForm.cancel();
    if (card.operationId !== undefined && card.status === 'processing')
        controlOperation(card.operationId, 'cancel');
    uploadCards.value = uploadCards.value.filter((c) => c.key !== card.key);
}

// ── Realtime updates (spec §34-35) ──────────────────────────────────

function refetch(): void {
    router.reload({
        only: [
            'files',
            'directories',
            'organization',
            'operations',
            'active_saved_view',
            'saved_view_unavailable',
        ],
        onSuccess: () => {
            void refreshTagOptions();
        },
    });
}

useTelegramEvents({
    onUploadProgress: (event) => uploadTracker.record(event, uploadCards.value),
    onUploadCompleted: (event) => {
        uploadTracker.record(event, uploadCards.value);
        refetch();
    },
    onUploadFailed: (event) => {
        uploadTracker.record(event, uploadCards.value);
        refetch();
    },
    onDeleteCompleted: () => refetch(),
});

// ── New folder / rename / move ──────────────────────────────────────

const newFolderOpen = ref(false);
const folderTagOpen = ref(false);
const folderTagTarget = ref<DirectoryEntry | null>(null);
const folderTagSearch = ref('');
const folderTagForm = useHttp({ tag_ids: [] as number[] });
const folderTagOptions = computed(() => {
    const query = folderTagSearch.value.trim().toLocaleLowerCase();
    return tagOptions.value.filter(
        (tag) =>
            !query ||
            [tag.name, ...(tag.aliases ?? [])].some((name) =>
                name.toLocaleLowerCase().includes(query),
            ),
    );
});
async function openFolderTags(folder: DirectoryEntry): Promise<void> {
    folderTagTarget.value = folder;
    folderTagSearch.value = '';
    folderTagForm.reset();
    folderTagForm.tag_ids = folder.tags.map((tag) => tag.id);
    folderTagOpen.value = true;
    await refreshTagOptions();
}
function saveFolderTags(): void {
    if (!folderTagTarget.value) return;
    folderTagForm.put(
        updateDirectoryTags({ directory: folderTagTarget.value.id }).url,
        {
            onSuccess: () => {
                folderTagOpen.value = false;
                toast.success(t('Folder tags saved'));
                refetch();
            },
        },
    );
}
const newFolderForm = useHttp({ name: '', parent_id: null as number | null });

function openNewFolder(): void {
    if (activeSavedView.value) return;
    newFolderForm.reset();
    newFolderForm.parent_id = props.directory?.id ?? null;
    newFolderOpen.value = true;
}

function createFolder(): void {
    newFolderForm.post(directoriesRoutes.store.url(), {
        onSuccess: () => {
            newFolderOpen.value = false;
            toast.success('Folder created');
            refetch();
        },
    });
}

type EntryKind = 'file' | 'directory';

const renameOpen = ref(false);
const renameTarget = ref<{
    id: number;
    name: string;
    metadata_protected?: boolean;
} | null>(null);
const renameKind = ref<EntryKind>('file');
const renameForm = useHttp({ name: '' });

function openRename(
    entry: { id: number; name: string },
    kind: EntryKind,
): void {
    renameTarget.value = entry;
    renameKind.value = kind;
    renameForm.name = entry.name;
    renameOpen.value = true;
}

async function submitRename(): Promise<void> {
    const target = renameTarget.value;

    if (!target) {
        return;
    }

    const protectedFile =
        renameKind.value === 'file'
            ? privateCatalog.value.find(
                  (file) => file.id === target.id && file.metadata_protected,
              )
            : undefined;
    if (target.metadata_protected && !protectedFile) {
        toast.error('Unlock and authenticate this file before renaming it.');
        return;
    }
    if (protectedFile) {
        if (
            await saveProtectedMetadata(protectedFile, {
                name: renameForm.name,
            })
        )
            renameOpen.value = false;
        return;
    }
    const url =
        renameKind.value === 'file'
            ? filesRoutes.rename({ file: target.id }).url
            : directoriesRoutes.rename({ directory: target.id }).url;

    renameForm.patch(url, {
        onSuccess: () => {
            renameOpen.value = false;
            refetch();
        },
    });
}

const moveOpen = ref(false);
let moveDialogGeneration = 0;
const bulkMoveIds = ref<number[]>([]);
const bulkMoveForm = useHttp({ file_ids: [] as number[], directory_id: null as number | null });
const bulkRenameOpen = ref(false);
const bulkRenameForm = useHttp({ entries: [] as { id: number; expected_name: string; name: string }[] });
const canBulkRename = computed(() => {
    const files = fileListing.value.data.filter(file => selectedIds.value.includes(file.id));
    return selectedIds.value.length > 0 && selectedIds.value.length <= 100
        && files.length === selectedIds.value.length && files.every(file => !file.metadata_protected);
});

function openBulkRename(): void {
    if (!canBulkRename.value) return;
    bulkRenameForm.clearErrors();
    bulkRenameForm.entries = fileListing.value.data
        .filter(file => selectedIds.value.includes(file.id))
        .map(file => ({ id: file.id, expected_name: file.name, name: file.name }));
    bulkRenameOpen.value = true;
}

function submitBulkRename(): void {
    if (bulkRenameForm.processing || !bulkRenameForm.entries.length) return;
    bulkRenameForm.post(filesRoutes.bulkRename.url(), {
        onSuccess: () => {
            bulkRenameOpen.value = false;
            bulkRenameForm.entries = [];
            selectedIds.value = [];
            toast.success(t('Selected files renamed'));
            refetch();
        },
    });
}

const copyMode = ref(false);
const copyForm = useHttp({
    directory_id: null as number | null,
    name: '',
    request_id: '',
});
const moveTarget = ref<{ id: number; name: string } | null>(null);
const moveKind = ref<EntryKind>('file');
const moveDirectoryId = ref<number | null>(null);
const moveForm = useHttp({
    directory_id: null as number | null,
    parent_id: null as number | null,
});
const allDirectories = ref<{ id: number; name: string; path: string }[]>([]);

async function openMove(
    entry: { id: number; name: string },
    kind: EntryKind,
    copying = false,
): Promise<void> {
    const file =
        kind === 'file'
            ? fileListing.value.data.find((item) => item.id === entry.id)
            : undefined;
    if (copying && (file?.encryption_header || file?.metadata_protected)) {
        toast.error(
            'Encrypted copies are not supported. Download and encrypt a new file on your device.',
        );
        return;
    }
    const generation = ++moveDialogGeneration;
    bulkMoveIds.value = [];
    copyMode.value = copying;
    if (copying) {
        copyForm.name = entry.name;
        copyForm.request_id = crypto.randomUUID();
    }
    moveTarget.value = entry;
    moveKind.value = kind;
    moveDirectoryId.value = props.directory?.id ?? null;

    if (await loadMoveDirectories(generation)) moveOpen.value = true;
}

async function loadMoveDirectories(generation: number): Promise<boolean> {
    allDirectories.value = [];
    try {
        const response = await fetch(directoriesRoutes.index.url(), {
            headers: { Accept: 'application/json' },
        });
        if (!response.ok) throw new Error('Unavailable');
        const body = (await response.json()) as {
            directories: { id: number; name: string; path: string }[];
        };
        if (generation !== moveDialogGeneration || sessionUserId.value !== vaultUserId) return false;
        allDirectories.value = body.directories;
        return true;
    } catch {
        if (generation === moveDialogGeneration) toast.error(t('Could not load destination folders'));
        return false;
    }
}

async function openBulkMove(): Promise<void> {
    if (!selectedIds.value.length || selectedIds.value.length > 100) return;
    const generation = ++moveDialogGeneration;
    const ids = [...selectedIds.value];
    bulkMoveForm.clearErrors();
    copyMode.value = false;
    moveTarget.value = null;
    moveDirectoryId.value = props.directory?.id ?? null;
    if (!await loadMoveDirectories(generation)) return;
    if (ids.length !== selectedIds.value.length || ids.some(id => !selectedIds.value.includes(id))) return;
    bulkMoveIds.value = ids;
    moveOpen.value = true;
}

function submitMove(): void {
    if (bulkMoveIds.value.length) {
        if (bulkMoveForm.processing) return;
        const expectedCount = bulkMoveIds.value.length;
        bulkMoveForm.file_ids = [...bulkMoveIds.value];
        bulkMoveForm.directory_id = moveDirectoryId.value;
        bulkMoveForm.post(filesRoutes.bulkMove.url(), {
            onSuccess: (response) => {
                const moved = (response as { moved?: number })?.moved;
                if (typeof moved === 'number' && moved < expectedCount) {
                    toast.error(t('Some selected files were unavailable'));
                } else {
                    toast.success(t('Selected files moved'));
                }
                moveOpen.value = false;
                bulkMoveIds.value = [];
                selectedIds.value = [];
                refetch();
            },
            onHttpException: () => {
                toast.error(t('Could not move selected files'));
                return false;
            },
        });
        return;
    }
    const target = moveTarget.value;

    if (!target) {
        return;
    }

    if (copyMode.value) {
        copyForm.directory_id = moveDirectoryId.value;
        copyForm.post(filesRoutes.copy({ file: target.id }).url, {
            onSuccess: () => {
                moveOpen.value = false;
                toast.info('Copy queued');
                refetch();
            },
            onHttpException: (response) => {
                toast.error(
                    (response.data as { message?: string })?.message ??
                        'Copy could not be started.',
                );
                return false;
            },
        });
        return;
    }
    moveForm.directory_id = moveDirectoryId.value;
    moveForm.parent_id = moveDirectoryId.value;

    const url =
        moveKind.value === 'file'
            ? filesRoutes.move({ file: target.id }).url
            : directoriesRoutes.move({ directory: target.id }).url;

    moveForm.patch(url, {
        onSuccess: () => {
            moveOpen.value = false;
            toast.success('Moved');
            refetch();
        },
    });
}

const zipRequest = shallowRef<AbortController>();
const zipProgress = ref({done: 0, total: 0});
const zipSelection = computed(() => {
    const files = fileListing.value.data.filter(file => selectedIds.value.includes(file.id));
    if (!files.length || files.length !== selectedIds.value.length || files.length > ZIP_COLLECTION_MAX_FILES ||
        files.some(file => file.status !== 'uploaded' || file.encryption_header || file.metadata_protected ||
            file.encryption_mode !== 'none' || !Number.isSafeInteger(file.size) || file.size < 0) ||
        files.reduce((total, file) => total + file.size, 0) > ZIP_COLLECTION_MAX_BYTES) return [];
    return files;
});

async function downloadSelectedZip(): Promise<void> {
    if (zipRequest.value || !zipSelection.value.length || sessionUserId.value !== vaultUserId) return;
    const files = zipSelection.value.map(file => ({id: file.id, name: file.name, size: file.size}));
    const request = new AbortController();
    const epoch = browserLogoutEpoch(vaultUserId);
    zipRequest.value = request;
    downloadAborts.add(request);
    zipProgress.value = {done: 0, total: files.length};
    const check = () => {
        request.signal.throwIfAborted();
        if (sessionUserId.value !== vaultUserId || browserLogoutEpoch(vaultUserId) !== epoch || uploadDisposed) {
            throw new Error('Account changed');
        }
    };
    try {
        const entries: ZipEntry[] = [];
        for (const file of files) {
            check();
            const signal = AbortSignal.any([request.signal, AbortSignal.timeout(300_000)]);
            const url = await preparedDownloadUrl(file.id, signal, false, null);
            check();
            const response = await fetch(url, {signal, cache: 'no-store', redirect: 'error'});
            const bytes = await readZipEntry(response, file.size, signal);
            check();
            entries.push({name: file.name, bytes});
            zipProgress.value.done++;
        }
        check();
        const blob = buildZipCollection(entries);
        check();
        const url = URL.createObjectURL(blob);
        const release = () => { URL.revokeObjectURL(url); exportedDownloads.delete(release); };
        exportedDownloads.add(release);
        const anchor = document.createElement('a');
        anchor.href = url;
        anchor.download = 'RoxiFile.zip';
        document.body.appendChild(anchor);
        anchor.click();
        anchor.remove();
        setTimeout(release, 60_000);
        toast.success(t('ZIP download started'));
    } catch {
        if (!request.signal.aborted && sessionUserId.value === vaultUserId) toast.error(t('Could not download ZIP. No partial archive was saved.'));
    } finally {
        downloadAborts.delete(request);
        zipRequest.value = undefined;
    }
}

const selectedIds = ref<number[]>([]);
const selectablePageIds = computed(() =>
    fileListing.value.data.map((file) => file.id),
);
const allPageFilesSelected = computed(
    () =>
        selectablePageIds.value.length > 0 &&
        selectablePageIds.value.every((id) => selectedIds.value.includes(id)),
);
const somePageFilesSelected = computed(() =>
    selectablePageIds.value.some((id) => selectedIds.value.includes(id)),
);

function togglePageSelection(checked: boolean): void {
    const pageIds = new Set(selectablePageIds.value);
    selectedIds.value = checked
        ? [...new Set([...selectedIds.value, ...pageIds])]
        : selectedIds.value.filter((id) => !pageIds.has(id));
}

const bulkTagOpen = ref(false);
const bulkTagDraft = ref('');

const {busy:organizationBusy, submit:submitOrganization, account:organizationAccount}=usePersonalOrganization();
const organization=computed(()=>props.organization??emptyOrganization());
const collectionFileIds=ref<number[]>([]);
const starredFiles=computed(()=>new Set(organization.value.starred_file_ids));
const starredDirectories=computed(()=>new Set(organization.value.starred_directory_ids));
const pinnedDirectories=computed(()=>new Set(organization.value.pins.map(folder=>folder.id)));
const canOrganizeSelected=computed(()=>{
    const ids=selectedIds.value;
    const rows=fileListing.value.data.filter(file=>ids.includes(file.id));
    return !props.filters.trash&&ids.length>0&&ids.length<=100&&rows.length===ids.length&&rows.every(canOrganizeFile);
});
const allSelectedStarred=computed(()=>canOrganizeSelected.value&&selectedIds.value.every(id=>starredFiles.value.has(id)));
watch([organizationAccount,()=>props.directory?.id,()=>props.filters.telegram_connection_id,()=>props.filters.trash,activeSavedView,()=>fileListing.value.current_page],()=>{collectionFileIds.value=[];},{flush:'sync'});
async function organize(command:OrganizationCommand):Promise<boolean>{
    const account=organizationAccount.value;
    const ok=await submitOrganization(command);
    if(organizationAccount.value!==account)return false;
    if(ok)router.reload({only:['organization']});
    else toast.error(t('Could not update personal organization. Refresh and try again.'));
    return ok;
}
function toggleFileFavorite(file:FileEntry):void{
    if(!props.filters.trash&&canOrganizeFile(file))void organize({operation:'star_files',file_ids:[file.id],enabled:!starredFiles.value.has(file.id)});
}
function toggleFolderMark(dir:DirectoryEntry, operation:'star_directory'|'pin_directory'):void{
    if(props.filters.trash||dir.purging)return;
    const marked=operation==='star_directory'?starredDirectories.value.has(dir.id):pinnedDirectories.value.has(dir.id);
    void organize({operation,directory_id:dir.id,enabled:!marked});
}
function toggleSelectedFavorites():void{
    if(canOrganizeSelected.value)void organize({operation:'star_files',file_ids:[...selectedIds.value],enabled:!allSelectedStarred.value});
}
function openCollection(files:FileEntry[]):void{
    if(!props.filters.trash&&files.length>0&&files.length<=100&&files.every(canOrganizeFile))collectionFileIds.value=files.map(file=>file.id);
}
function openSelectedCollection():void{
    if(canOrganizeSelected.value)openCollection(fileListing.value.data.filter(file=>selectedIds.value.includes(file.id)));
}
function recordRecentFile(file:FileEntry):void{
    if(!props.filters.trash&&canOrganizeFile(file))void submitOrganization({operation:'record_open',file_ids:[file.id]},true);
}


const selectionAnchor = ref<number | null>(null);
watch(selectedIds, ids => { if (!ids.length) selectionAnchor.value = null; }, {flush:'sync'});
const focusedEntry = ref<EntryKey | null>(null);
const contextEntry = ref<EntryKey | null>(null);
const listingRegion = ref<HTMLElement | null>(null);
function entryKey(kind: 'f' | 'd', id: number): EntryKey { return `${kind}:${id}`; }
const entryKeys = computed<EntryKey[]>(() => [
    ...props.directories.map(dir => ('d:' + dir.id) as EntryKey),
    ...selectablePageIds.value.map(id => ('f:' + id) as EntryKey),
]);
function entryTabIndex(key: EntryKey): number {
    return key === (focusedEntry.value && entryKeys.value.includes(focusedEntry.value) ? focusedEntry.value : entryKeys.value[0]) ? 0 : -1;
}
function resetListingSelection(): void {
    selectedIds.value = [];
    selectionAnchor.value = null;
    focusedEntry.value = null;
    contextEntry.value = null;
}
watch(() => JSON.stringify([preferenceAccount.value, props.directory?.id, props.filters, activeSavedView.value?.id, fileListing.value.current_page, search.value, typeFilter.value, tagFilter.value, mimeFilter.value]), resetListingSelection, {flush:'sync'});
watch([entryKeys, () => view.value], ([keys]) => {
    const available = new Set(selectablePageIds.value);
    selectedIds.value = selectedIds.value.filter(id => available.has(id));
    if(selectionAnchor.value !== null && !available.has(selectionAnchor.value)) selectionAnchor.value = null;
    if(focusedEntry.value && !keys.includes(focusedEntry.value)) focusedEntry.value = null;
    if(contextEntry.value && !keys.includes(contextEntry.value)) contextEntry.value = null;
});
function selectFile(id: number, event: MouseEvent | KeyboardEvent, checked?: boolean): void {
    if(props.filters.trash || !selectablePageIds.value.includes(id)) return;
    selectedIds.value = selectFileRange(selectablePageIds.value, selectedIds.value, selectionAnchor.value, id, event.shiftKey, event.ctrlKey || event.metaKey, checked);
    if(!event.shiftKey || selectionAnchor.value === null) selectionAnchor.value = id;
}
function fileClick(file: FileEntry, event: MouseEvent): void {
    if(!props.filters.trash && (event.shiftKey || event.ctrlKey || event.metaKey)) {
        event.preventDefault();
        selectFile(file.id, event);
    } else openDetails(file);
}
function rowClick(file: FileEntry, event: MouseEvent): void {
    if(event.target instanceof Element && event.target.closest('button,a,input,label,[role="button"],[role="menuitem"]'))return;
    if(!props.filters.trash && (event.shiftKey || event.ctrlKey || event.metaKey)) {
        event.preventDefault();selectFile(file.id,event);
    }
}
function openEntryContext(key: EntryKey, event?: MouseEvent): void {
    if(!entryKeys.value.includes(key))return;
    if(event?.target instanceof Element && event.target.closest('input,textarea,[contenteditable="true"]'))return;
    event?.preventDefault();
    event?.stopPropagation();
    focusedEntry.value = key;
    contextEntry.value = key;
}
function dismissEntryContext(key: EntryKey): void {
    if(contextEntry.value===key)contextEntry.value=null;
}
function focusEntry(key: EntryKey): void {
    const row=listingRegion.value?.querySelector<HTMLElement>('[data-entry-key="'+key+'"]');
    if(row){focusedEntry.value=key;row.focus();row.scrollIntoView({block:'nearest',inline:'nearest'});}
}
function onListingKeydown(event: KeyboardEvent): void {
    // No document-level shortcuts: dialogs, search inputs and menu items keep
    // their native keyboard behavior. Only a focused entry owns these keys.
    if(event.defaultPrevented || event.isComposing || event.altKey || !(event.target instanceof HTMLElement))return;
    const key=event.target.dataset.entryKey as EntryKey | undefined;
    if(!key || !entryKeys.value.includes(key) || !listingRegion.value?.contains(event.target))return;
    const ctrl=event.ctrlKey||event.metaKey;
    const file=key.startsWith('f:')?fileListing.value.data.find(item=>item.id===Number(key.slice(2))):undefined;
    const dir=key.startsWith('d:')?props.directories.find(item=>item.id===Number(key.slice(2))):undefined;
    if(ctrl && event.key.toLowerCase()==='a' && !props.filters.trash){
        event.preventDefault();togglePageSelection(true);return;
    }
    if(ctrl)return;
    if(event.key==='ContextMenu'||(event.shiftKey&&event.key==='F10')){
        event.preventDefault();openEntryContext(key);return;
    }
    if(event.key==='Escape'){
        event.preventDefault();resetListingSelection();focusEntry(key);return;
    }
    if(event.key==='Enter'){
        event.preventDefault();
        if(file)openDetails(file);else if(dir&&!props.filters.trash&&!dir.purging)openDirectory(dir.id);
        return;
    }
    if(event.key===' '&&file&&!props.filters.trash){event.preventDefault();selectFile(file.id,event);return;}
    if(event.key==='F2'&&!props.filters.trash){
        event.preventDefault();if(file)openRename(file,'file');else if(dir&&!dir.purging)openRename(dir,'directory');return;
    }
    if(event.key==='Delete'&&!props.filters.trash&&file&&!event.repeat){
        event.preventDefault();
        if(!bulkDeleteForm.processing){
            const ids=selectedIds.value.includes(file.id)?[...selectedIds.value]:[file.id];
            if(ids.length && ids.length<=100){
                selectedIds.value=ids;deleteSelectedFiles();
            }
        }
        return;
    }
    const rows=Array.from(listingRegion.value.querySelectorAll<HTMLElement>('[data-entry-key]')).map(row=>{
        const rect=row.getBoundingClientRect();
        return {key:row.dataset.entryKey as EntryKey,left:rect.left,top:rect.top,width:rect.width,height:rect.height};
    });
    const target=nextEntry(rows,key,event.key,view.value==='grid',getComputedStyle(listingRegion.value).direction==='rtl');
    if(target){
        event.preventDefault();
        if(event.shiftKey&&!props.filters.trash&&target.startsWith('f:')){
            if(selectionAnchor.value===null&&file)selectionAnchor.value=file.id;
            selectFile(Number(target.slice(2)),event);
        }
        focusEntry(target);
    }
}

type BulkTagMode = 'add' | 'remove' | 'replace';
const bulkTagMode = ref<BulkTagMode>('add');
const bulkReplacementDraft = ref('');
const bulkTagError = ref('');
const bulkChangeTagForm = useHttp({
    file_ids: [] as number[],
    tags: [] as string[],
    replacement_tags: [] as string[],
});
const bulkTagChoices = computed(() =>
    privateConnection.value ? displayedTagOptions.value : tagOptions.value,
);
function parseTagNames(value: string): string[] {
    return [
        ...new Set(
            value
                .split(',')
                .map((tag) => tag.trim())
                .filter(Boolean),
        ),
    ];
}
function transformFileTags(
    current: string[],
    source: string[],
    replacement: string[],
    mode: BulkTagMode,
): string[] {
    if (mode === 'add') return [...new Set([...current, ...source])];
    if (!current.some((tag) => source.includes(tag))) return current;
    return [
        ...new Set([
            ...current.filter((tag) => !source.includes(tag)),
            ...(mode === 'replace' ? replacement : []),
        ]),
    ];
}
function bulkTagSuggestions(value: string): Tag[] {
    const token = value.split(',').at(-1)?.trim().toLocaleLowerCase() ?? '';
    const exact = bulkTagChoices.value.some((tag) =>
        [tag.name, ...(tag.aliases ?? [])].some(
            (name) => name.toLocaleLowerCase() === token,
        ),
    );
    return bulkTagChoices.value.filter(
        (tag) =>
            !token ||
            exact ||
            [tag.name, ...(tag.aliases ?? [])].some((name) =>
                name.toLocaleLowerCase().includes(token),
            ),
    );
}
function appendBulkTag(name: string, replacement = false): void {
    const draft = replacement ? bulkReplacementDraft : bulkTagDraft;
    const parts = draft.value.split(',').map((part) => part.trim());
    const last = parts.at(-1) ?? '';
    if (
        last &&
        !bulkTagChoices.value.some((tag) =>
            [tag.name, ...(tag.aliases ?? [])].includes(last),
        )
    ) {
        parts.pop();
    }
    draft.value = [...new Set([...parts.filter(Boolean), name])].join(', ');
}
const privateBulkTagProcessing = ref(false);
const bulkTagForm = useHttp({ file_ids: [] as number[], tags: [] as string[] });

function openBulkTagDialog(): void {
    bulkTagDraft.value = '';
    bulkReplacementDraft.value = '';
    bulkTagMode.value = 'add';
    bulkTagError.value = '';
    bulkTagForm.clearErrors();
    bulkChangeTagForm.clearErrors();
    bulkTagOpen.value = true;
}
const bulkDeleteForm = useHttp({ file_ids: [] as number[] });

async function tagSelectedFiles(): Promise<void> {
    const mode = bulkTagMode.value;
    const tags = parseTagNames(bulkTagDraft.value);
    const replacements =
        mode === 'replace' ? parseTagNames(bulkReplacementDraft.value) : [];
    bulkTagError.value = '';
    if (bulkChangeTagForm.processing) return;
    if (mode === 'replace' && !replacements.length) {
        bulkTagError.value = t('Choose at least one replacement tag.');
        return;
    }
    if (
        tags.length > 20 ||
        replacements.length > 20 ||
        [...tags, ...replacements].some((tag) => tag.length > 32)
    ) {
        bulkTagError.value = t(
            'Choose up to 20 tags per field, each at most 32 characters.',
        );
        return;
    }
    if (tags.some((tag) => replacements.includes(tag))) {
        bulkTagError.value = t(
            'Source and replacement tags must be different.',
        );
        return;
    }
    if (
        !selectedIds.value.length ||
        !tags.length ||
        bulkTagForm.processing ||
        privateBulkTagProcessing.value
    ) {
        return;
    }

    if (privateConnection.value) {
        privateBulkTagProcessing.value = true;
        try {
            const files = fileListing.value.data.filter((item) =>
                selectedIds.value.includes(item.id),
            );
            if (
                files.length !== selectedIds.value.length ||
                files.some((file) => !file.metadata_unlocked)
            ) {
                bulkTagError.value = t(
                    'One or more selected files are unavailable.',
                );
                return;
            }
            let updated = 0;
            for (const file of files) {
                const current = file.tags.map((tag) => tag.name);
                const next = transformFileTags(
                    current,
                    tags,
                    replacements,
                    mode,
                );
                if (
                    next.length === current.length &&
                    next.every((tag, index) => tag === current[index])
                )
                    continue;
                if (!(await saveProtectedMetadata(file, { tags: next }))) {
                    bulkTagError.value = t(
                        'Some changes could not be saved. Review the selected files before retrying.',
                    );
                    return;
                }
                updated++;
            }
            bulkTagOpen.value = false;
            bulkTagDraft.value = '';
            selectedIds.value = [];
            toast.success(t('File tags updated') + ': ' + updated);
        } finally {
            privateBulkTagProcessing.value = false;
        }
        return;
    }

    if (mode !== 'add') {
        bulkChangeTagForm.file_ids = [...selectedIds.value];
        bulkChangeTagForm.tags = tags;
        bulkChangeTagForm.replacement_tags = replacements;
        bulkChangeTagForm.patch(changeBulkTags.url(), {
            onSuccess: () => {
                selectedIds.value = [];
                bulkTagDraft.value = '';
                bulkReplacementDraft.value = '';
                bulkTagOpen.value = false;
                toast.success(t('File tags updated'));
                refetch();
            },
        });
        return;
    }

    bulkTagForm.file_ids = [...selectedIds.value];
    bulkTagForm.tags = tags;
    bulkTagForm.post(filesRoutes.bulkTags.url(), {
        onSuccess: () => {
            selectedIds.value = [];
            bulkTagDraft.value = '';
            bulkTagOpen.value = false;
            toast.success('Tags added');
            refetch();
        },
    });
}

function deleteSelectedFiles(): void {
    const ids = [...selectedIds.value];
    if (props.filters.trash || bulkDeleteForm.processing || !ids.length || ids.length > 100 ||
        ids.some(id => !selectablePageIds.value.includes(id))) return;
    if (!window.confirm(t('Move the selected files to Trash?'))) return;
    bulkDeleteForm.file_ids = ids;
    bulkDeleteForm.post(filesRoutes.bulkDelete.url(), {
        onSuccess: () => {
            selectedIds.value = [];
            refetch();
        },
    });
}

// ── Details sheet ───────────────────────────────────────────────────

const detailsFile = ref<FileEntry | null>(null);
const storageCopiesOpen=ref(false);
const storageCopyFiles=shallowRef<FileEntry[]>([]);
const storageCopyTree=ref<number|null>(null);
function canStorageCopy(file:FileEntry):boolean{
    return !props.filters.trash&&file.connection_id!==null&&file.status==='uploaded'&&file.encryption_mode==='none'&&!file.encryption_header&&!file.metadata_protected&&!file.flagged&&file.size>0;
}
const selectedStorageCopyFiles=computed(()=>{
    const files=fileListing.value.data.filter(file=>selectedIds.value.includes(file.id));
    return files.length>0&&files.length<=20&&files.length===selectedIds.value.length&&files.every(canStorageCopy)?files:[];
});
function openStorageCopies(files:FileEntry[]=[]):void{
    if(!isUploadScopeActive()||files.length>20||files.some(file=>!canStorageCopy(file)))return;
    storageCopyTree.value=null;storageCopyFiles.value=[...files];storageCopiesOpen.value=true;
}
function openStorageCopyTree():void{if(!isUploadScopeActive()||!props.directory||props.filters.trash||activeSavedView.value)return;storageCopyFiles.value=[];storageCopyTree.value=props.directory.id;storageCopiesOpen.value=true;}
type EncryptedPlanEntry={observed_source_digest?:string|null;integrity_origin?:'original'|'observed';source_id:number;source_connection_id:number;connection_id:number;directory_id:number|null;size:number;mode:string;operation_id:number|null;file_id:number|null;digest:string|null;verified_at:string|null;status:string;tus_id?:string;tus_candidate?:string|null;tus_offset?:number|null;tus_state?:string|null;tus_expires_at?:string|null};
type EncryptedPlan={batch:string;cancelled:boolean;finished:boolean;tree_name?:string|null;entries:EncryptedPlanEntry[]};
type EncryptedPlanSummary={batch:string;cancelled:boolean;finished:boolean;total:number;verified:number};
type MixedTreePreview={fingerprint:string;name:string;folders:number;files:{id:number;size:number;source_connection_id:number;mode:string;integrity_origin?:'original'|'observed'}[]};
const encryptedCopySources=shallowRef<FileEntry[]>([]);
const encryptedCopySource=computed(()=>encryptedCopySources.value[0]??null);
const encryptedCopyHistory=ref(false);
const encryptedPlans=ref<EncryptedPlanSummary[]>([]);
const mixedTree=ref<MixedTreePreview|null>(null),mixedTreeId=ref<number|null>(null),mixedTreeName=ref('');
const mixedObservedCount=computed(()=>mixedTree.value?.files.filter(file=>file.integrity_origin==='observed').length??0);
const acceptMixedObserved=ref(false);
const encryptedPlan=ref<EncryptedPlan|null>(null);
const pendingEncryptedPlan=ref<{batch:string;entries?:{source_id:number;connection_id:number}[];source_directory_id?:number;fingerprint?:string;tree_name?:string;accept_observed?:boolean;destinations?:Record<string,number|null>}|null>(null);
const encryptedCopyDestinations=ref<Record<string,number|null>>({});
const encryptedCopyBusy=ref(false),encryptedCopyStatus=ref(''),encryptedCopyError=ref('');
let encryptedCopyAbort:AbortController|undefined;
const encryptedCopyGroups=computed(()=>{
    const all=mixedTree.value?.files??encryptedCopySources.value.map(file=>({id:file.id,size:file.size,source_connection_id:file.connection_id!,mode:file.encryption_mode}));
    return [...new Set(all.map(file=>file.mode))].map(mode=>{
        const files=all.filter(file=>file.mode===mode);
        const choices=props.connections.filter(c=>c.encryption_mode===mode&&(mode==='none'||vaultKeys.has(c.id))&&files.every(file=>c.id!==file.source_connection_id&&(mode==='none'?file.size<=Math.min(props.max_upload_bytes,c.method==='bot'?20*1024**2:Infinity):vaultKeys.has(file.source_connection_id)&&encryptedStorageCopySupported(file.size,Math.min(props.max_upload_bytes,c.method==='bot'?20*1024**2:Infinity)))));
        return {mode,files,choices};
    });
});
const encryptedCopyReady=computed(()=>encryptedCopyGroups.value.length>0&&(!mixedTree.value||!!mixedTreeName.value.trim())&&(!mixedObservedCount.value||acceptMixedObserved.value)&&encryptedCopyGroups.value.every(group=>group.choices.some(c=>c.id===encryptedCopyDestinations.value[group.mode])));
const encryptedPlanReady=computed(()=>!!encryptedPlan.value&&!encryptedPlan.value.cancelled&&!encryptedPlan.value.finished&&encryptedPlan.value.entries.filter(e=>!e.verified_at).every(e=>props.connections.some(c=>c.id===e.connection_id&&c.encryption_mode===e.mode)&&(e.mode==='none'||vaultKeys.has(e.source_connection_id)&&vaultKeys.has(e.connection_id)&&encryptedStorageCopySupported(e.size,props.max_upload_bytes))));
function canEncryptedStorageCopy(file:FileEntry):boolean{
    return !props.filters.trash&&file.status==='uploaded'&&!file.flagged&&!!file.encryption_header&&file.connection_id!==null&&vaultKeys.has(file.connection_id)&&encryptedStorageCopySupported(file.size,props.max_upload_bytes)&&(!file.metadata_protected||!!file.metadata_unlocked);
}
function closeEncryptedCopy():void{
    encryptedCopyAbort?.abort();encryptedCopyAbort=undefined;encryptedCopySources.value=[];encryptedCopyDestinations.value={};encryptedCopyBusy.value=false;encryptedCopyStatus.value='';encryptedCopyError.value='';encryptedCopyHistory.value=false;encryptedPlans.value=[];encryptedPlan.value=null;pendingEncryptedPlan.value=null;mixedTree.value=null;mixedTreeId.value=null;mixedTreeName.value='';acceptMixedObserved.value=false;
}
const selectedEncryptedCopyFiles=computed(()=>{
    const files=fileListing.value.data.filter(file=>selectedIds.value.includes(file.id));
    return files.length>0&&files.length<=20&&files.length===selectedIds.value.length&&files.every(canEncryptedStorageCopy)?files:[];
});
function openEncryptedCopies(files:FileEntry[]):void{
    if(!isUploadScopeActive()||files.length<1||files.length>20||new Set(files.map(f=>f.id)).size!==files.length||!files.every(canEncryptedStorageCopy))return;
    closeEncryptedCopy();encryptedCopySources.value=[...files];encryptedCopyDestinations.value=Object.fromEntries(files.map(file=>[file.encryption_mode,null]));
}
function openEncryptedCopy(file:FileEntry):void{openEncryptedCopies([file]);}
watch([sessionUserId,uploadScopeRevoked,()=>props.directory?.id,()=>props.filters.telegram_connection_id,()=>props.filters.trash,activeSavedView],closeEncryptedCopy,{flush:'sync'});
async function withEncryptedPlanRequest(work:(send:(url:string,body?:object|FormData,signal?:AbortSignal,extraHeaders?:Record<string,string>)=>Promise<Response>,guard:()=>void,abort:AbortController,owner:number)=>Promise<void>):Promise<void>{
    if(!isUploadScopeActive()||encryptedCopyBusy.value||!uploadScope)return;
    const owner=sessionUserId.value,scope=uploadScope.account;
    if(!owner)return;
    const abort=new AbortController();encryptedCopyAbort=abort;downloadAborts.add(abort);encryptedCopyBusy.value=true;encryptedCopyError.value='';
    const guard=()=>{
        abort.signal.throwIfAborted();
        if(encryptedCopyAbort!==abort||!isUploadScopeActive()||sessionUserId.value!==owner||browserAccountScope(owner)!==scope)throw Error('Storage copy scope changed');
    };
    const send=async(url:string,body?:object|FormData,signal=AbortSignal.any([abort.signal,AbortSignal.timeout(30000)]),extraHeaders:Record<string,string>={})=>{
        guard();
        const headers:Record<string,string>={Accept:'application/json',...offlineScopeHeaders(owner),...extraHeaders};
        if(body!==undefined){
            headers['X-XSRF-TOKEN']=decodeURIComponent(document.cookie.split('; ').find(v=>v.startsWith('XSRF-TOKEN='))?.slice(11)??'');
            if(!(body instanceof FormData))headers['Content-Type']='application/json';
        }
        const response=await fetch(url,{method:body===undefined?'GET':'POST',headers,body:body===undefined?undefined:body instanceof FormData?body:JSON.stringify(body),cache:'no-store',redirect:'error',signal});
        guard();if(!response.ok)throw Error('Plan request failed');return response;
    };
    try{await work(send,guard,abort,owner);}
    catch{if(encryptedCopyAbort===abort&&!abort.signal.aborted&&!encryptedCopyError.value)encryptedCopyError.value=t('Encrypted migration paused. Refresh the saved plan before continuing; accepted uploads are not repeated.');}
    finally{downloadAborts.delete(abort);if(encryptedCopyAbort===abort){encryptedCopyAbort=undefined;encryptedCopyBusy.value=false;refetch();}}
}
async function openMixedTree():Promise<void>{
    const id=props.directory?.id;
    if(!id||props.filters.trash||activeSavedView.value||!isUploadScopeActive())return;
    closeEncryptedCopy();mixedTreeId.value=id;
    await withEncryptedPlanRequest(async(send,guard)=>{
        const tree=await (await send(encryptedPlanRoutes.tree.url(id))).json() as MixedTreePreview;guard();
        mixedTree.value=tree;mixedTreeName.value=('copy-'+tree.name).slice(0,128);
        encryptedCopyDestinations.value=Object.fromEntries(tree.files.map(file=>[file.mode,null]));
    });
}
async function openEncryptedPlanHistory():Promise<void>{
    closeEncryptedCopy();encryptedCopyHistory.value=true;
    await withEncryptedPlanRequest(async(send,guard)=>{
        const body=await (await send(encryptedPlanRoutes.index.url())).json();guard();encryptedPlans.value=body.plans;
    });
}
async function selectEncryptedPlan(batch:string):Promise<void>{
    await withEncryptedPlanRequest(async(send,guard)=>{
        const plan=await (await send(encryptedPlanRoutes.show.url(batch))).json() as EncryptedPlan;guard();encryptedPlan.value=plan;
    });
}
async function cancelEncryptedPlan():Promise<void>{
    const batch=encryptedPlan.value?.batch;
    if(!batch||!window.confirm(t('Cancel remaining encrypted copies? Existing uploads and originals are preserved.')))return;
    await withEncryptedPlanRequest(async(send,guard)=>{
        await send(encryptedPlanRoutes.cancel.url(batch),{confirmed:true});
        const plan=await (await send(encryptedPlanRoutes.show.url(batch))).json() as EncryptedPlan;guard();encryptedPlan.value=plan;
    });
}
async function runEncryptedCopy():Promise<void>{
    if(!encryptedPlan.value&&!pendingEncryptedPlan.value&&!encryptedCopyReady.value)return;
    await withEncryptedPlanRequest(async(send,accountGuard,abort,owner)=>{
        if(!encryptedPlan.value){
            if(!pendingEncryptedPlan.value)pendingEncryptedPlan.value=mixedTree.value?{batch:crypto.randomUUID(),source_directory_id:mixedTreeId.value!,fingerprint:mixedTree.value.fingerprint,tree_name:mixedTreeName.value,accept_observed:acceptMixedObserved.value,destinations:{...encryptedCopyDestinations.value}}:{batch:crypto.randomUUID(),accept_observed:acceptMixedObserved.value,entries:encryptedCopySources.value.map(file=>({source_id:file.id,connection_id:encryptedCopyDestinations.value[file.encryption_mode]!}))};
            const plan=await (await send(pendingEncryptedPlan.value.source_directory_id?encryptedPlanRoutes.storeTree.url():encryptedPlanRoutes.store.url(),pendingEncryptedPlan.value)).json() as EncryptedPlan;
            accountGuard();encryptedPlan.value=plan;pendingEncryptedPlan.value=null;
        }
        const batch=encryptedPlan.value.batch;
        // Always reload authoritative receipt state before any new upload.
        let plan=await (await send(encryptedPlanRoutes.show.url(batch))).json() as EncryptedPlan;
        accountGuard();encryptedPlan.value=plan;
        if(plan.cancelled||plan.finished)return;
        if(!encryptedPlanReady.value)throw Error('Unlock required vaults');
        const entries=plan.entries;
        const ids=new Set(entries.filter(e=>!e.verified_at&&e.mode!=='none').flatMap(e=>[e.source_connection_id,e.connection_id]));
        const keys=new Map([...ids].map(id=>[id,vaultKeys.get(id)]));
        const generations=new Map([...ids].map(id=>[id,vaultGenerations.get(id)??0]));
        const guard=()=>{
            accountGuard();
            if([...ids].some(id=>!keys.get(id)||vaultKeys.get(id)!==keys.get(id)||(vaultGenerations.get(id)??0)!==generations.get(id)))throw Error('Vault changed');
        };
        await runEncryptedCopyBatch(entries,guard,async(entry,index,total)=>{
            if(entry.verified_at)return;
            const sourceId=entry.source_connection_id,destinationId=entry.connection_id;
            const destination=props.connections.find(c=>c.id===destinationId&&c.encryption_mode===entry.mode);
            const sourceKey=keys.get(sourceId),destinationKey=keys.get(destinationId);
            if(!destination||(entry.mode!=='none'&&(!sourceKey||!destinationKey)))throw Error('Vault unavailable');
            const signal=AbortSignal.any([abort.signal,AbortSignal.timeout(600000)]);
            const check=()=>{signal.throwIfAborted();guard();};
            let prepared:Awaited<ReturnType<typeof prepareEncryptedStorageCopy>>|undefined;
            let readback:StagedFile|undefined;
            let resumedSource:StagedFile|undefined;
            const sourceResponse=async()=>{
                if(entry.integrity_origin!=='observed'){
                    const url=await preparedDownloadUrl(entry.source_id,signal,false,owner);check();
                    return fetch(url,{headers:offlineScopeHeaders(owner),cache:'no-store',redirect:'error',signal});
                }
                const observation=await (await send(encryptedPlanRoutes.observe.url({batch,index}),{},signal)).json() as {operation_id:number;status:string};check();
                if(!Number.isSafeInteger(observation.operation_id)||observation.operation_id<1)throw Error('Invalid observation receipt');
                let status=observation.status;
                while(status!=='completed'){
                    if(['failed','cancelled','needs_review'].includes(status))throw Error('Legacy observation failed');
                    await new Promise(resolve=>setTimeout(resolve,1000));check();
                    const body=await (await send(operationRoutes.index.url({query:{ids:[observation.operation_id]}}),undefined,signal)).json();check();
                    const row=body.operations?.find((r:{operation_id:number})=>r.operation_id===observation.operation_id);
                    if(!row)throw Error('Observation unavailable');
                    status=row.status;
                }
                return send(encryptedPlanRoutes.observedBytes.url({batch,index},{query:{operation_id:observation.operation_id}}),undefined,signal);
            };
            const prepare=async(ownership?:{scope:NonNullable<typeof uploadScope>;check:()=>void})=>{
                    encryptedCopyStatus.value=(index+1)+'/'+total+' · '+t('Preparing encrypted source…');
                    const fresh=await browserOriginal(entry.source_id,signal,owner);check();
                    if(!fresh||fresh.connection_id!==sourceId||fresh.size!==entry.size||fresh.encryption_mode!==entry.mode)throw Error('Source changed');
                    const response=await sourceResponse();check();
                    const verifiedSource=entry.integrity_origin==='observed'?observedMigrationSnapshot(fresh,response,entry.observed_source_digest):fresh;
                    const maximum=Math.min(props.max_upload_bytes,destination.method==='bot'?20*1024**2:Infinity);
                    prepared=await prepareEncryptedStorageCopy(verifiedSource,response,sourceKey!,destinationKey!,{userId:owner,connectionId:destinationId},check,signal,maximum,ownership);
                    const again=await browserOriginal(entry.source_id,signal,owner);check();
                    if(!again||again.connection_id!==fresh.connection_id||again.checksum!==fresh.checksum||again.encryption_header!==fresh.encryption_header||again.storage_name!==fresh.storage_name||JSON.stringify(again.protected_metadata)!==JSON.stringify(fresh.protected_metadata))throw Error('Source changed');
                if(!prepared)throw Error('Missing prepared ciphertext');
                return prepared;
            };
            try{
                let targetId=entry.file_id,operationId=entry.operation_id,digest=entry.digest;
                if(operationId===null&&entry.mode==='none'){
                    encryptedCopyStatus.value=(index+1)+'/'+total+' · '+t('Copying plaintext file…');
                    plan=await (await send(encryptedPlanRoutes.copy.url({batch,index}),{},signal)).json() as EncryptedPlan;check();encryptedPlan.value=plan;
                    const accepted=plan.entries[index];targetId=accepted.file_id;operationId=accepted.operation_id;digest=accepted.digest;
                }else if(operationId===null&&(entry.tus_id||(entry.tus_candidate&&useTusUpload(props.tus_upload_modes,destination,uploadScope,entry.size)))){
                    if(!uploadScope)throw Error('Missing upload scope');
                    const scope=uploadScope;
                    const candidate=entry.tus_id??entry.tus_candidate!;
                    const client=createTusIngress({scope,cookie:()=>document.cookie,check});
                    const recovery=createTusRecovery(scope,check);
                    await withTusReceiptLock(scope.account,candidate,signal,async()=>{
                        // Re-read under the same cross-tab receipt lock before allocating anything.
                        plan=await (await send(encryptedPlanRoutes.show.url(batch),undefined,signal)).json() as EncryptedPlan;check();encryptedPlan.value=plan;
                        let current=plan.entries[index];
                        if(plan.cancelled||plan.finished)throw Error('Migration closed');
                        if(current.operation_id!==null)return;
                        if(current.tus_id&&current.tus_id!==candidate)throw Error('Migration receipt changed');
                        let source:Blob|undefined;
                        if(!current.tus_id){
                            if(!useTusUpload(props.tus_upload_modes,destination,scope,current.size))throw Error('TUS admission unavailable');
                            // Reuse the exact saved ciphertext even if the
                            // previous registration response was lost. Never
                            // replace it on the basis of one waiting snapshot.
                            const old=(await recovery.list()).find(row=>row.id===candidate);
                            let draft:TusReceipt,name:string,mime:string|null,metadata:MetadataEnvelope|null;
                            if(old){
                                source=await recovery.source(old,signal);check();
                                if(!source){
                                    encryptedCopyError.value=t('Exact migration ciphertext is missing. Restore it through Transfer Manager or cancel this plan.');
                                    throw Error('Exact draft unavailable');
                                }
                                draft=old;
                                const fresh=await browserOriginal(entry.source_id,signal,owner);check();
                                if(!fresh||fresh.connection_id!==sourceId||fresh.encryption_mode!==entry.mode||fresh.size!==entry.size)throw Error('Source changed');
                                name=fresh.name;mime=fresh.mime_type||'application/octet-stream';metadata=null;
                                if(fresh.metadata_protected){
                                    if(!fresh.protected_metadata)throw Error('Missing metadata');
                                    const details=await decryptMetadata(fresh.protected_metadata,sourceKey!,{userId:owner,connectionId:sourceId},fresh.storage_name);check();
                                    name=crypto.randomUUID();mime=null;
                                    metadata=await encryptMetadata(details,destinationKey!,{userId:owner,connectionId:destinationId},name);check();
                                }
                            }else{
                                const stagedCopy=await prepare({scope,check});
                                draft={id:candidate,length:current.size,sha256:stagedCopy.digest,encrypted:true,scope:{...scope},expiresAt:new Date(Date.now()+168*3600000).toISOString()};
                                // Commit recoverable ciphertext BEFORE registration or PATCH.
                                source=await recovery.save(draft,stagedCopy.staged.file,signal);
                                if(!source)throw Error('Ciphertext recovery storage unavailable');
                                name=stagedCopy.name;mime=stagedCopy.mime;metadata=stagedCopy.metadata;
                            }
                            check();
                            const header=await tusCiphertextHeader(source,destinationId);
                            const registration={length:draft.length,connection_id:destinationId,directory_id:current.directory_id,filename:name,
                                encryption_header:btoa(String.fromCharCode(...header)),expected_sha256:draft.sha256,protected_metadata:metadata,plaintext_mime:mime};
                            // If the registration response is lost, the immutable plan and draft remain recoverable.
                            try{
                                await send(encryptedPlanRoutes.registerTus.url({batch,index}),registration,signal,{'Tus-Resumable':'1.0.0'});
                            }catch(error){
                                // Resolve a committed competing registration by
                                // its exact persisted identity, never resend bytes
                                // unless the authoritative digest matches.
                                check();
                                const recovered=await (await send(encryptedPlanRoutes.show.url(batch),undefined,signal)).json() as EncryptedPlan;check();
                                if(recovered.cancelled||recovered.entries[index].tus_id!==candidate||recovered.entries[index].digest!==draft.sha256)throw error;
                            }
                            plan=await (await send(encryptedPlanRoutes.show.url(batch),undefined,signal)).json() as EncryptedPlan;check();encryptedPlan.value=plan;
                            current=plan.entries[index];
                            if(plan.cancelled)throw Error('Migration cancelled');
                            if(current.tus_id!==candidate||current.digest!==draft.sha256)throw Error('TUS reservation mismatch');
                        }
                        if(current.tus_id!==candidate||!current.digest)throw Error('Missing TUS receipt');
                        const receipt:TusReceipt={id:candidate,length:current.size,sha256:current.digest,encrypted:true,scope:{...scope},...(current.tus_expires_at?{expiresAt:current.tus_expires_at}:{})};
                        const offset=await client.head(receipt,signal);check();
                        if(offset<receipt.length){
                            source??=await recovery.source(receipt,signal);
                            if(!source){
                                encryptedCopyError.value=t('Exact migration ciphertext is missing. Restore it through Transfer Manager or cancel this plan.');
                                throw Error('Exact ciphertext unavailable');
                            }
                            await client.resume(receipt,source,signal,received=>{
                                encryptedCopyStatus.value=(index+1)+'/'+total+' · '+t('Uploading independently encrypted copy…')+' '+Math.floor(received/receipt.length*100)+'%';
                            },()=>{});
                        }
                        check();
                        await prepared?.staged.dispose();
                        await recovery.remove(receipt);
                    });
                    // Never start multipart or a fresh TUS reservation after admission.
                    encryptedCopyStatus.value=(index+1)+'/'+total+' · '+t('Browser upload complete; waiting for Telegram');
                    for(;;){
                        plan=await (await send(encryptedPlanRoutes.show.url(batch),undefined,signal)).json() as EncryptedPlan;check();encryptedPlan.value=plan;
                        const current=plan.entries[index];
                        if(plan.cancelled)throw Error('Migration cancelled');
                        if(current.operation_id!==null){targetId=current.file_id;operationId=current.operation_id;digest=current.digest;break;}
                        if(current.status==='missing'||['failed','needs_review'].includes(current.tus_state??''))throw Error('TUS publication needs review');
                        await new Promise(resolve=>setTimeout(resolve,2000));check();
                    }
                }else if(operationId===null){
                    if(entry.tus_candidate&&uploadScope){
                        const old=(await createTusRecovery(uploadScope,check).list()).find(row=>row.id===entry.tus_candidate);
                        if(old)throw Error('Unconfirmed TUS registration');
                    }
                    const stagedCopy=await prepare();
                    const form=new FormData();
                    form.append('file',stagedCopy.staged.file,stagedCopy.name);
                    form.append('connection_id',String(destinationId));form.append('encrypted','1');
                    form.append('ciphertext_digest',stagedCopy.digest);
                    if(entry.directory_id!==null)form.append('directory_id',String(entry.directory_id));
                    if(stagedCopy.metadata){for(const [key,value] of Object.entries(stagedCopy.metadata))form.append('protected_metadata['+key+']',String(value));}
                    else if(stagedCopy.mime)form.append('plaintext_mime',stagedCopy.mime);
                    check();encryptedCopyStatus.value=(index+1)+'/'+total+' · '+t('Uploading independently encrypted copy…');
                    await send(encryptedPlanRoutes.upload.url({batch,index}),form,signal);
                    // Use the persisted receipt, not the HTTP upload response.
                    plan=await (await send(encryptedPlanRoutes.show.url(batch),undefined,signal)).json() as EncryptedPlan;check();encryptedPlan.value=plan;
                    const accepted=plan.entries[index];targetId=accepted.file_id;operationId=accepted.operation_id;digest=accepted.digest;
                    if(digest!==stagedCopy.digest)throw Error('Accepted receipt changed');
                }
                if(!targetId||!operationId||(!digest&&entry.integrity_origin!=='observed')||targetId===entry.source_id)throw Error('Invalid upload receipt');
                encryptedCopyStatus.value=(index+1)+'/'+total+' · '+t('Verifying encrypted destination…');
                for(;;){
                    const body=await (await send(operationRoutes.index.url({query:{ids:[operationId]}}),undefined,signal)).json();check();
                    const row=body.operations?.find((r:{operation_id:number})=>r.operation_id===operationId);
                    if(!row||['failed','cancelled','needs_review'].includes(row.status))throw Error('Upload did not complete');
                    if(row.status==='completed')break;
                    await new Promise(resolve=>setTimeout(resolve,1500));check();
                }
                if(entry.integrity_origin==='observed'&&entry.mode==='none'){
                    plan=await (await send(encryptedPlanRoutes.show.url(batch),undefined,signal)).json() as EncryptedPlan;check();encryptedPlan.value=plan;
                    const accepted=plan.entries[index];
                    if(accepted.operation_id!==operationId||accepted.file_id!==targetId||accepted.status!=='completed'||!accepted.digest||accepted.integrity_origin!=='observed')throw Error('Missing observed receipt');
                    digest=accepted.digest;
                }
                const target=await browserOriginal(targetId,signal,owner);check();
                if(!target||target.connection_id!==destinationId||target.encryption_mode!==entry.mode||target.checksum!==digest||target.size!==entry.size)throw Error('Destination identity mismatch');
                const targetUrl=await preparedDownloadUrl(targetId,signal,false,owner);check();
                const verificationId=Number(new URL(targetUrl,window.location.origin).searchParams.get('operation_id'));
                if(!Number.isSafeInteger(verificationId)||verificationId<1)throw Error('Invalid verification receipt');
                if(entry.mode!=='none'){
                    readback=await stageDownload(await fetch(targetUrl,{headers:offlineScopeHeaders(owner),cache:'no-store',redirect:'error',signal}),target.size,signal);check();
                    if(await blobDigest(readback.file,check,signal)!==digest)throw Error('Destination ciphertext mismatch');
                    if(!prepared){
                        // No in-memory authenticated encryption receipt survived
                        // the pause. Reauthenticate both vaults and compare.
                        const source=await browserOriginal(entry.source_id,signal,owner);check();
                        if(!source||source.connection_id!==sourceId||source.encryption_mode!==entry.mode||source.size!==entry.size)throw Error('Source changed');
                        const response=await sourceResponse();check();
                        const verifiedSource=entry.integrity_origin==='observed'?observedMigrationSnapshot(source,response,entry.observed_source_digest):source;
                        resumedSource=await stageDownload(response,source.size,signal);check();
                        await compareResumedEncryptedCopy(verifiedSource,resumedSource.file,sourceKey!,target,readback.file,destinationKey!,owner,check,signal);
                    }

                }
                check();
                const updated=await (await send(encryptedPlanRoutes.verify.url({batch,index}),{verification_id:verificationId},signal)).json() as EncryptedPlan;
                check();encryptedPlan.value=updated;
            }finally{await prepared?.staged.dispose();await readback?.dispose();await resumedSource?.dispose();}
        },1000);
        guard();encryptedCopyStatus.value=t('Migration verified. Originals preserved.');
    });
}
function closeStorageCopies():void{storageCopiesOpen.value=false;storageCopyFiles.value=[];storageCopyTree.value=null;}
watch([sessionUserId,uploadScopeRevoked,()=>props.directory?.id,()=>props.filters.telegram_connection_id,()=>props.filters.trash,activeSavedView],closeStorageCopies,{flush:'sync'});

const editorFileId = ref<number | null>(null);
const archiveFileId = ref<number | null>(null);
const duplicateFileId = ref<number | null>(null);
function onDuplicateCleanup(count: number): void {
    if(count > 0) { previewOpen.value = false; toast.success(t('Selected duplicates moved to Trash.')); }
    refetch();
}
watch([() => props.directory?.id, () => props.filters.telegram_connection_id, () => props.filters.trash, activeSavedView, uploadScopeRevoked], () => { archiveFileId.value = null; duplicateFileId.value = null; });
watch(
    () => fileListing.value.data,
    (files) => {
        if (detailsFile.value)
            detailsFile.value =
                files.find((file) => file.id === detailsFile.value?.id) ??
                (privateConnection.value ? null : detailsFile.value);
    },
);
const descriptionDraft = ref('');
const descriptionForm = useHttp({ description: '' });
const tagDraft = ref('');

function openDetails(file: FileEntry): void {
    if (file.metadata_protected && !file.metadata_unlocked) {
        toast.error('Unlock the connection before viewing protected metadata.');
        return;
    }
    recordRecentFile(file);
    void preview(file);
}

async function saveBrowserDownload(file: FileEntry): Promise<void> {
    if (browserSaves.has(file.id)) return;
    const request = new AbortController();
    browserSaves.set(file.id, request);
    const notification = toast.loading('Saving for offline use…');
    try {
        await downloadToBrowser(vaultUserId, file.id, request.signal, () => {});
        toast.success('Saved for offline use', { id: notification });
    } catch (cause) {
        if (request.signal.aborted) toast.dismiss(notification);
        else
            toast.error(
                cause instanceof Error
                    ? t(cause.message as TranslationKey)
                    : 'Could not save the file.',
                { id: notification },
            );
    } finally {
        browserSaves.delete(file.id);
    }
}

async function saveSelectedOffline(): Promise<void> {
    if (bulkOfflineRequest.value || !selectedIds.value.length) return;
    const request = new AbortController();
    bulkOfflineRequest.value = request;
    const ids = [...selectedIds.value];
    try {
        const completed = await availableBrowserCopyIds(vaultUserId);
        if (ids.every((id) => completed.has(id))) return;
        const driver = await selectedDownloadDriver(vaultUserId);
        const result = await downloadMediaBatch(
            ids,
            completed,
            request.signal,
            (id, signal, progress) =>
                downloadToBrowser(vaultUserId, id, signal, progress, driver),
            (update) => {
                bulkOfflineProgress.value = update;
            },
        );
        if (result.saved.length)
            toast.success(
                t(':count files saved offline', { count: result.saved.length }),
            );
        if (result.failures.length)
            toast.error(t(result.failures[0].message as TranslationKey));
        if (result.cancelled)
            toast.info(
                t(
                    'Browser download canceled. Any previous complete copy is preserved.',
                ),
            );
    } catch (cause) {
        if (!request.signal.aborted)
            toast.error(
                t(
                    (cause instanceof Error
                        ? cause.message
                        : 'Offline storage usage is unavailable.') as TranslationKey,
                ),
            );
    } finally {
        bulkOfflineRequest.value = undefined;
        bulkOfflineProgress.value = undefined;
    }
}

async function saveDescription(): Promise<void> {
    const file = detailsFile.value;

    if (!file) {
        return;
    }

    // Autosave on blur (spec §19): skip no-op saves.
    if (descriptionDraft.value === (file.description ?? '')) {
        return;
    }

    if (file.metadata_protected) {
        await saveProtectedMetadata(file, {
            description: descriptionDraft.value,
        });
        return;
    }
    descriptionForm.description = descriptionDraft.value;
    descriptionForm.patch(filesRoutes.description({ file: file.id }).url, {
        onSuccess: () => {
            toast.success('Description saved');
            refetch();
        },
    });
}

async function attachTag(): Promise<void> {
    const file = detailsFile.value;
    const name = tagDraft.value.trim();

    if (!file || !name) {
        return;
    }

    if (file.metadata_protected) {
        if (
            await saveProtectedMetadata(file, {
                tags: [...new Set([...file.tags.map((tag) => tag.name), name])],
            })
        )
            tagDraft.value = '';
        return;
    }
    await fetch(filesTags.attach({ file: file.id }).url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-XSRF-TOKEN': csrfToken(),
        },
        body: JSON.stringify({ tags: [name] }),
    });

    tagDraft.value = '';
    refetch();
}

async function detachTag(tag: Tag): Promise<void> {
    const file = detailsFile.value;

    if (!file) {
        return;
    }

    if (file.metadata_protected) {
        await saveProtectedMetadata(file, {
            tags: file.tags
                .filter((item) => item.name !== tag.name)
                .map((item) => item.name),
        });
        return;
    }
    await fetch(filesTags.detach({ file: file.id, tag: tag.id }).url, {
        method: 'DELETE',
        headers: {
            Accept: 'application/json',
            'X-XSRF-TOKEN': csrfToken(),
        },
    });

    file.tags = file.tags.filter((t) => t.id !== tag.id);
    refetch();
}

function csrfToken(): string {
    return decodeURIComponent(
        document.cookie
            .split('; ')
            .find((row) => row.startsWith('XSRF-TOKEN='))
            ?.split('=')[1] ?? '',
    );
}

// ── Destructive actions ─────────────────────────────────────────────

// JSON endpoints — standalone HTTP, not Inertia visits.
const http = useHttp();

function deleteEntry(entry: { id: number }, kind: EntryKind): void {
    const url =
        kind === 'file'
            ? filesRoutes.destroy({ file: entry.id }).url
            : directoriesRoutes.destroy({ directory: entry.id }).url;

    http.delete(url, {
        onSuccess: () => refetch(),
        onError: (errors) =>
            toast.error(
                Object.values(errors)[0] ??
                    'The request could not be completed.',
            ),
        onHttpException: (response) => {
            toast.error(
                (response.data as { message?: string })?.message ??
                    'The request could not be completed.',
            );
            return false;
        },
    });
}

function restoreEntry(entry: { id: number }, kind: EntryKind): void {
    const url =
        kind === 'file'
            ? filesRoutes.restore({ file: entry.id }).url
            : directoriesRoutes.restore({ directory: entry.id }).url;

    http.post(url, {
        onSuccess: () => refetch(),
        onError: (errors) =>
            toast.error(Object.values(errors)[0] ?? 'Restore failed.'),
        onHttpException: (response) => {
            toast.error(
                (response.data as { message?: string })?.message ??
                    'Restore failed.',
            );
            return false;
        },
    });
}

function purgeEntry(entry: { id: number }, kind: EntryKind): void {
    if (!window.confirm(t('Permanently delete this item? This cannot be undone.'))) return;
    const url =
        kind === 'file'
            ? filesRoutes.purge({ file: entry.id }).url
            : directoriesRoutes.purge({ directory: entry.id }).url;

    http.delete(url, {
        onSuccess: (response) => {
            toast.info(
                (response as { purged: boolean }).purged
                    ? 'Permanently deleted.'
                    : 'Deletion queued. The file will be removed when processing completes.',
            );
            refetch();
        },
        onError: (errors) =>
            toast.error(
                Object.values(errors)[0] ?? 'Permanent deletion failed.',
            ),
        onHttpException: (response) => {
            toast.error(
                (response.data as { message?: string })?.message ??
                    'Permanent deletion failed.',
            );
            return false;
        },
    });
}

const preparingDownloads = new Map<string, AbortController>();
const previewOpen = ref(false);
const previewFile = ref<FileEntry | null>(null);
const previewUrl = ref('');
const previewStream = shallowRef<ReadableStream<Uint8Array> | null>(null);
const previewError = ref('');
// Thumbnails are ephemeral and explicitly requested; no background Telegram
// download or decrypted/protected image persistence is introduced.
const thumbnails=shallowReactive(new Map<number,string>());
const thumbnailAttempted=ref<number[]>([]);
const thumbnailBusy=ref(false);
let thumbnailRequest:AbortController|undefined;
const thumbnailCandidates=computed(()=>props.filters.trash?[]:fileListing.value.data.filter(thumbnailEligible));
const thumbnailPending=computed(()=>thumbnailCandidates.value.filter(file=>!thumbnailAttempted.value.includes(file.id)&&!thumbnails.has(file.id)));
const imageGallery=computed(()=>props.filters.trash?[]:fileListing.value.data.filter(galleryEligible).map(file=>({id:file.id,name:file.name,thumbnail:thumbnails.get(file.id)})));
const thumbnailContext=computed(()=>JSON.stringify([sessionUserId.value,props.directory?.id,props.filters,fileListing.value.current_page,thumbnailCandidates.value.map(file=>[file.id,file.size,file.updated_at,file.connection_id])]));
function clearThumbnails():void{
    thumbnailRequest?.abort();thumbnailRequest=undefined;thumbnailBusy.value=false;
    for(const url of thumbnails.values())URL.revokeObjectURL(url);
    thumbnails.clear();thumbnailAttempted.value=[];
}
watch(thumbnailContext,clearThumbnails,{flush:'sync'});
watch(uploadScopeRevoked,revoked=>{if(revoked)clearThumbnails();},{flush:'sync'});
watch(sessionUserId,clearThumbnails,{flush:'sync'});
onBeforeUnmount(clearThumbnails);
async function loadThumbnails():Promise<void>{
    if(thumbnailBusy.value || !thumbnailPending.value.length)return;
    const controller=new AbortController();thumbnailRequest=controller;thumbnailBusy.value=true;
    const account=sessionUserId.value,epoch=browserLogoutEpoch(account),context=thumbnailContext.value;
    const valid=()=>thumbnailRequest===controller&&!controller.signal.aborted&&sessionUserId.value===account&&browserLogoutEpoch(account)===epoch&&thumbnailContext.value===context;
    try{
        requireOfflineWrite(account);
        if(!offlineScopeHeaders(account)['X-Roxifile-Offline-Scope'])throw new Error('Account scope unavailable');
        for(const file of thumbnailPending.value.slice(0,THUMBNAIL_BATCH)){
            if(!valid())break;
            thumbnailAttempted.value.push(file.id);
            try{
                const signal=AbortSignal.any([controller.signal,AbortSignal.timeout(60000)]);
                const saved=await resolveBrowserCopy(account,file.id,undefined,copy=>copy.size===file.size&&copy.encryption_header===null&&copy.encryption_mode==='none'&&copy.connection_id===file.connection_id).catch(()=>null);
                if(!valid())break;
                let bytes:Uint8Array<ArrayBuffer>;
                if(saved && saved.file.size===file.size)bytes=new Uint8Array(await saved.file.arrayBuffer());
                else {
                    const snapshot=await browserOriginal(file.id,signal,account);
                    if(!snapshot||snapshot.size!==file.size||snapshot.mime_type!==file.mime_type||snapshot.connection_id!==file.connection_id||snapshot.encryption_mode!=='none'||snapshot.encryption_header||snapshot.metadata_protected||!snapshot.checksum||!/^[a-f0-9]{64}$/.test(snapshot.checksum))throw new Error('Thumbnail source unavailable');
                    const url=await preparedDownloadUrl(file.id,signal,false,account);
                    if(!valid())break;
                    const response=await fetch(url,{headers:offlineScopeHeaders(account),cache:'no-store',redirect:'error',signal});
                    bytes=await readPreviewBytes(response,THUMBNAIL_SOURCE_BYTES,signal,file.size);
                    const hash=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',bytes)),b=>b.toString(16).padStart(2,'0')).join('');
                    if(hash!==snapshot.checksum)throw new Error('Thumbnail source changed');
                }
                if(!valid())break;
                const blob=await makeThumbnail(bytes,file.mime_type,signal);
                if(!valid())break;
                thumbnails.set(file.id,URL.createObjectURL(blob));
            }catch{/* A failed candidate stays an ordinary icon. */}
        }
    }catch{if(valid())toast.error(t('Image thumbnails could not be loaded.'));}
    finally{if(thumbnailRequest===controller){thumbnailRequest=undefined;thumbnailBusy.value=false;}}
}
function navigateGallery(id:number):void{
    if(!previewOpen.value||!previewFile.value||!galleryEligible(previewFile.value))return;
    if(!imageGallery.value.some(row=>row.id===previewFile.value?.id))return;
    const file=fileListing.value.data.find(row=>row.id===id&&galleryEligible(row));
    if(file)openDetails(file);
}

let previewGeneration = 0;
let previewAbort: AbortController | undefined;
let previewCiphertext: StagedFile | undefined;
let previewPlaintext: StagedFile | undefined;
let previewObjectUrl = '';
function clearPreviewResources(): void {
    previewAbort?.abort();
    previewAbort = undefined;
    previewStream.value = null;
    void previewCiphertext?.dispose();
    previewCiphertext = undefined;
    void previewPlaintext?.dispose();
    previewPlaintext = undefined;
    if (previewObjectUrl) URL.revokeObjectURL(previewObjectUrl);
    previewObjectUrl = '';
}
let unsubscribeBrowserAccount: (() => void) | undefined;
const browserCopyIds = ref<ReadonlySet<number>>(new Set());
async function refreshBrowserCopyIds(): Promise<void> {
    browserCopyIds.value = await availableBrowserCopyIds(vaultUserId);
}
onMounted(() => {
    unsubscribeBrowserAccount = onBrowserCopiesChanged(() => {
        const currentLogoutEpoch = browserLogoutEpoch(vaultUserId);
        // Pending logout, scope quarantine and retained-logout markers also
        // invalidate the page, even before the account/epoch event arrives.
        if (uploadScopeReady.value && !isUploadScopeActive()) stopScopedUploads();
        if (
            browserAccount() !== vaultUserId ||
            currentLogoutEpoch !== logoutEpoch
        ) {
            if (uploadEpoch !== null && (currentLogoutEpoch !== uploadEpoch || browserAccount() !== vaultUserId)) stopScopedUploads();
            logoutEpoch = currentLogoutEpoch;
            previewOpen.value = false;
            clearThumbnails();
            bulkOfflineRequest.value?.abort();
            zipRequest.value?.abort();
            for (const request of browserSaves.values()) request.abort();
            for (const id of vaultKeys.keys()) lockVault(id);
        }
        if (!uploadScopeRevoked.value && uploadEpoch === null && browserAccount() === vaultUserId && currentLogoutEpoch !== null) {
            uploadEpoch = currentLogoutEpoch;
        }
        if (!uploadScopeReady.value && !uploadScopeRevoked.value && isUploadScopeActive()) {
            uploadScopeReady.value = true;
            void restoreTus();
        }
        void refreshBrowserCopyIds();
    });
    void refreshBrowserCopyIds();
});
onBeforeUnmount(() => {
    unsubscribeBrowserAccount?.();
    previewGeneration++;
    clearPreviewResources();
    bulkOfflineRequest.value?.abort();
    zipRequest.value?.abort();
    for (const release of exportedDownloads) release();
    for (const request of browserSaves.values()) request.abort();
});
watch(
    previewOpen,
    (open) => {
        if (!open) {
            detailsFile.value = null;
            previewGeneration++;
            clearPreviewResources();
            previewUrl.value = '';
            previewFile.value = null;
        }
    },
    { flush: 'sync' },
);
async function preview(file: FileEntry): Promise<void> {
    if (detailsFile.value?.id !== file.id) {
        detailsFile.value =
            file.metadata_protected && !file.metadata_unlocked ? null : file;
        tagDraft.value = '';
        descriptionDraft.value = detailsFile.value?.description ?? '';
    }
    previewGeneration++;
    clearPreviewResources();
    previewFile.value = file;
    previewUrl.value = '';
    previewError.value = '';
    previewOpen.value = true;
    const types = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/avif',
        'application/pdf',
        'text/plain',
        'audio/mpeg',
        'audio/ogg',
        'audio/wav',
        'audio/webm',
        'audio/webm;codecs=opus',
        'video/mp4',
        'video/webm',
        'video/webm;codecs=vp8',
    ];
    const encryptedMediaTypes = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/avif',
        'audio/mpeg',
        'audio/ogg',
        'audio/wav',
        'audio/webm',
        'audio/webm;codecs=opus',
        'video/mp4',
        'video/webm',
        'video/webm;codecs=vp8',
    ];
    if (file.encryption_header || file.metadata_protected) {
        if (
            !file.encryption_header ||
            file.connection_id === null ||
            !vaultKeys.has(file.connection_id) ||
            (file.metadata_protected && !file.metadata_unlocked)
        ) {
            previewError.value =
                'Unlock this file’s vault and authenticate its details before previewing.';
            return;
        }
        if (!encryptedMediaTypes.includes(file.mime_type)) {
            previewError.value =
                'Protected preview is unavailable for this format. Use Download.';
            return;
        }
        if (
            file.mime_type.startsWith('image/') &&
            file.size > 16 * 1024 * 1024
        ) {
            previewError.value =
                'This protected image is too large to preview safely. Use Download.';
            return;
        }
    } else if (
        ((!types.includes(file.mime_type) || file.mime_type === 'text/plain') && !textPreviewable(file))
    ) {
        previewError.value =
            'Preview is unavailable for this format or size. Use Download.';
        return;
    }
    const generation = previewGeneration;
    const saved = await resolveBrowserCopy(
        vaultUserId,
        file.id,
        undefined,
        (copy) =>
            copy.size === file.size &&
            copy.encryption_header === (file.encryption_header ?? null) &&
            copy.connection_id === (file.connection_id ?? null),
    ).catch(() => null);
    const local = saved?.file;
    if (generation !== previewGeneration || !previewOpen.value) return;

    if (local && local.size === file.size) {
        if (file.encryption_header) {
            await receiveEncryptedDownload(file, null, true, local);
        } else {
            previewObjectUrl = URL.createObjectURL(
                local.slice(0, local.size, file.mime_type),
            );
            previewUrl.value = previewObjectUrl;
        }
        return;
    }

    void download(file, true);
}
const operationPoll = usePoll(
    2000,
    { only: ['operations'] },
    { autoStart: false },
);

type SaveHandle = {
    createWritable: () => Promise<FileSystemWritableFileStream>;
};
async function download(file: FileEntry, showPreview = false): Promise<void> {
    const requestPreviewGeneration = previewGeneration;
    if (
        file.metadata_protected &&
        (!file.metadata_unlocked || !file.encryption_header)
    ) {
        toast.error(
            'Unlock and authenticate protected metadata before downloading.',
        );
        return;
    }
    const generation =
        file.connection_id === null
            ? 0
            : (vaultGenerations.get(file.connection_id) ?? 0);
    if (
        file.encryption_header &&
        (file.connection_id === null || !vaultKeys.has(file.connection_id))
    ) {
        toast.error(
            'Select this file’s storage chat and unlock its vault before downloading.',
        );
        return;
    }
    const requestKey = `${file.id}:${showPreview ? 'preview' : 'export'}`;
    const previous = preparingDownloads.get(requestKey);
    if (previous && !previous.signal.aborted) return;
    const abort = new AbortController();
    preparingDownloads.set(requestKey, abort);
    downloadAborts.add(abort);
    if (showPreview) previewAbort = abort;
    const stillCurrent = (): boolean =>
        !abort.signal.aborted &&
        sessionUserId.value === vaultUserId &&
        (!showPreview ||
            (previewOpen.value &&
                requestPreviewGeneration === previewGeneration)) &&
        (!file.encryption_header ||
            (file.connection_id !== null &&
                vaultKeys.has(file.connection_id) &&
                (vaultGenerations.get(file.connection_id) ?? 0) ===
                    generation));

    let exportDestination: SaveHandle | undefined;
    try {
        if (
            file.encryption_header &&
            file.size > 32 * 1024 * 1024 &&
            !showPreview
        ) {
            const picker = (
                window as Window & {
                    showSaveFilePicker?: (options: {
                        suggestedName: string;
                    }) => Promise<SaveHandle>;
                }
            ).showSaveFilePicker;
            if (!picker) {
                toast.error(
                    'This browser cannot safely export encrypted files larger than 32 MiB. Use a browser with Save File support.',
                );
                return;
            }
            const handle = await picker.call(window, {
                suggestedName: file.name,
            });
            if (!stillCurrent()) return;
            exportDestination = handle;
        }
        toast.info('Preparing download…');
        // Wait on the individual operation, not on a partial Inertia page reload.
        // Regular downloads use the authenticated session, not offline storage scope.
        const url = await preparedDownloadUrl(
            file.id,
            AbortSignal.any([abort.signal, AbortSignal.timeout(300_000)]),
            showPreview,
            null,
        );
        if (!stillCurrent()) return;
        if (file.encryption_header) {
            await receiveEncryptedDownload(
                file,
                url,
                showPreview,
                undefined,
                exportDestination,
            );
        } else if (showPreview) {
            previewUrl.value = url;
        } else {
            window.location.href = url;
        }
    } catch (error) {
        if (
            !stillCurrent() ||
            (error instanceof Error && error.name === 'AbortError')
        )
            return;
        const message =
            error instanceof Error && error.name === 'TimeoutError'
                ? 'Download preparation timed out. Try again.'
                : error instanceof Error
                  ? error.message
                  : 'The download could not be prepared. Try again.';
        if (showPreview) previewError.value = message;
        toast.error(message);
    } finally {
        if (preparingDownloads.get(requestKey) === abort)
            preparingDownloads.delete(requestKey);
        if (previewAbort === abort) previewAbort = undefined;
        downloadAborts.delete(abort);
    }
}

async function receiveEncryptedDownload(
    file: FileEntry,
    url: string | null,
    showPreview = false,
    local?: File,
    exportDestination?: SaveHandle,
): Promise<void> {
    const key =
        file.connection_id === null
            ? undefined
            : vaultKeys.get(file.connection_id);
    if (!key || file.connection_id === null) {
        toast.error(
            'The vault is locked. Unlock it and prepare the download again.',
        );
        return;
    }
    const generation = vaultGenerations.get(file.connection_id) ?? 0;
    const abort = new AbortController();
    if (showPreview) previewAbort = abort;
    downloadAborts.add(abort);
    let ciphertext: StagedFile | undefined;
    let plaintext: StagedFile | undefined;
    let destination: FileSystemWritableFileStream | undefined;
    try {
        if (!showPreview)
            destination = await exportDestination?.createWritable();
        abort.signal.throwIfAborted();
        if (local) {
            ciphertext = { file: local, dispose: async () => {} };
        } else if (url) {
            const response = await fetch(url, {
                headers: { Accept: 'application/octet-stream' },
                signal: abort.signal,
            });
            ciphertext = await stageDownload(response, file.size, abort.signal);
        } else {
            throw new Error('No download source is available.');
        }
        if (showPreview) {
            const stream = await decryptFileStream(
                ciphertext.file,
                key,
                { userId: vaultUserId, connectionId: file.connection_id },
                abort.signal,
                file.encryption_header ?? undefined,
            );
            if (
                abort.signal.aborted ||
                !previewOpen.value ||
                previewFile.value?.id !== file.id ||
                (vaultGenerations.get(file.connection_id) ?? 0) !== generation
            ) {
                await ciphertext.dispose();
                return;
            }
            if (file.mime_type.startsWith('image/')) {
                const reader = stream.getReader();
                const chunks: Uint8Array<ArrayBuffer>[] = [];
                try {
                    while (true) {
                        abort.signal.throwIfAborted();
                        const { done, value } = await reader.read();
                        if (done) break;
                        const chunk = new Uint8Array(value.byteLength);
                        chunk.set(value);
                        chunks.push(chunk);
                    }
                    abort.signal.throwIfAborted();
                } catch (error) {
                    for (const chunk of chunks) chunk.fill(0);
                    throw error;
                } finally {
                    reader.releaseLock();
                }
                if (
                    !previewOpen.value ||
                    previewFile.value?.id !== file.id ||
                    (vaultGenerations.get(file.connection_id) ?? 0) !==
                        generation
                ) {
                    for (const chunk of chunks) chunk.fill(0);
                    await ciphertext.dispose();
                    return;
                }
                const image = new Blob(chunks, { type: file.mime_type });
                for (const chunk of chunks) chunk.fill(0);
                previewObjectUrl = URL.createObjectURL(image);
                previewUrl.value = previewObjectUrl;
                previewCiphertext = ciphertext;
                ciphertext = undefined;
                return;
            }
            const reader = stream.getReader();
            const stagedCiphertext = ciphertext;
            let stagedCiphertextDisposed = false;
            const disposeStagedCiphertext = async (): Promise<void> => {
                if (stagedCiphertextDisposed) return;
                stagedCiphertextDisposed = true;
                await stagedCiphertext.dispose();
                if (previewCiphertext === stagedCiphertext)
                    previewCiphertext = undefined;
            };
            previewStream.value = new ReadableStream<Uint8Array>(
                {
                    async pull(controller) {
                        try {
                            const { done, value } = await reader.read();
                            if (done) {
                                controller.close();
                                await disposeStagedCiphertext();
                            } else {
                                controller.enqueue(value);
                            }
                        } catch (error) {
                            controller.error(error);
                            await disposeStagedCiphertext();
                        }
                    },
                    async cancel(reason) {
                        await reader.cancel(reason).catch(() => {});
                        await disposeStagedCiphertext();
                    },
                },
                { highWaterMark: 1 },
            );
            previewCiphertext = stagedCiphertext;
            ciphertext = undefined;
            return;
        }
        plaintext = await decryptFile(
            ciphertext.file,
            key,
            { userId: vaultUserId, connectionId: file.connection_id },
            abort.signal,
            file.encryption_header ?? undefined,
            destination,
        );
        abort.signal.throwIfAborted();
        if (destination) {
            plaintext = undefined;
            toast.success('File decrypted and saved.');
            return;
        }
        const exported = plaintext;
        const objectUrl = URL.createObjectURL(exported.file);
        const release = (): void => {
            URL.revokeObjectURL(objectUrl);
            void exported.dispose();
            exportedDownloads.delete(release);
        };
        exportedDownloads.add(release);
        const anchor = document.createElement('a');
        anchor.href = objectUrl;
        anchor.download = file.name;
        document.body.appendChild(anchor);
        anchor.click();
        anchor.remove();
        toast.success('File decrypted. Download started.');
        plaintext = undefined;
        setTimeout(release, 60_000);
    } catch (error) {
        await destination?.abort().catch(() => {});
        if (
            showPreview &&
            previewOpen.value &&
            previewFile.value?.id === file.id &&
            !abort.signal.aborted
        ) {
            const authenticationFailure =
                error instanceof Error && error.name === 'OperationError';
            previewError.value = authenticationFailure
                ? 'Protected media could not be authenticated. The vault key may be wrong or the encrypted file may be damaged.'
                : error instanceof Error
                  ? error.message
                  : 'Protected media could not be authenticated. Use Download.';
        }
        toast.error(
            error instanceof Error
                ? error.message
                : 'Decryption failed. No file was exported.',
        );
    } finally {
        await ciphertext?.dispose();
        await plaintext?.dispose();
        if (previewAbort === abort) previewAbort = undefined;
        downloadAborts.delete(abort);
    }
}

watch(
    () => props.operations,
    async (operations) => {
        const snapshots = [...operations];
        const watchedIds = uploadCards.value
            .filter((card) => card.status === 'processing')
            .map((card) => card.operationId)
            .filter((id): id is number => id !== undefined)
            .filter(
                (id) =>
                    !snapshots.some(
                        (operation) => operation.operation_id === id,
                    ),
            );
        if (watchedIds.length) {
            try {
                const response = await fetch(
                    operationRoutes.index({
                        query: { ids: [...new Set(watchedIds)].slice(0, 20) },
                    }).url,
                    { headers: { Accept: 'application/json' } },
                );
                if (response.ok) {
                    const body = (await response.json()) as {
                        operations: Props['operations'];
                    };
                    snapshots.push(...body.operations);
                }
            } catch {
                // The next snapshot refresh retries an interrupted status lookup.
            }
        }
        for (const operation of snapshots) {
            if (operation.operation === 'upload')
                uploadTracker.record(operation, uploadCards.value);
        }
        if (
            operations.some((operation) =>
                [
                    'pending',
                    'processing',
                    'uploading',
                    'downloading',
                    'retrying',
                ].includes(operation.status),
            )
        ) {
            operationPoll.start();
        } else {
            operationPoll.stop();
        }
    },
    { immediate: true },
);

const operationForm = useHttp({});
function controlOperation(id: number, command: 'retry' | 'cancel'): void {
    const url =
        command === 'retry'
            ? operationRoutes.retry({ operation: id }).url
            : operationRoutes.cancel({ operation: id }).url;
    operationForm.post(url, {
        onSuccess: () => {
            if (command === 'retry') {
                const card = uploadCards.value.find(
                    (item) => item.operationId === id,
                );
                if (card) {
                    card.status = 'processing';
                    card.progress = 0;
                    card.error = undefined;
                }
            }
            refetch();
        },
        onHttpException: (response) => {
            const body = response.data as { message?: string };
            if (
                command === 'retry' &&
                body.message ===
                    'The original upload expired. Upload the file again.'
            ) {
                const card = uploadCards.value.find(
                    (item) => item.operationId === id,
                );
                if (card) {
                    uploadAgainFromBrowser(card);
                    return false;
                }
                toast.error(
                    'The original upload is unavailable. Select the file and upload it again.',
                );
                return false;
            }
            toast.error(body.message ?? 'The operation could not be updated.');
            return false;
        },
    });
}

// ── Helpers ─────────────────────────────────────────────────────────

function formatSize(bytes?: number | null): string {
    if (!bytes) {
        return '—';
    }

    const units = ['B', 'KB', 'MB', 'GB'];
    let value = bytes;
    let unit = 0;

    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }

    return `${value.toFixed(value >= 10 || unit === 0 ? 0 : 1)} ${units[unit]}`;
}

function formatDate(value?: string | null): string {
    if (!value) {
        return '—';
    }

    return new Date(value).toLocaleDateString(undefined, {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
    });
}

function fileTypeIcon(file?: { file_type?: string } | null) {
    switch (file?.file_type) {
        case 'image':
            return FileImage;
        case 'video':
            return FileVideo;
        case 'audio':
            return FileAudio;
        case 'document':
            return FileText;
        default:
            return FileIcon;
    }
}

async function onDrop(event: DragEvent): Promise<void> {
    dragging.value = false;
    if (!folderImportAllowed() || folderImportBusy.value) return;
    const transfer = event.dataTransfer;
    const items = Array.from(transfer?.items ?? []).filter(item => item.kind === 'file');
    const entries = items.map(item => item.webkitGetAsEntry?.() ?? null);
    if (!entries.some(entry => entry?.isDirectory)) {
        enqueueUploads(transfer?.files ?? null);
        return;
    }
    if (entries.some(entry => entry === null)) {
        toast.error(t('Could not import folders'));
        return;
    }
    const parentId = props.directory?.id ?? null;
    const selectedChat = props.filters.telegram_connection_id;
    const request = new AbortController();
    folderImportRequest.value = request;
    folderImportBusy.value = true;
    let plan: FolderImportPlan | undefined;
    try {
        plan = await folderPlanFromEntries(entries as FileSystemEntry[], request.signal);
    } catch {
        if (!request.signal.aborted) toast.error(t('Invalid or oversized folder structure.'));
    } finally {
        if (folderImportRequest.value === request) {
            folderImportRequest.value = undefined;
            folderImportBusy.value = false;
        }
    }
    if (plan && !request.signal.aborted && selectedChat === props.filters.telegram_connection_id) requestFolderImport(plan, parentId);
}
watch(
    () => props.selected_file?.id,
    () => {
        if (props.selected_file) void openDetails(props.selected_file);
    },
    { immediate: true },
);

const { t } = useLocalization();
</script>

<template>
    <div
        class="flex min-h-[calc(100svh-3rem)] flex-col gap-4"
        @dragover.prevent="dragging = true"
        @dragleave.prevent="dragging = false"
        @drop.prevent="onDrop"
    >
        <Head title="File Manager" />
        <FileShareDialog v-model:open="shareOpen" :target="shareTarget" />
        <FileTextEditor :file-id="editorFileId" @close="editorFileId = null" @saved="refetch" />
        <FileArchivePreview :file-id="archiveFileId" :enqueue="enqueueArchivePlan" @close="archiveFileId = null" />
        <Dialog :open="encryptedCopySource!==null||encryptedCopyHistory||mixedTreeId!==null" @update:open="value=>{if(!value)closeEncryptedCopy();}">
            <DialogContent class="sm:max-w-md">
                <DialogTitle>{{ t(mixedTreeId!==null?'Copy mixed folder tree':'Copy encrypted files') }}</DialogTitle>
                <DialogDescription>{{ t('Unlock both vaults. Contents are re-encrypted on this device; the original is preserved. Large files require browser private storage and must fit the destination upload limit.') }}</DialogDescription>
                <div v-if="encryptedCopyHistory&&!encryptedPlan" class="max-h-64 space-y-2 overflow-auto">
                    <p v-if="!encryptedPlans.length&&!encryptedCopyBusy" class="text-sm">{{ t('No encrypted migration plans') }}</p>
                    <div v-for="plan in encryptedPlans" :key="plan.batch" class="flex flex-wrap items-center justify-between gap-2 rounded border p-2 text-sm">
                        <span>{{ plan.verified }}/{{ plan.total }} {{ t('Verified') }} · {{ t(plan.cancelled?'Cancelled':plan.finished?'Verified':'Pending') }}</span>
                        <Button size="sm" variant="outline" :disabled="encryptedCopyBusy" @click="selectEncryptedPlan(plan.batch)">{{ t('Open migration') }}</Button>
                    </div>
                </div>
                <template v-if="!encryptedPlan&&!encryptedCopyHistory">
                    <div v-if="mixedTree" class="space-y-2">
                        <p class="text-sm">{{ mixedTree.files.length }} {{ t('Files') }} · {{ mixedTree.folders }} {{ t('Folders') }}</p>
                        <label class="block text-sm">{{ t('Destination folder name') }}<input v-model="mixedTreeName" maxlength="128" :disabled="encryptedCopyBusy||!!pendingEncryptedPlan" class="mt-1 w-full rounded border bg-background p-2"/></label>
                        <label v-if="mixedObservedCount" class="flex items-start gap-2 rounded border p-2 text-sm">
                            <input type="checkbox" data-test="mixed-tree-observed-consent" v-model="acceptMixedObserved" :disabled="encryptedCopyBusy||!!pendingEncryptedPlan" class="mt-1"/>
                            <span>{{ mixedObservedCount }} · {{ t('Accept observed integrity for legacy files. The first remote read is pinned; historical original bytes cannot be proved. Protected files must authenticate locally. Originals are preserved.') }}</span>
                        </label>
                        <p class="text-xs text-muted-foreground">{{ t('A new root folder is created from this snapshot. Ordinary files use server-side copy; protected files are re-encrypted on this device. Originals are preserved.') }}</p>
                    </div>

                    <label v-if="!mixedTree&&encryptedCopySources.length" class="flex items-start gap-2 rounded border p-2 text-sm">
                        <input type="checkbox" v-model="acceptMixedObserved" :disabled="encryptedCopyBusy||!!pendingEncryptedPlan" class="mt-1"/>
                        <span>{{ t('Allow observed integrity if selected encrypted files lack an original checksum. Protected files must authenticate locally.') }}</span>
                    </label>
                    <div v-for="group in encryptedCopyGroups" :key="group.mode" class="space-y-1">
                        <label class="block text-sm">{{ t('Destination Storage Chat') }} · {{ group.mode==='none'?t('Unencrypted'):group.mode==='contents'?t('Contents encryption'):t('Contents and metadata encryption') }} ({{ group.files.length }})
                            <select v-model="encryptedCopyDestinations[group.mode]" :disabled="encryptedCopyBusy||!!pendingEncryptedPlan" class="mt-1 w-full rounded border bg-background p-2"><option :value="null">{{ t('Choose a storage chat') }}</option><option v-for="c in group.choices" :key="c.id" :value="c.id">{{ c.name }}</option></select>
                        </label>
                        <p v-if="!group.choices.length" class="text-xs text-muted-foreground">{{ t('Unlock another vault with the same encryption mode first.') }}</p>
                    </div>
                </template>
                <p v-if="encryptedCopyStatus" role="status" class="text-sm">{{ encryptedCopyStatus }}</p>
                <p v-if="encryptedCopyError" role="alert" class="text-sm text-destructive">{{ encryptedCopyError }}</p>
                <template v-if="encryptedPlan">
                    <p class="text-sm">{{ encryptedPlan.entries.filter(e=>e.verified_at).length }}/{{ encryptedPlan.entries.length }} {{ t('Verified') }}</p>
                    <p class="text-xs break-all">{{ t('Migration plan ID') }}: <code dir="ltr">{{ encryptedPlan.batch }}</code></p>
                    <div class="max-h-48 space-y-1 overflow-auto text-xs">
                        <p v-for="row in encryptedPlan.entries" :key="row.source_id">{{ t('Source File ID') }}: {{ row.source_id }} → {{ row.file_id??'—' }} · {{ row.verified_at?t('Verified'):row.status }}<span v-if="row.integrity_origin==='observed'" class="text-muted-foreground"> · {{ t('Observed integrity') }}</span></p>
                    </div>
                    <p v-if="!encryptedPlanReady&&!encryptedPlan.cancelled&&!encryptedPlan.finished" class="text-xs text-muted-foreground">{{ t('Unlock the required source and destination vaults, then reopen this migration.') }}</p>
                </template>
                <p class="text-xs text-muted-foreground">{{ t('Files are processed sequentially. If a copy fails, remaining files are not submitted. Closing this dialog stops further submissions; accepted uploads may finish independently.') }}</p>
                <DialogFooter class="flex-wrap">
                    <Button variant="outline" @click="closeEncryptedCopy">{{ t('Close') }}</Button>
                    <Button v-if="encryptedPlan&&!encryptedPlan.cancelled&&!encryptedPlan.finished" variant="outline" :disabled="encryptedCopyBusy" @click="cancelEncryptedPlan">{{ t('Cancel remaining entries') }}</Button>
                    <Button v-if="encryptedPlan&&!encryptedPlan.cancelled&&!encryptedPlan.finished" :disabled="encryptedCopyBusy||!encryptedPlanReady" @click="runEncryptedCopy">{{ t('Resume migration') }}</Button>
                    <Button v-if="!encryptedPlan&&!encryptedCopyHistory" :disabled="encryptedCopyBusy||(!encryptedCopyReady&&!pendingEncryptedPlan)" @click="runEncryptedCopy">{{ t(mixedTreeId!==null?'Copy mixed folder tree':'Copy encrypted files') }}</Button>
                    <Button v-if="encryptedCopyHistory&&!encryptedPlan" variant="outline" :disabled="encryptedCopyBusy" @click="openEncryptedPlanHistory">{{ t('Refresh') }}</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
        <StorageCopies :open="storageCopiesOpen" :files="storageCopyFiles" :source-directory-id="storageCopyTree" :directory-id="props.directory?.id??null" @close="closeStorageCopies" @changed="refetch"/>
        <DuplicateCleanup :file-id="duplicateFileId" @close="duplicateFileId = null" @changed="onDuplicateCleanup" />
        <AddToCollection :file-ids="collectionFileIds" :collections="organization.collections" :busy="organizationBusy" :submit="organize" @close="collectionFileIds = []" />
        <header
            class="bg-card -mx-4 -mt-4 flex flex-wrap items-center justify-between gap-3 border-b px-4 py-3 md:-mx-6 md:px-6"
            data-test="file-manager-header"
        >
            <div class="flex min-w-0 items-center gap-3">
                <SidebarTrigger class="-ml-1 shrink-0" />
                <span class="font-medium">{{ t('File Manager') }}</span>
            </div>
            <div
                class="flex max-w-full flex-wrap items-center gap-2"
                aria-label="Header actions"
            >
                <LanguageSelector />
                <Button
                    variant="outline"
                    size="sm"
                    data-test="new-folder-button"
                    :disabled="!!activeSavedView"
                    @click="openNewFolder"
                >
                    <FolderPlus class="size-4" />
                    {{ t('New folder') }}
                </Button>

                <Button
                    size="sm"
                    data-test="upload-button"
                    :disabled="!!activeSavedView"
                    @click="openUploadPicker"
                >
                    <Upload class="size-4" />
                    Upload
                </Button>
                <Button variant="outline" size="sm" :disabled="!uploadScopeReady||uploadScopeRevoked" @click="openStorageCopies()">{{ t('Storage copies') }}</Button>
                <Button variant="outline" size="sm" :disabled="!uploadScopeReady||uploadScopeRevoked" @click="openEncryptedPlanHistory">{{ t('Encrypted migrations') }}</Button>
                <Button v-if="props.directory&&!filters.trash&&!activeSavedView" variant="outline" size="sm" :disabled="!uploadScopeReady||uploadScopeRevoked" @click="openStorageCopyTree">{{ t('Copy current folder tree') }}</Button>
                <Button v-if="props.directory&&!filters.trash&&!activeSavedView" variant="outline" size="sm" :disabled="!uploadScopeReady||uploadScopeRevoked" @click="openMixedTree">{{ t('Copy mixed folder tree') }}</Button>
                <Button variant="outline" size="sm" data-test="placement-upload-button"
                    :disabled="!!activeSavedView || filters.trash || folderImportBusy || !uploadScopeReady || uploadScopeRevoked"
                    @click="placementInput?.click()"><SlidersHorizontal class="size-4"/>{{ t('Upload with placement rules') }}</Button>
                <input ref="placementInput" type="file" multiple class="hidden" @change="pickPlacement"/>
                <Button variant="outline" size="sm" data-test="upload-folder-button"
                    :disabled="!!activeSavedView || filters.trash || folderImportBusy"
                    @click="folderInput?.click()">
                    <FolderInput class="size-4" />
                    {{ folderImportBusy ? t('Importing folders…') : t('Upload folder') }}
                </Button>
                <input ref="folderInput" type="file" webkitdirectory multiple class="hidden" @change="onFolderPicked" />
                <input
                    ref="fileInput"
                    data-test="regular-upload-input"
                    type="file"
                    multiple
                    class="hidden"
                    @change="
                        enqueueUploads(
                            ($event.target as HTMLInputElement).files,
                            true,
                        );
                        ($event.target as HTMLInputElement).value = '';
                    "
                />
            </div>
        </header>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <Heading
                variant="small"
                :title="
                    activeSavedView?.name ??
                    (filters.trash
                        ? 'Trash'
                        : (directory?.name ??
                          (selectedChatName || t('File Manager'))))
                "
                :description="
                    activeSavedView
                        ? t(
                              'Virtual view — files remain in their original folders.',
                          )
                        : selectedChatName
                          ? t('Files in this storage chat')
                          : t('Files from all storage chats')
                "
            />

            <Badge
                v-if="selectedChatName"
                variant="secondary"
                data-test="active-storage-chat"
            >
                {{ selectedChatName }}
            </Badge>
            <Button v-if="!availableConnections.length" size="sm" as-child>
                <Link :href="telegramConnections()">Connect Chat</Link>
            </Button>
        </div>
        <StoragePlacementPreview :files="placementFiles" :directory-id="placementDirectory" :unlocked="Array.from(vaultKeys.keys())"
            :max-upload-bytes="props.max_upload_bytes" :connected-ids="props.connections.map(c=>c.id)" @close="closePlacement" @confirm="enqueuePlacement"/>
        <Dialog :open="uploadDestinationOpen" @update:open="(open) => { uploadDestinationOpen = open; if (!open) { pendingFolderImport = null; pendingUploadFiles = []; } }">
            <DialogContent data-test="upload-destination-dialog">
                <DialogHeader>
                    <DialogTitle>{{ t('Choose a storage chat') }}</DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'Select which Telegram chat should store these files.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>
                <Select v-model="uploadDestinationId">
                    <SelectTrigger aria-label="Upload destination chat">
                        <SelectValue :placeholder="t('Select a chat')" />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem
                            v-for="connection in props.connections"
                            :key="connection.id"
                            :value="connection.id"
                            >{{ connection.name }}</SelectItem
                        >
                    </SelectContent>
                </Select>
                <DialogFooter>
                    <Button
                        variant="outline"
                        @click="uploadDestinationOpen = false; pendingFolderImport = null; pendingUploadFiles = []"
                        >{{ t('Cancel') }}</Button
                    >
                    <Button
                        :disabled="!uploadDestinationId"
                        @click="confirmUploadDestination"
                    >
                        {{
                            pendingFolderImport || pendingUploadFiles.length
                                ? t('Upload files')
                                : t('Choose files')
                        }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
        <p
            v-if="!availableConnections.length && !filters.trash"
            class="text-muted-foreground text-sm"
            role="status"
        >
            To upload files, first connect a Telegram group or channel in
            Storage Chats.
        </p>

        <p
            v-if="privateConnection"
            class="text-muted-foreground text-sm"
            role="status"
        >
            Protected search and tags stay on this device. Folder paths remain
            readable.
            {{ metadataLoading ? 'Authenticating metadata…' : '' }}
        </p>
        <p v-if="metadataError" class="text-destructive text-sm" role="alert">
            {{ metadataError }}
        </p>
        <!-- Only surface actionable worker alerts in File Manager. -->
        <div
            v-if="(workerStatus?.flagged_files ?? 0) > 0"
            class="text-muted-foreground flex flex-wrap items-center gap-3 text-sm"
        >
            <Badge variant="outline" class="text-amber-600">
                <TriangleAlert class="size-3" />
                {{ workerStatus?.flagged_files }} file(s) need review
            </Badge>
        </div>

        <p
            v-if="activeSavedView && saved_view_unavailable"
            class="text-destructive text-sm"
            role="alert"
        >
            {{
                t(
                    'A saved view contains an unavailable tag, folder or storage source.',
                )
            }}
        </p>
        <!-- Toolbar -->
        <div
            class="flex flex-wrap items-center gap-2"
            data-test="file-manager-toolbar"
        >
            <div class="relative min-w-0 flex-1 basis-48 sm:max-w-xs">
                <Search
                    class="text-muted-foreground pointer-events-none absolute start-2.5 top-2 size-4"
                />
                <Input
                    v-model="search"
                    class="h-8 ps-8"
                    type="search"
                    placeholder="Search files…"
                    data-test="files-search"
                    @input="onSearchInput"
                />
            </div>

            <div
                class="flex items-center rounded-md border"
                data-test="view-toggle"
                role="group"
                :aria-label="t('View settings')"
            >
                <Button
                    :variant="view === 'list' ? 'secondary' : 'ghost'"
                    size="icon"
                    class="size-8 rounded-e-none border-0"
                    :aria-label="t('List view')"
                    :title="t('List view')"
                    :aria-pressed="view === 'list'"
                    @click="setView('list')"
                >
                    <List class="size-4" />
                </Button>
                <Button
                    :variant="view === 'grid' ? 'secondary' : 'ghost'"
                    size="icon"
                    class="size-8 rounded-none border-0"
                    :aria-label="t('Grid view')"
                    :title="t('Grid view')"
                    :aria-pressed="view === 'grid'"
                    @click="setView('grid')"
                >
                    <LayoutGrid class="size-4" />
                </Button>
                <div class="bg-border h-5 w-px" aria-hidden="true" />
                <Button
                    :variant="viewPreferences.density === 'compact' ? 'secondary' : 'ghost'"
                    size="icon"
                    class="size-8 rounded-s-none border-0"
                    data-test="compact-view-toggle"
                    :aria-label="t('Compact view')"
                    :title="t('Compact view')"
                    :aria-pressed="viewPreferences.density === 'compact'"
                    @click="setDensity(viewPreferences.density !== 'compact')"
                >
                    <ListCollapse class="size-4" />
                </Button>
            </div>

            <Button v-if="thumbnailCandidates.length" size="icon" variant="outline" class="size-8"
                :aria-label="t('Load image thumbnails')" :title="t('Load image thumbnails')" data-test="load-thumbnails"
                :disabled="thumbnailBusy || !thumbnailPending.length" @click="loadThumbnails">
                <FileImage class="size-4"/>
            </Button>
            <Button v-if="thumbnailBusy" size="icon" variant="ghost" class="size-8" :aria-label="t('Cancel')" @click="clearThumbnails"><X class="size-4"/></Button>
            <Sheet v-model:open="filtersOpen">
                <SheetTrigger as-child>
                    <Button
                        variant="outline"
                        size="sm"
                        data-test="advanced-filters-trigger"
                    >
                        <SlidersHorizontal class="size-4" />
                        Filters
                        <Badge v-if="activeFilterCount" variant="secondary">{{
                            activeFilterCount
                        }}</Badge>
                    </Button>
                </SheetTrigger>
                <SheetContent
                    side="right"
                    class="w-full overflow-y-auto sm:max-w-md"
                    data-test="advanced-filters-panel"
                >
                    <SheetHeader>
                        <SheetTitle>Search filters</SheetTitle>
                        <SheetDescription
                            >Filter by chat, type, tag, date, and
                            location.</SheetDescription
                        >
                    </SheetHeader>
                    <form
                        class="flex flex-col gap-4 p-4"
                        @submit.prevent="applyFilters"
                    >
                        <div class="space-y-2">
                            <Label>Storage chat</Label>
                            <Select
                                :model-value="draftChatFilter || 'all'"
                                @update:model-value="updateDraftChat"
                            >
                                <SelectTrigger
                                    class="w-full"
                                    data-test="chat-filter"
                                    aria-label="Filter by chat"
                                >
                                    <SelectValue placeholder="All chats" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all"
                                        >All chats</SelectItem
                                    >
                                    <SelectItem
                                        v-for="connection in filter_connections"
                                        :key="connection.id"
                                        :value="String(connection.id)"
                                    >
                                        {{
                                            connection.chat_title
                                                ? `${connection.chat_title} (${connection.name})`
                                                : connection.name
                                        }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                        <div class="space-y-2">
                            <Label>File type</Label>
                            <Select v-model="draftTypeFilter">
                                <SelectTrigger
                                    class="w-full"
                                    data-test="type-filter"
                                >
                                    <SelectValue placeholder="All types" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all"
                                        >All types</SelectItem
                                    >
                                    <SelectItem value="image"
                                        >Images</SelectItem
                                    >
                                    <SelectItem value="video"
                                        >Videos</SelectItem
                                    >
                                    <SelectItem value="audio">Audio</SelectItem>
                                    <SelectItem value="pdf">PDF</SelectItem>
                                    <SelectItem value="document"
                                        >Documents</SelectItem
                                    >
                                    <SelectItem value="spreadsheet"
                                        >Spreadsheets</SelectItem
                                    >
                                    <SelectItem value="presentation"
                                        >Presentations</SelectItem
                                    >
                                    <SelectItem value="archive"
                                        >Archives</SelectItem
                                    >
                                    <SelectItem value="text">Text</SelectItem>
                                    <SelectItem value="other">Other</SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                        <div class="space-y-2" data-test="tag-filter">
                            <Label>{{ t('Tags') }}</Label>
                            <Select
                                v-if="
                                    draftChatFilter === connectionFilter &&
                                    privateConnection
                                "
                                v-model="draftTagFilter"
                                :disabled="
                                    draftChatFilter !== connectionFilter &&
                                    draftTagOptions.length === 0
                                "
                            >
                                <SelectTrigger class="w-full">
                                    <SelectValue placeholder="All tags" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all"
                                        >All tags</SelectItem
                                    >
                                    <SelectItem
                                        v-for="tag in draftTagOptions"
                                        :key="tag.id"
                                        :value="
                                            draftChatFilter ===
                                                connectionFilter &&
                                            privateConnection
                                                ? tag.name
                                                : String(tag.id)
                                        "
                                    >
                                        {{ tag.name }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            <template v-else-if="draftTagOptions.length > 0">
                                <Select v-model="draftTagMode">
                                    <SelectTrigger class="w-full"
                                        ><SelectValue
                                    /></SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="any">{{
                                            t('Any selected tag (OR)')
                                        }}</SelectItem>
                                        <SelectItem value="all">{{
                                            t('All selected tags (AND)')
                                        }}</SelectItem>
                                        <SelectItem value="none">{{
                                            t('Exclude selected tags (NOT)')
                                        }}</SelectItem>
                                    </SelectContent>
                                </Select>
                                <div
                                    class="border-input max-h-40 space-y-1 overflow-y-auto rounded-md border p-2"
                                >
                                    <label
                                        v-for="tag in draftTagOptions"
                                        :key="tag.id"
                                        class="flex cursor-pointer items-center gap-2 text-sm"
                                    >
                                        <input
                                            v-model="draftTagIds"
                                            type="checkbox"
                                            :value="tag.id"
                                            :disabled="
                                                draftTagIds.length >= 20 &&
                                                !draftTagIds.includes(tag.id)
                                            "
                                            class="accent-primary size-4"
                                        />
                                        <span
                                            v-if="tag.color"
                                            class="size-2 shrink-0 rounded-full"
                                            :style="{
                                                backgroundColor: tag.color,
                                            }"
                                            aria-hidden="true"
                                        />
                                        <span class="truncate">{{
                                            tag.name
                                        }}</span>
                                    </label>
                                </div>
                            </template>
                            <p
                                v-if="
                                    draftChatFilter !== connectionFilter &&
                                    draftTagOptions.length === 0
                                "
                                class="text-muted-foreground text-xs"
                            >
                                Apply the selected chat first to load protected
                                tags.
                            </p>
                        </div>
                        <label class="flex flex-col gap-2 text-sm"
                            >MIME type<Input
                                v-model="draftMimeFilter"
                                placeholder="application/pdf"
                        /></label>
                        <template
                            v-if="
                                !availableConnections.some(
                                    (item) =>
                                        item.id === Number(draftChatFilter) &&
                                        item.encryption_mode ===
                                            'contents_and_metadata',
                                )
                            "
                        >
                            <label class="grid gap-1 text-sm"
                                >{{ t('Description contains')
                                }}<Input
                                    v-model="draftDescription"
                                    maxlength="255"
                            /></label>
                            <div class="grid grid-cols-2 gap-2">
                                <label class="grid gap-1 text-sm"
                                    >{{ t('Minimum size (bytes)')
                                    }}<Input
                                        :model-value="draftMinSize ?? ''"
                                        type="number"
                                        min="0"
                                        step="1"
                                        @update:model-value="
                                            (value) =>
                                                (draftMinSize =
                                                    value === ''
                                                        ? null
                                                        : Number(value))
                                        "
                                /></label>
                                <label class="grid gap-1 text-sm"
                                    >{{ t('Maximum size (bytes)')
                                    }}<Input
                                        :model-value="draftMaxSize ?? ''"
                                        type="number"
                                        min="0"
                                        step="1"
                                        @update:model-value="
                                            (value) =>
                                                (draftMaxSize =
                                                    value === ''
                                                        ? null
                                                        : Number(value))
                                        "
                                /></label>
                            </div>
                        </template>
                        <label class="text-sm"
                            >Created after<Input
                                v-model="draftCreatedAfter"
                                type="date"
                        /></label>
                        <label class="text-sm"
                            >Created before<Input
                                v-model="draftCreatedBefore"
                                type="date"
                        /></label>
                        <div v-if="!filters.trash && !activeSavedView && !availableConnections.some(item => item.id === Number(draftChatFilter) && item.encryption_mode !== 'none')" class="space-y-1">
                            <label class="flex items-center gap-2 text-sm">
                                <input v-model="draftDuplicatesOnly" type="checkbox" data-test="duplicates-only-filter" />
                                {{ t('Duplicate files only') }}
                            </label>
                            <p class="text-muted-foreground text-xs">{{ t('Matches stored SHA-256 and size across your unencrypted library. No files are deleted.') }}</p>
                        </div>
                        <label class="flex items-center gap-2 text-sm"
                            ><input
                                v-model="draftSearchEverywhere"
                                type="checkbox"
                            />Search all folders</label
                        >
                        <div
                            class="flex items-center justify-between gap-2 pt-2"
                        >
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                @click="clearDraftFilters"
                            >
                                Clear filters
                            </Button>
                            <Button type="submit" size="sm"
                                >Apply filters</Button
                            >
                        </div>
                    </form>
                </SheetContent>
            </Sheet>
            <Button variant="outline" size="icon" class="size-8" data-test="file-view-settings" :aria-label="t('View settings')" :title="t('View settings')" @click="viewSettingsOpen = true">
                <SlidersHorizontal class="size-4" />
            </Button>
            <Dialog v-model:open="viewSettingsOpen">
                <DialogContent class="max-h-[90dvh] overflow-y-auto sm:max-w-md">
                    <DialogHeader><DialogTitle>{{ t('View settings') }}</DialogTitle><DialogDescription>{{ t('Display preferences are saved for this account in this browser.') }}</DialogDescription></DialogHeader>
                    <div class="space-y-2 rounded-md border p-3">
                        <p class="text-sm font-medium">{{ t('List columns') }}</p>
                        <label v-for="column in optionalColumns" :key="column" class="flex items-center gap-2 text-sm">
                            <input type="checkbox" :checked="showColumn(column)" @change="setColumn(column,($event.target as HTMLInputElement).checked)" />{{ t(columnLabels[column]) }}
                        </label>
                    </div>
                    <div class="space-y-1 text-xs text-muted-foreground">
                        <p class="font-medium text-foreground">{{ t('Keyboard shortcuts') }}</p>
                        <p>↑ ↓ / ← → · {{ t('Navigate entries') }}</p>
                        <p>Home / End · {{ t('First or last entry') }}</p>
                        <p>Enter · {{ t('Open entry') }} · Space · {{ t('Toggle selection') }}</p>
                        <p>Shift + ↑ / ↓ · {{ t('Select range') }}</p>
                        <p>Ctrl / Cmd + A · {{ t('Select all files on this page') }}</p>
                        <p>F2 · {{ t('Rename') }} · Shift + F10 · {{ t('File actions') }}</p>
                        <p>Delete · {{ t('Move to trash') }} · Esc · {{ t('Clear selection') }}</p>
                    </div>
                    <DialogFooter><Button variant="outline" @click="resetViewPreferences">{{ t('Reset view settings') }}</Button><Button @click="viewSettingsOpen = false">{{ t('Close') }}</Button></DialogFooter>
                </DialogContent>
            </Dialog>
            <SavedFileViews
                :views="saved_views ?? []"
                :active="activeSavedView"
                :current="currentSavedFilters"
                :can-save-current="
                    !privateConnection &&
                    !filters.trash &&
                    !saved_view_unavailable
                "
                :tags="tagOptions"
                :connections="savableConnections"
                :directory="directory"
            />
            <ConnectionVault
                v-if="
                    selectedConnection &&
                    selectedConnection.encryption_mode !== 'none'
                "
                compact
                :key="selectedConnection.id"
                :context="{
                    userId: sessionUserId,
                    connectionId: selectedConnection.id,
                }"
                :mode="selectedConnection.encryption_mode"
                :envelope="selectedConnection.vault_envelope"
                @unlocked="unlockConnection"
                @locked="lockVault"
                @configured="
                    router.reload({
                        only: ['connections', 'vault_connections'],
                    })
                "
            />
            <div
                v-if="activeSavedView"
                class="flex min-w-0 items-center gap-1 rounded-md border px-1.5"
                :title="
                    t(
                        'Matching files update automatically. Changing filters opens a regular search.',
                    )
                "
            >
                <Badge variant="secondary">{{
                    activeSavedView.kind === 'smart_folder'
                        ? t('Smart folder')
                        : t('Saved search')
                }}</Badge>
                <Button
                    type="button"
                    size="icon-sm"
                    variant="ghost"
                    class="size-7"
                    :title="t('Close view')"
                    :aria-label="t('Close view')"
                    @click="openDirectory(null)"
                    ><X class="size-4"
                /></Button>
            </div>
            <div class="grow" />

            <Button
                :variant="filters.trash ? 'secondary' : 'ghost'"
                size="sm"
                data-test="trash-toggle"
                @click="toggleTrash"
            >
                <Trash2 class="size-4" />
                {{ t('Trash') }}
            </Button>
        </div>

        <p v-if="props.tus_transfers_enabled && props.tus_admission_paused && !filters.trash" class="text-muted-foreground text-xs px-2 py-1" role="status" data-test="tus-admission-paused">
            {{ t('New resumable uploads are paused. New selections use standard uploads; existing transfers can continue.') }}
        </p>

        <TusTransferManager
            v-if="props.tus_transfers_enabled && !filters.trash && uploadScopeReady && !uploadScopeRevoked"
            :key="String(usePage().props.auth.user.id) + ':' + (uploadScope?.account ?? '')"
            :scope="uploadScope?.account"
            :scope-active="isUploadScopeActive"
            :browser-rows="tusBrowserRows"
            :revision="tusRevision"
            :before-cancel="pauseTus"
            :after-action="(id, action) => action !== 'retry' ? releaseTus(id) : undefined"
            @resume-browser="resumeTus"
            @pause-browser="pauseTus"
            @snapshot="onTusSnapshot"
        />

        <!-- Upload cards -->
        <Teleport to="body">
            <div
                v-if="visibleUploadCards.length"
                class="fixed right-4 bottom-4 left-4 z-40 flex max-h-[50dvh] flex-col gap-2 overflow-y-auto sm:left-auto sm:w-96"
                role="region"
                aria-label="File uploads"
            >
                <div
                    v-for="card in visibleUploadCards"
                    :key="card.key"
                    :data-test="`upload-card-${card.status}`"
                    class="bg-card flex shrink-0 items-center gap-3 rounded-lg border p-3 shadow-lg"
                >
                    <Upload class="text-muted-foreground size-4 shrink-0" />
                    <div class="min-w-0 grow">
                        <div class="truncate text-sm font-medium">
                            {{ card.name }}
                        </div>
                        <div
                            class="bg-muted mt-1 h-1.5 overflow-hidden rounded-full"
                        >
                            <div
                                class="bg-primary h-full transition-all"
                                :style="{ width: `${card.progress}%` }"
                            />
                        </div>
                        <div
                            v-if="card.error"
                            class="text-destructive mt-1 text-xs"
                        >
                            {{ card.error }}
                        </div>
                    </div>
                    <Badge
                        v-if="card.status === 'uploading'"
                        variant="secondary"
                        >{{ card.tus ? t('Preparing resumable upload') : card.progress + '%' }}</Badge
                    >
                    <Badge
                        v-else-if="card.status === 'processing'"
                        variant="secondary"
                        >Telegram {{ card.progress }}%</Badge
                    >
                    <Badge v-else-if="card.status === 'done'" variant="default"
                        >Done</Badge
                    >
                    <span
                        v-else-if="card.needsReview || card.tus"
                        class="text-muted-foreground text-xs"
                        >{{ card.tus ? t('Transfer status unavailable') : 'Review before retrying' }}</span
                    >
                    <Button
                        v-else
                        variant="outline"
                        size="sm"
                        @click="retryUpload(card)"
                    >
                        {{
                            card.canRetryOperation === false
                                ? 'Upload again'
                                : 'Retry'
                        }}
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon"
                        class="size-7"
                        :disabled="card.tus && activeUpload === card.key"
                        @click="dismissUpload(card)"
                    >
                        <X class="size-3.5" />
                    </Button>
                </div>
            </div>
        </Teleport>

        <section
            class="overflow-hidden rounded-xl border"
            data-test="file-listing-panel"
        >
            <nav
                aria-label="Directory breadcrumb"
                class="text-muted-foreground flex min-w-0 flex-wrap items-center justify-between gap-2 border-b px-4 py-3 text-sm"
            >
                <div class="flex min-w-0 flex-wrap items-center gap-1">
                    <button
                        class="hover:text-foreground"
                        :class="{ 'text-foreground font-medium': !directory }"
                        @click="openDirectory(null)"
                    >
                        {{ t('My Files') }}
                    </button>
                    <template v-if="activeSavedView"
                        ><span>/</span
                        ><span class="text-foreground font-medium">{{
                            activeSavedView.name
                        }}</span></template
                    >
                    <template
                        v-for="crumb in activeSavedView ? [] : breadcrumbs"
                        :key="crumb.path"
                    >
                        <span>/</span>
                        <button
                            v-if="crumb.id"
                            class="hover:text-foreground"
                            :class="{
                                'text-foreground font-medium':
                                    crumb.path === directory?.path,
                            }"
                            @click="openDirectory(crumb.id)"
                        >
                            {{ crumb.name }}
                        </button>
                        <span v-else class="text-foreground font-medium">{{
                            crumb.name
                        }}</span>
                    </template>
                </div>
                <div
                    v-if="!filters.trash && selectedIds.length"
                    class="ms-auto flex shrink-0 items-center gap-1"
                    :class="'max-w-full flex-wrap justify-end'"
                    data-test="breadcrumb-bulk-actions"
                    role="group"
                    :aria-label="t('Selected file actions')"
                >
                    <Badge
                        variant="secondary"
                        class="me-1"
                        data-test="selected-files-count"
                    >
                        {{ selectedIds.length }} {{ t('selected') }}
                    </Badge>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="size-8"
                        :title="t('Save selected files offline')"
                        :aria-label="t('Save selected files offline')"
                        :disabled="!!bulkOfflineRequest"
                        data-test="bulk-save-offline"
                        @click="saveSelectedOffline"
                        ><Download class="size-4"
                    /></Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="size-8"
                        :title="t('Share selected files')"
                        :aria-label="t('Share selected files')"
                        :disabled="
                            selectedIds.length > 100 || !!privateConnection
                        "
                        @click="shareSelected"
                        ><Share2 class="size-4"
                    /></Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="size-8"
                        :title="t('Add tags')"
                        :aria-label="t('Add tags')"
                        data-test="bulk-add-tags"
                        @click="openBulkTagDialog"
                    >
                        <Tags class="size-4" />
                    </Button>
                    <Button type="button" variant="ghost" size="icon" class="size-8"
                        :title="t('Download selected files as ZIP (up to 32 MiB, unencrypted files)')"
                        :aria-label="t('Download selected files as ZIP (up to 32 MiB, unencrypted files)')"
                        :disabled="!!zipRequest || !zipSelection.length" data-test="bulk-download-zip" @click="downloadSelectedZip">
                        <FileArchive class="size-4" />
                    </Button>
                    <Button type="button" variant="ghost" size="icon" class="size-8"
                        :title="allSelectedStarred?t('Remove from favorites'):t('Add to favorites')" :aria-label="allSelectedStarred?t('Remove from favorites'):t('Add to favorites')"
                        :disabled="!canOrganizeSelected||organizationBusy" data-test="bulk-favorite-files" @click="toggleSelectedFavorites"><Star class="size-4" :class="allSelectedStarred?'fill-current':''"/></Button>
                    <Button type="button" variant="ghost" size="icon" class="size-8"
                        :title="t('Add to collection')" :aria-label="t('Add to collection')" :disabled="!canOrganizeSelected||organizationBusy" data-test="bulk-add-collection" @click="openSelectedCollection"><FolderPlus class="size-4"/></Button>
                    <Button type="button" variant="ghost" size="icon" class="size-8" :disabled="(!selectedStorageCopyFiles.length&&!selectedEncryptedCopyFiles.length)||!uploadScopeReady" :title="t('Copy to another Storage Chat')" :aria-label="t('Copy to another Storage Chat')" @click="selectedEncryptedCopyFiles.length?openEncryptedCopies(selectedEncryptedCopyFiles):openStorageCopies(selectedStorageCopyFiles)"><FolderInput class="size-4"/></Button>
                    <Button type="button" variant="ghost" size="icon" class="size-8"
                        :title="t('Move selected files')" :aria-label="t('Move selected files')"
                        :disabled="selectedIds.length > 100" data-test="bulk-move-files" @click="openBulkMove">
                        <FolderInput class="size-4" />
                    </Button>
                    <Button type="button" variant="ghost" size="icon" class="size-8"
                        :title="t('Rename selected files')" :aria-label="t('Rename selected files')"
                        :disabled="!canBulkRename" data-test="bulk-rename-files" @click="openBulkRename">
                        <Pencil class="size-4" />
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="text-destructive hover:text-destructive size-8"
                        :title="t('Move to trash')"
                        :aria-label="t('Move to trash')"
                        :disabled="bulkDeleteForm.processing || selectedIds.length > 100"
                        data-test="bulk-move-to-trash"
                        @click="deleteSelectedFiles"
                    >
                        <Trash2 class="size-4" />
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="size-8"
                        :title="t('Clear selection')"
                        :aria-label="t('Clear selection')"
                        data-test="bulk-clear-selection"
                        @click="selectedIds = []"
                    >
                        <X class="size-4" />
                    </Button>
                </div>
            </nav>
            <div v-if="zipRequest" class="flex flex-wrap items-center gap-3 px-4 py-2 text-sm" role="status">
                <span>{{ t('Preparing ZIP…') }} {{ zipProgress.done }} / {{ zipProgress.total }}</span>
                <progress :value="zipProgress.done" :max="zipProgress.total" />
                <Button size="sm" variant="outline" @click="zipRequest?.abort()">{{ t('Cancel') }}</Button>
            </div>
            <div
                v-if="bulkOfflineRequest"
                class="flex flex-wrap items-center gap-3 text-sm"
                role="status"
            >
                <span
                    >{{ t('Saving selected files offline…') }}
                    {{ bulkOfflineProgress?.position ?? 0 }} /
                    {{ bulkOfflineProgress?.count ?? selectedIds.length }}</span
                >
                <progress
                    v-if="bulkOfflineProgress?.total"
                    :value="bulkOfflineProgress.bytes"
                    :max="bulkOfflineProgress.total"
                />
                <Button
                    size="sm"
                    variant="outline"
                    @click="bulkOfflineRequest?.abort()"
                    >{{ t('Cancel') }}</Button
                >
            </div>
            <Dialog v-model:open="bulkTagOpen">
                <DialogContent class="sm:max-w-sm" data-test="bulk-tag-dialog">
                    <form class="space-y-4" @submit.prevent="tagSelectedFiles">
                        <DialogHeader>
                            <DialogTitle>{{
                                t('Manage file tags')
                            }}</DialogTitle>
                            <DialogDescription>
                                {{ selectedIds.length }}
                                {{ t('Selected files') }} —
                                {{
                                    t(
                                        'Replace changes matching tags only and keeps unrelated tags.',
                                    )
                                }}
                            </DialogDescription>
                        </DialogHeader>
                        <Select
                            v-model="bulkTagMode"
                            :disabled="
                                bulkTagForm.processing ||
                                privateBulkTagProcessing ||
                                bulkChangeTagForm.processing
                            "
                        >
                            <SelectTrigger
                                class="w-full"
                                data-test="bulk-tag-mode"
                                ><SelectValue
                            /></SelectTrigger>
                            <SelectContent>
                                <SelectItem value="add">{{
                                    t('Add tags')
                                }}</SelectItem>
                                <SelectItem value="remove">{{
                                    t('Remove tags')
                                }}</SelectItem>
                                <SelectItem value="replace">{{
                                    t('Replace tags')
                                }}</SelectItem>
                            </SelectContent>
                        </Select>
                        <div class="space-y-2">
                            <Label for="bulk-tags-input">{{
                                bulkTagMode === 'add'
                                    ? t('Tags')
                                    : t('Tags to remove')
                            }}</Label>
                            <Input
                                id="bulk-tags-input"
                                v-model="bulkTagDraft"
                                autofocus
                                :disabled="
                                    bulkTagForm.processing ||
                                    privateBulkTagProcessing ||
                                    bulkChangeTagForm.processing
                                "
                                :placeholder="t('Tags, separated by commas')"
                                data-test="bulk-tag-input"
                            />
                            <div
                                v-if="bulkTagChoices.length"
                                class="flex max-h-24 flex-wrap gap-1 overflow-y-auto"
                            >
                                <Button
                                    v-for="tag in bulkTagSuggestions(
                                        bulkTagDraft,
                                    )"
                                    :key="tag.id"
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    class="h-6 px-2 text-xs"
                                    :disabled="
                                        bulkTagForm.processing ||
                                        privateBulkTagProcessing ||
                                        bulkChangeTagForm.processing
                                    "
                                    @click="appendBulkTag(tag.name)"
                                >
                                    <span
                                        v-if="tag.color"
                                        class="size-2 rounded-full"
                                        :style="{ backgroundColor: tag.color }"
                                    />
                                    {{ tag.name }}
                                </Button>
                            </div>
                        </div>
                        <div v-if="bulkTagMode === 'replace'" class="space-y-2">
                            <Label for="bulk-replacement-tags">{{
                                t('Replacement tags')
                            }}</Label>
                            <Input
                                id="bulk-replacement-tags"
                                v-model="bulkReplacementDraft"
                                :placeholder="t('Tags, separated by commas')"
                                :disabled="
                                    bulkTagForm.processing ||
                                    privateBulkTagProcessing ||
                                    bulkChangeTagForm.processing
                                "
                            />
                            <div
                                class="flex max-h-24 flex-wrap gap-1 overflow-y-auto"
                            >
                                <Button
                                    v-for="tag in bulkTagSuggestions(
                                        bulkReplacementDraft,
                                    )"
                                    :key="tag.id"
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    class="h-6 px-2 text-xs"
                                    :disabled="
                                        bulkTagForm.processing ||
                                        privateBulkTagProcessing ||
                                        bulkChangeTagForm.processing
                                    "
                                    @click="appendBulkTag(tag.name, true)"
                                    >{{ tag.name }}</Button
                                >
                            </div>
                        </div>
                        <p
                            v-if="bulkTagError || bulkChangeTagForm.hasErrors"
                            class="text-destructive text-sm"
                            role="alert"
                        >
                            {{
                                bulkTagError ||
                                Object.values(bulkChangeTagForm.errors).join(
                                    ' ',
                                )
                            }}
                        </p>
                        <p
                            v-if="bulkTagForm.hasErrors"
                            class="text-destructive text-sm"
                            role="alert"
                        >
                            {{ Object.values(bulkTagForm.errors).join(' ') }}
                        </p>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                @click="bulkTagOpen = false"
                            >
                                {{ t('Cancel') }}
                            </Button>
                            <Button
                                type="submit"
                                :disabled="
                                    !bulkTagDraft.trim() ||
                                    (bulkTagMode === 'replace' &&
                                        !bulkReplacementDraft.trim()) ||
                                    bulkTagForm.processing ||
                                    privateBulkTagProcessing ||
                                    bulkChangeTagForm.processing
                                "
                                data-test="bulk-tag-apply"
                            >
                                {{ t('Apply tags') }}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
            <div ref="listingRegion" class="min-w-0 p-2 sm:p-3" @keydown="onListingKeydown">
                <!-- Sortable columns remain accessible in grid view without a sort select. -->
                <div
                    v-if="view === 'grid'"
                    class="mb-3 flex flex-wrap items-center gap-2"
                    data-test="grid-sort-columns"
                >
                    <label v-if="!filters.trash" class="flex items-center gap-2 pe-2 text-xs">
                        <input type="checkbox" :checked="allPageFilesSelected" :indeterminate="somePageFilesSelected && !allPageFilesSelected" :disabled="!selectablePageIds.length" @change="togglePageSelection(($event.target as HTMLInputElement).checked)" />
                        {{ t('Select all files on this page') }}
                    </label>
                    <span class="text-muted-foreground text-xs">Sort by:</span>
                    <div
                        role="group"
                        aria-label="Sort files"
                        class="flex flex-wrap items-center gap-1"
                    >
                        <Button
                            v-for="column in gridSortColumns"
                            :key="column.value"
                            type="button"
                            size="sm"
                            :variant="
                                columnSortDirection(column.value)
                                    ? 'secondary'
                                    : 'ghost'
                            "
                            class="h-8 gap-1.5"
                            :aria-pressed="
                                columnSortDirection(column.value) !== null
                            "
                            @click="sortByColumn(column.value)"
                        >
                            {{ column.label }}
                            <ArrowUp
                                v-if="
                                    columnSortDirection(column.value) === 'asc'
                                "
                                class="size-3.5"
                            />
                            <ArrowDown
                                v-else-if="
                                    columnSortDirection(column.value) === 'desc'
                                "
                                class="size-3.5"
                            />
                            <ArrowDownUp v-else class="size-3.5 opacity-50" />
                        </Button>
                    </div>
                </div>
                <!-- Listing (list view) -->
                <Table v-if="view === 'list'" :class="viewPreferences.density === 'compact' ? '[&_td]:py-1 [&_th]:h-8' : ''">
                    <TableHeader>
                        <TableRow>
                            <TableHead class="w-8" />
                            <TableHead
                                class=""
                                :aria-sort="
                                    columnSortDirection('name') === 'asc'
                                        ? 'ascending'
                                        : columnSortDirection('name') === 'desc'
                                          ? 'descending'
                                          : 'none'
                                "
                            >
                                <div class="flex items-center gap-2">
                                    <input
                                        v-if="!filters.trash"
                                        type="checkbox"
                                        data-test="select-all-files"
                                        class="size-4 shrink-0"
                                        :checked="allPageFilesSelected"
                                        :indeterminate="
                                            somePageFilesSelected &&
                                            !allPageFilesSelected
                                        "
                                        :disabled="!selectablePageIds.length"
                                        :aria-label="
                                            t('Select all files on this page')
                                        "
                                        @change="
                                            togglePageSelection(
                                                (
                                                    $event.target as HTMLInputElement
                                                ).checked,
                                            )
                                        "
                                    />
                                    <button
                                        type="button"
                                        class="hover:text-foreground focus-visible:outline-ring inline-flex items-center gap-1.5 rounded-sm transition-colors focus-visible:outline-2"
                                        data-test="sort-name"
                                        @click="sortByColumn('name')"
                                    >
                                        {{ t('Name') }}
                                        <ArrowUp
                                            v-if="
                                                columnSortDirection('name') ===
                                                'asc'
                                            "
                                            class="size-3.5"
                                        />
                                        <ArrowDown
                                            v-else-if="
                                                columnSortDirection('name') ===
                                                'desc'
                                            "
                                            class="size-3.5"
                                        />
                                        <ArrowDownUp
                                            v-else
                                            class="size-3.5 opacity-50"
                                        />
                                    </button>
                                </div>
                            </TableHead>
                            <TableHead v-if="showColumn('chat')" class="hidden sm:table-cell" data-test="file-chat-column">{{
                                t('Chat')
                            }}</TableHead>
                            <TableHead
                                v-if="showColumn('file_type')" class="hidden lg:table-cell"
                                :aria-sort="
                                    columnSortDirection('file_type') === 'asc'
                                        ? 'ascending'
                                        : columnSortDirection('file_type') ===
                                            'desc'
                                          ? 'descending'
                                          : 'none'
                                "
                            >
                                <button
                                    type="button"
                                    class="hover:text-foreground focus-visible:outline-ring inline-flex items-center gap-1.5 rounded-sm transition-colors focus-visible:outline-2"
                                    data-test="sort-file_type"
                                    @click="sortByColumn('file_type')"
                                >
                                    Type
                                    <ArrowUp
                                        v-if="
                                            columnSortDirection('file_type') ===
                                            'asc'
                                        "
                                        class="size-3.5"
                                    />
                                    <ArrowDown
                                        v-else-if="
                                            columnSortDirection('file_type') ===
                                            'desc'
                                        "
                                        class="size-3.5"
                                    />
                                    <ArrowDownUp
                                        v-else
                                        class="size-3.5 opacity-50"
                                    />
                                </button>
                            </TableHead>
                            <TableHead
                                v-if="showColumn('size')" class="hidden sm:table-cell"
                                :aria-sort="
                                    columnSortDirection('size') === 'asc'
                                        ? 'ascending'
                                        : columnSortDirection('size') === 'desc'
                                          ? 'descending'
                                          : 'none'
                                "
                            >
                                <button
                                    type="button"
                                    class="hover:text-foreground focus-visible:outline-ring inline-flex items-center gap-1.5 rounded-sm transition-colors focus-visible:outline-2"
                                    data-test="sort-size"
                                    @click="sortByColumn('size')"
                                >
                                    Size
                                    <ArrowUp
                                        v-if="
                                            columnSortDirection('size') ===
                                            'asc'
                                        "
                                        class="size-3.5"
                                    />
                                    <ArrowDown
                                        v-else-if="
                                            columnSortDirection('size') ===
                                            'desc'
                                        "
                                        class="size-3.5"
                                    />
                                    <ArrowDownUp
                                        v-else
                                        class="size-3.5 opacity-50"
                                    />
                                </button>
                            </TableHead>
                            <TableHead
                                v-if="showColumn('created_at')" class="hidden xl:table-cell"
                                :aria-sort="
                                    columnSortDirection('created_at') === 'asc'
                                        ? 'ascending'
                                        : columnSortDirection('created_at') ===
                                            'desc'
                                          ? 'descending'
                                          : 'none'
                                "
                            >
                                <button
                                    type="button"
                                    class="hover:text-foreground focus-visible:outline-ring inline-flex items-center gap-1.5 rounded-sm transition-colors focus-visible:outline-2"
                                    data-test="sort-created_at"
                                    @click="sortByColumn('created_at')"
                                >
                                    Created
                                    <ArrowUp
                                        v-if="
                                            columnSortDirection(
                                                'created_at',
                                            ) === 'asc'
                                        "
                                        class="size-3.5"
                                    />
                                    <ArrowDown
                                        v-else-if="
                                            columnSortDirection(
                                                'created_at',
                                            ) === 'desc'
                                        "
                                        class="size-3.5"
                                    />
                                    <ArrowDownUp
                                        v-else
                                        class="size-3.5 opacity-50"
                                    />
                                </button>
                            </TableHead>
                            <TableHead
                                v-if="showColumn('updated_at')" class="hidden md:table-cell"
                                :aria-sort="
                                    columnSortDirection('updated_at') === 'asc'
                                        ? 'ascending'
                                        : columnSortDirection('updated_at') ===
                                            'desc'
                                          ? 'descending'
                                          : 'none'
                                "
                            >
                                <button
                                    type="button"
                                    class="hover:text-foreground focus-visible:outline-ring inline-flex items-center gap-1.5 rounded-sm transition-colors focus-visible:outline-2"
                                    data-test="sort-updated_at"
                                    @click="sortByColumn('updated_at')"
                                >
                                    Updated
                                    <ArrowUp
                                        v-if="
                                            columnSortDirection(
                                                'updated_at',
                                            ) === 'asc'
                                        "
                                        class="size-3.5"
                                    />
                                    <ArrowDown
                                        v-else-if="
                                            columnSortDirection(
                                                'updated_at',
                                            ) === 'desc'
                                        "
                                        class="size-3.5"
                                    />
                                    <ArrowDownUp
                                        v-else
                                        class="size-3.5 opacity-50"
                                    />
                                </button>
                            </TableHead>
                            <TableHead class="w-10">Actions</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        <TableRow
                            :class="{ 'cursor-pointer': directory }"
                            @click="
                                directory &&
                                openDirectory(breadcrumbs.at(-2)?.id ?? null)
                            "
                        >
                            <TableCell />
                            <TableCell>
                                <button
                                    type="button"
                                    class="flex items-center gap-2"
                                    data-test="parent-directory-row"
                                    aria-label="Go up to parent directory"
                                    :disabled="!directory"
                                    @click.stop="
                                        openDirectory(
                                            breadcrumbs.at(-2)?.id ?? null,
                                        )
                                    "
                                >
                                    <ArrowUp
                                        class="text-muted-foreground size-4"
                                    />
                                    <span class="font-medium">..</span>
                                </button>
                            </TableCell>
                            <TableCell v-if="showColumn('chat')" class="hidden sm:table-cell">—</TableCell>
                            <TableCell v-if="showColumn('file_type')" class="hidden lg:table-cell"
                                >—</TableCell
                            >
                            <TableCell v-if="showColumn('size')" class="hidden sm:table-cell"
                                >—</TableCell
                            >
                            <TableCell v-if="showColumn('created_at')" class="hidden xl:table-cell"
                                >—</TableCell
                            >
                            <TableCell v-if="showColumn('updated_at')" class="hidden md:table-cell"
                                >—</TableCell
                            >
                            <TableCell />
                        </TableRow>
                        <TableRow
                            v-for="dir in directories"
                            :key="'d' + dir.id"
                            data-test="directory-row"
                            :data-entry-key="entryKey('d', dir.id)" :tabindex="entryTabIndex(entryKey('d', dir.id))"
                            class="cursor-pointer focus-visible:outline-primary focus-visible:outline-2 focus-visible:outline-offset-[-2px]"
                            @focus="focusedEntry = entryKey('d', dir.id)" @contextmenu="openEntryContext(entryKey('d', dir.id), $event)"
                            @click="openDirectory(dir.id)"
                        >
                            <TableCell />
                            <TableCell>
                                <div class="flex items-center gap-2">
                                    <Folder
                                        class="size-4 fill-amber-400 text-amber-500"
                                    />
                                    <Star v-if="starredDirectories.has(dir.id)" class="size-3.5 shrink-0 fill-amber-400 text-amber-500" :aria-label="t('Favorites')"/>
                                    <Pin v-if="pinnedDirectories.has(dir.id)" class="size-3.5 shrink-0 text-muted-foreground" :aria-label="t('Pinned locations')"/>
                                    <span class="font-medium"
                                        >{{ dir.name
                                        }}{{
                                            dir.purging
                                                ? ' · deletion pending'
                                                : ''
                                        }}</span
                                    >
                                    <Badge
                                        v-for="tag in dir.tags"
                                        :key="tag.id"
                                        variant="outline"
                                        class="shrink-0 text-xs"
                                    >
                                        <span
                                            v-if="tag.color"
                                            class="size-2 shrink-0 rounded-full"
                                            :style="{
                                                backgroundColor: tag.color,
                                            }"
                                            aria-hidden="true"
                                        />
                                        {{ tag.name }}
                                    </Badge>
                                </div>
                            </TableCell>
                            <TableCell v-if="showColumn('chat')" class="hidden sm:table-cell">—</TableCell>
                            <TableCell v-if="showColumn('file_type')" class="hidden lg:table-cell"
                                >—</TableCell
                            >
                            <TableCell v-if="showColumn('size')" class="hidden sm:table-cell"
                                >—</TableCell
                            >
                            <TableCell v-if="showColumn('created_at')" class="hidden xl:table-cell"
                                >—</TableCell
                            >
                            <TableCell v-if="showColumn('updated_at')" class="hidden md:table-cell">{{
                                formatDate(dir.updated_at)
                            }}</TableCell>
                            <TableCell @click.stop>
                                <OfflinePinButton
                                    v-if="!filters.trash"
                                    :account="vaultUserId"
                                    kind="folder"
                                    :id="dir.id"
                                    compact
                                />
                                <EntryMenu
                                    kind="directory"
                                    :organizable="!dir.purging" :starred="starredDirectories.has(dir.id)" :pinned="pinnedDirectories.has(dir.id)" :organization-busy="organizationBusy"
                                    @star="toggleFolderMark(dir,'star_directory')" @pin="toggleFolderMark(dir,'pin_directory')"
                                    :context-open="contextEntry === entryKey('d', dir.id)" @context-closed="dismissEntryContext(entryKey('d', dir.id))"
                                    :in-trash="filters.trash"
                                    @open="openDirectory(dir.id)"
                                    @rename="openRename(dir, 'directory')"
                                    @tags="openFolderTags(dir)"
                                    @share="shareEntry(dir, 'directory')"
                                    @workspace="
                                        router.get(workspacesIndex.url(), {
                                            directory_id: dir.id,
                                        })
                                    "
                                    @file-request="
                                        router.get(fileRequestsIndex.url(), {
                                            directory_id: dir.id,
                                        })
                                    "
                                    @move="openMove(dir, 'directory')"
                                    @delete="deleteEntry(dir, 'directory')"
                                    @restore="restoreEntry(dir, 'directory')"
                                    @purge="purgeEntry(dir, 'directory')"
                                />
                            </TableCell>
                        </TableRow>

                        <TableRow
                            v-for="file in fileListing.data"
                            :key="'f' + file.id"
                            data-test="file-row"
                            :data-entry-key="entryKey('f', file.id)" :tabindex="entryTabIndex(entryKey('f', file.id))"
                            :data-state="selectedIds.includes(file.id) ? 'selected' : undefined"
                            class="focus-visible:outline-primary focus-visible:outline-2 focus-visible:outline-offset-[-2px]"
                            @focus="focusedEntry = entryKey('f', file.id)" @contextmenu="openEntryContext(entryKey('f', file.id), $event)" @click="rowClick(file, $event)"
                        >
                            <TableCell data-test="offline-copy-cell">
                                <CloudDownload
                                    v-if="browserCopyIds.has(file.id)"
                                    role="img"
                                    aria-label="Saved for offline use in this browser"
                                    class="text-muted-foreground size-4 shrink-0"
                                />
                            </TableCell>
                            <TableCell>
                                <div class="flex min-w-0 items-center gap-2">
                                    <input
                                        v-if="!filters.trash"
                                        type="checkbox"
                                        :checked="selectedIds.includes(file.id)"
                                        @click.stop="selectFile(file.id, $event, ($event.target as HTMLInputElement).checked)"
                                        :aria-label="'Select ' + file.name"
                                        class="size-4"
                                    />
                                    <img v-if="thumbnails.has(file.id)" :src="thumbnails.get(file.id)" :alt="file.name" class="size-8 shrink-0 rounded object-contain" decoding="async" data-test="file-thumbnail"/>
                                    <component v-else
                                        :is="fileTypeIcon(file)"
                                        class="text-muted-foreground size-4 shrink-0"
                                    />
                                    <Star v-if="starredFiles.has(file.id)" class="size-3.5 shrink-0 fill-amber-400 text-amber-500" :aria-label="t('Favorites')"/>
                                    <button
                                        class="truncate hover:underline"
                                        @click="fileClick(file, $event)"
                                    >
                                        {{ file.name
                                        }}{{
                                            file.status !== 'uploaded'
                                                ? ' · ' + file.status
                                                : ''
                                        }}
                                    </button>
                                    <Badge v-if="file.version_info" :variant="file.version_info.current ? 'secondary' : 'outline'" class="shrink-0 text-xs" data-test="file-version-marker">
                                        v{{ file.version_info.version }}<span v-if="file.version_info.current"> · {{ t('Current version') }}</span>
                                    </Badge>
                                    <TriangleAlert
                                        v-if="file.flagged"
                                        class="size-3.5 shrink-0 text-amber-500"
                                    />
                                    <Badge
                                        v-for="tag in file.tags"
                                        :key="tag.id"
                                        variant="outline"
                                        class="shrink-0 text-xs"
                                    >
                                        <span
                                            v-if="tag.color"
                                            class="size-2 shrink-0 rounded-full"
                                            :style="{
                                                backgroundColor: tag.color,
                                            }"
                                            aria-hidden="true"
                                        />
                                        {{ tag.name }}
                                    </Badge>
                                </div>
                            </TableCell>
                            <TableCell v-if="showColumn('chat')" class="hidden sm:table-cell" data-test="file-chat-cell">
                                <Link
                                    v-if="
                                        file.connection_id &&
                                        props.filter_connections.some(
                                            (chat) =>
                                                chat.id === file.connection_id,
                                        )
                                    "
                                    :href="
                                        filesRoutes.index({
                                            query: {
                                                telegram_connection_id:
                                                    file.connection_id,
                                            },
                                        })
                                    "
                                    class="text-muted-foreground hover:text-foreground text-sm hover:underline"
                                    >{{ fileChatName(file) }}</Link
                                >
                                <span
                                    v-else
                                    class="text-muted-foreground text-sm"
                                    >{{ fileChatName(file) }}</span
                                >
                            </TableCell>
                            <TableCell v-if="showColumn('file_type')" class="hidden lg:table-cell">{{
                                file.file_type
                            }}</TableCell>
                            <TableCell v-if="showColumn('size')" class="hidden sm:table-cell">{{
                                formatSize(file.size)
                            }}</TableCell>
                            <TableCell v-if="showColumn('created_at')" class="hidden xl:table-cell">{{
                                formatDate(file.created_at)
                            }}</TableCell>
                            <TableCell v-if="showColumn('updated_at')" class="hidden md:table-cell">{{
                                formatDate(file.updated_at)
                            }}</TableCell>
                            <TableCell>
                                <div class="flex items-center gap-1">
                                    <div
                                        v-if="!filters.trash"
                                        class="hidden items-center gap-1 lg:flex"
                                        data-test="file-actions"
                                    >
                                        <Button
                                            size="icon"
                                            variant="ghost"
                                            class="size-8"
                                            aria-label="Download"
                                            title="Download"
                                            @click="download(file)"
                                        >
                                            <Download class="size-4" />
                                        </Button>
                                        <Button
                                            size="icon"
                                            variant="ghost"
                                            class="size-8"
                                            aria-label="Save offline"
                                            title="Save offline"
                                            @click="saveBrowserDownload(file)"
                                        >
                                            <CloudDownload class="size-4" />
                                        </Button>
                                        <Button
                                            size="icon"
                                            variant="ghost"
                                            class="text-destructive size-8"
                                            aria-label="Delete"
                                            title="Delete"
                                            @click="deleteEntry(file, 'file')"
                                        >
                                            <Trash2 class="size-4" />
                                        </Button>
                                    </div>
                                    <OfflinePinButton
                                        v-if="!filters.trash"
                                        :account="vaultUserId"
                                        kind="file"
                                        :id="file.id"
                                        compact
                                    />
                                    <EntryMenu
                                        kind="file"
                                    :organizable="canOrganizeFile(file)" :starred="starredFiles.has(file.id)" :organization-busy="organizationBusy"
                                    @star="toggleFileFavorite(file)" @collection="openCollection([file])"
                                        :context-open="contextEntry === entryKey('f', file.id)" @context-closed="dismissEntryContext(entryKey('f', file.id))"
                                        :in-trash="filters.trash"
                                        @download="download(file)"
                                        @share="shareEntry(file, 'file')"
                                        @browser-download="
                                            saveBrowserDownload(file)
                                        "
                                        @preview="openDetails(file)"
                                        @copy="openMove(file, 'file', true)"
                                        @rename="openRename(file, 'file')"
                                        @move="openMove(file, 'file')"
                                        @delete="deleteEntry(file, 'file')"
                                        @restore="restoreEntry(file, 'file')"
                                        @purge="purgeEntry(file, 'file')"
                                    />
                                </div>
                            </TableCell>
                        </TableRow>
                    </TableBody>
                </Table>

                <!-- Listing (grid view) -->
                <div
                    v-else
                    class="grid sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4"
                    :class="viewPreferences.density === 'compact' ? 'gap-2' : 'gap-3'"
                    data-test="grid-view"
                >
                    <div
                        v-for="dir in directories"
                        :key="'gd' + dir.id"
                        class="bg-card hover:border-primary/40 focus-visible:outline-primary flex cursor-pointer flex-col gap-2 rounded-xl border transition-colors focus-visible:outline-2"
                        :class="viewPreferences.density === 'compact' ? 'p-2' : 'p-3 sm:p-4'"
                        data-test="directory-card" :data-entry-key="entryKey('d', dir.id)" :tabindex="entryTabIndex(entryKey('d', dir.id))"
                        @focus="focusedEntry = entryKey('d', dir.id)" @contextmenu="openEntryContext(entryKey('d', dir.id), $event)"
                        @click="openDirectory(dir.id)"
                    >
                        <div class="flex items-start justify-between">
                            <Folder
                                class="size-8 fill-amber-400 text-amber-500"
                            />
                            <span @click.stop>
                                <OfflinePinButton
                                    v-if="!filters.trash"
                                    :account="vaultUserId"
                                    kind="folder"
                                    :id="dir.id"
                                    compact
                                />
                                <EntryMenu
                                    kind="directory"
                                    :organizable="!dir.purging" :starred="starredDirectories.has(dir.id)" :pinned="pinnedDirectories.has(dir.id)" :organization-busy="organizationBusy"
                                    @star="toggleFolderMark(dir,'star_directory')" @pin="toggleFolderMark(dir,'pin_directory')"
                                    :context-open="contextEntry === entryKey('d', dir.id)" @context-closed="dismissEntryContext(entryKey('d', dir.id))"
                                    :in-trash="filters.trash"
                                    @open="openDirectory(dir.id)"
                                    @rename="openRename(dir, 'directory')"
                                    @tags="openFolderTags(dir)"
                                    @share="shareEntry(dir, 'directory')"
                                    @workspace="
                                        router.get(workspacesIndex.url(), {
                                            directory_id: dir.id,
                                        })
                                    "
                                    @file-request="
                                        router.get(fileRequestsIndex.url(), {
                                            directory_id: dir.id,
                                        })
                                    "
                                    @move="openMove(dir, 'directory')"
                                    @delete="deleteEntry(dir, 'directory')"
                                    @restore="restoreEntry(dir, 'directory')"
                                    @purge="purgeEntry(dir, 'directory')"
                                />
                            </span>
                        </div>
                        <div v-if="starredDirectories.has(dir.id)||pinnedDirectories.has(dir.id)" class="flex items-center gap-1">
                            <Star v-if="starredDirectories.has(dir.id)" class="size-3.5 fill-amber-400 text-amber-500" :aria-label="t('Favorites')"/>
                            <Pin v-if="pinnedDirectories.has(dir.id)" class="size-3.5 text-muted-foreground" :aria-label="t('Pinned locations')"/>
                        </div>
                        <span
                            class="truncate text-sm font-medium"
                            :title="dir.name"
                            >{{ dir.name }}</span
                        >
                        <div
                            v-if="dir.tags.length"
                            class="flex flex-wrap gap-1"
                        >
                            <Badge
                                v-for="tag in dir.tags"
                                :key="tag.id"
                                variant="outline"
                                class="text-xs"
                            >
                                <span
                                    v-if="tag.color"
                                    class="size-2 shrink-0 rounded-full"
                                    :style="{ backgroundColor: tag.color }"
                                    aria-hidden="true"
                                />
                                {{ tag.name }}
                            </Badge>
                        </div>
                        <span
                            v-if="
                                serverTagIds.length &&
                                dir.parent_id !== (directory?.id ?? null)
                            "
                            class="text-muted-foreground truncate text-xs"
                            :title="dir.path"
                            >{{ dir.path }}</span
                        >
                        <span class="text-muted-foreground text-xs">{{
                            formatDate(dir.updated_at)
                        }}</span>
                    </div>

                    <div
                        v-for="file in fileListing.data"
                        :key="'gf' + file.id"
                        class="bg-card hover:border-primary/40 focus-visible:outline-primary flex cursor-pointer flex-col gap-2 rounded-xl border transition-colors focus-visible:outline-2"
                        :class="[viewPreferences.density === 'compact' ? 'p-2' : 'p-3 sm:p-4', selectedIds.includes(file.id) ? 'ring-2 ring-primary/60' : '']"
                        data-test="file-card" :data-entry-key="entryKey('f', file.id)" :tabindex="entryTabIndex(entryKey('f', file.id))"
                        @focus="focusedEntry = entryKey('f', file.id)" @contextmenu="openEntryContext(entryKey('f', file.id), $event)"
                        @click="fileClick(file, $event)"
                    >
                        <div class="flex items-start justify-between">
                            <div class="flex items-center gap-2">
                                <input
                            v-if="!filters.trash"
                            type="checkbox"
                            :checked="selectedIds.includes(file.id)"
                            @click.stop="selectFile(file.id, $event, ($event.target as HTMLInputElement).checked)"
                            :aria-label="'Select ' + file.name"
                            class="size-5 sm:size-4"
                        />
                                <component :is="fileTypeIcon(file)" class="text-muted-foreground size-8" />
                            </div>
                            <span @click.stop>
                                <OfflinePinButton
                                    v-if="!filters.trash"
                                    :account="vaultUserId"
                                    kind="file"
                                    :id="file.id"
                                    compact
                                />
                                <EntryMenu
                                    kind="file"
                                    :organizable="canOrganizeFile(file)" :starred="starredFiles.has(file.id)" :organization-busy="organizationBusy"
                                    @star="toggleFileFavorite(file)" @collection="openCollection([file])"
                                    :context-open="contextEntry === entryKey('f', file.id)" @context-closed="dismissEntryContext(entryKey('f', file.id))"
                                    :in-trash="filters.trash"
                                    @download="download(file)"
                                    @share="shareEntry(file, 'file')"
                                    @browser-download="
                                        saveBrowserDownload(file)
                                    "
                                    @preview="openDetails(file)"
                                    @copy="openMove(file, 'file', true)"
                                    @rename="openRename(file, 'file')"
                                    @move="openMove(file, 'file')"
                                    @delete="deleteEntry(file, 'file')"
                                    @restore="restoreEntry(file, 'file')"
                                    @purge="purgeEntry(file, 'file')"
                                />
                            </span>
                        </div>
                        <div v-if="thumbnails.has(file.id)" class="bg-muted/40 flex items-center justify-center overflow-hidden rounded-md" :class="viewPreferences.density==='compact'?'h-20':'h-36'">
                            <img :src="thumbnails.get(file.id)" :alt="file.name" class="size-full object-contain" loading="lazy" decoding="async" data-test="file-thumbnail"/>
                        </div>
                        <span
                            class="flex items-center gap-1 text-sm font-medium"
                        >
                            <CloudDownload
                                v-if="browserCopyIds.has(file.id)"
                                role="img"
                                aria-label="Saved for offline use in this browser"
                                class="text-muted-foreground size-4 shrink-0"
                            />
                            <Star v-if="starredFiles.has(file.id)" class="size-3.5 shrink-0 fill-amber-400 text-amber-500" :aria-label="t('Favorites')"/>
                            <span class="truncate" :title="file.name">{{
                                file.name
                            }}</span>
                            <TriangleAlert
                                v-if="file.flagged"
                                class="size-3.5 shrink-0 text-amber-500"
                            />
                        </span>
                        <Badge v-if="file.version_info" :variant="file.version_info.current ? 'secondary' : 'outline'" class="w-fit text-xs" data-test="file-version-marker">
                            v{{ file.version_info.version }}<span v-if="file.version_info.current"> · {{ t('Current version') }}</span>
                        </Badge>
                        <span class="text-muted-foreground text-xs">
                            {{ formatSize(file.size) }} ·
                            {{ formatDate(file.updated_at) }}
                        </span>
                        <span
                            class="text-muted-foreground truncate text-xs"
                            data-test="grid-chat-label"
                        >
                            {{ fileChatName(file) }}
                        </span>
                        <div
                            v-if="file.tags.length"
                            class="flex flex-wrap gap-1"
                        >
                            <Badge
                                v-for="tag in file.tags"
                                :key="tag.id"
                                variant="outline"
                                class="text-xs"
                            >
                                <span
                                    v-if="tag.color"
                                    class="size-2 shrink-0 rounded-full"
                                    :style="{ backgroundColor: tag.color }"
                                    aria-hidden="true"
                                />
                                {{ tag.name }}
                            </Badge>
                        </div>
                    </div>
                </div>

                <!-- Empty state -->
                <div
                    v-if="
                        fileListing.data.length === 0 &&
                        directories.length === 0
                    "
                    class="border-border/60 bg-muted/30 flex flex-col items-center justify-center gap-3 rounded-2xl border border-dashed p-16 text-center"
                >
                    <span
                        class="bg-primary/10 text-primary flex size-14 items-center justify-center rounded-2xl"
                    >
                        <Upload class="size-6" />
                    </span>
                    <div class="max-w-sm space-y-1">
                        <h3 class="font-medium">
                            {{
                                filters.trash
                                    ? 'Trash is empty'
                                    : 'Nothing here yet'
                            }}
                        </h3>
                        <p class="text-muted-foreground text-sm">
                            {{
                                filters.trash
                                    ? 'Deleted files will appear here.'
                                    : 'Upload files or create a folder to get started. Files are stored privately on Telegram.'
                            }}
                        </p>
                    </div>
                </div>
            </div>
        </section>

        <!-- Pagination -->
        <div
            v-if="fileListing.last_page > 1"
            class="flex items-center justify-end gap-2"
        >
            <Button
                variant="outline"
                size="sm"
                :disabled="fileListing.current_page <= 1"
                @click="changePage(fileListing.current_page - 1)"
            >
                <ChevronLeft class="size-4" />
            </Button>
            <span class="text-muted-foreground text-sm">
                Page {{ fileListing.current_page }} of
                {{ fileListing.last_page }}
            </span>
            <Button
                variant="outline"
                size="sm"
                :disabled="fileListing.current_page >= fileListing.last_page"
                @click="changePage(fileListing.current_page + 1)"
            >
                <ChevronRight class="size-4" />
            </Button>
        </div>

        <!-- Dropzone overlay -->
        <div
            v-if="dragging"
            class="bg-primary/5 pointer-events-none fixed inset-0 z-50 flex items-center justify-center border-4 border-dashed"
        >
            <p class="text-lg font-medium">Drop files to upload</p>
        </div>

        <!-- New folder dialog -->
        <Dialog v-model:open="folderTagOpen">
            <DialogContent class="sm:max-w-md" data-test="folder-tag-dialog">
                <form class="space-y-4" @submit.prevent="saveFolderTags">
                    <DialogHeader>
                        <DialogTitle>{{ t('Manage folder tags') }}</DialogTitle>
                        <DialogDescription
                            >{{ folderTagTarget?.name }} —
                            {{
                                t(
                                    'Folder tags do not change the tags of files inside.',
                                )
                            }}</DialogDescription
                        >
                    </DialogHeader>
                    <Input
                        v-model="folderTagSearch"
                        :placeholder="t('Search tags')"
                    />
                    <div
                        class="border-input max-h-60 space-y-1 overflow-y-auto rounded-md border p-2"
                    >
                        <label
                            v-for="tag in folderTagOptions"
                            :key="tag.id"
                            class="flex cursor-pointer items-center gap-2 rounded px-1 py-1 text-sm"
                        >
                            <input
                                v-model="folderTagForm.tag_ids"
                                type="checkbox"
                                :value="tag.id"
                                :disabled="
                                    folderTagForm.processing ||
                                    (folderTagForm.tag_ids.length >= 100 &&
                                        !folderTagForm.tag_ids.includes(tag.id))
                                "
                                class="accent-primary size-4"
                            />
                            <span
                                v-if="tag.color"
                                class="size-2 shrink-0 rounded-full"
                                :style="{ backgroundColor: tag.color }"
                                aria-hidden="true"
                            />
                            {{ tag.name }}
                        </label>
                        <p
                            v-if="!folderTagOptions.length"
                            class="text-muted-foreground p-3 text-center text-sm"
                        >
                            {{ t('No matching tags') }}
                        </p>
                    </div>
                    <p class="text-muted-foreground text-xs">
                        {{ folderTagForm.tag_ids.length }} / 100
                    </p>
                    <p
                        v-if="folderTagForm.hasErrors"
                        class="text-destructive text-sm"
                        role="alert"
                    >
                        {{ Object.values(folderTagForm.errors).join(' ') }}
                    </p>
                    <DialogFooter>
                        <DialogClose as-child
                            ><Button type="button" variant="outline">{{
                                t('Cancel')
                            }}</Button></DialogClose
                        >
                        <Button
                            type="submit"
                            :disabled="folderTagForm.processing"
                            >{{ t('Save') }}</Button
                        >
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog :open="newFolderOpen" @update:open="newFolderOpen = $event">
            <DialogContent class="sm:max-w-sm">
                <form @submit.prevent="createFolder">
                    <DialogHeader>
                        <DialogTitle>{{ t('New folder') }}</DialogTitle>
                        <DialogDescription>
                            Create a folder{{
                                directory ? ` inside “${directory.name}”` : ''
                            }}.
                        </DialogDescription>
                    </DialogHeader>
                    <div class="mt-4 space-y-2">
                        <Label for="folder-name">{{ t('Name') }}</Label>
                        <Input
                            id="folder-name"
                            v-model="newFolderForm.name"
                            autofocus
                            maxlength="128"
                        />
                        <p
                            v-if="newFolderForm.errors.name"
                            class="text-destructive text-sm"
                        >
                            {{ newFolderForm.errors.name }}
                        </p>
                    </div>
                    <DialogFooter class="mt-4">
                        <DialogClose as-child>
                            <Button type="button" variant="ghost">{{
                                t('Cancel')
                            }}</Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            :disabled="newFolderForm.processing"
                            >Create</Button
                        >
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <!-- Rename dialog -->
        <Dialog :open="renameOpen" @update:open="renameOpen = $event">
            <DialogContent class="sm:max-w-sm">
                <form @submit.prevent="submitRename">
                    <DialogHeader>
                        <DialogTitle>Rename {{ renameKind }}</DialogTitle>
                    </DialogHeader>
                    <div class="mt-4 space-y-2">
                        <Label for="rename-name">{{ t('Name') }}</Label>
                        <Input
                            id="rename-name"
                            v-model="renameForm.name"
                            autofocus
                            maxlength="255"
                        />
                        <p
                            v-if="renameForm.errors.name"
                            class="text-destructive text-sm"
                        >
                            {{ renameForm.errors.name }}
                        </p>
                    </div>
                    <DialogFooter class="mt-4">
                        <DialogClose as-child>
                            <Button type="button" variant="ghost">{{
                                t('Cancel')
                            }}</Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            :disabled="renameForm.processing"
                            >{{ t('Save') }}</Button
                        >
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <!-- Move dialog -->
        <Dialog v-model:open="bulkRenameOpen">
            <DialogContent class="sm:max-w-lg" data-test="bulk-rename-dialog">
                <form @submit.prevent="submitBulkRename">
                    <DialogHeader>
                        <DialogTitle>{{ t('Rename selected files') }}</DialogTitle>
                        <DialogDescription>{{ t('Review the new names before applying. Protected metadata is not supported here.') }}</DialogDescription>
                    </DialogHeader>
                    <div class="my-4 max-h-[50vh] space-y-3 overflow-y-auto">
                        <div v-for="entry in bulkRenameForm.entries" :key="entry.id">
                            <Label :for="`bulk-rename-${entry.id}`" class="block truncate">{{ entry.expected_name }}</Label>
                            <Input :id="`bulk-rename-${entry.id}`" v-model="entry.name" required maxlength="255" :disabled="bulkRenameForm.processing" />
                        </div>
                    </div>
                    <p v-for="(error, key) in bulkRenameForm.errors" :key="key" class="text-destructive text-sm">{{ error }}</p>
                    <DialogFooter>
                        <DialogClose as-child><Button type="button" variant="ghost">{{ t('Cancel') }}</Button></DialogClose>
                        <Button type="submit" :disabled="bulkRenameForm.processing || !bulkRenameForm.entries.some(entry => entry.name.trim() !== entry.expected_name)">{{ t('Save changes') }}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog :open="moveOpen" @update:open="moveOpen = $event">
            <DialogContent class="sm:max-w-sm">
                <form @submit.prevent="submitMove">
                    <DialogHeader>
                        <DialogTitle
                            >{{ bulkMoveIds.length ? t('Move selected files') : (copyMode ? 'Copy' : 'Move') + ' ' + moveKind }}</DialogTitle
                        >
                        <DialogDescription>
                            {{ bulkMoveIds.length ? t('Choose a destination for selected files') : `Choose a destination folder for “${moveTarget?.name}”.` }}
                        </DialogDescription>
                    </DialogHeader>
                    <div class="mt-4 space-y-2">
                        <Label v-if="copyMode" for="copy-name">Copy name</Label>
                        <Input
                            v-if="copyMode"
                            id="copy-name"
                            v-model="copyForm.name"
                            maxlength="255"
                        />
                        <p v-if="copyForm.errors.name" class="text-destructive">
                            {{ copyForm.errors.name }}
                        </p>
                        <Label for="move-directory">Destination</Label>
                        <Select v-model="moveDirectoryId">
                            <SelectTrigger id="move-directory">
                                <SelectValue placeholder="My Files (root)" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem :value="null"
                                    >My Files (root)</SelectItem
                                >
                                <SelectItem
                                    v-for="dir in allDirectories"
                                    :key="dir.id"
                                    :value="dir.id"
                                >
                                    {{ dir.path || dir.name }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                    <div v-if="bulkMoveIds.length"><p v-for="(error, key) in bulkMoveForm.errors" :key="key" class="text-destructive text-sm">{{ error }}</p></div>
                    <DialogFooter class="mt-4">
                        <DialogClose as-child>
                            <Button type="button" variant="ghost">{{
                                t('Cancel')
                            }}</Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            :disabled="
                                moveForm.processing || copyForm.processing || bulkMoveForm.processing
                            "
                            >{{ copyMode ? 'Copy' : 'Move' }}</Button
                        >
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <!-- File preview and details -->
        <MediaViewer
            v-model:open="previewOpen"
            :file="previewFile"
            :url="previewUrl"
            :stream="previewStream"
            :error="previewError"
            :gallery="imageGallery"
            :account-scope="uploadScope?.account"
            :account-id="sessionUserId"
            :advanced-pdf-enabled="props.document_preview_enabled === true"
            @navigate="navigateGallery"
            @retry="previewFile && preview(previewFile)"
            @download="previewFile && download(previewFile)"
        >
            <div
                v-if="detailsFile"
                class="space-y-6 border-t pt-6"
                data-test="file-details"
            >
                <p class="text-muted-foreground text-sm">
                    {{ formatSize(detailsFile.size) }} ·
                    {{ detailsFile.mime_type }}
                </p>
                <div
                    v-if="detailsFile.flagged"
                    class="flex items-start gap-2 rounded-lg bg-amber-500/10 p-3 text-sm text-amber-600"
                >
                    <TriangleAlert class="mt-0.5 size-4 shrink-0" />
                    Telegram reports the underlying message is missing. Download
                    may fail.
                </div>

                <dl class="space-y-2 text-sm">
                    <div
                        v-if="detailsFile.directory_path"
                        class="flex justify-between gap-4"
                    >
                        <dt class="text-muted-foreground">Folder</dt>
                        <dd class="break-all">
                            {{ detailsFile.directory_path }}
                        </dd>
                    </div>
                    <div class="flex justify-between gap-4">
                        <dt class="text-muted-foreground">Created</dt>
                        <dd>{{ formatDate(detailsFile.created_at) }}</dd>
                    </div>
                    <div class="flex justify-between gap-4">
                        <dt class="text-muted-foreground">Updated</dt>
                        <dd>{{ formatDate(detailsFile.updated_at) }}</dd>
                    </div>
                </dl>

                <BrowserDownloads
                    :account="Number(usePage().props.auth.user.id)"
                    :file-id="detailsFile.id"
                />
                <Button v-if="canEncryptedStorageCopy(detailsFile)" size="sm" variant="outline" :disabled="!uploadScopeReady" @click="openEncryptedCopy(detailsFile)">{{ t('Copy encrypted file') }}</Button>
                <Button v-if="canStorageCopy(detailsFile)" size="sm" variant="outline" :disabled="!uploadScopeReady" @click="openStorageCopies([detailsFile])">{{ t('Copy to another Storage Chat') }}</Button>
                <Button v-if="detailsFile.status === 'uploaded' && detailsFile.encryption_mode === 'none' && !detailsFile.encryption_header && !detailsFile.metadata_protected && !detailsFile.flagged && zipPreviewable(detailsFile)"
                    size="sm" variant="outline" data-test="archive-preview" @click="archiveFileId = detailsFile.id">
                    <FileArchive class="size-4" />{{ t('Archive preview') }}
                </Button>
                <Button v-if="detailsFile.status === 'uploaded' && detailsFile.encryption_mode === 'none' && !detailsFile.encryption_header && !detailsFile.metadata_protected && !detailsFile.flagged && textEditable(detailsFile) && detailsFile.version_info?.current !== false"
                    size="sm" variant="outline" data-test="edit-text-file" @click="editorFileId = detailsFile.id">
                    <Pencil class="size-4" />{{ t('Edit text file') }}
                </Button>
                <Button v-if="!props.filters.trash && detailsFile.status === 'uploaded' && detailsFile.encryption_mode === 'none' && !detailsFile.encryption_header && !detailsFile.metadata_protected"
                    size="sm" variant="outline" data-test="duplicate-cleanup" @click="duplicateFileId = detailsFile.id">
                    {{ t('Review duplicate files') }}
                </Button>
                <FileVersionHistory
                    v-if="detailsFile.status === 'uploaded' && detailsFile.encryption_mode === 'none' && !detailsFile.encryption_header && !detailsFile.metadata_protected && !detailsFile.flagged"
                    :key="detailsFile.id"
                    :file-id="detailsFile.id"
                    @changed="refetch"
                />

                <div class="space-y-2">
                    <div class="flex items-center gap-2 text-sm font-medium">
                        Telegram storage
                    </div>
                    <dl class="space-y-2 text-sm">
                        <div class="flex justify-between gap-4">
                            <dt class="text-muted-foreground">
                                {{ t('Account') }}
                            </dt>
                            <dd>
                                {{ detailsFile.telegram.account ?? '—' }}
                            </dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-muted-foreground">Storage chat</dt>
                            <dd>
                                {{ detailsFile.telegram.connection ?? '—' }}
                            </dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-muted-foreground">
                                {{ t('Method') }}
                            </dt>
                            <dd class="capitalize">
                                {{ detailsFile.telegram.method ?? '—' }}
                            </dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-muted-foreground">Chat ID</dt>
                            <dd class="font-mono text-xs">
                                {{ detailsFile.telegram.chat_id ?? '—' }}
                            </dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-muted-foreground">Message ID</dt>
                            <dd class="font-mono text-xs">
                                {{ detailsFile.telegram.message_id ?? '—' }}
                            </dd>
                        </div>
                    </dl>
                </div>

                <div class="space-y-2">
                    <Label for="description">Description</Label>
                    <textarea
                        id="description"
                        v-model="descriptionDraft"
                        rows="3"
                        maxlength="5000"
                        class="border-input bg-background placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-ring/50 flex w-full rounded-md border px-3 py-2 text-sm shadow-xs focus-visible:ring-2 focus-visible:outline-none"
                        @blur="saveDescription"
                    />
                    <p class="text-muted-foreground text-xs">
                        Saved automatically when you click outside.
                    </p>
                </div>

                <div class="space-y-2">
                    <Label>{{ t('Tags') }}</Label>
                    <div class="flex flex-wrap gap-1.5">
                        <Badge
                            v-for="tag in detailsFile.tags"
                            :key="tag.id"
                            variant="outline"
                        >
                            <span
                                v-if="tag.color"
                                class="size-2 shrink-0 rounded-full"
                                :style="{ backgroundColor: tag.color }"
                                aria-hidden="true"
                            />
                            {{ tag.name }}
                            <button class="ml-1" @click="detachTag(tag)">
                                <X class="size-3" />
                            </button>
                        </Badge>
                        <span
                            v-if="detailsFile.tags.length === 0"
                            class="text-muted-foreground text-sm"
                        >
                            No tags yet.
                        </span>
                    </div>
                    <datalist
                        v-if="!detailsFile.metadata_protected"
                        id="file-tag-suggestions"
                    >
                        <template v-for="tag in tagOptions" :key="tag.id">
                            <option :value="tag.name" />
                            <option
                                v-for="alias in tag.aliases ?? []"
                                :key="alias"
                                :value="alias"
                            >
                                {{ tag.name }}
                            </option>
                        </template>
                    </datalist>
                    <form class="flex gap-2" @submit.prevent="attachTag">
                        <Input
                            v-model="tagDraft"
                            :list="
                                detailsFile.metadata_protected
                                    ? undefined
                                    : 'file-tag-suggestions'
                            "
                            placeholder="Add a tag…"
                            maxlength="32"
                        />
                        <Button type="submit" variant="outline" size="sm"
                            >Add</Button
                        >
                    </form>
                </div>
            </div>
        </MediaViewer>
    </div>
</template>
