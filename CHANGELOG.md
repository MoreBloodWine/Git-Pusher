# Changelog

## v1.0.0 — 2026-12-18
### Added
- **Single-Container Web Dashboard & Launchpad:** Lightweight PHP 8.2 + Apache web UI (`port 8095`) for comparing local `_git` directories against GitHub repositories and pushing updated files safely.
- **Exact Git Blob SHA-1 Diffing:** Computes standard Git blob SHA-1 hashes (`blob <size>\0<content>`) against remote repository trees so only genuinely modified or new files are queued.
- **Pre-Push Security & Syntax Gates:** Hard-blocks `.env`, `.gh_pat`, private keys (`*.pem`, `*.key`), local `projects.json`, scans file contents for embedded secrets/tokens, validates PHP (`php -l`) and JSON syntax, and enforces strict uppercase `PUSHNOW` confirmation.
- **Live PAT Expiration & Strict `repo` Scope Enforcement:** Parses `GitHub-Authentication-Token-Expiration` and `X-OAuth-Scopes` headers, blocks scope-less Classic PATs, and dynamically shifts **Get / Renew PAT** from neutral (`>7` days) to amber (`<=7` days) to red (expired or missing `repo` scope).
- **Zero-Config `_git` Auto-Discovery & One-Click `Create Folder`:** Automatically discovers local repositories inside `_git`, detects Docker Compose web ports for instant **Launch** buttons, indexes `screenshots/*`, and provisions `<RepoName>-git/screenshots` folders for unlinked GitHub repositories.
- **One-Click `README.md` Caution Banner Toggle:** Prepends or removes a live-timestamped GitHub `[!CAUTION]` (`DO NOT USE — LIVE TESTING IN PROGRESS`) banner directly from the dashboard.
- **Built-In Self-Updater & Release Checker:** Checks GitHub Releases (`MoreBloodWine/Git-Pusher`) against the local version, previews new `CHANGELOG.md` notes, and updates `index.php` in-place after `php -l` syntax verification without touching `.gh_pat` or `projects.json`.
