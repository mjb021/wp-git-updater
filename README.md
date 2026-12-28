# Git Updater Core

A WordPress plugin that checks GitHub repositories for updates to installed
plugins. It integrates with WordPress's plugin updater; it does not update
WordPress itself.

Requires WordPress 6.2 or newer and PHP 8.1 or newer.

## Installation and configuration

Install and activate the release ZIP, then open **Settings > GitHub Updater**.
Select the repository owners whose plugins may receive updates and save. This
existing owner-level setting applies to every detected repository under that
owner; it is not a per-repository approval mechanism.

For private repositories, configure one GitHub personal access token per owner
under **GitHub Tokens (PATs)**. Give each token read-only contents access to
that owner's required repositories. An owner without a token is accessed
anonymously; tokens are never borrowed from another owner. Leave a token field
blank to keep its existing value, or select **Remove token** to delete it.
Tokens for previously detected owners remain available for removal even if
their plugins are no longer installed.

After upgrading from a version with a shared token, that token is inactive.
Use the settings-page notice to assign it to one detected owner without
re-entering it, or delete it. Assigning it does not overwrite an existing
owner token. Configure separate tokens for any other private owners.

Tokens are stored in the WordPress options database, so protect database access
and backups. They are sent to `api.github.com` for that owner's API requests
and package downloads, not to download redirect destinations. Rotate any
token that may have been exposed by an earlier version.

**Refresh Updates** clears the GitHub metadata cache and WordPress's update
transient. WordPress checks again on its next update request. Errors from the
most recent GitHub check are displayed in the settings table.

## Plugin headers

Add a header to each plugin's main file:

```php
/**
 * Plugin Name: My Plugin
 * Version: 1.0.0
 * GitHub Plugin URI: https://github.com/owner/repository
 * GitHub Updater Source: release
 */
```

- `GitHub Plugin URI` must be an HTTPS GitHub repository URL.
- `GitHub Updater Source` is `tags` (the default) or `release`.
  - `tags` selects the highest version-like tag and downloads its source
    archive. Version-like prerelease tags are considered too. Repositories
    with 5,000 or more tags are rejected rather than partially checked.
  - `release` uses GitHub's latest non-prerelease release and its ZIP asset.
    It prefers a ZIP named after the installed plugin directory, then the
    repository; otherwise there must be exactly one ZIP. It does not silently
    fall back to source code when an asset is missing or ambiguous.
- `GitHub Plugin Subdirectory` optionally selects a relative directory inside
  the downloaded archive. It must exist in the actual archive selected above,
  contain the installed plugin's main filename, and not contain `.` or `..`
  path segments. If WordPress unwraps a single top-level directory, the path
  may include that directory's name. Plugins must be installed in their own
  directory. The downloaded main file must declare the same version as the tag
  and compatible WordPress and PHP requirements.

Versions must begin with a number, optionally prefixed by `v`; comparisons use
PHP's `version_compare`. GitHub metadata is cached for 12 hours, or one hour
after an API error. Release compatibility requirements are not inferred from
the currently installed version.

## Development and releases

Run the focused regression checks with:

```sh
php tests/run.php
```

Set the version in the plugin header, commit the change, and push a matching
tag such as `v1.2.3`. The release workflow validates the tag against the header,
runs the checks, and builds the production ZIP. Versions
containing letters are published as prereleases. Pushing to `main` alone does
not publish or replace a release.

## License

GPL-3.0-or-later.
