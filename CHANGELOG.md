# Changelog

## v1.0.6 (2026-12-29)
- **Automatic `.gitignore` Enforcement:** Parses each repository's `.gitignore` rules (including directory patterns, wildcards, and `!` exceptions) during directory scans so ignored runtime files never queue for push.
- **Expanded Default Runtime & Credential Exclusions:** Automatically skips and blocks `data.json`, `config.json`, `settings.json`, `state.json`, `secrets.json`, `credentials.json`, `.env.*` variants, SQLite databases (`*.sqlite`, `*.sqlite3`, `*.db`), and log/PID/session files (`*.log`, `*.pid`, `sess_*`) across all repositories.
- **Populated Secret-Key & Webhook Scanner:** Added pre-push content detection for non-prefixed secrets assigned to `api_key`, `smtp_pass`, `app_password`, `client_secret`, `private_key`, `access_token`, and Discord/Slack webhook URLs (excluding `*.example.*` templates).

## v1.0.5 — 2026-12-25
### Added
- **4-Pane File Manifest Modal:** Separated `Inspect Files` and `Push` manifests into 4 independent scrollable panes (`New Files`, `Modified Files`, `Deleted Files`, and `Matched Files`) with live item counts.
- **Automatic Remote Orphan Pruning:** Detects files removed or moved out of `_git/<RepoName>-git` (`DELETED` state) and automatically prunes those stale paths from GitHub on push (`DELETE /repos/{owner}/{repo}/contents/{path}`).
- **Batch File Recovery (`RESTORENOW`):** Added individual and `Select All` checkboxes in the `Deleted Files` pane paired with a header `Restore (X)` button gated behind typing `RESTORENOW` + `Enter` to restore deleted files directly from GitHub.

## v1.0.4 — 2026-12-23
### Fixed
- **New-File Mirroring Inside Tracked Live Subdirectories:** Enhanced `sync_live_dir()` so brand-new non-blocked files created inside tracked top-level subfolders (such as `web/player_addons/*` or new `.php` endpoints) on the live runtime directory are automatically mirrored into `_git/<RepoName>-git` before every scan, preview, and push.

## v1.0.3 — 2026-12-23
### Changed
- **Expanded Header Layout Width (`1180px`):** Increased `.wrap` minimum width from `1100px` to `1180px` so multi-digit release badges (`v20.0.0`) and `Update Available: v20.0.0` pills fit on a single header line without wrapping.

### Added
- **Automatic Live Runtime Directory Sync (`live_dir`):** Silently mirrors modified tracked files from live container runtime folders (mounted at `/host_docker`) into `_git/<RepoName>-git` overlays before every scan, file preview, and push—auto-detecting matching `/host_docker/<project>` directories (or optional `"live_dir"` entries in `projects.json`).

## v1.0.2 — 2026-12-23

### Added
- **GitHub-Style Read-Only File Preview Modal:** Clicking any file inside the **File Manifest** modal opens a read-only GitHub-styled preview modal—rendering Markdown files (`.md`) with GitHub headings, tables, code blocks, relative images, and `[!CAUTION]`/`[!NOTE]`/`[!WARNING]` callouts, line-numbered code views for source/config files, and inline image previews.
- **Host Terminal Pop-Out & Dock-Back:** Added **Pop Out** (`Click` for a standalone window, `Shift+Click` for a full tabbed browser window) and **Dock Back** (plus automatic dock-back on window close) with instant keyboard focus and active terminal viewport output transfer in both directions, plus BroadcastChannel/localStorage dock-back recovery even if the main dashboard tab is refreshed or closed and reopened.

## v1.0.1 — 2026-12-21
### Added
- **Integrated Interactive Host Terminal (`git-pusher-term`):** Added a collapsible **Host Terminal** card directly beneath the Self-Sync bar powered by `tsl0922/ttyd` and proxied same-origin via `/term/`, providing a full interactive root PTY bash shell (`clear`, multi-line heredocs, ANSI colors, vertical resize, and **Hide**) without needing an external SSH client.
- **Repository `Files` & `Commits` Columns:** Renamed `Tracked Files` to `Files`, added a `Commits` column alongside it (plus commit counts in the Self-Sync bar), and applied comma thousands separators (`1,000+`) across all displayed counts.
### Changed
- **Slim Header Expiration Alert:** Streamlined the header authentication line to display `Authenticated as <user>` cleanly and surface `• Renew PAT soon` only when the GitHub PAT is within 7 days of expiration.

## v1.0.0 — 2026-12-18
### Added
- **Single-Container Web Dashboard & Launchpad:** Lightweight PHP 8.2 + Apache web UI (`port 8095`) for comparing local `_git` directories against GitHub repositories and pushing updated files safely.
- **Exact Git Blob SHA-1 Diffing:** Computes standard Git blob SHA-1 hashes (`blob <size>\0<content>`) against remote repository trees so only genuinely modified or new files are queued.
- **Pre-Push Security & Syntax Gates:** Hard-blocks `.env`, `.gh_pat`, private keys (`*.pem`, `*.key`), local `projects.json`, scans file contents for embedded secrets/tokens, validates PHP (`php -l`) and JSON syntax, and enforces strict uppercase `PUSHNOW` confirmation.
- **Live PAT Expiration & Strict `repo` Scope Enforcement:** Parses `GitHub-Authentication-Token-Expiration` and `X-OAuth-Scopes` headers, blocks scope-less Classic PATs, and dynamically shifts **Get / Renew PAT** from neutral (`>7` days) to amber (`<=7` days) to red (expired or missing `repo` scope).
- **Zero-Config `_git` Auto-Discovery & One-Click `Create Folder`:** Automatically discovers local repositories inside `_git`, detects Docker Compose web ports for instant **Launch** buttons, indexes `screenshots/*`, and provisions `<RepoName>-git/screenshots` folders for unlinked GitHub repositories.
- **One-Click `README.md` Caution Banner Toggle:** Prepends or removes a live-timestamped GitHub `[!CAUTION]` (`DO NOT USE — LIVE TESTING IN PROGRESS`) banner directly from the dashboard.
- **Built-In Self-Updater & Release Checker:** Checks GitHub Releases (`MoreBloodWine/Git-Pusher`) against the local version, previews new `CHANGELOG.md` notes, and updates `index.php` in-place after `php -l` syntax verification without touching `.gh_pat` or `projects.json`.
