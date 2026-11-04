#!/usr/bin/env bash
# Snapshot config/ to ~/backups/merge-multisite/config-<timestamp>/
# Run occasionally; keeps each backup so older configs aren't lost.
#
# Unlike other bin/ files, don't run with PHP -- this is a Bash
# script. (PHP would just print this file's text, including this note.)
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
SRC="$ROOT/config"
BASELINE="$ROOT/var/state/destination-baseline.sql"
DEST="$HOME/backups/merge-multisite"
STAMP="$(date +%Y%m%d-%H%M%S)"

mkdir -p "$DEST"
cp -a "$SRC" "$DEST/config-$STAMP"
echo "Backed up $SRC -> $DEST/config-$STAMP"

# The reset baseline is a one-time artifact: losing it means a full
# WP reinstall before a fresh migrate. -p keeps it read-only here too.
if [ -f "$BASELINE" ]; then
    cp -p "$BASELINE" "$DEST/destination-baseline-$STAMP.sql"
    echo "Backed up $BASELINE -> $DEST/destination-baseline-$STAMP.sql"
fi
