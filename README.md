# Get Aligned Manager

WordPress plugin that gives Get Aligned's automated tools a key-based API for client sites, and updates itself from this repository's GitHub releases. Blog keys (the default) can only publish posts and images. Full access keys, which an administrator has to create and switch on per site, can manage the whole site. Administrator access keys need one more switch, and can also manage users, delete things for good and change every setting.

- `get-aligned-manager/`: the plugin. Its README has setup steps and the API reference.
- `bin/build.sh 1.2.3`: sets the version everywhere and builds `dist/get-aligned-manager.zip`.
- `bin/release.sh 1.2.3 "notes"`: builds, commits, tags, pushes and publishes a GitHub release. Client sites install it automatically within about 12 hours.
- `tests/`: checks to run against test WordPress sites. `tests/README.md` explains how.

## Making a change

1. Edit the plugin.
2. Run the tests against test sites. If you add a route for full keys, add it to `GAM_Actions::all()` (or `GAM_Admin_Actions::all()` for administrator access), which handles access, dry runs and logging, and add tests.
3. `bin/release.sh <next version> "What changed"`.
