#!/bin/sh
# Installs the `onedrop` command (WT-001): curl -fsSL https://onedrop.io/cli | sh
# ONEDROP_INSTALL_DIR picks the folder (default /usr/local/bin when writable, else ~/.local/bin).
set -eu

BASE="${ONEDROP_DOWNLOADS:-https://github.com/onedrop-io/onedrop/releases/download/desktop-latest}"

case "$(uname -s)" in
  Darwin) os=apple-darwin ;;
  Linux) os=unknown-linux-gnu ;;
  *) echo "onedrop: $(uname -s) isn't supported by this script; on Windows use install.ps1." >&2; exit 1 ;;
esac

case "$(uname -m)" in
  arm64|aarch64) arch=aarch64 ;;
  x86_64|amd64) arch=x86_64 ;;
  *) echo "onedrop: no build for $(uname -m)." >&2; exit 1 ;;
esac

target="$arch-$os"
if [ -n "${ONEDROP_INSTALL_DIR:-}" ]; then
  dir="$ONEDROP_INSTALL_DIR"
elif [ -w /usr/local/bin ]; then
  dir=/usr/local/bin
else
  dir="$HOME/.local/bin"
fi

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

echo "Downloading onedrop for $target…"
curl -fsSL "$BASE/onedrop-$target.tar.gz" -o "$tmp/onedrop.tar.gz"
tar -xzf "$tmp/onedrop.tar.gz" -C "$tmp"
mkdir -p "$dir"
mv "$tmp/onedrop" "$dir/onedrop"
chmod +x "$dir/onedrop"

echo "Installed $("$dir/onedrop" --version 2>/dev/null || echo onedrop) in $dir."
case ":$PATH:" in
  *":$dir:"*) ;;
  *) echo "Add $dir to your PATH to run it." ;;
esac
echo "Next: cd into a repository and run  onedrop link"
