#!/bin/sh
# Fills in the Homebrew formula (onedrop.rb) for a release (WT-001): formula.sh <version> <folder with the release's
# onedrop-<target>.tar.gz files> prints Formula/onedrop.rb for the onedrop-io/homebrew-tap repository, which the
# desktop workflow pushes on each release.
set -eu

version="$1"
folder="$2"
here="$(cd "$(dirname "$0")" && pwd)"

checksum() {
  file="$folder/onedrop-$1.tar.gz"
  if [ ! -f "$file" ]; then
    echo "formula.sh: $file is missing" >&2
    exit 1
  fi
  if command -v sha256sum > /dev/null; then
    sha256sum "$file" | cut -d' ' -f1
  else
    shasum -a 256 "$file" | cut -d' ' -f1
  fi
}

aarch64_darwin="$(checksum aarch64-apple-darwin)"
x86_64_darwin="$(checksum x86_64-apple-darwin)"
x86_64_linux="$(checksum x86_64-unknown-linux-gnu)"

# Only the formula itself: the template's comment lines are for this repository.
sed -e '/^#/d' \
  -e "s/VERSION/$version/" \
  -e "s/SHA256_AARCH64_APPLE_DARWIN/$aarch64_darwin/" \
  -e "s/SHA256_X86_64_APPLE_DARWIN/$x86_64_darwin/" \
  -e "s/SHA256_X86_64_UNKNOWN_LINUX_GNU/$x86_64_linux/" \
  "$here/onedrop.rb"
