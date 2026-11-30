<p align="center">
  <img src="public/roxifile_logo.png" alt="RoxiFile" width="300">
</p>

<h1 align="center">RoxiFile</h1>

<p align="center">
  <strong>The web-based file manager and music player you've been missing in Telegram.</strong>
</p>

<p align="center">
  Your own cloud drive. Your music library. Powered by Telegram.
</p>

**Turn Telegram into your own cloud storage.** RoxiFile is a self-hosted, web-based file manager that lets you organize documents, photos, videos, archives, backups, and music using the cloud storage available with your Telegram account. Make use of Telegram's free storage without subscribing to a separate cloud storage service.

Think of a personal cloud drive with familiar folders, file previews, searchable descriptions, flexible tagging, bulk operations, and browser offline access. Your files belong in an organized workspace, not buried in a never-ending chat history.

And when it comes to music, RoxiFile turns Telegram channels and conversations into a personal streaming library, with synced playlists, a full-featured player, and offline listening.

Telegram holds the file bytes; RoxiFile manages your virtual filesystem, metadata, playlists, and permissions in PostgreSQL. You choose the storage connections and host the application yourself.

> **Free storage, not unlimited storage:** use Telegram storage available to your account without a separate paid storage plan. Telegram's limits, API restrictions, terms, and account availability still apply. RoxiFile also has configurable storage and transfer quotas (the default application storage quota is 10 GiB per user), and self-hosting may incur infrastructure costs.

