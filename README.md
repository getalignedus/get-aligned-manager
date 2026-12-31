# Get Aligned Manager

WordPress plugin that gives Get Aligned's automated tools a limited, key-based API for publishing blog posts on client sites, and updates itself from this repository's GitHub releases.

- `get-aligned-manager/`: the plugin. Its README has setup steps and the API reference.
- `bin/build.sh 1.2.3`: sets the version everywhere and builds `dist/get-aligned-manager.zip`.
- `bin/release.sh 1.2.3 "notes"`: builds, commits, tags, pushes and publishes a GitHub release. Client sites install it automatically within about 12 hours.
- `tests/test_api.py`: 52 API checks to run against a test WordPress site (see the comments at the top of `tests/README.md`).

## Making a change

1. Edit the plugin.
2. Run the tests against a test site.
3. `bin/release.sh <next version> "What changed"`.
