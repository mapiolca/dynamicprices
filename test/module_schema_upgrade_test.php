<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit;
}

$core = realpath((string) getenv('SUPPLIER_JOURNAL_TEST_CORE'));
$baseline = isset($argv[1]) ? realpath($argv[1]) : false;
$current = realpath(__DIR__.'/../sql');
$dsn = (string) getenv('SUPPLIER_JOURNAL_TEST_DSN');
if (!$core || !$baseline || !$current || !is_dir($baseline) || !is_dir($current) || $baseline === $current
	|| !preg_match('/\Amysql:host=127\.0\.0\.1;port=([0-9]+);dbname=dynamicprices_test\z/', $dsn, $connection)) {
	throw new RuntimeException('The schema upgrade test requires the Dolibarr core, the 3.0.4 SQL directory and the local CI database.');
}

define('DOL_DOCUMENT_ROOT', $core);
define('MAIN_DB_PREFIX', 'dp_up_'.bin2hex(random_bytes(5)).'_');
require_once DOL_DOCUMENT_ROOT.'/core/lib/functions.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/db/mysqli.class.php';
require_once __DIR__.'/../core/modules/modDynamicsPrices.class.php';

class DynamicPricesSchemaUpgradeProbe extends modDynamicsPrices
{
	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	public function loadSqlDirectory(string $directory): int
	{
		global $conf;

		$conf->file->dol_document_root = array(dirname($directory));
		return $this->_load_tables('/'.basename($directory).'/');
	}
}

function checkSchemaUpgrade(bool $condition, string $failure): void
{
	if (!$condition) {
		throw new RuntimeException($failure);
	}
}

$conf = (object) array(
	'entity' => 1,
	'global' => (object) array(),
	'file' => (object) array(),
	'db' => (object) array('dolibarr_main_db_collation' => 'utf8mb4_unicode_ci'),
);
mysqli_report(MYSQLI_REPORT_OFF);
$db = new DoliDBMysqli('mysqli', '127.0.0.1', getenv('SUPPLIER_JOURNAL_TEST_USER'), getenv('SUPPLIER_JOURNAL_TEST_PASSWORD'), 'dynamicprices_test', (int) $connection[1]);
checkSchemaUpgrade($db->connected && $db->database_selected, 'Cannot connect to the local CI database.');

$module = new DynamicPricesSchemaUpgradeProbe($db);
checkSchemaUpgrade($module->loadSqlDirectory($baseline) === 1, 'The Dolibarr loader failed to load the 3.0.4 schema.');
$costTable = MAIN_DB_PREFIX.'dynamicprices_product_cost';
checkSchemaUpgrade((bool) $db->query("INSERT INTO ".$costTable." (entity, fk_product, dynamic_cost_price, date_creation) VALUES (1, 42, 12.34, NOW()), (2, 42, 54.32, NOW())"), 'Cannot seed existing product costs in two entities.');

for ($run = 1; $run <= 2; $run++) {
	checkSchemaUpgrade($module->loadSqlDirectory($current) === 1, 'The Dolibarr loader failed on upgrade pass '.$run.'.');
	foreach (array('digest', 'digest_delivery', 'digest_event', 'notifhub_event', 'sale_proposal', 'sales_management', 'supplier_price_log') as $table) {
		checkSchemaUpgrade((bool) $db->query('SELECT entity FROM '.MAIN_DB_PREFIX.'dynamicprices_'.$table.' WHERE 1 = 0'), 'Missing table after upgrade: '.$table);
	}

	$result = $db->query('SELECT entity, dynamic_cost_price FROM '.$costTable.' WHERE fk_product = 42 ORDER BY entity');
	checkSchemaUpgrade((bool) $result && $db->num_rows($result) === 2, 'The upgrade changed the number of existing product costs.');
	foreach (array(1 => 12.34, 2 => 54.32) as $entity => $price) {
		$row = $db->fetch_object($result);
		checkSchemaUpgrade((int) $row->entity === $entity && (float) $row->dynamic_cost_price === $price, 'The upgrade changed existing product costs.');
	}
}

$fixtureRoot = sys_get_temp_dir().'/'.MAIN_DB_PREFIX;
$fixtureDirectory = $fixtureRoot.'/dynamicsprices/sql';
checkSchemaUpgrade(mkdir($fixtureDirectory, 0700, true), 'Cannot create the failing SQL fixture directory.');
$fixture = $fixtureDirectory.'/llx_test_invalid.sql';
try {
	checkSchemaUpgrade(file_put_contents($fixture, "CREATE TABLE llx_test_invalid (invalidfield INVALID_DATATYPE);\n") !== false, 'Cannot write the failing SQL fixture.');
	$conf->file->dol_document_root = array($fixtureRoot);
	checkSchemaUpgrade($module->init() === -1, 'Module activation must stop when the native SQL loader returns zero.');
} finally {
	if (is_file($fixture)) {
		unlink($fixture);
	}
	rmdir($fixtureDirectory);
	rmdir(dirname($fixtureDirectory));
	rmdir($fixtureRoot);
}

print "Dolibarr SQL loader: upgrade from 3.0.4, replay, two entities and activation refusal verified.\n";
