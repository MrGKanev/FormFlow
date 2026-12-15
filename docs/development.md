# Development

```bash
composer install
composer validate --strict
vendor/bin/phpunit
composer analyse          # PHPStan level 6
composer mutation         # Infection mutation testing; needs PCOV or Xdebug, also a manual CI job
```

Docker smoke test (CI runs it too):

```bash
docker build --load -t formflow-test .
python3 tests/Smoke/docker_operations.py --image=formflow-test
```

## Schema versions

`SqliteSubmissionRepository` tracks one-off migrations with `PRAGMA user_version` (`SCHEMA_VERSION`).
A migration runs under `BEGIN IMMEDIATE`, re-checks the version inside the lock and raises it in the same
transaction, so parallel workers start safely. Databases from before versioning (version 0) rebuild the
search index once. Bump the constant and gate the new step on it; a higher stored version is left alone.

## Releases

`composer.json` `version` is the single source (`php bin/formflow --version`).

```bash
composer update --lock --no-install --no-scripts
git tag -a v0.2.0 -m "FormFlow 0.2.0" && git push origin v0.2.0
```
