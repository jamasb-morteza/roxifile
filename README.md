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

[Features](#features) · [Screenshots](#screenshots) · [How it works](#how-it-works) · [Local setup](#local-setup) · [Production runbook](docs/RUNBOOK.md)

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
- **Make it yours:** player themes, equalizer, volume control, and live audio visualizer modes (spectrum, wave, orbit).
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
