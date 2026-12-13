<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr> */
// Offline SQL/ERP simulation. Optional argument: Dolibarr htdocs for its real HookManager.
$core = $argv[1] ?? '';
$fixture = sys_get_temp_dir().'/dynamicprices-sales-'.bin2hex(random_bytes(8));
$files = array('/product/class/product.class.php', '/core/lib/security.lib.php', '/core/class/commonhookactions.class.php', '/fourn/class/fournisseur.commande.class.php', '/fourn/class/fournisseur.product.class.php', '/societe/class/societe.class.php', '/api/class/api.class.php');
foreach ($files as $file) {
	if (!is_dir(dirname($fixture.$file))) { mkdir(dirname($fixture.$file), 0700, true); }
	file_put_contents($fixture.$file, "<?php\n");
}
register_shutdown_function(static function () use ($fixture, $files) {
	foreach ($files as $file) { unlink($fixture.$file); }
	$dirs = array();
	foreach ($files as $file) {
		$dir = dirname($fixture.$file);
		while ($dir !== $fixture) { $dirs[$dir] = $dir; $dir = dirname($dir); }
	}
	usort($dirs, static function ($a, $b) { return strlen($b) - strlen($a); });
	foreach ($dirs as $dir) { rmdir($dir); }
	rmdir($fixture);
});
define('DOL_DOCUMENT_ROOT', $fixture);
define('DOL_URL_ROOT', '/erp');
define('DOL_VERSION', '24.0.0');
define('MAIN_DB_PREFIX', 'prefix_for_sales_tests_');

