> [!CAUTION]
> **DO NOT USE — LIVE TESTING IN PROGRESS (Updated: 2026-12-26 12:05 AM EST)** This repository is currently undergoing active live testing and deployment verification. Please wait until this notice is removed before cloning or installing.

# GitHub Project Pusher

Lightweight single-container PHP 8.2 web dashboard and project launchpad for comparing local project directories against GitHub repositories and pushing updated files safely with built-in secret, credential, and syntax checks.

## The Origin Story: Why This Exists
Every self-hoster eventually hits the same wall: you build working tools on a headless NAS or home server, and when it is finally time to publish or update your repositories on GitHub, you end up wrestling with ephemeral `alpine/git` container flags, mangled remote URLs, expiring Personal Access Tokens, and manual diff checks—all while hoping a stray `.env` or secret key doesn't slip into a commit.

Like building a dedicated utility belt after one too many messy nights in the field, **GitHub Project Pusher** was forged out of pure necessity to eliminate CLI Git friction once and for all. Instead of fighting terminal commands every time a single file changes, it gives you a single, self-hosted command center where every repository on your GitHub profile and every project folder on your server meet on one screen—inspected, validated, and ready to push with a single deliberate confirmation.

## Screenshots

### First-Time Cold-Start Screen
![First-Time Cold-Start Screen](screenshots/cold-start.png)

### Authenticated Dashboard & Project Launchpad
![Authenticated Dashboard](screenshots/dashboard.png)

### 4-Pane File Manifest & RESTORENOW Batch Recovery Modal
![4-Pane File Manifest & Batch Recovery Modal](screenshots/manifest.png)

### GitHub-Style Read-Only File Preview Modal
![GitHub-Style Read-Only File Preview Modal](screenshots/file-preview.png)

## Practical Use Cases
- **Headless NAS & Docker Workflows:** Manage and push multiple GitHub repositories directly from a browser without installing full Git toolchains on the host OS or crafting one-off `docker run` push commands.
- **New Project Launchpad:** Pre-create an empty repository on GitHub, spot it immediately in the dashboard as a dimmed **No Local Folder** entry, and click **Create Folder** to auto-provision `<RepoName>-git` with a ready-to-use `screenshots/` directory.
- **Multi-Repo Maintenance & Fork Overlays:** Track standalone projects inside `_git` automatically while optionally mapping live container files or custom `Launch` URLs via `projects.json`.
- **Zero-Leak Peace of Mind:** Every push passes through automatic secret/token scanning, syntax validation (`php -l` and JSON checks), and a strict case-sensitive `PUSHNOW` confirmation gate before a single byte leaves your server.

## How It Works (New Project Launchpad Workflow)
1. **Create Your Repository on GitHub First:** Create a new empty repository on GitHub (with or without an initial README).
2. **Provision Local Folders in One Click:** Refresh the dashboard—your new GitHub repository automatically appears as a dimmed **No Local Folder** row. Click **Create Folder** to automatically generate `_git/<RepoName>-git` along with a `screenshots/` subfolder ready for local files and images.
3. **Code, Screenshot, & Push:** Drop your code files and any `screenshots/*` images into `_git/<RepoName>-git`, inspect the diff manifest, type `PUSHNOW`, and push only changed/new files to GitHub.

## Features
- **Live PAT Expiration, Dynamic Button Status & Strict Scope Enforcement:** Automatically reads GitHub's `GitHub-Authentication-Token-Expiration` and `X-OAuth-Scopes` headers, displays days remaining, refuses to save any Classic PAT generated without the required `repo` scope ticked, and dynamically shifts the **Get / Renew PAT** button from neutral (>7 days) to amber (≤7 days left) to red (expired or missing `repo` scope).
- **Zero-Config `_git` Auto-Discovery & Case-Insensitive Folder Matching:**
  - Automatically pulls repositories from your authenticated GitHub profile (`GET /user/repos`) and surfaces unlinked repositories with a one-click **Create Folder** button (`<RepoName>-git/screenshots`).
  - Automatically matches any folder inside `_git` via `.git/config` or case-insensitive substring matching against your GitHub repository names (for example, `MyRepo`, `myrepo-git`, or `custom-MyRepo-git-dev`), even without `git init` or `git clone`.
  - Automatically detects web ports from `docker-compose.yml` or `docker-compose.override.yml` to generate instant **Launch** buttons without manual configuration.
  - Automatically indexes images placed inside each project's `screenshots/` directory alongside project files.
