#!/usr/bin/env bash
# Run from the module root. The test services never publish ports and are removed on exit.
# TYPESENSE_CI_WITHOUT_MSI=1 replaces the inventory packages, as merchants without MSI do, and skips the MSI group.
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
name="typesense-ci-$(openssl rand -hex 6)"
cleanup() {
    docker rm --force --volumes "$name-php" "$name-db" "$name-search" "$name-ts" >/dev/null 2>&1 || true
    docker network rm "$name" >/dev/null 2>&1 || true
}
trap cleanup EXIT
docker network create "$name" >/dev/null
docker run -d --name "$name-db" --network "$name" --network-alias db \
    -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 -e MARIADB_DATABASE=magento mariadb:11.8 >/dev/null
docker run -d --name "$name-search" --network "$name" --network-alias opensearch \
    -e discovery.type=single-node -e DISABLE_SECURITY_PLUGIN=true -e DISABLE_INSTALL_DEMO_CONFIG=true \
    -e 'OPENSEARCH_JAVA_OPTS=-Xms512m -Xmx512m' opensearchproject/opensearch:3 >/dev/null
TYPESENSE_API_KEY=$(openssl rand -hex 32)
export TYPESENSE_API_KEY
docker run -d --name "$name-ts" --network "$name" --network-alias typesense \
    -e TYPESENSE_API_KEY typesense/typesense:29.0 --data-dir=/tmp --enable-search-analytics=true \
    --analytics-dir=/tmp/analytics >/dev/null

cache=()
if [[ -n "${MAGE_OS_COMPOSER_CACHE:-}" ]]; then
    cache=(-v "$MAGE_OS_COMPOSER_CACHE:/tmp/composer/cache")
fi
docker run -d --name "$name-php" --network "$name" --entrypoint sleep \
    -v "$root:/module:ro" "${cache[@]}" -e COMPOSER_HOME=/tmp/composer \
    wardenenv/php-fpm:8.4-magento2 infinity >/dev/null

docker exec -e TYPESENSE_CI_WITHOUT_MSI "$name-php" bash -euc '
    cd /tmp
    composer2 create-project --no-interaction --no-install --no-progress --repository-url=https://repo.mage-os.org/ \
        mage-os/project-community-edition:4.1.0 store
    cd store
    # Mage-OS 4 requires Predis 2. Limit these exceptions to this disposable, Redis-free fixture.
    composer2 config --json policy.advisories.ignore-id "[\"PKSA-f9j7-4qg7-xnh7\",\"PKSA-b567-hr8h-6y87\",\"PKSA-9dc3-9gw5-3ypy\",\"PKSA-hqv4-17sz-1xjt\"]"
    composer2 config repositories.typesense path /module
    composer2 require --no-interaction --no-progress run-as-root/magento2-typesense:@dev
    if [[ "${TYPESENSE_CI_WITHOUT_MSI:-}" == 1 ]]; then
        composer2 show --name-only | php /module/Test/ci/replace-msi.php
        composer2 update --no-interaction --no-progress
    fi
    php -dmemory_limit=3G bin/magento setup:install --base-url=http://localhost/ --db-host=db \
        --db-name=magento --db-user=root --search-engine=opensearch --opensearch-host=opensearch
    php -dmemory_limit=3G bin/magento setup:di:compile
'
docker exec -w /tmp/store -e TYPESENSE_API_KEY "$name-php" php /module/Test/ci/fixture.php seed
docker exec -w /tmp/store -e TYPESENSE_CI_WITHOUT_MSI "$name-php" bash -euc '
    php bin/magento cache:flush
    php bin/magento indexer:reindex
    php bin/magento typesense:reindex
    php /module/Test/ci/fixture.php verify
    phpunit=(vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php --do-not-cache-result
        --fail-on-all-issues --fail-on-skipped --fail-on-empty-test-suite)
    if [[ "${TYPESENSE_CI_WITHOUT_MSI:-}" == 1 ]]; then
        phpunit+=(--exclude-group msi)
    fi
    "${phpunit[@]}" /module/Test/Unit
    TYPESENSE_TEST_MAGENTO_ROOT="$PWD" "${phpunit[@]}" /module/Test/Integration
    # Keep destructive checks last. Bound the wait if the MSI consumer receives no message.
    TYPESENSE_CI_FIXTURE=1 timeout 90 "${phpunit[@]}" /module/Test/ci/CatalogUpdatesTest.php
'
