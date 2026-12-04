# DataSquirrel – UTM Tracking for Gravity Forms

WordPress plugin source (`data-squirrel-utm/`). Sites update from this repo's GitHub releases:
the plugin's `includes/github-updater.php` reads the latest release and installs the asset
`data-squirrel-utm-v<version>.zip` from Plugins → Updates.

## Release a new version
1. Bump `Version:` and `const VERSION` in `data-squirrel-utm/data-squirrel-utm.php`; add a changelog line in `README.txt`.
2. Commit.
3. `scripts/release.sh "What changed"`