- **Optional UI Repository Linker (`ENABLE_REPO_LINKER`):** Disabled by default (`false`) to keep the interface clean; set `ENABLE_REPO_LINKER: "true"` in `docker-compose.yml` to enable the **+ Link GitHub Repo** button for standalone directories outside `_git` or custom Launch URLs.
- **Integrated Interactive Host Terminal (`git-pusher-term`):** Collapsible full-width PTY bash shell card (`tsl0922/ttyd`, proxied same-origin via `/term/`) directly beneath the Self-Sync bar for running shell commands, multi-line heredocs, and Docker operations without external SSH. Includes **Pop Out** (`Click` for a standalone window, `Shift+Click` for a full tabbed window) and **Dock Back** (with auto-dock on window close) that carries active viewport output, locks keyboard focus in both directions, and recovers dock-back across refreshed or reopened dashboard tabs via BroadcastChannel and localStorage.
- **Live File & Commit Counters:** Displays tracked file counts and total GitHub commit counts per repository (with comma thousands separators for `1,000+`) both in the main table and the Self-Sync bar.
- **Automatic Live Runtime Directory Sync (`live_dir` + `.gitignore` Engine):** Silently mirrors modified tracked files and brand-new files inside tracked subfolders from a live container runtime folder (`/volume1/docker:/host_docker`) into `_git/<RepoName>-git` before every scan, preview, and push—honoring each repo's `.gitignore` rules, protecting root `.gitignore`/`LICENSE` from shared parent folders, and surfacing explicit red error badges if a sync write ever fails.
- **Exact Git Blob SHA-1 Diffing:** Computes standard Git blob SHA-1 hashes (`blob <size>\0<content>`) against remote repository trees so only genuinely modified or new files are queued.
- **4-Pane File Manifest & Batch Recovery (`RESTORENOW`):** Separates `New Files`, `Modified Files`, `Deleted Files`, and `Matched Files` into 4 independent scrollable panes with a live button percentage & item progress counter during upload; includes checkboxes and a `RESTORENOW` + `Enter` confirmation bar in `Deleted Files` to restore deleted files straight from GitHub without touching a terminal.
- **Automatic Remote Orphan Pruning:** Automatically detects local file deletions/renames (`DELETED` state) and removes orphaned paths from GitHub during push so remote trees stay strictly 1:1.
- **GitHub-Style Read-Only File Preview Modal:** Click any file inside the **File Manifest** modal to inspect it in a full GitHub-styled dark reader before pushing:
  - **Rendered GitHub Flavored Markdown (`.md`):** Renders headings, pipe tables, fenced code blocks, relative `screenshots/*` images, and GitHub alert callouts (`[!CAUTION]`, `[!WARNING]`, `[!NOTE]`, `[!TIP]`, `[!IMPORTANT]`).
  - **Line-Numbered Source & Config Viewer:** Displays `.php`, `.js`, `.json`, `.yml`, `.lua`, `.css`, and config files with a non-copyable line-number gutter and line/byte metadata.
  - **Inline Image Preview:** Displays PNG/JPG/WebP/GIF assets directly inside the modal with exact byte-size metadata.
- **Pre-Push Checks & Balances:**
  - **Strict Case-Sensitive `PUSHNOW` Confirmation Guard:** Prevents accidental pushes by requiring exact uppercase `PUSHNOW` before executing any upload.
  - **Hard Credential & Key Blocker:** Blocks `.env`, `.gh_pat`, private keys (`*.pem`, `*.key`), local `projects.json`, automatically excludes embedded `.git/` subfolders in third-party libraries, and scans file contents for GitHub PATs (`ghp_`, `github_pat_`), API keys (`sk-`, `AKIA`), and private key headers before any API call is sent.
  - **Syntax Validation:** Runs `php -l` on `.php` files and `json_decode` validation on `.json` files prior to upload.
