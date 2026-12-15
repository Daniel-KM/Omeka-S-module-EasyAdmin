# Regeneration with AnyCloud and Moto

Run from the root of a **disposable** Omeka S 4.2.1 development installation
with development dependencies, Common 3.4.98, this module in
`modules/EasyAdmin`, PHP 8.2 with cURL and GD, ImageMagick 7 and Python 3.
Use the default thumbnail types and sizes. The test reads the resulting URLs
with PHP's HTTP stream wrapper (`allow_url_fopen`). PDF requires Ghostscript
and an ImageMagick policy permitting PDF. Omit unsupported formats.

**The Common test bootstrap drops and recreates the schema configured in
`application/test/config/database.ini`.** Use a dedicated test database.
Use a fresh install with a writable local files directory, no configured
cloud store or provider credentials, and no existing AnyCloud checkout.
The test activates AnyCloud in that test database. It configures the selected
adapter with endpoint `http://127.0.0.1:5011`, bucket `easyadmin-test`,
region `us-east-1` and dummy Moto credentials. It verifies the store and
endpoint before ingestion.

For example, with a pre-created disposable MariaDB database and a dedicated
user, set `application/test/config/database.ini` as follows, substituting
your local test values. Omeka also requires a valid `config/database.ini`.
Keep both connections separate from production.

```ini
user = "omeka_test"
password = "local-test-password"
dbname = "omeka_test"
host = "127.0.0.1"
```

Run the ordinary suite first with AnyCloud absent. Use real directories for
the modules because the bootstrap locates Omeka relative to its own file.

```bash
set -e
composer install
composer install --working-dir=modules/Common --no-dev
composer install --working-dir=modules/EasyAdmin --no-dev
php vendor/bin/phpunit -c modules/EasyAdmin/phpunit.xml
```

Install the fork and start a fresh emulator on an unused loopback port.
For official AnyCloud, substitute `HBLL-Collection-Development` for
`mjlassila`, check out `000c485441cb8213187ac7e532fcfece780f682c` and omit
`allas` from the loop.

```bash
set -e
git clone https://github.com/mjlassila/omeka-s-any-cloud.git modules/AnyCloud
git -C modules/AnyCloud checkout --detach 5ca22d47101a58ef8ecd5c6af287a8eba1c9bf6d
composer install --working-dir=modules/AnyCloud --no-dev
work=$(mktemp -d)
python3 -m venv "$work/venv"
"$work/venv/bin/pip" install 'moto[server]==5.2.7'
export NO_PROXY=127.0.0.1 no_proxy=127.0.0.1
"$work/venv/bin/moto_server" -H 127.0.0.1 -p 5011 >"$work/moto.log" 2>&1 &
server=$!
trap 'kill "$server"' EXIT
curl --retry 5 --retry-connrefused -fsS -X PUT http://127.0.0.1:5011/easyadmin-test
mkdir "$work/images" "$work/temp"
export EASYADMIN_MOTO_FIXTURES="$work/images"
magick -size 960x480 gradient:red-blue "$work/images/image.jpg"
for ext in png tif pdf; do
    magick "$work/images/image.jpg" "$work/images/image.$ext"
done
for adapter in aws wasabi allas; do
    EASYADMIN_MOTO_ADAPTER="$adapter" php -d sys_temp_dir="$work/temp" \
        vendor/bin/phpunit -c modules/EasyAdmin/phpunit.xml \
        modules/EasyAdmin/tests/integration/AnyCloudTest.php
done
```

Expect one passing test per adapter. The test ingests via Omeka's
`TempFile::mediaIngestFile()`, deletes only the medium thumbnail with the
database flag still true, then runs the real job in-process. It also checks
forced replacement of an existing wrong-size JPEG and simulates a pending
bulk upload by removing all derivatives and resetting the flag and ingester.
It checks public URLs, 800×400 and 400×200 JPEGs, 200×200 squares, storage
IDs, original checksums, local absence and temporary cleanup. Moto logs
should show HEAD 404 for the removed medium file followed by an original GET
and derivative PUTs. The forced job itself should issue no HEAD probes.

The test also stores a transparent PNG as a remote asset. It checks the green
center pixels on ingestion and on all three sizes after each job. Finally it
deletes the PNG and checks that a new job logs the failure, leaves existing
watermarked thumbnails intact and removes temporary files.

For the four fixtures, expect seven successful asset GETs per adapter (four
ingestions and one for each of the three jobs), followed by one failed GET
for the entire job with the missing asset. Inspect them with
`grep 'GET /easyadmin-test/asset/' "$work/moto.log"`. The temporary test
directory and local reports can be discarded after review.

This verifies the adapter path and upload behavior against Moto. In staging,
also run the admin action with the normal background worker and a small set
of newly imported test items. Confirm direct URL access, actual provider ACLs,
cache freshness, thumbnail dimensions and checksums before a collection-wide run.
