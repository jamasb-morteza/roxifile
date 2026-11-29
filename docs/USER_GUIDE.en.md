# RoxiFile user guide

Your own cloud drive and music library, powered by Telegram. RoxiFile keeps virtual folders, metadata, playlists and permissions in its own database while storing file contents in authorized Telegram chats.

> Telegram storage is subject to account and API limits. RoxiFile also applies application storage and transfer quotas. Keep independent backups of important files.

## 1. Getting started

1. Open **Storage Chats** and add a supported Roxi, invite, bot or personal Telegram connection.
2. Complete the required authorization or provisioning steps and verify the connection.
3. Choose an authorized storage chat. Check that the Telegram worker is running before starting transfers.
4. Open **File Manager** to upload your first file, or **Media Player** to discover music.

Personal and bot connections may use an assigned proxy profile. Administrators manage proxy profiles, connection limits and worker settings. Never share session files, bot tokens or API credentials.

## 2. File Manager

Create nested virtual folders, upload files to an authorized storage connection, and use the list or grid view. The entry menu supports preview, download, copy, rename, move, tags, sharing and deletion, depending on the item and its state.

- Use the search box and advanced filters to find files by name, description, type, size, date, storage source or tags.
- Select multiple files for bulk tagging, sharing and supported bulk operations.
- Deleted files and folders can be restored from **Trash** until permanently purged. Permanent deletion cannot be undone.
- Monitor asynchronous transfers and use retry or cancellation where available.

Virtual folders organize references; moving a file between folders does not require re-uploading its contents.

## 3. Tags and smart folders

Open **Tags** to create tags with colors, icons, categories, descriptions, parent tags and aliases. Assign tags to files, folders, music tracks and playlists. Use **AND**, **OR** or **NOT** to match selected tags.

In File Manager, create a **Smart folder** or **Saved search** from current filters, then edit its conditions. Advanced conditions support field-specific comparisons, relative dates and AND/OR groups. Matching files appear automatically, without copying bytes. Saved views are accessible from the sidebar.

Saved views are server-side and exclude client-protected metadata. Smart folders are virtual search results, not upload destinations.

## 4. Secure sharing

1. Choose **Share** on a file or folder, or select multiple files and use the share action.
2. Select a specific verified RoxiFile account or explicitly allow anyone with the link.
3. Set viewer or downloader permission, an optional password, expiration and transfer limit.
4. Save the share and copy the link or send it via Telegram.

Open **Sharing** to manage **Shared by me** and **Shared with me**, change access settings, inspect activity or revoke a link. Folder shares include eligible files added later and access is checked for each requested file.

| Permission | Access |
| --- | --- |
| Viewer | Preview supported safe formats |
| Downloader | Preview, download and save to a personal library (verified users) |

Each preview, download or accepted library copy consumes one transfer. Preparation and status checks do not. Preview access does not guarantee prevention of copying. Revocation blocks future server-mediated access, not copies already received.

**Encrypted files cannot currently be shared.** Folder sharing excludes encrypted files. Secure recipient key exchange and independent release security validation are planned.

### Save shared files to my library

On a download-authorized share or workspace file, choose **Save to my library**. Sign in with a verified account and select your own connected, unencrypted Telegram storage, destination folder and filename. The copy uses your storage and temporary-transfer quotas; follow its progress in File Manager. A completed copy is independent of the original. A queued copy rechecks its authorization before transfer; an accepted link copy consumes one transfer even on failure.

### Shared workspaces and collaboration

Open **Workspaces** from the sidebar, or choose **Create workspace** on an existing folder. Create a new folder or select an existing one, choose a connected unencrypted upload storage source and enter a name. The owner or authorized manager can invite existing verified RoxiFile accounts by email and assign roles.

| Role | Additional permissions |
| --- | --- |
| Viewer | Browse eligible files, safe previews, workspace discussion |
| Downloader | Download files |
| Uploader | Upload files and create subfolders |
| Editor | Rename files, edit descriptions, move files within the workspace and move files to Trash |
| Manager | Invite, change roles and remove lower-role members |
| Owner | Manage managers, change workspace settings and archive |

Roles are cumulative. Uploads use the owner's configured storage connection and quota; members never receive the owner's Telegram credentials. Encrypted files are excluded. A workspace shows current eligible files in its folder and descendants, so new eligible files become visible automatically.

Use **Members** to manage membership and **Activity** to post workspace comments, read recent events and mark activity as read. Upload progress is shown in the workspace. Invitations grant immediate access to verified existing accounts. Members can leave, and the owner can archive a workspace without deleting its files. Revocation prevents future workspace access; previously downloaded copies and transfers already reserved cannot be recalled. Existing independent share links are unaffected by archiving.

Per-file discussion, delegated subfolder rename/move/trash and external notifications are planned.

### File requests (upload-only links)

Open **File requests** in the sidebar or choose **Request files** from a folder menu. Select an existing destination folder and a connected, unencrypted storage source, add a name and instructions, set expiration, file-count, per-file and total size limits, and optionally protect the link with a password.

