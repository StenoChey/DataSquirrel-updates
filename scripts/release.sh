#!/bin/bash
# Release DataSquirrel UTM: sites update from Plugins > Updates (the plugin's own updater reads this repo's latest release).
#   1. Bump "Version:" and const VERSION in data-squirrel-utm/data-squirrel-utm.php (and the README changelog), commit.
#   2. scripts/release.sh "What changed"
# Pushes main and publishes release v<version> with data-squirrel-utm-v<version>.zip, the exact asset name the updater expects.
set -euo pipefail
cd "$(dirname "$0")/.."
REPO=StenoChey/DataSquirrel-updates
DIR=data-squirrel-utm
NOTES=${1:-"DataSquirrel update"}
VER=$(sed -n "s/.*const VERSION = '\([0-9.]*\)'.*/\1/p" $DIR/data-squirrel-utm.php)
HDR=$(sed -n 's/^ \* Version: //p' $DIR/data-squirrel-utm.php)
[ "$VER" = "$HDR" ] || { echo "Version mismatch: header $HDR, const $VER"; exit 1; }
[[ "$VER" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Version must be X.Y.Z (got $VER)"; exit 1; }
[ -z "$(git status --porcelain)" ] || { echo "Commit your changes first"; exit 1; }
if gh release view "v$VER" -R $REPO >/dev/null 2>&1; then echo "v$VER already released; bump the version"; exit 1; fi
if command -v php >/dev/null; then find $DIR -name '*.php' -exec php -l {} \; >/dev/null; fi
if command -v node >/dev/null; then for f in $DIR/assets/*.js; do node --check "$f"; done; fi
git push -q origin HEAD:main
ZIP=release/$DIR-v$VER.zip
mkdir -p release; rm -f "$ZIP"
zip -qr "$ZIP" $DIR -x '*.DS_Store'
gh release create "v$VER" "$ZIP" -R $REPO --title "DataSquirrel $VER" --notes "$NOTES"
echo "Released v$VER. Sites show it under Plugins / Dashboard > Updates within 12 hours (or after Check again)."
