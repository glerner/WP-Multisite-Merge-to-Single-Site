# devin-sandboxed.sh — run Devin Desktop in a bubblewrap sandbox

Devin Desktop is an Electron app that runs as **you**, with your file
permissions. The editor, the agent, and every extension can read or
write anything your account can — SSH keys, browser profiles, other
projects, credentials. Devin ships an optional sandbox for the agent's
shell commands (a research preview), but nothing confines the app
itself on Linux.

`devin-sandboxed.sh` (in this repo) launches Devin Desktop inside
[bubblewrap](https://github.com/containers/bubblewrap), the same
sandboxing tool Flatpak uses. Inside the sandbox:

- The app sees only your chosen projects directory (`~/sites` by
  default) plus its own state directories.
- `$HOME` starts empty. Anything the app writes to a path that isn't
  explicitly bound vanishes when it exits.
- SSH keys, GnuPG, cloud credentials, `~/Documents`, browser data and
  shell history are invisible.
- The GUI, audio, D-Bus, networking and Docker still work normally.

It is not a hard security boundary — it shares your kernel, network
and display, and the optional Docker socket bind is root-equivalent
(see *Caveats*). It is a practical blast-radius limiter: accidents,
bugs and prompt-injection-driven file access stop at the bind list.

## Requirements

- Linux with `bwrap` installed (`sudo apt install bubblewrap` on
  Debian/Ubuntu — it is the same binary Flatpak needs).
- `strace` — only for debugging, not required to run.
- Devin Desktop installed at `/usr/bin/devin-desktop`.

## Install

```bash
mkdir -p ~/bin
cp devin-sandboxed.sh ~/bin/devin-sandboxed.sh
chmod +x ~/bin/devin-sandboxed.sh
```

Edit the top of the file for your system:

- `ALLOWED_SITE_DIR` — the directory that holds your projects. Only
  this is writable inside the sandbox. Everything outside it is
  invisible.
- `--uid 1000 --gid 1000` — change to your real ids if they differ
  (see yours with `id -u` and `id -g`).

To launch it from a desktop menu: open the menu editor (right-click
the menu, "Edit Menus"), find Devin, and set its command to

```
/home/YOURNAME/bin/devin-sandboxed.sh %F
```

Note that you must use the full `/home/...` path — `~` does not expand there. The `%F`
passes "open these files" through to Devin.

## How the script works

The file is one `bwrap` invocation built as a `BWRAP_ARGS` array.
Reading top to bottom:

**Path variables and `mkdir -p`.** Defines every path the sandbox
will bind, then creates them. `mkdir -p` matters because a bind mount
onto a nonexistent directory fails. It also pre-creates the relocated
state dirs (see below).

**Namespaces.** `--unshare-user` gives a private user namespace so
uid mapping and mounts are possible unprivileged. `--uid/--gid`
pin your real ids. `--share-net` deliberately keeps the host network —
Devin needs it for API calls, and X11/D-Bus need shared IPC, so
`--unshare-all` is *not* used. `--clearenv` drops your whole
environment so nothing leaks in implicitly.

**Environment.** Re-adds the minimum the app needs: `HOME`, `USER`,
`PATH` (including `~/bin`, npm-global and lando), locale/term,
`DISPLAY`/`WAYLAND_DISPLAY`, `XDG_RUNTIME_DIR`, and the session D-Bus
address plus the X authority cookie. If your distro gives D-Bus an
abstract-socket address instead of a path under `XDG_RUNTIME_DIR`,
that line needs adjusting.

**System binds.** `/usr`, `/lib`, `/lib64`, `/etc`, `/sys` read-only;
`/dev/shm` writable (Chromium renderers crash without it — not
optional); `/dev/dri` if present for GPU acceleration; a private
`/tmp` (app IPC sockets are per-instance; the X11 socket dir is
re-bound at the bottom); `/proc` and `/dev`.

**Optional tool sockets.** `/var/run/docker.sock` for lando/docker,
`~/.cache/lando` read-only, `/run/dbus` for the system bus,
`/run/nscd` (a no-op if nscd isn't installed — the resulting ENOENT
in strace is harmless), `/var/lib/dbus` for the D-Bus machine-id,
which the "OS keyring" integration wants.

**The key invariant — `--dir "$HOME"`.** Creates an *empty* home
inside the sandbox. From here on, only the paths listed below exist;
everything else in your home is invisible, and writes to unbound
paths land in ephemeral storage that dies with the sandbox. This is
what makes the sandbox work and also what makes debugging subtle —
see *Debugging*.

**Bound app state.** `~/sites` (your work) and the directories Devin
actually uses: `~/.config/devin-desktop`, `~/.config/Devin` (the
Electron user-data dir — settings, `state.vscdb`, sessions, logs),
`~/.local/share/devin-desktop`, `~/.devin` (`argv.json`, extensions),
`~/.devin-shared` (shared workbench state — **workspace trust lives
here**), `~/.local/share/pki` (NSS cert database, so TLS exceptions
persist), `~/.cache/devin-desktop`, and the mesa shader cache.

**Relocated CLI state.** The Devin CLI insists on writing to
`~/.local/share/devin`, `~/.config/devin` and `~/.cache/devin`. To
keep *all* of Devin's writable state inside the one allowed
directory, the script bind-mounts `~/sites/.devin-state/{local-share,
config,cache}` over those paths. Sessions, summaries, OAuth state,
`trusted_workspaces.json` and the CLI `config.json` survive there —
without this, session history would evaporate on every exit.

**Tool and UI binds.** `~/.vscode`, `~/.windsurf`, `~/.codeium`,
`~/.agents` (agent memories/rules the tools share), `~/.lando`,
`~/.npm-global`, git config read-only (both `~/.config/git/config`
and `~/.gitconfig`), fontconfig cache and `~/.themes` read-only.

**Sealed paths.** `~/.ssh`, `~/Documents`, `~/.gnupg`, `~/.aws`,
`~/.claude`, `~/.bash_history` are masked with empty tmpfs mounts.
The empty-`$HOME` invariant already hides them; masking also stops
the app creating and populating its own versions.

**Launch.** `exec bwrap ... /usr/bin/devin-desktop "$@"` — `%F` file
arguments pass through.

## Where Devin keeps its state

Useful when deciding what must be bound. Confirmed empirically via
`strace -f -e trace=%file`:

| Path | Contents |
|---|---|
| `~/.config/Devin` | Electron user-data: settings, `User/globalStorage/state.vscdb` (`windsurf.customTrusted`), `workspaceStorage`, session logs |
| `~/.devin-shared` | `sharedStorage/state.vscdb` — cross-window workbench state incl. workspace-trust decisions |
| `~/.local/share/devin` | CLI data: `sessions.db`, `trusted_workspaces.json`, `installation_id`, summaries, MCP OAuth |
| `~/.config/devin` | CLI `config.json` (permissions allowlist etc.) |
| `~/.cache/devin` | model configs, feature flags, telemetry state |
| `~/.devin` | `argv.json` (incl. `password-store`), installed extensions |

A workspace trust click commits a SQLite transaction in
`~/.devin-shared/sharedStorage/state.vscdb`. Before that bind was
added, the write succeeded into ephemeral storage and the trust
prompt reappeared every launch — a save that reported no error but
never persisted.

## Debugging

Two strace recipes, run from the **host** (the sandboxed app can't
see your whole home, so write the log inside `~/sites`):

```bash
# Socket problems: connection refused, missing unix sockets
strace -f -e trace=connect,accept,socket -o ~/sites/devin_failures.txt ~/bin/devin-sandboxed.sh

# File problems: settings that don't stick, "file not found" weirdness
strace -f -e trace=%file -o ~/sites/devin_files.txt ~/bin/devin-sandboxed.sh
```

For the socket trace, expected benign noise: `EINPROGRESS`
(non-blocking connects), `ENOENT` on `/var/run/nscd/socket` (nscd not
installed), `SIGSYS` on `sched_*` (Chromium's own seccomp), `SIGURG`
floods (Go runtime preemption). Anything else — `EACCES`, `EPERM`, a
missing unix socket — is a real problem.

For the file trace, the signature of a missing bind is **not an
error** — it is `mkdir("/home/USER/....")` succeeding, or a
successful `open(O_CREAT)` on a `$HOME` path not in the bind list.
Writes to unbound home paths succeed silently and vanish on exit;
that is exactly how the "workspace not trusted every time Devin loaded"
behaved. Grep the trace for `mkdir("/home/` and for the filename you
expected to be saved (`trusted_workspaces.json`, `state.vscdb`, ...).

Other tools:

- `lsof -p <pid> | grep "$HOME"` on the host — sandboxed processes
  are visible in host `/proc`; shows real open files live.
- Change the last line to `exec bwrap "${BWRAP_ARGS[@]}" bash` for a
  shell *inside* the sandbox. `grep george /proc/mounts` then shows
  exactly what is bound; `touch`/`ls` any suspect path.
- `devin doctor` diagnoses the CLI's own config from inside.

## Caveats

- **Docker socket = root on the host.** `--bind-try
  /var/run/docker.sock` lets the app (and any agent command) run
  containers that mount `/`. Keep it only if you use lando/docker
  inside the sandbox; otherwise delete that line.
- The commented `--symlink ../run /var/run` stays off because the
  docker.sock bind already creates `/var/run` as a real dir; anything
  addressed via `/var/run/...` other than docker.sock won't resolve
  to `/run/...`.
- `uid/gid 1000` assumes the first desktop user; adjust otherwise.
- Session D-Bus is assumed to live under `$XDG_RUNTIME_DIR` — most
  systemd distros. A distro using an abstract socket address needs a
  different approach for that line.
- `~/Documents` is sealed inside the sandbox; save strace logs and
  work files under `~/sites` instead.
- The `/var/lib/dbus` machine-id bind is read-only but still exposes
  your host machine id; remove it if you don't need keyring
  integration.
- If Devin Desktop updates install to a different path, update the
  last line.

## License / origin

Written by a Devin user, for Devin users — not affiliated with
Cognition. The debugging workflow above is how the missing binds
(`.devin-shared`, `pki`, shader cache, `~/.gitconfig`) were found;
expect to add one or two more for your own setup the same way.
