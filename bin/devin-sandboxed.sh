#!/bin/bash

# save as ~/bin/devin-sandboxed.sh
# chmod +x ~/bin/devin-sandboxed.sh
# In Menu, right-click Edit Menu, select Devin (in Programming), click Properties, in Command put
#   /home/YOURNAME/bin/devin-sandboxed.sh %F
#   NOTE: do not use ~ instead of /home/YOURNAME
# To capture errors (run from the host; ~/Documents is hidden inside the sandbox)
#   strace -f -e trace=connect,accept,socket -o ~/Documents/devin_failures.txt ~/bin/devin-sandboxed.sh
# For missing state (a "saved" setting that doesn't stick), sockets show nothing.
# Trace files instead; watch for mkdir under $HOME - those dirs are unbound:
#   strace -f -e trace=%file -o ~/sites/devin_files.txt ~/bin/devin-sandboxed.sh
# Expected benign noise in that file:
#   = -1 EINPROGRESS: normal non-blocking TCP connects.
#   ENOENT on /var/run/nscd/socket: nscd not installed; glibc falls back.
#   SIGSYS on sched_*: Chromium's own seccomp sandbox, handled internally.
#   SIGURG floods: Go runtime preemption in the backend process.
# Anything else (EACCES, EPERM, a missing unix socket) is a real problem.

# Configuration: Define paths using explicit variables
ALLOWED_SITE_DIR="$HOME/sites"
CONFIG_DIR="$HOME/.config/devin-desktop"
DEVIN_PROPER_CONFIG="$HOME/.config/Devin"
LOCAL_SHARE="$HOME/.local/share/devin-desktop"
DEVIN_HOME_CONFIG="$HOME/.devin"
#   sharedStorage/state.vscdb holds workspace-trust decisions; unbound it is
#   ephemeral and "Trust this workspace" silently fails to persist
DEVIN_SHARED="$HOME/.devin-shared"
PKI_DIR="$HOME/.local/share/pki"
MESA_CACHE="$HOME/.cache/mesa_shader_cache"
CACHE_DIR="$HOME/.cache/devin-desktop"
LANDO_CACHE="$HOME/.cache/lando"

# State the app insists on writing under ~/.local/share/devin, ~/.config/devin
# and ~/.cache/devin is relocated into the already-bound sites dir instead.
# Inside the sandbox these are mounted at the paths the app expects.
DEVIN_STATE="$ALLOWED_SITE_DIR/.devin-state"
DEVIN_CLI_SHARE="$DEVIN_STATE/local-share"
DEVIN_CLI_CONFIG="$DEVIN_STATE/config"
DEVIN_CLI_CACHE="$DEVIN_STATE/cache"

# Additional required tool/UI paths
VSCODE_DIR="$HOME/.vscode"
WINDSURF_DIR="$HOME/.windsurf"
CODEIUM_DIR="$HOME/.codeium"
AGENTS_DIR="$HOME/.agents"
LANDO_BIN="$HOME/.lando"
NPM_GLOBAL="$HOME/.npm-global"
FONT_CACHE="$HOME/.cache/fontconfig"
THEMES_DIR="$HOME/.themes"

# Ensure config/share dirs exist so they can be mounted writable
mkdir -p "$CONFIG_DIR" "$DEVIN_PROPER_CONFIG" "$DEVIN_CLI_CONFIG" "$LOCAL_SHARE" "$DEVIN_CLI_SHARE" "$DEVIN_HOME_CONFIG" "$DEVIN_SHARED" "$PKI_DIR" "$MESA_CACHE" "$CACHE_DIR" "$DEVIN_CLI_CACHE" "$VSCODE_DIR" "$WINDSURF_DIR" "$CODEIUM_DIR" "$AGENTS_DIR" "$ALLOWED_SITE_DIR"