Copy the link or send it via Telegram. Anyone with the valid link (and password if required) can submit a file without a RoxiFile account. Recipients cannot browse, preview, download or delete your existing files. They may enter a self-reported name and follow their current submission progress.

Use the File requests dashboard to inspect submission history, edit limits or password, and revoke a link. Each accepted reservation consumes one submission and its bytes even if the upload later fails. Storage and transfer quotas belong to the owner. Revocation stops new submissions, not already accepted transfers. Encrypted storage is not supported, and uploaded files are not automatically scanned for malware; treat received files as untrusted.

## 5. Music and playlists

Open **Media Player**. Choose library files or discover music in authorized Telegram conversations, groups or channels. Sync a chat to create a browsable playlist and retrieve new tracks.

- Create manual and smart playlists; organize them in playlist folders.
- Add tracks to favorites using the heart icon. Rate tracks from 1 to 10 using five half-step stars.
- Assign track and playlist tags; filter by tags or search by available metadata.
- Use the queue, shuffle, repeat, crossfade, equalizer and visualizer. The default visualizer is Wave; preferences are stored in the browser.
- View play counts on track rows and listening statistics on the Dashboard.

Smart playlists may use tags, metadata, ratings and favorites; some history-based rules currently apply only to file-based tracks. Playlist sharing is available through Shared playlists.

### Shared playlists and collaboration

Choose **Share playlist** from a manual, smart or synced Telegram playlist, or open **Shared playlists** in the sidebar. Name the collection, select visibility and optional expiry, and confirm permission to share the music. A smart playlist creates a separate manual source snapshot of current eligible tracks, up to 1,000 references. Later rule matches are not automatically published. Encrypted tracks remain excluded.

Private playlists require invited membership. Unlisted and public playlists are accessible to verified RoxiFile users; public playlists appear in Discover playlists. The owner can separately opt in to **Allow guest listening without a RoxiFile account** for non-private playlists. Guest links support a dedicated player, not editing, liking or saving tracks. Contributors must explicitly consent when guests can listen.

| Role | Access |
| --- | --- |
| Listener | Listen, like and follow |
| Collaborator | Also add tracks from authorized sources, remove entries and reorder tracks |
| Owner | Also invite/remove members, change roles/settings, manage cover and revoke sharing |

Use **Change shared artwork** to upload a JPEG, PNG or WebP cover (up to 4 MiB, maximum 3000 pixels per side); it is re-encoded as a JPEG. Guest-enabled links contain Open Graph preview metadata for Telegram; the external crawler may cache previews and has not yet been validated.

Authenticated listening contributes to the listener's Dashboard statistics. Follow does not bypass access checks. **Allow permanent copies** on your contributed track enables verified listeners to save an independent file into their own storage. Only that contributor can change the permission. **Save to my library** works for authorized file or chat tracks; Clone my tracks still clones only your own references. Removing a member removes their contributions, not completed copies. Revocation prevents subsequent server-mediated access, not previously received bytes.

Encrypted sharing, bulk cross-owner playlist cloning and shared offline playback are not yet available.

## 6. Offline files and playback

Use the browser download/offline action to save supported files, tracks or playlists locally. Open the offline library or player to access stored copies without fetching their bytes from Telegram.

Offline copies are scoped to the browser, account and device. Available space and browser support vary. Clearing browser data may remove copies or their catalog. Removing an offline copy does not delete the Telegram original.

A user-selected local filesystem driver and a separate native synchronization agent are planned; current offline storage uses browser-managed storage.

## 7. Privacy and security

Enable available account security options, such as two-factor authentication and passkeys. Use only storage sources you are authorized to access.

Optional client-side encryption protects file contents and, in supported mode, metadata. This is a preview feature. Save and protect the recovery file before enabling encryption; the server cannot recover missing decryption keys. Do not send keys or recovery files through public links.

Share only files you have permission to distribute. Do not use RoxiFile to bypass Telegram limits or access restrictions.

## 8. Troubleshooting

| Problem | What to check |
| --- | --- |
| Worker offline | Connection settings, worker status and administrator service logs |
| Upload or download failed | Storage connection, permissions, available quota and transfer status; retry if offered |
| Music missing | Authorized chat, sync status, selected playlist and filters |
| Offline copy unavailable | Correct browser/account, available storage and offline catalog |
| Share unavailable | Correct recipient, password, expiration, transfer limit, revocation and source availability |
| Encrypted file cannot open | Unlock the vault using your saved recovery material; do not reset or delete keys blindly |

For deployment, service configuration and recovery, administrators can consult the project runbook and roadmap in the repository. Use the Repository link in the sidebar for source code and project documentation.

## 9. What is coming next

The roadmap includes user-selected filesystem offline storage with browser-storage fallback, shared workspaces, encrypted sharing, playlist sharing, native semantic search, a versioned REST API, backup/recovery and a separate sync agent. These are planned features, not guarantees of availability in this version.
