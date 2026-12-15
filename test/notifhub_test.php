<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

if (PHP_SAPI !== 'cli') {
	exit(1);
}

define('MAIN_DB_PREFIX', 'test_dp_notifhub_');
define('DOL_DOCUMENT_ROOT', sys_get_temp_dir().'/dp-notifhub-'.bin2hex(random_bytes(6)));
$includes = array('/user/class/user.class.php', '/core/class/commonobject.class.php');
foreach ($includes as $include) {
	mkdir(dirname(DOL_DOCUMENT_ROOT.$include), 0700, true);
	file_put_contents(DOL_DOCUMENT_ROOT.$include, '<?php');
}
register_shutdown_function(static function () use ($includes) {
	foreach ($includes as $include) {
		unlink(DOL_DOCUMENT_ROOT.$include);
		rmdir(dirname(DOL_DOCUMENT_ROOT.$include));
	}
	foreach (array('/user', '/core', '') as $dir) {
		rmdir(DOL_DOCUMENT_ROOT.$dir);
	}
});

class CommonObject { public DoliDB $db; }
class DoliDB
{
	public int $failFor = 0;
	public int $attempts = 0;

	public function __construct(public PDO $pdo, private bool $sqlite)
	{
	}
	public function query(string $sql)
	{
		if (strpos($sql, 'INSERT INTO '.MAIN_DB_PREFIX.'notifhub_notification') === 0 && ++$this->attempts === $this->failFor) {
			return false;
		}
		return $this->pdo->query($this->sqlite ? str_replace(' FOR UPDATE', '', $sql) : $sql);
	}
	public function fetch_object(PDOStatement $stmt) { return $stmt->fetch(PDO::FETCH_OBJ); }
	public function free(PDOStatement $stmt): void { $stmt->closeCursor(); }
	public function begin(): bool { return $this->pdo->beginTransaction(); }
	public function commit(): bool { return $this->pdo->commit(); }
	public function rollback(): bool { return $this->pdo->rollBack(); }
	public function idate(int $timestamp): string { return gmdate('Y-m-d H:i:s', $timestamp); }
	public function escape(string $str): string { return substr($this->pdo->quote($str), 1, -1); }
	public function plimit(int $limit, int $offset): string { return " LIMIT $limit OFFSET $offset"; }
	public function lasterror(): string { return 'simulated failure'; }
	public function last_insert_id(string $table): string { return $this->pdo->lastInsertId(); }
}

class User
{
	public int $id;
	public int $statut = 1;
	public int $socid = 0;
	public int $datestartvalidity = 0;
	public int $dateendvalidity = 0;

	public function fetch(int $id): int
	{
		$this->id = $id;
		return 1;
	}
	public function loadRights(string $module, int $force): void {}
	public function hasRight(string $module, string $object, string $permission = ''): bool
	{
		return $this->id !== 13;
	}
}

function isModEnabled(string $module): bool { return $GLOBALS['modules'][$module] ?? false; }
function getDolGlobalString(string $code): string { return $GLOBALS['settings'][$GLOBALS['conf']->entity][$code] ?? ''; }
function dol_now(): int { return 1767268800; }
function dol_syslog(string $message, int $level): void {}
function price2num($value, string $mode): float { return (float) $value; }
function dol_buildpath(string $path, int $type): string { return '/custom'.$path; }
function dol_include_once(string $path): int
{
	$GLOBALS['includesCalled']++;
	if (!isModEnabled('notifhub') || $GLOBALS['apiMissing']) {
		return 0;
	}
	if ($GLOBALS['apiPath'] !== false) {
		require_once $GLOBALS['apiPath'].substr($path, strlen('/notifhub'));
	}
	return 1;
}

function checkSame($expected, $actual, string $message): void
{
	if ($expected !== $actual) {
		throw new RuntimeException($message.' expected '.var_export($expected, true).', got '.var_export($actual, true));
	}
}

require_once __DIR__.'/../class/cron_notifhub.class.php';