$conf = (object) array('entity' => 1);
$modules = array('dynamicsprices' => true, 'pricelist' => false);
$globals = array('DYNAMICPRICES_COST_RECALC_KITS' => 1, 'DYNAMICPRICES_COST_INCLUDE_SERVICES' => 1);
$scopes = array();
$objectAllowed = true;
$logs = array();
$events = array();
function isModEnabled($m) { global $modules; return $modules[$m] ?? false; }
function getEntity($e) { global $scopes, $conf; return $scopes[$e] ?? (string) $conf->entity; }
function getDolGlobalInt($k, $d = 0) { global $globals; return (int) ($globals[$k] ?? $d); }
function getDolGlobalString($k, $d = '') { global $globals; return (string) ($globals[$k] ?? $d); }
function dol_strlen($value) { return strlen($value); }
function dol_now() { return 1795852800; }
function dol_syslog($s, $level = 0) { global $logs; $logs[] = $s; }
function dol_include_once($s) { return 1; }
function price2num($v, $mode = '') { return $v === null ? null : (float) $v; }
function checkUserAccessToObject($u, $features, $o, $table = '') { global $objectAllowed; return $objectAllowed; }
function dol_escape_htmltag($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function img_picto($title, $icon) { return '<span data-native-icon="'.$icon.'" title="'.dol_escape_htmltag($title).'"></span>'; }
function newToken() { return 'validtoken'; }
function GETPOST($key, $type = '') { return $_POST[$key] ?? ''; }
function setEventMessages($message, $errors = null, $type = '') { global $events; $events[] = $message; }
function accessforbidden($message = '') { throw new RuntimeException('forbidden'); }
function dol_print_error($db) { throw new RuntimeException($db->lasterror()); }
class User {
	public $id = 7;
	public $admin = 0;
	public $socid = 0;
	public $denied = array();
	public function hasRight(...$parts) { return !in_array(implode('/', $parts), $this->denied, true); }
}
class Translate {
	public function load($s) {}
	public function trans($s, ...$args) { return $s; }
	public function transnoentities($s) { return $s; }
}
class CommonObject {}
class Product extends CommonObject {
	const TYPE_PRODUCT = 0;
	const TYPE_SERVICE = 1;
	public $id = 0;
	public $entity = 1;
	public $type = 0;
	public $tva_tx = 20;
	public $array_options = array('options_lmdb_commercial_category' => 'GENERAL');
	public $ref = 'P';
	public $cost_price = 777;
	public $error = '';
	private $db;
	public function __construct($db) { $this->db = $db; }
	public function fetch($id) {
		if (!isset($this->db->products[$id])) { return 0; }
		$this->id = (int) $id;
		foreach ($this->db->products[$id] as $k => $v) { $this->$k = $v; }
		return 1;
	}
	public function fetch_optionals() { return 1; }
	public function updatePrice($price, $base, $user, $vat, $minimum, $level, ...$options) {
		$row = array($this->id, $level, $price, $minimum, $price * (1 + $vat / 100), $minimum * (1 + $vat / 100), $vat);
		return $this->db->query('INSERT INTO '.MAIN_DB_PREFIX.'product_price (fk_product, price_level, price, price_min, price_ttc, price_min_ttc, tva_tx) VALUES ('.implode(',', $row).')') ? 1 : -1;
	}
}
class DolibarrApi {}
class TestRestException extends RuntimeException {
	public function __construct($code, $message) { parent::__construct($message, $code); }
}
class_alias(TestRestException::class, 'Luracast\Restler\RestException');
class DoliDB {}
class SalesResult {
	public $rows;
	public function __construct($rows) { $this->rows = $rows; }
}
class SalesDb extends DoliDB {
	public $products = array(10 => array('entity' => 1, 'type' => 0));
	public $preferences = array();
	public $tariffs = array();
	public $prices = array();
	public $proposals = array();
	public $costs = array();
	public $costLogs = array();
	public $components = array();
	public $supplierPrice = 80.0;
	public $lastObservation = 0;
	public $rules = array(array('pricelevel' => 1, 'minrate' => 5, 'targetrate' => 25));
	public $schema = array('rowid', 'entity', 'fk_product', 'from_qty', 'price', 'tx_discount');
	public $failContains = '';
	public $throwContains = '';
	public $failBegin = false;
	public $failCommit = false;
	public $queries = array();
	private $depth = 0;
	private $initial = array();
	private $savepoints = array();
	public function begin() {
		if ($this->failBegin) { return 0; }
		if ($this->depth++ === 0) { $this->initial = array($this->preferences, $this->prices, $this->costs, $this->costLogs, $this->proposals); }
		return 1;
	}
	public function commit() {
		if ($this->failCommit && $this->depth === 1) { return 0; }
		$this->depth = max(0, $this->depth - 1);
		return 1;
	}
	public function rollback() {
		if ($this->depth <= 1 && $this->initial) { list($this->preferences, $this->prices, $this->costs, $this->costLogs, $this->proposals) = $this->initial; }
		$this->depth = max(0, $this->depth - 1);
		return 1;
	}
	public function escape($s) { return str_replace("'", "''", $s); }
	public function sanitize($s) { return preg_replace('/[^0-9,]/', '', $s); }
	public function idate($t) { return gmdate('Y-m-d H:i:s', $t); }
	public function lasterror() { return 'simulated read/write error'; }
	public function plimit($limit, $offset = 0) { return ' LIMIT '.$limit.' OFFSET '.$offset; }
	public function fetch_object($r) { return array_shift($r->rows); }
	public function num_rows($r) { return count($r->rows); }
	public function free($r) {}
	private function rows($rows) { return new SalesResult(array_map(static function ($r) { return (object) $r; }, $rows)); }
	public function query($sql) {
		$this->queries[] = $sql;
		if ($this->throwContains !== '' && strpos($sql, $this->throwContains) !== false) { throw new RuntimeException('simulated exception'); }
		if ($this->failContains !== '' && strpos($sql, $this->failContains) !== false) { return false; }
		preg_match('/(?:fk_product|rowid|fk_product_pere) = (\d+)/', $sql, $m);
		$id = (int) ($m[1] ?? 10);
		preg_match('/(?:\b|\.)entity = (\d+)/', $sql, $m);
		$entity = (int) ($m[1] ?? 1);
		if (preg_match('/^(SAVEPOINT|ROLLBACK TO SAVEPOINT|RELEASE SAVEPOINT) (dp_sales_[0-9]+)$/', $sql, $point)) {
			if ($point[1] === 'SAVEPOINT') {
				$this->savepoints[$point[2]] = array($this->prices, $this->proposals);
			} elseif ($point[1] === 'ROLLBACK TO SAVEPOINT' && isset($this->savepoints[$point[2]])) {
				list($this->prices, $this->proposals) = $this->savepoints[$point[2]];
			} elseif ($point[1] === 'RELEASE SAVEPOINT') {
				unset($this->savepoints[$point[2]]);
			}
			return true;
		}
		if (strpos($sql, 'INSERT INTO ') === 0) {
			preg_match('/INSERT INTO (\w+)\s*\(([^)]+)\)\s*VALUES\s*\((.*?)\)(?: ON DUPLICATE|$)/s', $sql, $m);
			if (!$m) { throw new RuntimeException('Cannot parse insert: '.$sql); }
			$values = array_map('trim', str_getcsv($m[3], ',', "'", '\\'));
			$row = array_combine(array_map('trim', explode(',', $m[2])), $values);
			$key = ($row['entity'] ?? 1).':'.($row['fk_product'] ?? 0);
			if (strpos($m[1], 'dynamicprices_sales_management') !== false) { $this->preferences[$key] = (int) $row['managed']; }
			elseif (strpos($m[1], 'dynamicprices_product_cost_log') !== false) { $this->costLogs[] = $row; }
			elseif (strpos($m[1], 'dynamicprices_product_cost') !== false) { $row['rowid'] = 50; $this->costs[$key] = $row; }
			elseif (str_ends_with($m[1], 'dynamicprices_sale_proposal')) {
				if (!isset($this->proposals[$row['fingerprint']])) {
					$row['rowid'] = count($this->proposals) + 1;
					$this->proposals[$row['fingerprint']] = $row;
				}
			}
			elseif (substr($m[1], -13) === 'product_price') { $row['rowid'] = count($this->prices) + 1; $this->prices[] = $row; }
			else { throw new RuntimeException('Unexpected write: '.$sql); }
			return true;
		}
		if (strpos($sql, MAIN_DB_PREFIX.'dynamicprices_sale_proposal') !== false) {
			if (str_contains($sql, "SET fingerprint = CONCAT('obsolete:', rowid)")
				&& preg_match("/AND fingerprint = '([a-f0-9]{64})' AND status = 'obsolete'$/", $sql, $match)) {
				$key = $match[1];
				$proposal = $this->proposals[$key] ?? null;
				if ($proposal && (int) $proposal['entity'] === $entity && (int) $proposal['fk_product'] === $id && $proposal['status'] === 'obsolete') {
					unset($this->proposals[$key]);
					$proposal['fingerprint'] = 'obsolete:'.$proposal['rowid'];
					$this->proposals[$proposal['fingerprint']] = $proposal;
				}
				return true;
			}
			if (str_starts_with($sql, 'UPDATE')) {
				preg_match("/SET status = '([^']+)'/", $sql, $status);
				preg_match("/fingerprint <> '([^']+)'/", $sql, $except);
				foreach ($this->proposals as $key => &$proposal) {
					if ((int) $proposal['entity'] === $entity && $proposal['status'] === 'pending'
						&& (($status[1] === 'obsolete' && !str_contains($sql, 'rowid = ') && (int) $proposal['fk_product'] === $id && $key !== ($except[1] ?? ''))
							|| (str_contains($sql, 'rowid = ') && (int) $proposal['rowid'] === $id))) {
						$proposal['status'] = $status[1];
					}
				}
				return true;
			}
			return $this->rows(array_values(array_filter($this->proposals, static fn ($p) => (int) $p['rowid'] === $id && (int) $p['entity'] === $entity)));
		}
		if (strpos($sql, 'SHOW COLUMNS') === 0) {
			$columns = strpos($sql, 'pricelist') !== false ? $this->schema : array('code_commercial_category', 'entity');
			return $this->rows(array_map(static function ($c) { return array('Field' => $c); }, $columns));
		}
		if (strpos($sql, 'dynamicprices_sales_management') !== false) {
			return $this->rows(isset($this->preferences[$entity.':'.$id]) ? array(array('managed' => $this->preferences[$entity.':'.$id])) : array());
		}
		if (strpos($sql, 'pricelist') !== false) {
			preg_match('/entity IN \(([^)]+)\)/', $sql, $scope);
			foreach ($this->tariffs as $r) {
				if ($r['fk_product'] === $id && in_array($r['entity'], array_map('intval', explode(',', $scope[1])), true)
					&& ($r['price'] !== null || $r['tx_discount'] !== null)) { return $this->rows(array($r)); }
			}
			return $this->rows(array());
		}
		if (strpos($sql, 'dynamicprices_supplier_price_log') !== false) { return $this->rows(array(array('last_observation' => $this->lastObservation))); }
		if (strpos($sql, 'dynamicprices_product_cost') !== false) { return $this->rows(isset($this->costs[$entity.':'.$id]) ? array($this->costs[$entity.':'.$id]) : array()); }
		if (strpos($sql, 'product_association') !== false) {
			$rows = $this->components[$id] ?? array();
			return $this->rows(strpos($sql, 'COUNT(') !== false ? array(array('nb' => count($rows))) : $rows);
		}
		if (strpos($sql, 'product_fournisseur_price') !== false) { return $this->rows($this->supplierPrice === null ? array() : array(array('unitprice' => $this->supplierPrice))); }
		if (strpos($sql, 'c_margin_on_cost') !== false) { return $this->rows(array(array('margin_on_cost_percent' => 10))); }
		if (strpos($sql, 'c_coefprice') !== false) { return $this->rows($this->rules); }
		if (strpos($sql, 'product_price') !== false) {
			$matches = array_values(array_filter($this->prices, static function ($r) use ($id) { return (int) $r['fk_product'] === $id; }));
			if (strpos($sql, 'SELECT price_level') !== false) { return $this->rows(array_reverse($matches)); }
			return $this->rows($matches ? array(end($matches)) : array());
		}
		if (strpos($sql, 'FROM '.MAIN_DB_PREFIX.'product') !== false) {
			if (strpos($sql, 'p.tosell = 1') !== false) { return $this->rows(array(array('rowid' => 10, 'code_commercial_category' => 'GENERAL', 'cost_price' => 777))); }
			preg_match('/entity IN \(([^)]+)\)/', $sql, $scope);
			if (!isset($this->products[$id]) || ($scope && !in_array($this->products[$id]['entity'], array_map('intval', explode(',', $scope[1])), true))) { return $this->rows(array()); }
			return $this->rows(array(array('rowid' => $id, 'cost_price' => 777, 'pmp' => 75)));
		}
		throw new RuntimeException('Unexpected query: '.$sql);
	}
}

if ($core !== '') {
	require_once $core.'/core/class/commonhookactions.class.php';
	require_once $core.'/core/class/hookmanager.class.php';
} else {
	class CommonHookActions { public $resprints; public $results = array(); public $error; public $errors = array(); }
}
require_once __DIR__.'/../class/dynamicpricessalesmanagement.class.php';
require_once __DIR__.'/../class/actions_dynamicsprices.class.php';
require_once __DIR__.'/../class/cron_dynamicsprices.class.php';
require_once __DIR__.'/../class/api_dynamicprices_cost.class.php';
$user = new User();
$langs = new Translate();
$assertions = 0;
function expect($condition, $message) { global $assertions; $assertions++; if (!$condition) { throw new RuntimeException($message); } }
function resetSales() {
	global $db, $user, $conf, $modules, $scopes, $globals, $objectAllowed, $events;
	$db = new SalesDb(); $user = new User(); $conf->entity = 1; $scopes = array(); $modules['pricelist'] = false; $modules['dynamicsprices'] = true;
	$globals = array('DYNAMICPRICES_COST_RECALC_KITS' => 1, 'DYNAMICPRICES_COST_INCLUDE_SERVICES' => 1); $objectAllowed = true; $events = array();
	$p = new Product($db); $p->fetch(10); return $p;
}
function tariff($entity = 1, $price = 0, $discount = null) { return array('rowid' => 9, 'fk_product' => 10, 'entity' => $entity, 'from_qty' => 1, 'price' => $price, 'tx_discount' => $discount, 'fk_soc' => 123); }
function publish($p, $kit = false) {
	global $db, $user, $conf;
	return $kit ? dynamicsprices_update_kit_prices_from_components($db, $user, $p, array(array('id' => 20, 'qty' => 2)), 20, $conf->entity)
		: dynamicsprices_update_prices_from_base($db, $user, $p, 80, array(1 => array('minrate' => 5, 'targetrate' => 25)), 20, $conf->entity);
}
$p = resetSales(); $s = new DynamicPricesSalesManagement($db);
expect($s->getState($p)['managed'], 'Absent preference must default to enabled');
expect($s->setManaged(10, false, $user) === 1 && $db->preferences['1:10'] === 0 && !$db->prices && !$db->costs, 'Disable persists without recalculation');
foreach (array(false, true) as $kit) { expect(publish($p, $kit) === 0 && !$db->prices, 'Disabled preference blocks both sales writers'); }
expect($s->setManaged(10, true, $user) === 1 && $db->preferences['1:10'] === 1, 'Enable preference');
expect((float) $db->costs['1:10']['dynamic_cost_price'] === 88.0 && (float) $db->prices[0]['price'] === 100.0, 'Enable uses current cost and supplier-based sale rule');
$count = count($db->prices); $logCount = count($db->costLogs);
expect($s->setManaged(10, true, $user) === 1 && count($db->prices) === $count && count($db->costLogs) === $logCount, 'Repeated enable is idempotent');
expect((new Product($db))->cost_price === 777, 'Native product cost stays unchanged');

foreach (array(0, 1) as $preference) {
	$p = resetSales(); $s = new DynamicPricesSalesManagement($db); $db->preferences['1:10'] = $preference; $modules['pricelist'] = true; $db->tariffs[] = tariff();
	$state = $s->getState($p);
	expect($state['locked'] && !$state['managed'] && !$state['error'], 'Zero targeted PriceList tariff locks');
	expect($s->setManaged(10, true, $user) === -1 && $db->preferences['1:10'] === $preference, 'Server rejects a locked reactivation without overwriting preference');
	foreach (array(false, true) as $kit) { expect(publish($p, $kit) === 0 && !$db->prices, 'PriceList blocks both sale paths'); }
	$db->tariffs = array();
	expect($s->getState($p)['managed'] === (bool) $preference && !$db->costs, 'Removing tariff restores explicit preference without render side effect');
}
$p = resetSales(); $s = new DynamicPricesSalesManagement($db); $modules['pricelist'] = true;
$db->tariffs[] = tariff(1, null, 0);
expect($s->getState($p)['locked'], 'Zero discount is an explicit sales tariff');
$db->tariffs[0]['from_qty'] = 0;
expect($s->getState($p)['locked'], 'Legacy zero quantity tariff cannot bypass the lock');
$db->tariffs = array(tariff(1, null, null));
expect($s->getState($p)['managed'], 'Cost-only rule does not lock sales');
$db->tariffs = array(tariff(2));
expect($s->getState($p)['managed'], 'Unshared foreign tariff does not lock local catalogue');
$scopes['productprice'] = '1,2';
expect($s->getState($p)['locked'], 'Shared sale catalogue includes foreign PriceList tariffs');
$modules['pricelist'] = false;
expect($s->getState($p)['managed'], 'Inactive PriceList does not lock');

foreach (array('SHOW COLUMNS', 'SELECT rowid FROM '.MAIN_DB_PREFIX.'pricelist', 'SELECT managed') as $failure) {
	$p = resetSales(); $modules['pricelist'] = true; $db->failContains = $failure; $s = new DynamicPricesSalesManagement($db);
	expect($s->getState($p)['error'] && publish($p) === 0 && !$db->prices, 'Read error cannot become absence: '.$failure);
	expect($s->setManaged(10, true, $user) < 0 && !$db->preferences, 'Read error refuses explicit mutation');
}
$p = resetSales(); $modules['pricelist'] = true; $db->schema[] = 'active';
expect((new DynamicPricesSalesManagement($db))->getState($p)['error'], 'Unknown lifecycle schema fails closed');
$p = resetSales(); $db->preferences['1:10'] = 2;
expect((new DynamicPricesSalesManagement($db))->getState($p)['error'], 'Corrupt preference fails closed');

foreach (array('dynamicsprices/cost/write', 'produit/creer') as $denial) {
	foreach (array(0, 1) as $admin) {
		$p = resetSales(); $user->admin = $admin; $user->denied = array($denial, 'dynamicsprices/cost/massupdate');
		expect((new DynamicPricesSalesManagement($db))->setManaged(10, false, $user) < 0 && !$db->preferences, 'No admin permission elevation');
		expect(publish($p) === 0 && !$db->prices, 'Denied writer has no sales effect');
	}
}
foreach (array('external', 'business_scope', 'foreign_product', 'disabled_module') as $case) {
	$p = resetSales();
	if ($case === 'external') { $user->socid = 12; }
	if ($case === 'business_scope') { $objectAllowed = false; }
	if ($case === 'foreign_product') { $p->entity = 2; $db->products[10]['entity'] = 2; }
	if ($case === 'disabled_module') { $modules['dynamicsprices'] = false; }
	expect((new DynamicPricesSalesManagement($db))->setManaged(10, false, $user) < 0 && !$db->preferences, 'Mutation refused: '.$case);
	expect(publish($p) <= 0 && !$db->prices, 'Sales refused: '.$case);
}
$p = resetSales(); $s = new DynamicPricesSalesManagement($db); $s->setManaged(10, false, $user);
$conf->entity = 2; $scopes['product'] = '1,2';
expect($s->getState($p)['managed'], 'Shared product has an independent entity-local preference');
$s->setManaged(10, false, $user);
expect($db->preferences === array('1:10' => 0, '2:10' => 0), 'Both entity preferences persist independently');
$p = resetSales(); $scopes['productprice'] = '1,2'; $scopes['product_fournisseur_price'] = '1';
expect(publish($p) === 0, 'Unsafe shared catalogue remains protected');
$globals['DYNAMICPRICES_SHARED_SELL_PRICE_SOURCE_ENTITY'] = 1;
expect(publish($p) === 1, 'Source entity configuration is re-evaluated, not cached blindly');

foreach (array('begin', 'commit', 'preference', 'sales', 'cost', 'source', 'rules', 'exception') as $failure) {
	$p = resetSales(); $db->preferences['1:10'] = 0; $s = new DynamicPricesSalesManagement($db);
	if ($failure === 'begin') { $db->failBegin = true; }
	if ($failure === 'commit') { $db->failCommit = true; }
	if ($failure === 'preference') { $db->failContains = 'INSERT INTO '.MAIN_DB_PREFIX.'dynamicprices_sales_management'; }
	if ($failure === 'sales') { $db->failContains = 'INSERT INTO '.MAIN_DB_PREFIX.'product_price'; }
	if ($failure === 'cost') { $db->failContains = 'INSERT INTO '.MAIN_DB_PREFIX.'dynamicprices_product_cost'; }
	if ($failure === 'source') { $db->supplierPrice = null; }
	if ($failure === 'rules') { $db->failContains = 'FROM '.MAIN_DB_PREFIX.'c_coefprice'; }
	if ($failure === 'exception') { $db->throwContains = 'INSERT INTO '.MAIN_DB_PREFIX.'dynamicprices_product_cost'; }
	expect($s->setManaged(10, true, $user) < 0 && $db->preferences['1:10'] === 0 && !$db->prices && !$db->costs, 'Failed reactivation rolls back: '.$failure);
}
$p = resetSales(); $db->preferences['1:10'] = 0;
$db->begin(); expect(publish($p) === 0, 'Nested excluded publication is neutral'); $db->commit();
expect($db->preferences['1:10'] === 0 && !$db->prices, 'Nested call preserves preference');

// Exercise both legacy orchestrators and the real cost engine while sales are disabled/locked.
foreach (array(false, true) as $fromCost) {
	foreach (array(false, true) as $lock) {
		foreach (array(0, 10) as $entryId) {
		$p = resetSales(); $db->preferences['1:10'] = 0;
		if ($lock) { $db->preferences['1:10'] = 1; $modules['pricelist'] = true; $db->tariffs[] = tariff(); }
		$fn = $fromCost ? 'update_customer_prices_from_cost_price' : 'update_customer_prices_from_suppliers';
		expect($fn($db, $user, $langs, $conf, $entryId) === 0 && !$db->prices && (float) $db->costs['1:10']['dynamic_cost_price'] === 88.0, 'Costs still update through '.$fn);
		}
	}
}
$p = resetSales(); $globals['LMDB_COST_PRICE_ONLY'] = 1; $db->preferences['1:10'] = 0;
expect((new DynamicPricesSalesManagement($db))->setManaged(10, true, $user) === 1 && (float) $db->prices[0]['price'] === 110.0, 'Cost-based reactivation uses dynamic cost');
// Kit reactivation preserves both existing pricing modes and recalculates its current cost.
foreach (array(0, 1) as $componentSales) {
	$p = resetSales(); $db->preferences['1:10'] = 0; $globals['LMDB_KIT_PRICE_FROM_COMPONENTS'] = $componentSales;
	$db->products[20] = array('entity' => 1, 'type' => 0);
	$db->components[10] = array(array('fk_product_fils' => 20, 'fk_product' => 20, 'qty' => 2, 'ref' => 'COMP'));
	$db->costs['1:20'] = array('rowid' => 20, 'dynamic_cost_price' => 30, 'calculation_status' => 1, 'status' => 1);
	$db->prices[] = array('fk_product' => 20, 'price_level' => 1, 'price' => 50, 'price_min' => 40, 'price_ttc' => 60, 'price_min_ttc' => 48);
	expect((new DynamicPricesSalesManagement($db))->setManaged(10, true, $user) === 1, 'Kit reactivation succeeds');
	expect((float) $db->costs['1:10']['dynamic_cost_price'] === 60.0, 'Kit current cost is recomputed');
	expect((float) $db->prices[1]['price'] === ($componentSales ? 100.0 : 75.0), 'Kit sales preserve configured pricing mode');
}
$p = resetSales(); $p->type = 1; $db->products[10]['type'] = 1; $user->denied = array('service/creer');
expect((new DynamicPricesSalesManagement($db))->setManaged(10, false, $user) < 0 && publish($p) === 0, 'Service requires its native permission');
$p = resetSales(); $user->denied = array('dynamicsprices/cost/write');
expect(publish($p) === 1, 'Mass-update permission can authorize an automatic sales update');
$p = resetSales(); $db->preferences['1:10'] = 0;
expect((new Cron_DynamicsPrices($db))->updatePrices() === 0 && !$db->prices && isset($db->costs['1:10']), 'Cron preserves disabled sales and updates costs');
// A native cron run must honor PriceList in both sales engines while updating cost.
foreach (array(0, 1) as $fromCost) {
	$p = resetSales();
	$globals['LMDB_COST_PRICE_ONLY'] = $fromCost;
	$modules['pricelist'] = true;
	$db->tariffs[] = tariff();
	$cron = new Cron_DynamicsPrices($db);
	expect($cron->updatePrices() === 0, 'Cron completes with a PriceList lock');
	expect((float) ($db->costs['1:10']['dynamic_cost_price'] ?? 0) === 88.0, 'Cron updates cost with the PriceList lock');
	expect(!$db->prices, 'Cron leaves the selling price unchanged with the PriceList lock');
}
$p = resetSales(); $db->failContains = 'INSERT INTO '.MAIN_DB_PREFIX.'product_price';
$cron = new Cron_DynamicsPrices($db);
expect($cron->updatePrices() !== 0 && !$db->prices && !$db->costs, 'Cron rolls back an observed publication error');

foreach (array(false, true) as $kit) {
	$p = resetSales(); $db->failContains = 'FROM '.MAIN_DB_PREFIX.'product_price';
	expect(publish($p, $kit) === -1 && !$db->prices, 'Sales read error does not become an empty price list');
}
foreach (array('missing', 'foreign', 'denied') as $case) {
	$p = resetSales(); $db->preferences['1:10'] = 0;
	$db->components[10] = array(array('fk_product_fils' => 20, 'fk_product' => 20, 'qty' => 2, 'ref' => 'COMP'));
	if ($case !== 'missing') { $db->products[20] = array('entity' => $case === 'foreign' ? 2 : 1, 'type' => 0); }
	if ($case === 'denied') { $user->denied = array('produit/lire'); }
	expect((new DynamicPricesSalesManagement($db))->setManaged(10, true, $user) < 0 && !$db->costs && !$db->prices && $db->preferences['1:10'] === 0, 'Invalid component cannot enter reactivation: '.$case);
}
// Scheduled publication uses the entity and keeps the actor for audit.
foreach (array(0, 1) as $fromCost) {
	$p = resetSales();
	$globals['LMDB_COST_PRICE_ONLY'] = $fromCost;
	$user->denied = array('dynamicsprices/cost/write', 'dynamicsprices/cost/massupdate', 'produit/creer');
	$_POST['scheduled'] = '1';
	expect(publish($p) === 0 && !$db->prices, 'A request parameter cannot authorize interactive publication');
	unset($_POST['scheduled']);
	$cron = new Cron_DynamicsPrices($db);
	$cron->entity = 1;
	expect($cron->updatePrices() === 0 && count($db->prices) === 1 && isset($db->costs['1:10']),
		'The scheduled job recalculates and publishes without actor rights');
	$proposal = array_values($db->proposals)[0] ?? array();
	expect((int) ($proposal['fk_user_creat'] ?? 0) === $user->id, 'The scheduled actor remains in the audit trail');
}
$p = resetSales();
$cron = new Cron_DynamicsPrices($db);
$cron->entity = 2;
expect($cron->updatePrices() !== 0 && !$db->costs && !$db->prices, 'Cron refuses an unexpected entity context');
$cron->entity = 1;
$user->socid = 123;
expect($cron->updatePrices() !== 0 && !$db->costs && !$db->prices, 'Cron refuses an external account');

// The existing cost API keeps its contract: exclusion never disables cost recalculation.
foreach (array(false, true) as $locked) {
	$p = resetSales(); $db->preferences['1:10'] = $locked ? 1 : 0;
	if ($locked) { $modules['pricelist'] = true; $db->tariffs[] = tariff(); }
	$api = new DynamicsPricesCostApi();
	$result = $api->recalculateCost(10);
	expect((float) $result['dynamic_cost_price'] === 88.0 && !$db->prices, 'Cost API does not publish excluded sales');
	$api->request_data = array('product_ids' => array(10));
	expect($api->recalculateCosts()['updated'] === 1 && !$db->prices, 'Bulk cost API does not publish excluded sales');
}

$p = resetSales();
$db->products[20] = array('entity' => 2, 'type' => 0);
$api = new DynamicsPricesCostApi();
try {
	$api->recalculateCosts(array('product_ids' => array(10, 20)));
	expect(false, 'An out-of-entity product must refuse the whole API batch');
} catch (TestRestException $e) {
	expect($e->getCode() === 404 && !$db->costs, 'An out-of-entity product cannot leave partial cost writes');
}
$user->admin = 1;
$user->denied = array('dynamicsprices/cost/massupdate');
try {
	$api->recalculateCosts(array('product_ids' => array(10)));
	expect(false, 'An administrator without the functional right must be refused');
} catch (TestRestException $e) {
	expect($e->getCode() === 403 && !$db->costs, 'API batch checks the functional right for administrators');
}

// Actual hooks: no UI outside the sale tab; no nested forms on native edit.
$p = resetSales(); $hooks = new ActionsDynamicsPrices($db); $action = ''; $manager = null;
ob_start(); $hooks->addMoreActionsButtons(array('context' => 'productpricecard'), $p, $action, $manager); $html = ob_get_clean();
expect(strpos($html, 'role="switch"') !== false && strpos($html, 'method="POST"') !== false && strpos($html, 'name="token"') !== false, 'Native switch has a protected POST form');
$modules['pricelist'] = true; $db->tariffs[] = tariff();
ob_start(); $hooks->addMoreActionsButtons(array('context' => 'productpricecard'), $p, $action, $manager); $html = ob_get_clean();
expect(strpos($html, 'aria-disabled="true"') !== false && strpos($html, '<form') === false && strpos($html, 'DynamicPricesSalesLockedPriceList') !== false, 'Locked switch is disabled with a reason');
$hooks->resprints = null;
$hooks->formObjectOptions(array('context' => 'productpricecard'), $p, $action, $manager);
expect(strpos($hooks->resprints, '<tr') === 0 && strpos($hooks->resprints, '<form') === false, 'Native edit renders no nested form');
ob_start(); $hooks->addMoreActionsButtons(array('context' => 'productcard'), $p, $action, $manager); $html = ob_get_clean();
expect($html === '', 'No switch in product card');
foreach (array('missing', 'invalid', 'get', 'invalid_value', 'denied') as $case) {
	$p = resetSales(); $hooks = new ActionsDynamicsPrices($db); $action = 'dynamicsprices_set_sales_management';
	$_SESSION['token'] = 'validtoken'; $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = array('token' => 'validtoken', 'managed' => '0');
	if ($case === 'missing') { unset($_POST['token']); }
	if ($case === 'invalid') { $_POST['token'] = 'badtoken'; }
	if ($case === 'get') { $_SERVER['REQUEST_METHOD'] = 'GET'; }
	if ($case === 'invalid_value') { $_POST['managed'] = '2'; }
	if ($case === 'denied') { $user->admin = 1; $user->denied = array('dynamicsprices/cost/write'); }
	$refused = false;
	try { $refused = $hooks->doActions(array('context' => 'productpricecard'), $p, $action, $manager) < 0; } catch (RuntimeException $e) { $refused = $e->getMessage() === 'forbidden'; }
	expect($refused && !$db->preferences && !$db->prices, 'Hook refuses request: '.$case);
}
if ($core !== '') {
	$p = resetSales(); $hooks = new ActionsDynamicsPrices($db); $manager = new HookManager($db);
	$manager->contextarray = array('productpricecard');
	$manager->hooks = array('productpricecard' => array('dynamicsprices' => $hooks));
	$manager->hooksSorted = $manager->hooks;
	$action = 'edit_price';
	for ($i = 0; $i < 2; $i++) {
		expect($manager->executeHooks('formObjectOptions', array(), $p, $action) === 0, 'Native HookManager returns neutral');
		expect(substr_count($manager->resPrint, 'role="switch"') === 1 && $hooks->resprints === null, 'Native HookManager consumes and clears result');
	}
	$manager->contextarray = array('productcard'); $manager->hooksSorted = array('productcard' => array('dynamicsprices' => $hooks));
	expect($manager->executeHooks('formObjectOptions', array(), $p, $action) === 0 && $manager->resPrint === '', 'No stale output in another context');
}
// A successful hook exits via POST-Redirect-GET: exercise it in isolated processes.
$hookCase = $argv[2] ?? '';
if (in_array($hookCase, array('hook_enable', 'hook_disable'), true)) {
	$p = resetSales(); $hooks = new ActionsDynamicsPrices($db); $action = 'dynamicsprices_set_sales_management'; $manager = null;
	$_SERVER['REQUEST_METHOD'] = 'POST'; $_SESSION['token'] = 'validtoken';
	$_POST = array('token' => 'validtoken', 'managed' => $hookCase === 'hook_enable' ? '1' : '0');
	if ($hookCase === 'hook_enable') { $db->preferences['1:10'] = 0; }
	register_shutdown_function(static function () use ($db) {
		print json_encode(array('preference' => $db->preferences['1:10'] ?? null, 'prices' => count($db->prices), 'cost' => $db->costs['1:10']['dynamic_cost_price'] ?? null));
	});
	$hooks->doActions(array('context' => 'productpricecard'), $p, $action, $manager);
	throw new RuntimeException('Successful POST must redirect and exit');
}
foreach (array('hook_enable', 'hook_disable') as $hookCase) {
	$process = proc_open(array(PHP_BINARY, __FILE__, $core, $hookCase), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	if (!is_resource($process)) { throw new RuntimeException('Cannot run hook success test'); }
	$output = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
	$exit = proc_close($process); $result = json_decode($output, true);
	expect($exit === 0 && $stderr === '' && is_array($result), 'Successful hook exits cleanly: '.$stderr.$output);
	expect($result['preference'] === ($hookCase === 'hook_enable' ? 1 : 0) && $result['prices'] === ($hookCase === 'hook_enable' ? 1 : 0), 'Valid token permits only requested mutation');
}

// Lot C: rules, proposal identity, decisions and conflict handling.
function setSalesMode($mode, array $thresholds = array()) {
	global $globals;
	$globals[DynamicPricesSalesPolicy::SETTING] = json_encode(array_replace(DynamicPricesSalesPolicy::DEFAULTS, array('mode' => $mode), $thresholds));
}
function proposalStatus($db) {
	$records = array_values($db->proposals);
	return $records[0]['status'] ?? '';
}
function seedPrice($db, $price) {
	$db->prices[] = array('rowid' => 1, 'fk_product' => 10, 'price_level' => 1,
		'price' => $price, 'price_min' => 84, 'price_ttc' => $price * 1.2, 'price_min_ttc' => 100.8, 'tva_tx' => 20);
}
$p = resetSales();
setSalesMode('automatic');
expect(publish($p) === 1 && proposalStatus($db) === 'signalled', 'Automatic mode publishes with a signal');
$p = resetSales();
setSalesMode('supervised');
expect(publish($p) === 1 && proposalStatus($db) === 'attention', 'Supervised mode publishes with a separate in-app alert');
$p = resetSales();
seedPrice($db, 99);
setSalesMode('approval');
expect(publish($p) === 1 && !$db->proposals, 'A change below both thresholds is published');

foreach (array('approve', 'reject', 'source', 'policy', 'price', 'pricelist', 'purchase') as $case) {
	$p = resetSales();
	setSalesMode('approval');
	$workflow = new DynamicPricesSalesApproval($db);
	expect(publish($p) === 0 && !$db->prices && proposalStatus($db) === 'pending', 'Pending proposal preserves published price: '.$case);
	expect(publish($p) === 0 && count($db->proposals) === 1, 'Repeated pending calculation is idempotent');
	if ($case === 'source') { $db->supplierPrice = 83; }
	if ($case === 'purchase') { $db->lastObservation = 2; }
	if ($case === 'price') { seedPrice($db, 80); }
	if ($case === 'policy') { setSalesMode('approval', array('revision' => str_repeat('a', 32))); }
	if ($case === 'pricelist') { $modules['pricelist'] = true; $db->tariffs[] = tariff(); }
	$user->denied[] = 'dynamicsprices/supplierjournal/approve';
	expect($workflow->decide(1, $p, $user, 1, true, '') === 0 && proposalStatus($db) === 'pending', 'Decision permission is required');
	$user->denied = array();
	expect($workflow->decide(1, $p, $user, 2, true, '') === 0, 'Cross-entity decisions are refused');
	if ($case === 'approve') {
		expect($workflow->decide(1, $p, $user, 1, true, '') === 1 && proposalStatus($db) === 'approved' && count($db->prices) === 1, 'Approval publishes exactly once');
		expect($workflow->decide(1, $p, $user, 1, true, '') === 0 && count($db->prices) === 1, 'Replay of approval is neutral');
	} elseif ($case === 'reject') {
		expect($workflow->decide(1, $p, $user, 1, false, '') === 0 && proposalStatus($db) === 'pending', 'Rejection requires a reason');
		expect($workflow->decide(1, $p, $user, 1, false, 'Outdated campaign') === 1 && proposalStatus($db) === 'rejected' && !$db->prices, 'Rejection preserves selling price');
		expect(publish($p) === 0 && count($db->proposals) === 1 && proposalStatus($db) === 'rejected', 'Identical rejected proposal never reopens');
	} else {
		$before = count($db->prices);
		expect($workflow->decide(1, $p, $user, 1, true, '') === 2 && proposalStatus($db) === 'obsolete' && count($db->prices) === $before, 'Stale proposal never publishes: '.$case);
	}
}
$p = resetSales();
setSalesMode('approval');
$workflow = new DynamicPricesSalesApproval($db);
expect(publish($p) === 0 && proposalStatus($db) === 'pending', 'Initial proposal awaits approval');
$original = array_values($db->proposals)[0];
for ($id = 1; $id <= 2; $id++) {
	$db->preferences['1:10'] = 0;
	expect($workflow->decide($id, $p, $user, 1, true, '') === 2, 'Disabling management makes the proposal obsolete');
	$db->preferences['1:10'] = 1;
	$beforeRetry = $db->proposals;
	$db->failContains = 'INSERT INTO '.MAIN_DB_PREFIX.DynamicPricesSalesApproval::TABLE;
	expect(publish($p) === -1 && $db->proposals === $beforeRetry, 'A failed replacement rolls back the deduplication key change');
	$db->failContains = '';
	expect(publish($p) === 0 && !$db->prices, 'Recalculation after restoring management keeps the published price');
	$obsolete = $workflow->find($id, 1);
	$replacement = $workflow->find($id + 1, 1);
	expect($obsolete && $obsolete->status === 'obsolete' && $obsolete->snapshot === $original['snapshot'], 'The original proposal remains in the history');
	expect($replacement && $replacement->status === 'pending' && $replacement->snapshot === $original['snapshot'], 'An identical calculation can create a fresh pending proposal after obsolescence');
	expect(publish($p) === 0 && count($db->proposals) === $id + 1, 'Repeating the restored calculation creates no duplicate');
}
expect($workflow->decide(1, $p, $user, 1, true, '') === 0 && !$db->prices, 'An obsolete proposal cannot be approved');
expect($workflow->decide(3, $p, $user, 1, true, '') === 1 && count($db->prices) === 1, 'The replacement proposal can be approved');
expect($workflow->decide(3, $p, $user, 1, true, '') === 0 && count($db->prices) === 1, 'Replaying the replacement approval does not publish twice');

$p = resetSales();
setSalesMode('approval');
$db->products[20] = array('entity' => 1, 'type' => 0);
$db->components[10] = array(array('fk_product' => 20, 'fk_product_fils' => 20, 'qty' => 2, 'ref' => 'COMP'));
$db->prices[] = array('fk_product' => 20, 'price_level' => 1, 'price' => 50, 'price_min' => 40, 'price_ttc' => 60, 'price_min_ttc' => 48);
expect(publish($p, true) === 0 && proposalStatus($db) === 'pending' && count($db->prices) === 1, 'Kits use the same policy');
$db->prices[0]['price'] = 51;
expect((new DynamicPricesSalesApproval($db))->decide(1, $p, $user, 1, true, '') === 2, 'A changed component price invalidates the kit proposal');
$p = resetSales();
setSalesMode('approval');
$globals['LMDB_KIT_PRICE_FROM_COMPONENTS'] = 1;
$user->denied = array('dynamicsprices/cost/write', 'dynamicsprices/cost/massupdate', 'produit/creer', 'produit/lire');
$db->products[20] = array('entity' => 1, 'type' => 0);
$db->components[10] = array(array('fk_product' => 20, 'fk_product_fils' => 20, 'qty' => 2, 'ref' => 'COMP'));
$db->costs['1:20'] = array('rowid' => 20, 'dynamic_cost_price' => 30, 'calculation_status' => 1, 'status' => 1);
$db->prices[] = array('fk_product' => 20, 'price_level' => 1, 'price' => 50, 'price_min' => 40, 'price_ttc' => 60, 'price_min_ttc' => 48);
$cron = new Cron_DynamicsPrices($db);
expect($cron->updatePrices() === 0 && proposalStatus($db) === 'pending' && count($db->prices) === 1,
	'The scheduled job snapshots a kit without the audit account having product permissions');
$proposal = array_values($db->proposals)[0];
expect((int) $proposal['fk_product'] === 10 && (int) $proposal['fk_user_creat'] === $user->id, 'The scheduled kit proposal identifies the product and actor');
expect($cron->updatePrices() === 0 && count($db->proposals) === 1 && count($db->prices) === 1,
	'Repeating a scheduled kit calculation creates no duplicate or premature sale publication');
$p = resetSales();
setSalesMode('approval');
expect(update_customer_prices_from_suppliers($db, $user, $langs, $conf, 10) === 0 && !$db->prices && $db->costs, 'Pending sales do not prevent recalculating costs');

$policy = DynamicPricesSalesPolicy::DEFAULTS;
$policy['mode'] = 'approval';
$relative = static fn ($from, $to) => array(1 => array('before' => array('price' => $from), 'after' => array('price' => $to)));
expect(DynamicPricesSalesPolicy::decision($policy, $relative(100.0, 115.0)) === 'pending', 'Exact increase threshold blocks');
expect(DynamicPricesSalesPolicy::decision($policy, $relative(100.0, 85.0)) === 'pending', 'Exact decrease threshold blocks');
expect(DynamicPricesSalesPolicy::decision($policy, $relative(0.0, 1.0)) === 'pending', 'Zero baseline requires approval');
expect(DynamicPricesSalesPolicy::decision($policy, $relative(0.0, 0.0)) === 'publish', 'Zero to zero is not a variation');
expect(DynamicPricesSalesPolicy::signalsPurchase($policy, 100.0, 105.0) && !DynamicPricesSalesPolicy::signalsPurchase($policy, 100.0, 101.0), 'Purchase reporting uses the signal threshold');
expect(DynamicPricesSalesPolicy::validate(array_replace($policy, array('approval_down' => -1))) === null, 'Invalid thresholds fail closed');
$p = resetSales();
$db->failContains = 'VALUES (10,2,100';
$db->begin();
expect(dynamicsprices_update_prices_from_base($db, $user, $p, 80, array(
	1 => array('minrate' => 5, 'targetrate' => 25),
	2 => array('minrate' => 5, 'targetrate' => 25),
), 20, 1) === -1, 'Second price level failure is reported');
$db->commit();
expect(!$db->prices && !$db->proposals, 'Nested failure rolls back only the attempted sales writes');


print 'Sales management tests passed ('.$assertions." assertions; simulated SQL".($core !== '' ? ', real HookManager' : '').").\n";
