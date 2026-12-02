<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Run with a disposable SQL database. SQLite exercises the journal SQL with the
// lock clause removed. The MariaDB CI service also executes the native lock clause.
if (PHP_SAPI !== 'cli') {
	exit(1);
}

define('MAIN_DB_PREFIX', 'test_dynamicprices_long_prefix_');
define('DOL_DOCUMENT_ROOT', getenv('SUPPLIER_JOURNAL_TEST_CORE') ?: __DIR__.'/../../dolibarr/htdocs');
if (!is_file(DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php')) {
	throw new RuntimeException('Set SUPPLIER_JOURNAL_TEST_CORE to the Dolibarr htdocs directory');
}

class User
{
	public $id = 17;
}
class Conf
{
	public $entity = 1;
}
class Translate
{
	public function load(string $catalog): void
	{
	}
	public function trans(string $key, int ...$values): string
	{
		return $key.' '.implode(' ', $values);
	}
}
class ProductFournisseur
{
	public $id = 42;
	public $product_fourn_price_id = 1;
}
class DoliDB
{
	public bool $failAppend = false;
	public array $log = array();

	public function __construct(public PDO $pdo)
	{
	}
	public function begin(): bool
	{
		return $this->pdo->beginTransaction();
	}
	public function commit(): bool
	{
		return $this->pdo->commit();
	}
	public function rollback(): bool
	{
		return $this->pdo->rollBack();
	}
	public function query(string $sql)
	{
		if ($this->failAppend && strpos($sql, 'INSERT INTO '.MAIN_DB_PREFIX.DynamicPricesSupplierJournal::TABLE) === 0) {
			return false;
		}
		if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
			$sql = str_replace(' FOR UPDATE', '', $sql);
		}
		return $this->pdo->query($sql);
	}
	public function fetch_object(PDOStatement $result)
	{
		return $result->fetch(PDO::FETCH_OBJ);
	}
	public function free(PDOStatement $result)
	{
		$result->closeCursor();
	}
	public function escape(string $value): string
	{
		return substr($this->pdo->quote($value), 1, -1);
	}
	public function idate(int $value): string
	{
		return gmdate('Y-m-d H:i:s', $value);
	}
}
function dol_now(): int
{
	return 1795953600;
}
function price2num($value, $mode = '')
{
	if ($mode !== 'MU') {
		throw new RuntimeException('Expected native unit-price precision');
	}
	return round($value, 5);
}
function dol_syslog($message, $level = 0)
{
	global $db;
	$db->log[] = $message;
}
function isModEnabled($name)
{
	return $name === 'dynamicsprices';
}
function getDolGlobalInt($name, $default = 0)
{
	return 0;
}
function getDolGlobalString($name)
{
	return '';
}
function same($expected, $actual, string $message): void
{
	if ($actual !== $expected) {
		throw new RuntimeException($message.' expected '.var_export($expected, true).', got '.var_export($actual, true));
	}
}

require_once __DIR__.'/../class/cron_supplierjournal.class.php';
require_once __DIR__.'/../core/triggers/interface_99_modDynamicsPrices_DynamicsPricesTriggers.class.php';

