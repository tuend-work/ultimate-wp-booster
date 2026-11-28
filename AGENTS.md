# Project Rules — Ultimate WP Booster

## Release & Git Workflow
After every code modification or bug fix in this repository (unless the user explicitly asks not to commit/push):
1. **Bump the plugin patch version** (e.g., `5.4.26` -> `5.4.27`) consistently in:
   - `ultimate-wp-booster.php` (`Version:` header and `UWB_VERSION` constant)
   - `readme.txt` (`Stable tag:` and a new `== Changelog ==` entry)
2. **Commit and push to `main`** on GitHub (`git add`, `git commit`, `git push`) immediately after completing and verifying the update.