- **Alphabetical Sorting, A–Z Filter & Pagination:** Automatically sorts projects A–Z with a centered `All | # | A–Z` quick-filter bar and 10-per-page pagination (`First`, `Prev`, `Next`, `Last`).
- **One-Click `README.md` Caution Banner Toggle:** Instantly prepend or strip a live-timestamped GitHub `[!CAUTION]` (`DO NOT USE — LIVE TESTING IN PROGRESS`) notice at the top of any repository's `README.md` directly from the dashboard.
- **Owner-Scoped Self-Sync Bar:** Automatically displays a pinned Self-Sync bar when authenticated as the repository owner and hides itself for all other users.

- **Built-In Release Checker & One-Click Self-Updater:** Checks GitHub Releases (`MoreBloodWine/Git-Pusher`) against the local version, previews `CHANGELOG.md` notes, and applies updates in-place after `php -l` syntax verification without touching `.gh_pat` or `projects.json`.

## Repository Structure
- `docker-compose.yml` — Service definition (`php:8.2-apache`, `user: "0:0"`, port `8095:80`, `restart: unless-stopped`, `_git` & `/host_docker` mounts, `ENABLE_REPO_LINKER` toggle).
- `index.php` — Complete single-file PHP backend and web UI.
- `CHANGELOG.md` — Version history and release notes (`v1.0.0` – `v1.0.5`).
- `ttyd-proxy.conf` — Apache reverse-proxy and WebSocket config for `/term/`.
- `LICENSE` — MIT License.
- `projects.example.json` — Optional template manifest for custom fork overlays or custom Launch URLs.
- `.gitignore` — Excludes local runtime secrets (`.gh_pat`) and local overrides (`projects.json`) from tracking.
- `screenshots/` — Dashboard, manifest modal, cold-start UI, file preview modal, and ETH QR code assets.

## Quick Start
1. Clone this repository into your `_git` directory:
   ```bash
   gh repo clone MoreBloodWine/Git-Pusher /volume1/docker/_git/Git-Pusher-git
   cd /volume1/docker/_git/Git-Pusher-git
   ```
2. Make your central `_git` directory writable by the container (`chmod 777 /your/path/_git`) and mount it in `docker-compose.yml` (`/your/path/_git:/projects_git` and `/your/path:/host_docker`) so the dashboard can auto-discover existing project folders and provision new `<RepoName>-git/screenshots` folders via **Create Folder**.
   - Any folder inside `_git` containing a `.git/config` remote URL or matching a GitHub repository name (case-insensitive substring) is linked automatically.
    - Folders starting with a dot (`.`) or underscore (`_`) (such as `_template-blueprint`) are automatically ignored and hidden from the dashboard.
   - Any project outside `_git` will not be auto-discovered unless explicitly mapped in `projects.json` or linked via the optional UI linker (`ENABLE_REPO_LINKER: "true"`).
3. Create an empty placeholder file for your GitHub token (`touch .gh_pat && chmod 600 .gh_pat`), optionally copy `projects.example.json` to `projects.json` if you want custom Launch URLs or fork overlays, and start the container:
   ```bash
   docker compose up -d
   ```
4. Open `http://<your-server-ip>:8095`, click **Get / Renew PAT** to generate a GitHub Personal Access Token (`repo` scope for Classic tokens or `Contents: Read and write` for Fine-Grained tokens), paste it into **Paste GitHub PAT (hidden)**, and press **Enter** (or click **Save PAT**).

## Security Notes
- `.gh_pat` and `projects.json` are excluded via `.gitignore` and hard-blocked inside `index.php` so tokens and local directory paths are never pushed to GitHub.

## Support
If **GitHub Project Pusher** saves you time on your self-hosted stack, please consider a donation (ETH):

![ETH QR Code](screenshots/eth-qr.png)

- **ETH:** `0x6005b62eFA83a46913Bc7D4C1Cc6617c1eFf3360`
