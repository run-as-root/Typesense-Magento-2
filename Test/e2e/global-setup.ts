import { execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';

// CI bootstrap for graycoreio/github-actions-magento2's check-extension "e2e-test" job.
//
// That job installs Magento with this module and serves it, but its service containers are a fixed
// set (MySQL, OpenSearch, RabbitMQ, Valkey, nginx, php-fpm): there is no Typesense, and no hook to
// configure the module before the tests run. So, on GitHub Actions only, this starts Typesense on the
// job's service network and configures and indexes the store through the php-fpm container.
// A local run (Warden) targets a store that is already set up, and skips all of this.

const TYPESENSE_IMAGE = 'typesense/typesense:28.0';
const TYPESENSE_API_KEY = randomBytes(24).toString('hex');
const TYPESENSE_PORT = 8108;

const docker = (...args: string[]): string =>
  execFileSync('docker', args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] }).trim();

const findPhpFpmContainer = (): string | undefined =>
  docker('ps', '--format', '{{.ID}} {{.Image}}')
    .split('\n')
    .map(line => line.split(' '))
    .find(([, image]) => /magento-php:fpm/.test(image ?? ''))?.[0];

async function waitFor(url: string, timeoutMs: number): Promise<void> {
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    try {
      if ((await fetch(url)).ok) return;
    } catch {
      // not up yet
    }
    await new Promise(resolve => setTimeout(resolve, 1_000));
  }
  throw new Error(`Timed out waiting for ${url}`);
}

export default async function globalSetup() {
  if (process.env.GITHUB_ACTIONS !== 'true' || process.env.TYPESENSE_E2E_BOOTSTRAP === '0') return;

  const php = findPhpFpmContainer();
  if (!php) {
    console.log('[typesense-e2e] no php-fpm service container found, skipping the Typesense bootstrap');
    return;
  }

  const network = docker('inspect', '--format', '{{range $name, $_ := .NetworkSettings.Networks}}{{$name}} {{end}}', php)
    .split(' ')[0];
  const root = docker(
    'exec', php, 'sh', '-c',
    'for d in /var/www/html/_ghamagento /var/www/html; do [ -f "$d/bin/magento" ] && echo "$d" && break; done',
  );
  if (!root) throw new Error('[typesense-e2e] could not find bin/magento in the php-fpm container');

  console.log(`[typesense-e2e] starting ${TYPESENSE_IMAGE} on network ${network}`);
  const container = docker(
    'run', '-d', '--rm', '--network', network, '--network-alias', 'typesense',
    '-p', `127.0.0.1:${TYPESENSE_PORT}:${TYPESENSE_PORT}`, '--tmpfs', '/data',
    TYPESENSE_IMAGE, '--data-dir=/data', `--api-key=${TYPESENSE_API_KEY}`, '--enable-cors',
  );
  const teardown = () => { docker('rm', '-f', container); };
  try {
    await configureStore(php, root);
    return teardown;
  } catch (error) {
    teardown();
    throw error;
  }
}

async function configureStore(php: string, root: string): Promise<void> {
  await waitFor(`http://127.0.0.1:${TYPESENSE_PORT}/health`, 60_000);

  const magento = (...args: string[]) => {
    console.log(`[typesense-e2e] bin/magento ${args.slice(0, 2).join(' ')}`);
    execFileSync('docker', ['exec', '-w', root, php, 'php', 'bin/magento', ...args], { stdio: 'inherit' });
  };

  const config: Record<string, string> = {
    // The job installs without URL rewrites: the admin cookie path then is /index.php/admin, and
    // the specs' /admin/... URLs never send it, so every admin page bounces back to the login.
    'web/seo/use_rewrites': '1',
    'run_as_root_typesense/general/enabled': '1',
    'run_as_root_typesense/general/protocol': 'http',
    'run_as_root_typesense/general/host': 'typesense',
    'run_as_root_typesense/general/port': String(TYPESENSE_PORT),
    'run_as_root_typesense/general/api_key': TYPESENSE_API_KEY,
    'run_as_root_typesense/general/search_only_api_key': TYPESENSE_API_KEY,
    'run_as_root_typesense/general/index_prefix': 'rar',
    'run_as_root_typesense/instant_search/enabled': '1',
    'run_as_root_typesense/instant_search/replace_category_page': '1',
    'run_as_root_typesense/autocomplete/enabled': '1',
    'run_as_root_typesense/merchandising/query_merchandiser_enabled': '1',
  };
  for (const [path, value] of Object.entries(config)) magento('config:set', path, value);
  magento('cache:flush');
  // The job may install a catalog without sample data. Exercise the real product indexer and lookup.
  docker('exec', '-w', root, php, 'php', '-r', String.raw`
    require 'app/bootstrap.php';
    $om = Magento\Framework\App\Bootstrap::create(BP, $_SERVER)->getObjectManager();
    $om->get(Magento\Framework\App\State::class)->setAreaCode('adminhtml');
    $products = $om->get(Magento\Catalog\Api\ProductRepositoryInterface::class);
    foreach (['Pinned', 'Hidden'] as $name) {
        $product = $om->create(Magento\Catalog\Model\Product::class);
        $product->setSku('TS-CI-' . strtoupper($name))->setName('Typesense ' . $name . ' Bag')
            ->setTypeId('simple')->setPrice(12)->setVisibility(4)->setStatus(1)
            ->setAttributeSetId($product->getDefaultAttributeSetId())->setWebsiteIds([1])
            ->setStockData(['qty' => 5, 'is_in_stock' => 1]);
        $products->save($product);
    }
  `);
  magento('typesense:reindex');
  magento('typesense:health');

  // bin/magento ran as root above: hand var/ and generated/ back to the web server user.
  docker('exec', '-w', root, php, 'chown', '-R', 'www-data:www-data', 'var', 'generated', 'pub/static', 'pub/media');

  // The admin specs read this job's fixtures through the published loopback port.
  process.env.TYPESENSE_SEARCH_URL = `http://127.0.0.1:${TYPESENSE_PORT}`;
  process.env.TYPESENSE_SEARCH_API_KEY = TYPESENSE_API_KEY;
}