# Build BWRAP flags array safely.
# Do not use --unshare-all: it would also unshare the network, IPC and PID
# namespaces, and Devin/Electron needs host networking plus shared IPC for
# X11 and D-Bus.
# Give your actual user ID and group ID to the sandboxed process (1000:1000 is the default for the first user)
BWRAP_ARGS=(
    --unshare-user
    --share-net
    --uid 1000
    --gid 1000
    # Drop every host env var, then re-add only what the app needs below
    --clearenv

    # Environment Setup for Display and User
    --setenv HOME "$HOME"
    --setenv USER "$USER"
    --setenv LOGNAME "$USER"
    --setenv PATH "/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:$HOME/bin:$NPM_GLOBAL/bin:$LANDO_BIN/bin"
    --setenv LANG "${LANG:-en_US.UTF-8}"
    --setenv TERM "${TERM:-xterm-256color}"
    --setenv SHELL "${SHELL:-/bin/bash}"
    --setenv DISPLAY "$DISPLAY"
    --setenv WAYLAND_DISPLAY "$WAYLAND_DISPLAY"
    --setenv XDG_SESSION_TYPE "${XDG_SESSION_TYPE:-x11}"
    --setenv XDG_RUNTIME_DIR "$XDG_RUNTIME_DIR"
    #   assumes a unix:path= address under XDG_RUNTIME_DIR; a distro using
    #   an abstract-socket address would need a different approach
    --setenv DBUS_SESSION_BUS_ADDRESS "$DBUS_SESSION_BUS_ADDRESS"
    #   X auth cookie at the default path; if XAUTHORITY is set to a
    #   different location, bind that path and --setenv XAUTHORITY instead
    --ro-bind-try "$HOME/.Xauthority" "$HOME/.Xauthority"
    #   carries the session D-Bus socket, PulseAudio/PipeWire and at-spi
    --bind-try "${XDG_RUNTIME_DIR}" "${XDG_RUNTIME_DIR}"

    # System core read-only binds
    --ro-bind /usr /usr
    --ro-bind /lib /lib
    --ro-bind /lib64 /lib64
    --ro-bind /etc /etc
    --ro-bind /sys /sys
    #   Chromium renderers crash without shared memory; not optional
    --bind /dev/shm /dev/shm
    #   GPU acceleration; without it Electron uses software GL
    --bind-try /dev/dri /dev/dri
    --symlink usr/bin /bin
    --proc /proc
    --dev /dev
    #   private /tmp; app IPC sockets are per-instance and the X11 socket
    #   dir is re-bound below
    --tmpfs /tmp
    #   Lando cache (optional; harmless if not used)
    #   ~/.lando/bin/lando -> ~/.cache/lando/v3.26.9/bin/lando [with the current version number]
    --ro-bind-try "$LANDO_CACHE" "$LANDO_CACHE"
    #   Docker daemon socket: lando and docker commands talk to the daemon
    #   through it; resolves via the /var/run -> ../run symlink above.
    --bind-try /var/run/docker.sock /var/run/docker.sock

    # System service sockets Devin probes at startup (missing -> ENOENT in strace)
    #   system D-Bus: Electron/GTK use it for power, network and hardware state
    --ro-bind-try /run/dbus /run/dbus
    #   nscd: glibc probes /var/run/nscd/socket for the name-service cache.
    #   If nscd isn't installed on the host this bind is a no-op and the
    #   resulting ENOENT in strace is expected, harmless fallback noise.
    --ro-bind-try /run/nscd /run/nscd
    #   restore the normal /var/run -> /run layout so /var/run/* paths resolve
    --dir /var
    # --symlink ../run /var/run

    # enable "OS keyring for storing the encryption related data in your current desktop environment"
    --ro-bind-try /var/lib/dbus /var/lib/dbus

    # Recreate a clean home directory structure inside the sandbox.
    # KEY INVARIANT: $HOME starts empty, so any path not explicitly bound
    # below is invisible or ephemeral - writes vanish when bwrap exits.
    --dir "$HOME"

    # Explicitly bind your allowed site directory and app configurations
    --bind "$ALLOWED_SITE_DIR" "$ALLOWED_SITE_DIR"
    --bind "$CONFIG_DIR" "$CONFIG_DIR"
    --bind "$DEVIN_PROPER_CONFIG" "$DEVIN_PROPER_CONFIG"
    --bind "$LOCAL_SHARE" "$LOCAL_SHARE"
    --bind "$DEVIN_HOME_CONFIG" "$DEVIN_HOME_CONFIG"
    --bind "$DEVIN_SHARED" "$DEVIN_SHARED"
    #   NSS cert database: cert exceptions must persist
    --bind "$PKI_DIR" "$PKI_DIR"
    --bind "$CACHE_DIR" "$CACHE_DIR"
    #   GPU shader cache; rebuilt each launch if ephemeral
    --bind "$MESA_CACHE" "$MESA_CACHE"

    # Relocated app state: real files live under ~/sites/.devin-state (bound
    # above) and are mounted at the paths the app hardcodes.
    #   local-share -> ~/.local/share/devin: sessions.db, session_locks,
    #     summaries, mcp/oauth, installation_id. Without this, session
    #     history dies when bwrap exits and nothing can be continued.
    #   config -> ~/.config/devin: CLI config.json.
    #   cache -> ~/.cache/devin: model configs, feature flags, MCP cache.
    --bind "$DEVIN_CLI_SHARE" "$HOME/.local/share/devin"
    --bind "$DEVIN_CLI_CONFIG" "$HOME/.config/devin"
    --bind "$DEVIN_CLI_CACHE" "$HOME/.cache/devin"
    --bind "$VSCODE_DIR" "$VSCODE_DIR"
    --bind "$WINDSURF_DIR" "$WINDSURF_DIR"
    --bind "$CODEIUM_DIR" "$CODEIUM_DIR"
    --bind "$AGENTS_DIR" "$AGENTS_DIR"

    # Bind Development Tools & System UI (Read-Only where appropriate)
    --bind "$LANDO_BIN" "$LANDO_BIN"
    --bind "$NPM_GLOBAL" "$NPM_GLOBAL"
    --ro-bind-try "$HOME/.config/git/config" "$HOME/.config/git/config"
    #   git identity usually lives in ~/.gitconfig, not ~/.config/git
    --ro-bind-try "$HOME/.gitconfig" "$HOME/.gitconfig"
    --ro-bind-try "$FONT_CACHE" "$FONT_CACHE"
    --ro-bind-try "$THEMES_DIR" "$THEMES_DIR"
    --ro-bind-try "$HOME/.Xauthority" "$HOME/.Xauthority"
    --bind /dev/shm /dev/shm
    --bind-try /dev/dri /dev/dri
    --bind /dev/shm /dev/shm
    --bind-try /dev/dri /dev/dri

    # Explicitly block/hide sensitive folders by turning them into empty tmpfs mounts
    --tmpfs "$HOME/.ssh"
    --tmpfs "$HOME/Documents"
    --tmpfs "$HOME/.gnupg"
    --tmpfs "$HOME/.aws"
    --tmpfs "$HOME/.claude"
    --tmpfs "$HOME/.bash_history"

    # GUI / X11 / Wayland socket access
    --ro-bind-try /tmp/.X11-unix /tmp/.X11-unix
)

exec bwrap "${BWRAP_ARGS[@]}" /usr/bin/devin-desktop "$@"