$dsn = getenv('SUPPLIER_JOURNAL_TEST_DSN') ?: 'sqlite::memory:';
$sqlite = $dsn === 'sqlite::memory:';
if (!$sqlite && !preg_match('/^mysql:host=(?:localhost|127\.0\.0\.1);port=[0-9]+;dbname=dynamicprices_test$/D', $dsn)) {
	throw new RuntimeException('Use a disposable local database named dynamicprices_test');
}
$pdo = new PDO($dsn, getenv('SUPPLIER_JOURNAL_TEST_USER') ?: null, getenv('SUPPLIER_JOURNAL_TEST_PASSWORD') ?: null,
	array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$db = new DoliDB($pdo, $sqlite);
$cron = new Cron_NotifHub($db);
$conf = (object) array('entity' => 1);
$langs = new class {
	public function load(string $catalog): void {}
	public function transnoentities(string $key): string { return $key; }
	public function trans(string $key, int $count = 0): string { return $key.' '.$count; }
};
$modules = array('dynamicsprices' => true, 'cron' => true);
$settings = array();
$apiPath = getenv('NOTIFHUB_TEST_MODULE');
$apiMissing = false;
$includesCalled = 0;

$journal = MAIN_DB_PREFIX.DynamicPricesSupplierJournal::TABLE;
$ledger = MAIN_DB_PREFIX.'dynamicprices_notifhub_event';
$notifications = MAIN_DB_PREFIX.'notifhub_notification';
$users = MAIN_DB_PREFIX.'user';
foreach (array('dynamicprices_supplier_price_log', 'dynamicprices_notifhub_event') as $table) {
	$ddl = file_get_contents(__DIR__.'/../sql/llx_'.$table.'.sql');
	$ddl = str_replace('llx_', MAIN_DB_PREFIX, $ddl);
	if ($sqlite) {
		$ddl = str_ireplace(array('bigint AUTO_INCREMENT PRIMARY KEY', ' ENGINE=InnoDB'), array('integer PRIMARY KEY', ''), $ddl);
	}
	$pdo->exec($ddl);
}
$pdo->exec("CREATE TABLE $users (rowid integer PRIMARY KEY, entity integer)");
$pdo->exec("INSERT INTO $users VALUES (11,1), (12,1), (13,1), (21,2)");
$changes = $pdo->prepare("INSERT INTO $journal (rowid, entity, fk_supplier_price, fk_product, fk_soc, revision, event_type, origin, date_event, date_creation, old_snapshot, new_snapshot) VALUES (?, ?, 41, 51, 61, ?, ?, ?, '2026-01-01 11:00:00', '2026-01-01 11:00:00', ?, ?)");
$snapshot = static fn (int $amount): string => json_encode(array('amount' => $amount, 'quantity' => 1, 'currency' => '', 'foreign' => null), JSON_THROW_ON_ERROR);
$changes->execute(array(1, 1, 1, 'increase', 'dolibarr', $snapshot(100), $snapshot(200)));
$floor = $cron->lastEventId(1);
checkSame(1, $floor, 'Activation checkpoints only the existing journal');
$changes->execute(array(2, 1, 2, 'increase', 'dolibarr', $snapshot(100), $snapshot(120)));
$changes->execute(array(3, 1, 3, 'decrease', 'native_log', $snapshot(100), $snapshot(70)));
$changes->execute(array(4, 1, 4, 'change', 'scan', $snapshot(0), $snapshot(10)));
$changes->execute(array(5, 1, 5, 'increase', 'dolibarr', $snapshot(100), $snapshot(101)));
$changes->execute(array(6, 1, 6, 'create', 'dolibarr', null, $snapshot(100)));
$changes->execute(array(7, 1, 7, 'delete', 'scan', $snapshot(100), null));
$changes->execute(array(8, 1, 8, 'baseline', 'scan', null, $snapshot(100)));
$changes->execute(array(9, 1, 9, 'checkpoint', 'native_log', null, $snapshot(100)));
$changes->execute(array(10, 2, 1, 'increase', 'dolibarr', $snapshot(100), $snapshot(200)));

$configure = static function (string $mode, array $ids, int $after) use (&$settings, $conf): void {
	$settings[$conf->entity][Cron_NotifHub::SETTING] = json_encode(Cron_NotifHub::validate($mode, $ids, $after), JSON_THROW_ON_ERROR);
};
checkSame(null, Cron_NotifHub::validate('invalid', array(11), $floor), 'Unknown mode rejected');
checkSame(null, Cron_NotifHub::validate('all', array(0), $floor), 'Broadcast rejected');
checkSame(null, Cron_NotifHub::validate('all', array(), $floor), 'Empty audience rejected');
checkSame('off', Cron_NotifHub::current()['mode'], 'Defaults to off');
$configure('all', array(11), $floor);
checkSame(0, $cron->sendNotifications(), 'Job succeeds without NotifHub or its table');
$modules['notifhub'] = false;
checkSame(0, $cron->sendNotifications(), 'Job succeeds when NotifHub is disabled');
checkSame(0, $includesCalled, 'Optional API was not loaded');
checkSame(10, (int) $pdo->query("SELECT COUNT(*) FROM $journal")->fetchColumn(), 'Journal remains intact');

$modules['notifhub'] = true;
$apiMissing = true;
checkSame(-1, $cron->sendNotifications(), 'An active module with no API gets a diagnostic');
$apiMissing = false;
if ($apiPath !== false) {
	$ddl = str_replace('llx_', MAIN_DB_PREFIX, file_get_contents($apiPath.'/sql/llx_notifhub_notification.sql'));
	if ($sqlite) {
		$ddl = str_replace(array('INT          NOT NULL AUTO_INCREMENT', ' ON UPDATE CURRENT_TIMESTAMP', ' ENGINE=InnoDB'),
			array('INTEGER      NOT NULL', '', ''), $ddl);
	}
	$pdo->exec($ddl);
} else {
	// Optional CI fixture for the API's transaction, targeting and return value.
	$identity = $sqlite ? 'integer PRIMARY KEY' : 'integer AUTO_INCREMENT PRIMARY KEY';
	$pdo->exec("CREATE TABLE $notifications (rowid $identity, entity integer, fk_user_target integer, message varchar(255), type varchar(32), url varchar(255))");
	class NotifHubApi
	{
		public static function push(DoliDB $db, string $source, string $type, string $title, string $message, string $url, int $target): int
		{
			global $conf;

			$table = MAIN_DB_PREFIX.'notifhub_notification';
			$sql = "INSERT INTO $table (entity, fk_user_target, message, type, url) VALUES (".(int) $conf->entity.", ".$target.", '".$db->escape($message)."', '".$db->escape($type)."', '".$db->escape($url)."')";
			return $db->query($sql) ? (int) $db->last_insert_id($table) : -1;
		}
	}
}

$results = static fn (): array => $pdo->query("SELECT message FROM $notifications ORDER BY rowid")->fetchAll(PDO::FETCH_COLUMN);
$expected = array(
	'off' => array(),
	'anomalies' => array('Anomaly'),
	'significant' => array('Increase', 'Decrease', 'Anomaly'),
	'all' => array('Increase', 'Decrease', 'Anomaly', 'Other', 'Other', 'Other'),
);
foreach ($expected as $mode => $kinds) {
	$pdo->exec("DELETE FROM $ledger");
	$pdo->exec("DELETE FROM $notifications");
	$configure($mode, array('11', 11, 13, 21), $floor);
	checkSame(0, $cron->sendNotifications(), 'First run in '.$mode);
	checkSame(0, $cron->sendNotifications(), 'Second run in '.$mode);
	checkSame(array_map(static fn (string $kind): string => 'DynamicPricesNotifHubEvent'.$kind, $kinds), $results(), 'Selected notifications in '.$mode);
	checkSame(0, (int) $pdo->query("SELECT COUNT(*) FROM $notifications WHERE entity <> 1 OR fk_user_target <> 11")->fetchColumn(), 'Only eligible target in TEST 1');
	if ($mode === 'anomalies') {
		$configure('all', array(11), $floor);
		checkSame(0, $cron->sendNotifications(), 'Changing the level does not replay processed events');
		checkSame(array('DynamicPricesNotifHubEventAnomaly'), $results(), 'Filtered events stay processed');
	}
}

$pdo->exec("DELETE FROM $ledger");
$pdo->exec("DELETE FROM $notifications");
$configure('all', array(11, 12), $floor);
$db->failFor = $db->attempts + 2;
checkSame(-1, $cron->sendNotifications(), 'Failure on second recipient is reported');
checkSame(array(), $results(), 'First recipient is rolled back with the marker');
checkSame(0, (int) $pdo->query("SELECT COUNT(*) FROM $ledger")->fetchColumn(), 'No processed marker survives the failure');
checkSame(0, $cron->sendNotifications(), 'Retry completes');
checkSame(0, $cron->sendNotifications(), 'Retry is repeatable');
checkSame(12, count($results()), 'Exactly one notification per eligible recipient and event');

$conf->entity = 2;
$configure('all', array(21), 0);
checkSame(0, $cron->sendNotifications(), 'Second entity run succeeds');
checkSame(0, $cron->sendNotifications(), 'Second entity replay succeeds');
checkSame(1, (int) $pdo->query("SELECT COUNT(*) FROM $notifications WHERE entity = 2 AND fk_user_target = 21")->fetchColumn(), 'Second entity receives only its event');
checkSame(13, count($results()), 'No duplicate or cross-entity notifications');

if ($apiPath !== false) {
	$reads = MAIN_DB_PREFIX.'notifhub_notification_read';
	$ddl = str_replace('llx_', MAIN_DB_PREFIX, file_get_contents($apiPath.'/sql/llx_notifhub_notification_read.sql'));
	if ($sqlite) {
		$ddl = preg_replace('/INT\s+NOT NULL AUTO_INCREMENT/i', 'INTEGER NOT NULL', $ddl);
		$ddl = str_replace(' ENGINE=InnoDB', '', $ddl);
	}
	$pdo->exec($ddl);
	require_once $apiPath.'/class/notifhubnotification.class.php';
	$bell = new NotifHubNotification($db);
	$viewer = new User();

	$viewer->fetch(21);
	checkSame(1, count($bell->getListForUser($viewer)), 'The native bell returns the target notification in TEST 2');
	$viewer->fetch(11);
	checkSame(array(), $bell->getListForUser($viewer), 'A recipient from TEST 1 sees no notifications in TEST 2');
	$conf->entity = 1;
	$items = $bell->getListForUser($viewer);
	checkSame(6, count($items), 'The native bell returns all six distinct notifications for recipient 11');
	checkSame(array('dynamicsprices'), array_values(array_unique(array_column($items, 'module_source'))), 'The source survives the bell projection');
	checkSame(count($items), count(array_unique(array_column($items, 'id'))), 'The native bell contains no duplicate notifications');
	$viewer->fetch(13);
	checkSame(array(), $bell->getListForUser($viewer), 'Another recipient in TEST 1 sees none of the targeted notifications');
}

echo 'NotifHub tests passed ('.($sqlite ? 'SQLite' : 'MariaDB').', '.($apiPath === false ? 'API fixture' : 'real NotifHub API').").\n";
