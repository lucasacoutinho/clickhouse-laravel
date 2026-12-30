# Releasing the Laravel package

Use the [clickhouse-php release workflow](https://github.com/lucasacoutinho/clickhouse-php/blob/main/RELEASING.md)
from the source repository. Select `laravel` after both extension releases
and the matching PDO image are available. The first coordinated version
after Laravel v1.4.3 is v1.6.4.

The distribution repository's `Release` workflow checks the tag against
`main` and the dated changelog, tests both tagged extensions and publishes
the Composer ZIP and checksum. Its manual trigger can rebuild an existing
release at the current distribution head. It cannot create a tag.

Verify the version on [Packagist](https://packagist.org/packages/lucasacoutinho/clickhouse-laravel)
before announcing it.