$dsn = getenv('SUPPLIER_JOURNAL_TEST_DSN') ?: 'sqlite::memory:';
if ($dsn !== 'sqlite::memory:' && !preg_match('/^mysql:host=(?:localhost|127\.0\.0\.1);port=[0-9]+;dbname=dynamicprices_test$/D', $dsn)) {
	throw new RuntimeException('Use a disposable local database named dynamicprices_test');
}
$pdo = new PDO($dsn, getenv('SUPPLIER_JOURNAL_TEST_USER') ?: null, getenv('SUPPLIER_JOURNAL_TEST_PASSWORD') ?: null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$db = new DoliDB($pdo);
$table = MAIN_DB_PREFIX.DynamicPricesSupplierJournal::TABLE;
$native = MAIN_DB_PREFIX.'product_fournisseur_price';
$nativeLog = MAIN_DB_PREFIX.'product_fournisseur_price_log';
$isSqlite = $dsn === 'sqlite::memory:';

foreach (array(
	'sql/llx_dynamicprices_supplier_price_log.sql',
	'sql/llx_dynamicprices_supplier_price_log.key.sql',
	'sql/llx_dynamicprices_sale_proposal.sql',
	'sql/llx_dynamicprices_sale_proposal.key.sql',
) as $file) {
	$queries = str_replace('llx_', MAIN_DB_PREFIX, file_get_contents(__DIR__.'/../'.$file));
	if ($isSqlite) {
		$queries = str_replace(array('bigint AUTO_INCREMENT PRIMARY KEY', 'integer AUTO_INCREMENT PRIMARY KEY', ' ENGINE=innodb', ' ENGINE=InnoDB'), array('integer PRIMARY KEY', 'integer PRIMARY KEY', '', ''), $queries);
		$queries = preg_replace('/ALTER TABLE (\w+) ADD (UNIQUE )?INDEX (\w+) /', 'CREATE ${2}INDEX $3 ON $1 ', $queries);
	}
	foreach (explode(';', $queries) as $sql) {
		if (trim($sql) !== '') {
			$pdo->exec($sql);
		}
	}
}
// The prospective workflow has an independent idempotency key in each entity.
$proposalTable = MAIN_DB_PREFIX.'dynamicprices_sale_proposal';
$insert = $pdo->prepare("INSERT INTO $proposalTable (entity, fk_product, fingerprint, status, snapshot, date_creation, fk_user_creat) VALUES (?, 42, ?, 'pending', '{}', '2026-01-01 08:00:00', 17)");
$fingerprint = str_repeat('a', 64);
$insert->execute(array(1, $fingerprint));
$insert->execute(array(2, $fingerprint));
try {
	$insert->execute(array(1, $fingerprint));
	throw new RuntimeException('Proposal identity can be duplicated in the same entity');
} catch (PDOException $e) {
	same('23000', (string) $e->getCode(), 'Same entity cannot create a duplicate proposal');
}
same(2, (int) $pdo->query("SELECT COUNT(*) FROM $proposalTable")->fetchColumn(), 'Same proposal identity is independent across entities');
$pdo->exec("CREATE TABLE $native (rowid integer PRIMARY KEY, entity integer, fk_product integer, fk_soc integer, price double, quantity double, multicurrency_price double, multicurrency_code varchar(3))");
$pdo->exec("CREATE TABLE $nativeLog (rowid integer PRIMARY KEY, fk_product_fournisseur integer, fk_user integer, datec datetime, price double, quantity double, multicurrency_price double, multicurrency_code varchar(3))");
$pdo->exec("INSERT INTO $native VALUES (1, 1, 42, 7, 10, 1, NULL, NULL), (2, 2, 42, 7, 10, 1, NULL, NULL), (3, 1, 42, 8, 0, 1, NULL, NULL)");

$journal = new DynamicPricesSupplierJournal($db);
$trigger = new InterfaceDynamicsPricesTriggers($db);
$user = new User();
$langs = new Translate();
$conf = new Conf();
$product = new ProductFournisseur();

$observe = static function (int $entity, int $id, string $operation = 'scan') use ($pdo, $journal): int {
	$pdo->beginTransaction();
	$result = $journal->observe($entity, $id, $operation);
	if ($result < 0) {
		$pdo->rollBack();
	} else {
		$pdo->commit();
	}
	return $result;
};
$visible = static function (int $id) use ($pdo, $table): array {
	$sql = "SELECT event_type, origin, fk_user_author, date_event, old_snapshot, new_snapshot FROM $table WHERE fk_supplier_price = $id";
	$sql .= " AND event_type NOT IN ('baseline', 'checkpoint') ORDER BY revision";
	return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
};
$coreLog = static function (int $id, int $amount, int $tariffId = 1) use ($pdo, $nativeLog): void {
	$pdo->exec("INSERT INTO $nativeLog VALUES ($id, $tariffId, 17, '2026-11-29 12:00:00', $amount, 1, NULL, NULL)");
};

same(0, $observe(1, 1), 'Existing row creates a silent baseline');
same(0, $observe(1, 2), 'No read or write outside the current entity');
same(0, (int) $pdo->query("SELECT COUNT(*) FROM $table WHERE fk_supplier_price = 2")->fetchColumn(), 'No cross-entity checkpoint');
same(0, $observe(2, 2), 'Other entity keeps its own baseline');
same(0, $observe(1, 3), 'Zero is a valid initial price');

$pdo->beginTransaction();
$pdo->exec("UPDATE $native SET price = 20 WHERE rowid = 1");
same(0, $trigger->runTrigger('SUPPLIER_PRODUCT_BUYPRICE_MODIFY', $product, $user, $langs, $conf), 'Native trigger leaves result neutral');
same(0, $trigger->runTrigger('PRODUCT_BUYPRICE_MODIFY', $product, $user, $langs, $conf), 'Second trigger alias can replay');
$coreLog(1, 20);
$pdo->commit();
same(0, $observe(1, 1), 'Core log after modify is consumed without a duplicate');
same(0, $observe(1, 1), 'Repeated catch-up is idempotent');
same(array('increase'), array_column($visible(1), 'event_type'), 'One event for both trigger aliases and catch-up');
same(17, (int) $visible(1)[0]['fk_user_author'], 'Native actor is recorded');
same(10.0, DynamicPricesSupplierJournal::decodeSnapshot($visible(1)[0]['old_snapshot'])['amount'], 'Old native price');
same(20.0, DynamicPricesSupplierJournal::decodeSnapshot($visible(1)[0]['new_snapshot'])['amount'], 'New native price');

$pdo->beginTransaction();
$pdo->exec("UPDATE $native SET price = 10 WHERE rowid = 1");
$coreLog(2, 10);
$pdo->exec("UPDATE $native SET price = 20 WHERE rowid = 1");
$coreLog(3, 20);
$pdo->commit();
same(2, $observe(1, 1), 'Catch-up replays two native changes ending at the old observed price');
same(array('increase', 'decrease', 'increase'), array_column($visible(1), 'event_type'), 'A to B to A to B retains all movements at the same timestamp');
same(array('dolibarr', 'native_log', 'native_log'), array_column($visible(1), 'origin'), 'Recovered provenance');
same(0, $observe(1, 1), 'No native log replay duplicates');
same(array(), $visible(2), 'The other entity sees no event');

$pdo->beginTransaction();
$pdo->exec("UPDATE $native SET price = 30 WHERE rowid = 1");
$trigger->runTrigger('PRODUCT_BUYPRICE_MODIFY', $product, $user, $langs, $conf);
$coreLog(4, 30);
$pdo->rollBack();
same(3, count($visible(1)), 'An outer rollback also removes the observation');
same(0, $observe(1, 1), 'Rolled-back native price is not recovered');

$pdo->beginTransaction();
$pdo->exec("UPDATE $native SET price = 30 WHERE rowid = 1");
$db->failAppend = true;
same(0, $trigger->runTrigger('PRODUCT_BUYPRICE_MODIFY', $product, $user, $langs, $conf), 'Journal failure must not block the native purchase');
$coreLog(4, 30);
$pdo->commit();
$db->failAppend = false;
same(3, count($visible(1)), 'Journal failure advances no checkpoint');
same(1, $observe(1, 1), 'Recover a committed purchase after a journal failure');
same(0, $observe(1, 1), 'Recovered purchase stays unique');

$pdo->exec("UPDATE $native SET price = 25 WHERE rowid = 1");
same(1, $observe(1, 1), 'Direct SQL change recovered from the live snapshot');
same('scan', $visible(1)[4]['origin'], 'Unknown source stays unknown');
same(null, $visible(1)[4]['fk_user_author'], 'Rattrapage does not claim authorship');
same(0, $observe(1, 1), 'Direct SQL observation remains unique');

$pdo->beginTransaction();
$pdo->exec("INSERT INTO $native VALUES (4, 1, 42, 7, 12, 1, NULL, NULL)");
$coreLog(5, 12, 4);
$product->product_fourn_price_id = 4;
$trigger->runTrigger('SUPPLIER_PRODUCT_BUYPRICE_CREATE', $product, $user, $langs, $conf);
$trigger->runTrigger('PRODUCT_BUYPRICE_CREATE', $product, $user, $langs, $conf);
$pdo->commit();
same(0, $observe(1, 4), 'Create log written before trigger is not replayed');
same(array('create'), array_column($visible(4), 'event_type'), 'Creation recorded once');

$pdo->beginTransaction();
// The reused object points to row 4, while the native delete receives row 1.
$trigger->runTrigger('PRODUCT_BUYPRICE_DELETE', $product, $user, $langs, $conf);
$pdo->exec("DELETE FROM $native WHERE rowid = 1");
$pdo->commit();
same(1, $observe(1, 1), 'Missing known row produces one deletion');
same(0, $observe(1, 1), 'Repeated deletion scan is idempotent');
same('delete', $visible(1)[5]['event_type'], 'Deletion keeps the last snapshot');
same(array('create'), array_column($visible(4), 'event_type'), 'A stale trigger object cannot delete a different tariff');

$pdo->exec("UPDATE $native SET price = 1 WHERE rowid = 3");
same(1, $observe(1, 3), 'A rise from zero is recorded');
same(0.0, DynamicPricesSupplierJournal::decodeSnapshot($visible(3)[0]['old_snapshot'])['amount'], 'Previous zero is distinct from a missing price');

$pdo->exec("UPDATE $native SET price = 100, quantity = 2, multicurrency_price = 200, multicurrency_code = 'USD' WHERE rowid = 3");
same(1, $observe(1, 3), 'Quantity and currency changes are journaled');
same('change', $visible(3)[1]['event_type'], 'Direction is unavailable across currencies');
same(100.0, DynamicPricesSupplierJournal::unitPrice(DynamicPricesSupplierJournal::decodeSnapshot($visible(3)[1]['new_snapshot'])), 'Unit price uses original currency and quantity');
same(0, $observe(1, 3), 'Multicurrency observation is idempotent');

// Native purchase form: add_fournisseur inserts an empty row, then update_buyprice
// emits MODIFY before recording the first core log. The previous value is unknown.
$pdo->beginTransaction();
$pdo->exec("INSERT INTO $native VALUES (5, 1, 42, 7, 0, 1, NULL, NULL)");
$pdo->exec("UPDATE $native SET price = 14 WHERE rowid = 5");
$product->product_fourn_price_id = 5;
$trigger->runTrigger('PRODUCT_BUYPRICE_MODIFY', $product, $user, $langs, $conf);
$coreLog(6, 14, 5);
$pdo->commit();
same(0, $observe(1, 5), 'The first native log does not duplicate the first observation');
same(array('initial'), array_column($visible(5), 'event_type'), 'Native form creates a visible first observation');
same(null, $visible(5)[0]['old_snapshot'], 'Missing before-image does not become an artificial zero');

$cron = new Cron_SupplierJournal($db);
$pdo->exec("UPDATE $native SET price = 13 WHERE rowid = 4");
$pdo->exec("UPDATE $native SET price = 999 WHERE rowid = 2");
same(0, $cron->reconcile(), 'Native job runs without a functional-rights dependency');
same(array('create', 'increase'), array_column($visible(4), 'event_type'), 'Job reconciles local rows');
same(array(), $visible(2), 'Job leaves another entity untouched');
same(0, $cron->reconcile(), 'The job can run twice');
same(2, count($visible(4)), 'Running the job twice leaves event count unchanged');
$db->failAppend = true;
$pdo->exec("UPDATE $native SET price = 15 WHERE rowid = 4");
same(1, $cron->reconcile(), 'Cron reports a journal write failure');
same(2, count($visible(4)), 'Cron rolls back the failed write');
$db->failAppend = false;
same(0, $cron->reconcile(), 'Next cron pass can retry the failed observation');
same(3, count($visible(4)), 'The retried observation is unique');

echo 'Supplier price journal tests passed ('.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).")\n";
