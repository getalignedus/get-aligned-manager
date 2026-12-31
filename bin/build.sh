#!/usr/bin/env bash
# Usage: bin/build.sh 1.2.3
# Sets the version everywhere in the plugin and writes dist/get-aligned-manager.zip.
set -euo pipefail
V="${1:?version like 1.2.3}"
[[ "$V" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Version must look like 1.2.3"; exit 1; }
cd "$(dirname "$0")/.."
P=get-aligned-manager
sed -i -E "s/^( \* Version: +).*/\1$V/" $P/get-aligned-manager.php
sed -i -E "s/define\( 'GAM_VERSION', '[^']+' \)/define( 'GAM_VERSION', '$V' )/" $P/get-aligned-manager.php
sed -i -E "s/^Stable tag: .*/Stable tag: $V/" $P/readme.txt
sed -i -E "s/^# Get Aligned Manager \(WordPress plugin\) v[0-9.]+/# Get Aligned Manager (WordPress plugin) v$V/" $P/README.md
for f in $(find $P -name '*.php'); do php -l "$f" >/dev/null || { echo "Syntax error in $f"; exit 1; }; done
mkdir -p dist && rm -f dist/get-aligned-manager.zip
zip -rq dist/get-aligned-manager.zip $P -x '*.DS_Store'
grep -E "Version:|GAM_VERSION'" $P/get-aligned-manager.php
echo "Built dist/get-aligned-manager.zip ($V)"
