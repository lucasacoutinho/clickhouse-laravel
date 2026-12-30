# Releasing

Starting with v1.6.4, use the same stable `vX.Y.Z` tag for all three packages.
Release `ext-clickhouse` first, then `ext-clickhouse-pdo`, then
`clickhouse-laravel`. Laravel moves directly from v1.4.3 to v1.6.4.

The `Release` workflow publishes an existing Laravel tag. It passes the
version from that tag to the integration tests, which build both extension
tags and check the loaded module versions. Composer reads the Laravel version
from the tag.

## Prepare

1. Update the version in both extension headers, the PDO dependency pin,
   `.github/workflows/tests.yml` and the benchmark image references. Run
   driver and Laravel tests together before tagging any package. While
   a tag is missing, branch CI checks the dependency's `main` commit and
   requires its module version to match. Release CI always requires tags.
   Once all checks pass, publish the two extension tags in order. Verify
   both tags and the matching PDO image before publishing Laravel.
2. Move the intended entries from `Unreleased` into a dated
   `## [X.Y.Z] - YYYY-MM-DD` section in `CHANGELOG.md`.
3. Update the comparison links at the bottom of the changelog.
4. Merge the release commit into `main` and wait for the normal `Tests`
   workflow to pass.

## Publish

Push an annotated tag for that release commit. The tag must be a stable semver
with a `v` prefix, and the commit must be on `main`:

```bash
git switch main
git pull
git tag --annotate v1.6.4 --message "Release v1.6.4"
git push origin v1.6.4
```

The tag push runs `Release`. It derives the version by stripping the leading
`v`, checks that the tag is `vX.Y.Z`, that the tagged commit is on the default
branch, and that `CHANGELOG.md` contains `## [X.Y.Z] - `. It then reruns the
complete PHP, Laravel, and ClickHouse test matrix, builds a Composer archive
and SHA-256 checksum, and publishes the GitHub release for the existing tag.

`workflow_dispatch` is only a fallback to publish again when the tag already
exists and points at the current default-branch commit. It does not create a
tag. If the tag is missing, push `vX.Y.Z` (or run `gh release create`) first:

```bash
gh workflow run release.yml \
    --repo lucasacoutinho/clickhouse-laravel \
    --ref main \
    --field version=1.6.4
```

Packagist is connected to the GitHub repository and imports semantic tags after
they are pushed. Verify the new version at
<https://packagist.org/packages/lucasacoutinho/clickhouse-laravel> before
announcing it.
