<p align="center">
  <img src="public/roxifile_logo.png" alt="RoxiFile" width="300">
</p>

<h1 align="center">RoxiFile</h1>

<p align="center">
  <strong>The web-based file manager and music player you've been missing in Telegram.</strong>
</p>

<p align="center">
  Your files. Your music. Your Telegram. All in one place.
</p>

RoxiFile brings a desktop-style file manager and a full-featured music player to your browser, powered by the Telegram chats you already use. Organize documents into virtual folders, turn music channels into playlists, stream your favorite tracks, and take them offline — all from a self-hosted workspace.

Telegram holds the file bytes, while RoxiFile manages your folders, metadata, playlists, and access permissions in PostgreSQL. You get an organized library without having to turn Telegram itself into a filesystem.

[Features](#features) · [Screenshots](#screenshots) · [How it works](#how-it-works) · [Roadmap](#roadmap) · [Local setup](#local-setup) · [Production runbook](docs/RUNBOOK.md)

## Screenshots

### Music Player

Turn a Telegram channel, group, or conversation into a browsable music library. A dedicated playback dock keeps the current track, queue, visualizer, and controls within reach.

![RoxiFile music player with a synced Telegram playlist, pagination, offline indicators and live audio visualizer](docs/screenshots/music-player.png)

### File Manager

Browse Telegram-backed files with familiar folders, search, sorting, filters, and quick actions — without changing the underlying chat history.

![RoxiFile file manager showing folders and files](docs/screenshots/file-manager.png)

<details>
<summary>Inside a virtual folder</summary>

![RoxiFile file manager inside a virtual folder](docs/screenshots/file-manager-folder.png)

</details>

### Connections

Manage storage connections and the shared Roxi account, monitor the MadelineProto worker, and inspect connection details from a compact settings interface.

![RoxiFile connection management with worker status and shared Telegram account](docs/screenshots/connections.png)

### Proxy profiles

Manage direct access, SOCKS5 and HTTP CONNECT proxy profiles, test Telegram connectivity, and choose the default worker proxy or a connection-specific override.

![RoxiFile proxy management with direct and SOCKS5 profiles](docs/screenshots/proxy-profiles.png)

## Features

### A real file manager for Telegram

- **Virtual filesystem:** create folders and subfolders, upload, download, rename, move, and copy files without reorganizing Telegram messages.
- **Find files faster:** search, filters, sortable lists, grid and list views, descriptions, and tags.
- **File previews:** open supported images, audio, video, and other supported formats directly in the browser.
- **Bulk operations and trash:** work with multiple files, restore deleted items, or permanently delete them.
- **Offline copies:** save supported files to local browser storage for access without an active Telegram connection.
- **Transfer management:** asynchronous transfers with live progress, retries, cancellation where safe, recent history, and recovery for interrupted operations.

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
    Worker --> Telegram[(Telegram<br/>file storage and music chats)]
    App -. live status .-> Reverb[Reverb]
    Reverb -. updates .-> Browser
```

The dedicated `telegram:worker` process keeps the Roxi MadelineProto runtime alive and processes the `telegram` queue. Upload and download temporary files are kept on private local storage and shared by the web process and worker. Reverb delivers live transfer and worker status updates.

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

**From a Telegram-backed file manager to a self-hosted music platform and an API-first personal storage workspace.**

The goal is to bring a Spotify-like experience to your own music collection, with Telegram as the storage layer and RoxiFile as the interface, library, discovery engine, and control plane. Your library should remain yours, whether you use the web interface, a mobile client, a Telegram bot, or your own automation.

The following items are planned, not claims of existing functionality. The release numbers and priorities are tentative; features may be delivered incrementally.

| Milestone | Focus |
| --- | --- |
| v0.2 | Unified music library, metadata, tags, and listening history |
| v0.3 | Playlist sharing and collaboration |
| v0.4 | Music discovery, artists, albums, and native embedding search |
| v0.5 | Versioned REST API, Telegram automation, and integrations |
| v0.6 | Personalized recommendations and AI-assisted organization |
| v0.7 | Social music experience and listening insights |
| v0.8 | RoxiFile Connect and installable music experience |
| v1.0 | Stable, secure, API-first self-hosted platform |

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
- [ ] Index filenames, descriptions, tags, artist and album metadata, and supported document text. Explore audio embeddings and image embeddings as optional later stages.
- [ ] Combine PostgreSQL full-text search, exact filters, and vector similarity into hybrid search with relevance ranking.
- [ ] Generate and refresh embeddings asynchronously, with model/version tracking, incremental indexing, retryable jobs, and re-indexing controls.
- [ ] Add vector indexes (such as HNSW) when justified by measured workload, and keep search paginated with predictable response times.
- [ ] Enforce ownership, source authorization, and sharing permissions throughout retrieval and ranking. Remove embeddings when the source is deleted or access is revoked.
- [ ] Preserve the client-side encryption boundary: do not decrypt protected contents on the server or send private metadata to external embedding services without explicit consent.

Example searches: "relaxing instrumental music for late-night coding" or "documents about project architecture". Results should come from the user's authorized library, not an external music catalog. The core file manager and keyword search must work without an embedding provider.

### REST API and API-first management

- [ ] Introduce a documented, versioned REST API (proposed prefix: `/api/v1`) for all supported application operations.
- [ ] Add scoped, revocable API tokens, per-resource authorization, rate limiting, audit logs, and consistent error responses.
- [ ] Support file and folder CRUD, uploads, downloads, copies, moves, bulk operations, trash, restoration, tags, metadata, and authorized sharing.
- [ ] Expose music tracks, artists, albums, playlists, playlist membership and ordering, favorites, ratings, playback history, discovery, sync, and authorized streaming.
- [ ] Support playlist sharing, collaboration, followers, search, semantic search, and recommendations as these features become available.
- [ ] Provide safe administrative endpoints for users, roles, settings, Telegram accounts, storage connections, proxy profiles, worker health, and transfer operations. Keep secrets write-only and never expose raw session data.
- [ ] Expose asynchronous operation IDs, progress, cancellation, retry, and status endpoints; support idempotency for retryable mutations.
- [ ] Provide pagination, filtering, sorting, stable resource identifiers, consistent response schemas, and HTTP Range streaming where appropriate.
- [ ] Publish an OpenAPI specification, interactive API documentation, and practical examples for curl, CLI tools, mobile clients, and integrations.
- [ ] Add authenticated webhooks for selected transfer, playlist, and synchronization events, with signature verification, retry policies, and delivery logs.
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

RoxiFile is intended for organizing and listening to music that users are entitled to access and share, not for unrestricted redistribution. Telegram's terms, rate limits, source permissions, copyright, and the security of private and encrypted storage remain design constraints.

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
