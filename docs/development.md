# Development

```bash
composer install
composer validate --strict
vendor/bin/phpunit
composer analyse          # PHPStan level 6
```

Docker smoke test (CI runs it too):

```bash
docker build --load -t formflow-test .
python3 tests/Smoke/docker_operations.py --image=formflow-test
```

Native HTTP access checks (no Docker; requires the corresponding installed server):

```bash
python3 tests/Smoke/http_security.py --server=apache
python3 tests/Smoke/http_security.py --server=nginx
```

These start an isolated server on loopback and check private paths against the deployment configs.
CI runs both servers in the `native-http-security` job.

## Releases

`composer.json` `version` is the single source (`php bin/formflow --version`).

```bash
composer update --lock --no-install --no-scripts
git tag -a v0.2.0 -m "FormFlow 0.2.0" && git push origin v0.2.0
```
