#!/usr/bin/env bash
# Usage: bin/release.sh 1.2.3 "What changed, in plain words"
# Builds, commits, tags and publishes a GitHub release with the zip attached.
# Every site running the plugin installs it automatically within about 12 hours.
set -euo pipefail
V="${1:?version like 1.2.3}"; NOTES="${2:?release notes}"
cd "$(dirname "$0")/.."
git fetch -q --tags origin 2>/dev/null || true
LAST=$(git tag --list 'v*' --sort=-v:refname | head -1 | sed 's/^v//')
if [ -n "$LAST" ]; then
  HIGHEST=$(printf '%s\n%s\n' "$LAST" "$V" | sort -V | tail -1)
  if [ "$V" = "$LAST" ] || [ "$HIGHEST" != "$V" ]; then
    echo "Version $V must be higher than the last release ($LAST)"; exit 1
  fi
fi
bin/build.sh "$V"
git add -A && git commit -qm "Release $V" -m "$NOTES" && git tag "v$V"
git push -q origin HEAD --tags
gh release create "v$V" dist/get-aligned-manager.zip --title "v$V" --notes "$NOTES"
echo "Released v$V"