[Features](#features) · [Screenshots](#screenshots) · [How it works](#how-it-works) · [Roadmap](#roadmap) · [Local setup](#local-setup) · [Production runbook](docs/RUNBOOK.md)

## Screenshots

### File Manager

Your personal Telegram-backed cloud drive: organize files into virtual folders, attach tags, search across storage connections, and preview or download files directly from your browser.

![RoxiFile file manager showing folders and files](docs/screenshots/file-manager.png)

<details>
<summary>Inside a virtual folder</summary>

![RoxiFile file manager inside a virtual folder](docs/screenshots/file-manager-folder.png)

</details>

### Music Player

Turn a Telegram channel, group, or conversation into a browsable music library. A dedicated playback dock keeps the current track, queue, visualizer, and controls within reach.

![RoxiFile music player with a synced Telegram playlist, pagination, offline indicators and live audio visualizer](docs/screenshots/music-player.png)

### Connections

Manage storage connections and the shared Roxi account, monitor the MadelineProto worker, and inspect connection details from a compact settings interface.

![RoxiFile connection management with worker status and shared Telegram account](docs/screenshots/connections.png)

### Proxy profiles

Manage direct access, SOCKS5 and HTTP CONNECT proxy profiles, test Telegram connectivity, and choose the default worker proxy or a connection-specific override.

![RoxiFile proxy management with direct and SOCKS5 profiles](docs/screenshots/proxy-profiles.png)

## Features

### A personal cloud drive powered by Telegram

- **Free Telegram-backed storage:** use storage available with your Telegram account rather than paying for a separate cloud drive subscription, subject to Telegram and application limits.
- **Desktop-style virtual filesystem:** create nested folders, upload, download, rename, move, and copy files without reorganizing Telegram messages.
- **Flexible file tagging:** create, rename, and delete personal tags; attach or remove tags on individual files and apply tags to multiple files at once. Organize the same file by project, topic, document type, or purpose without duplicating its contents.
- **Powerful search and filters:** search filenames, descriptions, tags, and folder paths across your authorized library. Filter by file type, MIME type, tags, storage connection, or date; sort and browse paginated results.
- **Rich file previews:** open supported images, audio, video, and other supported formats directly in your browser, using grid or list views.
- **Bulk operations and trash:** manage multiple files, move or delete selections, recover deleted files and folders, or permanently delete items to reclaim quota.
- **Browser offline copies:** save supported files locally for access without an active Telegram connection, and export them when needed.
- **Transfer management:** asynchronous transfers with live progress, retries, cancellation where safe, recent history, and recovery for interrupted operations.
- **Multiple storage connections:** organize files across authorized Telegram groups and channels using shared Roxi, bot, invite, or personal account connections.
- **Private by design:** authenticated workspaces and optional browser-side encryption keep ownership and access separate from the physical Telegram storage.

**Next up:** secure file and folder sharing, collaborative workspaces, smart folders, advanced tagging, content indexing, and backup and synchronization tools. See the [file manager roadmap](#file-manager-sharing-and-collaboration).

### Your Telegram music collection, reimagined

- **Chat Music Discovery:** select an authorized Telegram account and discover music in its conversations, groups, or channels. Shared-account discovery is available to super admins.
- **Synced playlists:** scan chat history, resume incomplete synchronization, and fetch new music. Display original Telegram publication dates, track counts, and sync status.
- **Playlists your way:** organize your library into folders, create manual and smart playlists, and add Telegram tracks to manual playlists without duplicating files.
- **Built for large libraries:** server-side pagination and search for synced chat playlists, selectable page sizes (10, 20, 30, 40, 50, 100, or 500), and compact track actions.
- **Streaming and playback:** HTTP Range streaming where supported, playback queue, shuffle, repeat, next/previous, adjustable crossfade, and keyboard/media-key controls where supported by the browser.
- **Make it yours:** player themes, equalizer, volume control, and live audio visualizer modes (wave by default, spectrum, orbit) with a saved browser preference.
- **Stay in sync with playback:** current-track indicators, jump to the playing track across pages, track name in the browser tab, and the original RoxiFile favicon changing color during playback.
- **Listen offline:** save individual tracks or supported playlists to browser storage, see inline download progress, and open a dedicated offline player. Saved copies stay on the current browser and device.
- **Music library extras:** favorites, ratings, tags, playback history, and export for supported file-based tracks.

### Connections, accounts and worker management

- **Flexible storage:** use the shared Roxi MTProto account, a Telegram bot, an MTProto invite, or an optional personal Telegram account.
- **Multiple connections:** organize storage chats and manage connection details from a central settings page.
- **Worker status:** monitor the dedicated MadelineProto runtime, refresh connection status, and access available worker controls.
- **Proxy profiles:** configure SOCKS5 or HTTP CONNECT with optional authentication, or connect directly. Choose a worker-wide default or a per-connection override.
- **Connectivity checks:** test MTProto TCP and Bot API HTTPS reachability and inspect latency before using a proxy.
- **Compact interface:** icon-driven actions and information popovers for connection and proxy details.

### Security and personalization

- Authenticated workspaces with user ownership and access checks.
- Account security settings, two-factor authentication, passkeys, and Google sign-in when configured.
- Optional browser-side encryption for file contents, including a mode for protected metadata. This feature is marked as a preview; save the recovery file before enabling it.
- English and Persian interfaces, including right-to-left layout, and customizable appearance.
- Self-hosted deployment with PostgreSQL, Redis, and dedicated background processes.

> Offline downloads require a supported browser and sufficient local storage. Smart playlists and chat-synced playlists are automatically managed; manual track additions are intended for manual playlists. Encrypted storage connections are not used for direct chat music discovery.

## How it works

```mermaid
flowchart LR
    Browser[Browser / Vue] --> App[Laravel / Octane]
    Browser --> Offline[(Browser offline storage)]
    App --> DB[(PostgreSQL<br/>files, metadata and playlists)]
    App --> Queue[Redis queue]
    Queue --> Worker[Telegram worker / MadelineProto]
    App -->|Streaming and discovery| Worker
    Worker --> Connections

    subgraph Connections["Telegram storage connections"]
        direction TB
        Roxi["Shared Roxi / Invite<br/>MTProto"]
        Personal["Personal account<br/>MTProto"]
        Bot["Bot connection<br/>Bot API"]
    end

    Roxi --> Default["Worker default"]
    Personal --> Resolver["Proxy selection"]
    Bot --> Resolver
    Resolver -->|Inherit| Default
    Resolver -->|Override| Proxy["SOCKS5 / HTTP CONNECT"]
    Resolver -->|No proxy| Direct["Direct connection"]
    Default --> Proxy
    Default --> Direct
    Proxy --> Telegram[(Telegram<br/>file storage and music chats)]
    Direct --> Telegram

    App -. live status .-> Reverb[Reverb]
    Reverb -. updates .-> Browser
```

The dedicated `telegram:worker` process keeps the Roxi MadelineProto runtime alive and processes the `telegram` queue. Upload and download temporary files are kept on private local storage and shared by the web process and worker. Reverb delivers live transfer and worker status updates.

Storage connections associate authorized Telegram accounts or bots with storage chats. Shared Roxi and invite connections use the shared MTProto runtime; personal connections use their own MTProto sessions, and bot connections use the Telegram Bot API.

Proxy profiles are configured centrally by administrators. Shared Roxi and invite connections use the worker default; bot and personal connections can inherit that default, select a SOCKS5 or HTTP CONNECT profile, or explicitly bypass the proxy. Personal MTProto sessions and bot update polling resolve their proxy at account level; bot file operations resolve it per connection. If account-level connection choices differ, the worker default applies. The proxy affects server-to-Telegram traffic, not browser-to-RoxiFile traffic.

The media library maintains its own Telegram track and playlist membership records, independently of the file manager. Adding a discovered song to another manual playlist creates a membership reference rather than another file.

## Technology stack

| Layer | Technologies |
| --- | --- |
| Backend | PHP 8.5, Laravel 13, Octane |
| Frontend | Vue 3, Inertia.js 3, TypeScript, Tailwind CSS 4, Reka UI, Lucide |
| Database | PostgreSQL |
| Queues and realtime | Redis, Horizon, Reverb |
| Telegram integration | MadelineProto (MTProto) and Telegram Bot API |
| Browser media and offline | Web Audio API, Media Session API, Service Workers, local browser storage |

## Roadmap

**A self-hosted alternative to traditional cloud drives, with a Spotify-like music experience and an API-first foundation.**

The goal is to make Telegram-backed storage useful as a complete personal cloud drive: store and organize files, share them securely, find information through tags and semantic search, and automate everyday file workflows. Alongside that, bring a Spotify-like experience to your own music collection. Telegram remains the storage layer; RoxiFile owns the interface, metadata, permissions, discovery, and automation. Your files and music should remain under your control whether you use the browser, a mobile client, a Telegram bot, or your own scripts.

The following items are planned, not claims of existing functionality. The release numbers and priorities are tentative; features may be delivered incrementally.

| Milestone | Focus |
| --- | --- |
| v0.2 | **P0: Local filesystem offline storage**, advanced file tagging, smart folders, unified music library and metadata |
| v0.3 | Secure file/folder sharing, shared workspaces, playlist sharing and collaboration |
| v0.4 | File content indexing, native embedding search, music discovery, artists and albums |
| v0.5 | Versioned REST API, file automation, Telegram inbox and integrations |
| v0.6 | AI-assisted file organization, version history, duplicate detection and music recommendations |
| v0.7 | Storage management, backup and recovery, social music and listening insights |
| v0.8 | Desktop synchronization, WebDAV, PWA and RoxiFile Connect |
| v1.0 | Stable, secure, API-first self-hosted platform |

### P0 — Local filesystem offline storage (next implementation priority)

Allow users to keep offline files and music in a real, user-selected directory using the browser File System Access API. Preserve the current Origin Private File System (OPFS) implementation as the default until a user opts in, and as the fallback for browsers without external directory access. No native installation is required for this milestone.

Implementation order:

- [x] **1. Offline storage abstraction:** refactor the existing `resources/js/lib/browserDownloads.ts` storage operations behind a common client-side interface for capability detection, reading, streamed writing, listing, validation, deletion and cancellation. Keep IndexedDB as the account-scoped metadata catalog; version its schema and preserve existing OPFS copies, account guards, locks and encryption metadata.
    - OPFS driver and versioned IndexedDB catalog implemented; Chromium upgrade tests pass (see [Roadmap](docs/ROADMAP.md)).
- [x] **2. Local filesystem driver:** feature-detect `showDirectoryPicker()` in a secure context, request read/write access from a user gesture, persist directory handles in IndexedDB and check permissions on reuse. Scope all operations to an app-managed subdirectory and account; never trust raw paths or overwrite unrelated user files. Keep OPFS available when the API is unsupported or permission is unavailable.
    - Local driver, account-scoped directory handles and permission checks implemented; headless driver coverage is recorded in OFFLINE-08; manual OS-picker QA remains pending (see [Roadmap](docs/ROADMAP.md)).
- [x] **3. Storage settings and UX:** add an Offline Storage & Sync settings section with Browser Storage and Local File System options, directory selection/change, permission status and reconnect action, per-driver usage and clear offline availability indicators. Explain device-local settings, data visibility, and the fallback behavior. Never silently duplicate files into OPFS when an explicitly selected local folder becomes unavailable; offer an explicit fallback for new downloads.
    - Localized settings and device/account preference implemented; downloads now use the chosen driver (see [Roadmap](docs/ROADMAP.md)).
- [x] **4. Download and playback integration:** route existing file, bulk and playlist offline downloads through the chosen driver. Stream bytes directly to storage, verify completion and expected size (and checksum when available), handle interrupted writes and cleanup, and keep the catalog consistent. Resolve validated local copies before OPFS copies and then authorized online streaming; reuse the existing offline player, file previews and offline application shell. Revoke object URLs when no longer needed.
    - Preference-driven downloads and mixed-driver catalog v3 implemented; headless browser tests pass; bounded streaming SHA-256 verifies large files when a server checksum is available; native OS-picker QA remains (see [Roadmap](docs/ROADMAP.md)).
- [x] **5. Existing copy migration:** offer an opt-in, resumable migration from OPFS to a selected local folder (and back when sufficient browser storage is available). Copy and verify first, switch the catalog only after success, and remove the source only with explicit approval. Keep mixed-driver copies readable and avoid downloading the same file again.
    - Two-way local migration, file-level resume, bounded-memory byte verification and separately confirmed source removal implemented; headless driver coverage is recorded in OFFLINE-08; manual OS-picker QA remains pending (see [Roadmap](docs/ROADMAP.md)).
- [x] **6. Reconciliation and recovery:** check missing, renamed, changed and externally deleted files on app startup, focus and explicit refresh; never treat a missing local file as a request to delete its Telegram original. Maintain a versioned, account-bound recovery manifest with protected metadata; treat restored manifests as untrusted and revalidate them. Support reselecting the folder after browser data loss and show distinct missing-file, disconnected-folder and permission-denied states.
    - Versioned encrypted local recovery manifests, account/origin binding, fingerprint reconciliation, verified catalog restore and confirmed orphan cleanup implemented. Enable recovery and save the independent code outside the browser before data loss; headless Chromium/Firefox QA is recorded in OFFLINE-08; manual release validation remains pending (see [Roadmap](docs/ROADMAP.md)).
- [x] **7. Selective offline downloads:** allow explicit pinning of files, folders, playlists, favorites and smart playlists; reconcile membership while the app is active and online, with progress, cancellation, storage budgets and a free-up-space action that removes only managed local copies. Do not promise continuous background synchronization or bidirectional propagation in a browser.
    - Foreground account-scoped pin reconciliation, budgets, cancellation and confirmed unpinned snapshot cleanup implemented; headless Chromium/Firefox QA is recorded in OFFLINE-08; manual release validation remains pending (see [Roadmap](docs/ROADMAP.md)).
- [ ] **8. Security, compatibility and release validation:** preserve encrypted bytes and protected metadata without writing plaintext unless explicitly requested; isolate accounts and server instances, retain logout access guards and require confirmation before destructive local cleanup. Test migration, permission revocation, missing folders, disk-full/interrupted downloads, multiple tabs, encrypted previews/playback, account switching, offline reload and fallback. Validate real Chromium browsers and unsupported Firefox/Safari environments with capability detection rather than user-agent sniffing.
    - Security hardening and headless Chromium/Firefox regression tests implemented; manual OS-picker, Safari, performance and independent security validation remain release gates. Server/account scope quarantine, server-anchored encrypted recovery manifests, logout fencing, collision-safe staging and reduced catalog scanning are in place. Recovery now requires an authenticated online check; upgrade existing v1 manifests before losing their browser binding. New recovery-anchor database migration is required before deployment. Keep APP_KEY and ROXIFILE_OFFLINE_INSTANCE_ID stable, and use distinct instance IDs for cloned installations sharing an APP_KEY. Standard streaming SHA-256 and synthetic benchmarks at 1,000/10,000/50,000 catalog records are implemented, including a native 50,000-file Chromium scan. Realistic media/native directory performance and manual release QA remain pending. See [Roadmap](docs/ROADMAP.md) for evidence and limitations.

Acceptance criteria: a supported browser can download a file or track directly into a chosen directory and reopen it offline without network requests for the bytes; existing OPFS downloads remain usable; unsupported browsers retain existing behavior; revoked permissions or deleted files produce actionable states without data loss; encrypted files stay encrypted on disk; local cleanup never removes Telegram originals. The offline shell and catalog remain browser-managed, so clearing site data may require reconnecting the directory and recovering its manifest.

Out of scope: OS-level file watchers, always-on background transfers, automatic propagation of arbitrary local edits/deletions, and virtual drive mounts. These belong to the separate RoxiFile Sync Agent project below.

### File manager sharing and collaboration

- [ ] Share individual files, folders, or selected collections through secure, revocable links with optional expiration, password protection, and download limits.
- [ ] Invite specific RoxiFile users to shared files and folders with distinct viewer, downloader, uploader, editor, and manager permissions.
- [ ] Provide a Shared with me view and a central Shared by me dashboard for managing active links, recipients, and access.
- [ ] Add shared folders and team workspaces with explicit membership, inherited permissions, and per-resource authorization.
- [ ] Create upload-only file request links so recipients can submit documents without seeing the owner's storage.
- [ ] Add comments, activity history, notifications, and an audit trail for shared resources.
- [ ] Share files directly to Telegram and provide lightweight preview/download pages for authorized recipients without exposing Telegram credentials.
- [ ] Allow recipients to save authorized shared files into their own library, with clear copy and storage accounting.

Sharing should be private by default. Validate file permissions on every preview, download, upload, and mutation, including nested folder contents. Revoking a link must prevent future server-mediated access; it cannot recall copies already downloaded. Encrypted storage must retain its client-side trust boundary.

### Advanced file tagging and organization

- [ ] Extend existing file tags with colors, icons, descriptions, categories, hierarchical tags, and aliases.
- [ ] Add folder tags, multi-tag AND/OR/NOT filters, bulk tag removal and replacement, and tag autocomplete.
- [ ] Provide a dedicated tag explorer, tag usage counts, tag merging, and duplicate tag cleanup.
- [ ] Add smart folders and saved searches based on tags, file type, dates, size, storage source, and metadata.
- [ ] Add starred files and folders, pinned locations, recently opened files, and custom collections spanning multiple folders.
- [ ] Support custom metadata fields, file notes, and document attributes such as project, status, and expiry date.
- [ ] Suggest tags and classifications from file metadata and supported content, with user approval and optional local AI.
- [ ] Add rule-based organization: for example, tag incoming PDFs as Documents or move matching invoices into a Finance folder.

Smart folders and collections should reference files rather than duplicate their bytes in Telegram.

### File previews, productivity, and transfers

- [ ] Improve image galleries, thumbnail generation, PDF/document previews, text and code viewers, and audio/video previews.
- [ ] Add an advanced document viewer with page navigation, search, and optional OCR for scanned documents.
- [ ] Preview supported archive contents safely and selectively extract files with resource limits.
- [ ] Add browser-side text/Markdown editing and save new versions of supported files.
- [ ] Add file version history, replacement with conflict handling, comparison, and restore of earlier versions.
- [ ] Support bulk rename, drag-and-drop folder uploads, recursive directory imports, and downloadable ZIP collections.
- [ ] Improve resumable uploads and downloads, transfer priorities, bandwidth controls, and recovery after interrupted sessions.
- [ ] Add duplicate detection through content checksums, with explicit confirmation before cleanup and correct reference accounting.
- [ ] Improve keyboard navigation, multi-select, context menus, configurable views, and mobile file management.

### Telegram cloud storage management

- [ ] Add a storage dashboard with usage by account, connection, folder, file type, trash, and temporary transfers.
- [ ] Expose configurable per-user and per-connection quotas, upload limits, available headroom, and quota alerts.
- [ ] Support user-controlled storage placement rules across authorized Telegram connections, with predictable accounting.
- [ ] Add verified migration and copy workflows between storage chats/accounts, with progress, integrity checks, and recovery.
- [ ] Detect missing Telegram messages, orphaned metadata, failed transfers, and inaccessible storage connections.
- [ ] Provide a reconciliation and repair workflow with dry runs, explicit confirmation for destructive actions, and safe retries.
- [ ] Add configurable trash retention, cleanup schedules, duplicate reports, and temporary-storage management.
- [ ] Export and restore the virtual filesystem manifest, tags, metadata, and permissions; support independent content backups to user-controlled storage.
- [ ] Offer optional secondary copies for important files, respecting Telegram limits, quotas, and user consent.

Telegram is a convenient storage backend, not a guaranteed unlimited disk or a substitute for independent backups. The application should not bypass account limits or flood-control policies, and backups must be tested for recoverability.

### File synchronization and automation

- [ ] Add a Telegram File Inbox for registering authorized incoming documents and media in chosen virtual folders, building on existing import workflows.
- [ ] Integrate the separately developed RoxiFile Sync Agent for selected local folders (see the dedicated roadmap below).
- [ ] Explore WebDAV support for compatible desktop file managers and applications, with documented limitations and scoped access.
- [ ] Add scheduled backup tasks, watched folders, and configurable workflows driven by tags, file arrivals, or metadata changes.
- [ ] Extend PWA support for offline file browsing and managed offline copies, including storage budgets and explicit synchronization.
- [ ] Add file upload, download, sharing, tagging, and sync integrations through the REST API and webhooks.

### RoxiFile Sync Agent (separate project, after API foundation)

- [ ] Create an independent cross-platform repository and release lifecycle for a lightweight native sync service (Go is the initial candidate; language choice to be validated).
- [ ] Use the versioned RoxiFile REST API with scoped, revocable device credentials, incremental change tracking, stable file versions and resumable transfers; do not depend on browser storage or direct database access.
- [ ] Provide selected-folder sync, OS-level file watching, startup/background execution, bandwidth limits, persistent local sync state and retry queues.
- [ ] Deliver download-only sync first, then opt-in upload and bidirectional sync with conflict copies, explicit deletion policies and protection for encrypted storage.
- [ ] Explore a CLI, system tray UI and secure optional browser integration; consider virtual filesystem mounts only after the core synchronization engine is reliable.

The native agent is not a dependency of the P0 browser-local filesystem milestone. Its repository and implementation are deferred until the API contracts and native sync scope are defined.

### Unified music library and tagging

- [ ] Unify file-based music and directly discovered Telegram tracks under a consistent track identity, without duplicating the stored audio.
- [ ] Support favorites, ratings, playback history, and personal tags for all track sources.
- [ ] Add track and playlist tags, bulk tagging, and typed categories such as genre, mood, and activity (Focus, Chill, Coding, Workout).
- [ ] Extract and normalize audio metadata (title, artist, album, year, genre, duration, artwork) from ID3 and other supported formats.
- [ ] Add artist and album pages, multiple artist credits, artwork management, and bulk metadata editing.
- [ ] Extend smart playlists to Telegram tracks, with rules based on tags, metadata, ratings, favorites, and listening history.
- [ ] Detect duplicate tracks through checksums and, later, optional audio fingerprinting.

### Playlist sharing and collaboration

- [ ] Share playlists through revocable, optionally expiring links.
- [ ] Support private invitations, unlisted links, and opt-in public playlists where the underlying music may be shared.
- [ ] Provide separate listen-only and collaborative permissions, including controlled editing and track ordering.
- [ ] Follow, like, and clone playlists while respecting each track's access permissions.
- [ ] Share a playlist to Telegram with its title, description, artwork, and link.
- [ ] Support collaborative playlists spanning multiple authorized Telegram sources.
- [ ] Add playlist descriptions, covers, tags, and public discovery where enabled.

Sharing a playlist must never expose a Telegram session, account credentials, private chat access, or encrypted file contents. Playlist visibility and track-level streaming authorization must be checked independently. Access revocation, expiry, and source removal must be enforced when serving tracks, not just when rendering the playlist.

### Music discovery and search

- [ ] Introduce a dedicated music home with Liked Songs, Recently Played, personal mixes, and newly synced tracks.
- [ ] Browse by artist, album, genre, mood, activity, and Telegram source.
- [ ] Search the entire authorized music library by filename, title, artist, album, and tags.
- [ ] Discover music across authorized Telegram channels, groups, and conversations.
- [ ] Add track radio and related tracks using metadata and listening preferences.
- [ ] Support Telegram deep links to original messages when the user can access them.

### Native embedding search

- [ ] Add first-class semantic search for files, tracks, playlists, and their searchable metadata using embeddings stored in PostgreSQL with pgvector.
- [ ] Generate embeddings locally through a configurable self-hosted embedding provider by default; optionally support external providers with explicit opt-in.
- [ ] Index filenames, descriptions, tags, folder paths, supported document text, OCR text, and artist/album metadata. Explore audio embeddings and image embeddings as optional later stages.
- [ ] Combine PostgreSQL full-text search, exact filters, and vector similarity into hybrid search with relevance ranking.
- [ ] Generate and refresh embeddings asynchronously, with model/version tracking, incremental indexing, retryable jobs, and re-indexing controls.
- [ ] Add vector indexes (such as HNSW) when justified by measured workload, and keep search paginated with predictable response times.
- [ ] Enforce ownership, source authorization, and sharing permissions throughout retrieval and ranking. Remove embeddings when the source is deleted or access is revoked.
- [ ] Preserve the client-side encryption boundary: do not decrypt protected contents on the server or send private metadata to external embedding services without explicit consent.

Example searches: "relaxing instrumental music for late-night coding" or "documents about project architecture". Results should come from the user's authorized library, not an external music catalog. The core file manager and keyword search must work without an embedding provider.

### REST API and API-first management

- [ ] Introduce a documented, versioned REST API (proposed prefix: `/api/v1`) for all supported application operations.
- [ ] Add scoped, revocable API tokens, per-resource authorization, rate limiting, audit logs, and consistent error responses.
- [ ] Support file and folder CRUD, uploads, downloads, copies, moves, bulk operations, trash, restoration, tags, metadata, smart folders, file versions, authorized sharing, file requests, quotas, and storage management as these features become available.
- [ ] Expose music tracks, artists, albums, playlists, playlist membership and ordering, favorites, ratings, playback history, discovery, sync, and authorized streaming.
- [ ] Support playlist sharing, collaboration, followers, search, semantic search, and recommendations as these features become available.
- [ ] Provide safe administrative endpoints for users, roles, settings, Telegram accounts, storage connections, proxy profiles, worker health, and transfer operations. Keep secrets write-only and never expose raw session data.
- [ ] Expose asynchronous operation IDs, progress, cancellation, retry, and status endpoints; support idempotency for retryable mutations.
- [ ] Provide pagination, filtering, sorting, stable resource identifiers, consistent response schemas, and HTTP Range streaming where appropriate.
- [ ] Publish an OpenAPI specification, interactive API documentation, and practical examples for curl, CLI tools, mobile clients, and integrations.
- [ ] Add authenticated webhooks for selected file, sharing, tagging, transfer, playlist, and synchronization events, with signature verification, retry policies, and delivery logs.
- [ ] Reuse the same domain actions and authorization policies across the web UI, REST API, Telegram bot, and future clients; avoid duplicating business logic.

The API should cover the full server-side feature set, not just read-only access. Browser-local features, such as offline storage, the equalizer, and visualizer settings, remain client-side; the API can expose authorized source data and transferable preferences without pretending to control another device's local storage.

### Telegram automation and integrations

- [ ] Telegram Music Inbox: forward or submit an authorized audio message to a bot and add it to the user's music library.
- [ ] Telegram Playlist Bot: search music, create playlists, add tracks, and share playlist links from Telegram.
- [ ] Scheduled and incremental channel synchronization with rate-limit handling, pause/resume, and retryable jobs.
- [ ] Import and export M3U/M3U8 playlists using authorized, resolvable tracks.
- [ ] Integrate external apps, scripts, and automation tools through the REST API and webhooks.

### Personalized recommendations and AI

- [ ] Start with explainable, SQL-based weighted scoring using tags, genres, favorites, ratings, listening history, and recency.
- [ ] Build Daily Mix, Discover Weekly, Similar Tracks, and Personal Radio from accessible music.
- [ ] Add AI-assisted tagging for mood, genre, and activity, with user review and correction.
- [ ] Generate playlists from natural-language prompts using native embedding search and metadata filters.
- [ ] Explore optional audio analysis for BPM, energy, and acoustic similarity.
- [ ] Keep AI providers optional; ensure ordinary browsing, playback, and management remain available without AI services.

### Social music experience

- [ ] Opt-in music profiles, public playlists, following users, and playlist likes.
- [ ] Privacy-controlled listening activity and currently playing status.
- [ ] Collaborative playlists and synchronized listening rooms.
- [ ] Explore community playlists and opt-in weekly music charts.
- [ ] Record listening duration and completed/skipped plays with appropriate privacy controls.
- [ ] Introduce RoxiFile Wrapped: monthly or yearly listening summaries, favorite artists, genres, tracks, and shareable statistics.

### RoxiFile Connect and offline experience

- [ ] Discover authenticated devices and remotely control playback using Reverb and Redis.
- [ ] Synchronize the queue, current track, seek position, repeat/shuffle state, and volume across supported devices.
- [ ] Transfer playback between devices, subject to source permissions and browser autoplay restrictions.
- [ ] Improve installable PWA support for mobile and desktop, including media controls.
- [ ] Add automatic offline mixes, user-defined storage budgets, and opt-in offline synchronization.
- [ ] Add a sleep timer and optional synchronized lyrics from authorized sources.

### Architecture and reliability

- [ ] Evolve existing media tables toward a canonical track catalog with separate storage locations, artist/album relationships, tags, user preferences, playback events, and playlist memberships.
- [ ] Introduce dedicated records for playlist shares, collaborators, followers, social relationships, and embeddings as required, preserving existing data through migrations.
- [ ] Keep all API, search, sharing, and recommendation queries permission-aware and add indexes based on actual PostgreSQL query plans.
- [ ] Retain Telegram as the media storage layer; avoid unnecessary copies, respect API limits, and bound transfer concurrency, caches, and temporary storage.
- [ ] Add integration tests for access revocation, streaming, API authorization, sync recovery, and large libraries.

RoxiFile is intended for organizing, storing, sharing, and playing files and music that users are entitled to access and share, not for unrestricted redistribution. Telegram's terms, rate limits, source permissions, copyright, and the security of private and encrypted storage remain design constraints.

## Requirements

- PHP 8.5 and Composer
- Node.js 24 and npm (the versions used by CI)
- PostgreSQL for RoxiFile's application database
- Redis for queues, cache, and worker coordination
- A separate PostgreSQL database for MadelineProto state when using MTProto connections
- Telegram API credentials and a configured Roxi session for Roxi MTProto storage

Bot-only storage can run without the Roxi MTProto session, but still requires the Telegram worker. Google sign-in and Reverb are optional for local development. For full production process and recovery guidance, see [docs/RUNBOOK.md](docs/RUNBOOK.md).

## Local setup

1. Install dependencies and create the environment file:

   ```bash
   composer install
   npm install
   cp .env.example .env
   php artisan key:generate
   ```

2. Configure `.env` before running migrations. Set the application PostgreSQL connection (`DB_*`), Redis connection (`REDIS_*`), and the separate MadelineProto PostgreSQL connection (`TELEGRAM_DB_*`). Set `TELEGRAM_APP_ID`, `TELEGRAM_API_HASH`, and `TELEGRAM_ROXI_USERNAME` for Roxi MTProto mode. Do not commit credentials.

3. Create the application and MadelineProto databases, then run the application migrations:

   ```bash
   php artisan migrate
   ```

   MadelineProto manages its own tables in the database configured by `TELEGRAM_DB_*`.

4. Start the development processes in one terminal:

   ```bash
   composer run dev
   ```

   This starts Horizon, Octane, Reverb, Laravel logs, and Vite. Start Redis and PostgreSQL separately if they are not already running.

5. Start the Telegram worker and scheduler in separate terminals:

   ```bash
   php artisan telegram:worker
   ```

   ```bash
   php artisan schedule:work
   ```

   The worker must be a single instance. It consumes the `telegram` queue; do not run a generic queue worker against that queue. Horizon handles the default application queue.

6. Open the URL printed by Octane (normally `http://localhost:8000`), register an account, and sign in. Connect a Telegram group or channel from **Storage Chats**, then use **Files** to create folders and upload files. Open **Media Player** for your music library, or choose **Chat Music Discovery** to turn a Telegram conversation into a synced playlist.

For Roxi MTProto, a super admin must bootstrap the shared Roxi Telegram session once. Stop the worker while logging in if it currently owns the runtime lock, then run:

```bash
php artisan telegram:roxi:login
```

Start `php artisan telegram:worker` again after login. Manage storage chats from **Storage Chats**, and configure accounts and connections in **Settings → Connections**; a bot must be present in the target chat with the required permissions.

For proxy configuration, open **Settings → Proxies**. Set a worker default or assign an individual connection its own proxy. Restart the Telegram worker after changing MTProto proxy settings.

Use HTTPS in production: browser offline storage and service workers require a secure context (localhost is supported for development).

## Build and checks

Build production frontend assets with:

```bash
npm run build
```

Run the test suite with:

```bash
php artisan test --compact
npm run test:frontend
```

## Operational notes

- Keep Telegram session data and temporary files on private storage, outside the public web root.
- Keep the `telegram` queue reserved for `php artisan telegram:worker`; Horizon or a generic queue worker must not consume it.
- Run exactly one Telegram worker instance. In production, supervise it along with Octane, Horizon, Reverb, and the scheduler.
- Never place API hashes, bot tokens, login codes, two-step verification passwords, or session data in source control or logs.
- RoxiFile uses an authenticated virtual filesystem. The Telegram chat itself is not the application's folder hierarchy.
