<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr> */

// Disposable SQL fixture. Dolibarr accounts, templates, translations and mail
// transport are simulated. No real address is used and no message leaves this process.
if (PHP_SAPI !== 'cli') {
	exit(1);
}
define('MAIN_DB_PREFIX', 'test_dp_digest_long_prefix_');
if (!defined('LOG_ERR')) {
	define('LOG_ERR', 3);
}
define('DOL_DOCUMENT_ROOT', sys_get_temp_dir().'/dp-digest-'.bin2hex(random_bytes(6)));
$includes = array('/user/class/user.class.php', '/core/class/CMailFile.class.php');
foreach ($includes as $include) {
	if (!is_dir(dirname(DOL_DOCUMENT_ROOT.$include))) {
		mkdir(dirname(DOL_DOCUMENT_ROOT.$include), 0700, true);
	}
	file_put_contents(DOL_DOCUMENT_ROOT.$include, '<?php');
}
register_shutdown_function(static function () use ($includes) {
	if (is_dir(DOL_DOCUMENT_ROOT.'/entity2/temp')) {
		rmdir(DOL_DOCUMENT_ROOT.'/entity2/temp');
		rmdir(DOL_DOCUMENT_ROOT.'/entity2');
	}
	foreach ($includes as $include) {
		unlink(DOL_DOCUMENT_ROOT.$include);
	}
	foreach (array('/user/class', '/user', '/core/class', '/core', '') as $dir) {
		rmdir(DOL_DOCUMENT_ROOT.$dir);
	}
});

class DoliDB
{
	public bool $available = true;

	public function __construct(public PDO $pdo, private bool $sqlite)
	{
	}
	public function query(string $sql)
	{
		if ($this->sqlite && (strpos($sql, 'SELECT GET_LOCK(') === 0 || strpos($sql, 'SELECT RELEASE_LOCK(') === 0)) {
			$sql = 'SELECT '.(int) $this->available.' AS acquired';
		}
		return $this->pdo->query($sql);
	}
	public function fetch_object(PDOStatement $stmt) { return $stmt->fetch(PDO::FETCH_OBJ); }
	public function free(PDOStatement $stmt) { $stmt->closeCursor(); }
	public function begin(): bool { return $this->pdo->beginTransaction(); }
	public function commit(): bool { return $this->pdo->commit(); }
	public function rollback(): bool { return $this->pdo->rollBack(); }
	public function last_insert_id(string $table): string { return $this->pdo->lastInsertId(); }
	public function idate(int $timestamp): string { return gmdate('Y-m-d H:i:s', $timestamp); }
	public function jdate(string $date): int { return (int) strtotime($date.' UTC'); }
	public function escape(string $str): string { return substr($this->pdo->quote($str), 1, -1); }
}

class Translate
{
	public function load(string $catalog): void {}
	public function setDefaultLang(string $lang): void {}
	public function getDefaultLang(): string { return 'en_US'; }
	public function trans(string $key, ...$args): string { return $key.' '.implode(' ', $args); }
	public function transnoentities(string $key, ...$args): string { return $this->trans($key, ...$args); }
}

class User
{
	public static array $denied = array();
	public int $id;
	public int $statut = 1;
	public int $socid = 0;
	public int $datestartvalidity = 0;
	public int $dateendvalidity = 0;
	public string $email;

	public function fetch(int $id): int
	{
		$this->id = $id;
		$this->email = ($id === 19 ? 17 : $id).'@example.invalid';
		return 1;
	}
	public function loadRights(string $module, int $force): void {}
	public function hasRight(string $module, string $object, string $permission = ''): bool
	{
		return !in_array($this->id, self::$denied, true);
	}
}

class CMailFile
{
	public static array $calls = array();
	public static array $answers = array();
	public string $error = '';
	public string $sendmode = 'smtps';
	public object $smtps;

	public function __construct(private string $subject, private string $to, string $from, private string $body, array $files = array(),
		array $mimes = array(), array $names = array(), string $cc = '', string $bcc = '', int $receipt = 0, private int $html = 0,
		string $errorsTo = '', string $css = '', string $trackId = '', string $headers = '', string $context = '', string $replyTo = '', private string $uploadDir = '')
	{
	}
	public function sendfile(): bool
	{
		self::$calls[] = array($this->to, $this->subject, $this->body, $this->html, $this->uploadDir);
		$code = array_shift(self::$answers) ?? '250';
		$this->smtps = (object) array('lastretval' => $code);
		return $code === '250';
	}
}

function isModEnabled(string $module): bool { return in_array($module, array('dynamicsprices', 'cron'), true); }
function getDolGlobalString(string $code): string { return $GLOBALS['settings'][$code] ?? ''; }
function isValidEmail(string $address): bool { return filter_var($address, FILTER_VALIDATE_EMAIL) !== false; }
function dol_now(): int { return $GLOBALS['now']; }
function dol_syslog(string $message, int $level): void {}
function dol_buildpath(string $path, int $type): string { return 'https://dolibarr.example.invalid'.$path; }
function dol_print_date(int $value, string $format, string $zone, Translate $langs): string { return gmdate('Y-m-d H:i', $value); }
function dol_strlen(string $str): int { return strlen($str); }
function dol_htmlentitiesbr_decode(string $str): string { return html_entity_decode($str); }
function dol_escape_htmltag(string $str): string { return htmlspecialchars($str, ENT_QUOTES, 'UTF-8'); }
function dol_htmlwithnojs(string $str, int $noSandbox): string { return $str; }
function dol_mkdir(string $dir): int { return is_dir($dir) ? 0 : (mkdir($dir, 0700, true) ? 1 : -1); }
function dol_string_nohtmltag(string $str): string { return strip_tags($str); }
function price2num($value, string $mode): float { return (float) $value; }
function same($expected, $actual, string $message): void
{
	if ($expected !== $actual) {
		throw new RuntimeException($message.' expected '.var_export($expected, true).', got '.var_export($actual, true));
	}
}

require_once __DIR__.'/../class/cron_dailydigest.class.php';

$dsn = getenv('SUPPLIER_JOURNAL_TEST_DSN') ?: 'sqlite::memory:';
$sqlite = $dsn === 'sqlite::memory:';
if (!$sqlite && !preg_match('/^mysql:host=(?:localhost|127\.0\.0\.1);port=[0-9]+;dbname=dynamicprices_test$/D', $dsn)) {
	throw new RuntimeException('Use a disposable local database named dynamicprices_test');
}
$pdo = new PDO($dsn, getenv('SUPPLIER_JOURNAL_TEST_USER') ?: null, getenv('SUPPLIER_JOURNAL_TEST_PASSWORD') ?: null,
	array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$db = new DoliDB($pdo, $sqlite);
$langs = new Translate();
$conf = (object) array('entity' => 1);
$journal = MAIN_DB_PREFIX.DynamicPricesSupplierJournal::TABLE;
$report = MAIN_DB_PREFIX.DynamicPricesDailyDigest::REPORT;
$events = MAIN_DB_PREFIX.DynamicPricesDailyDigest::EVENT;
$delivery = MAIN_DB_PREFIX.DynamicPricesDailyDigest::DELIVERY;
$proposals = MAIN_DB_PREFIX.'dynamicprices_sale_proposal';
$users = MAIN_DB_PREFIX.'user';
$products = MAIN_DB_PREFIX.'product';
$suppliers = MAIN_DB_PREFIX.'societe';
$templates = MAIN_DB_PREFIX.'c_email_templates';

foreach (array('dynamicprices_supplier_price_log', 'dynamicprices_sale_proposal', 'dynamicprices_digest',
	'dynamicprices_digest_delivery', 'dynamicprices_digest_event') as $table) {
	foreach (array('.sql', '.key.sql') as $suffix) {
		$sql = str_replace('llx_', MAIN_DB_PREFIX, file_get_contents(__DIR__.'/../sql/llx_'.$table.$suffix));
		if ($sqlite) {
			$sql = str_ireplace(array('bigint AUTO_INCREMENT PRIMARY KEY', 'integer AUTO_INCREMENT PRIMARY KEY', ' ENGINE=InnoDB'),
				array('integer PRIMARY KEY', 'integer PRIMARY KEY', ''), $sql);
			$sql = preg_replace('/ALTER TABLE (\w+) ADD (UNIQUE )?INDEX (\w+) /', 'CREATE ${2}INDEX $3 ON $1 ', $sql);
		}
		foreach (explode(';', $sql) as $statement) {
			if (trim($statement) !== '') {
				$pdo->exec($statement);
			}
		}
	}
}
$pdo->exec("CREATE TABLE $users (rowid integer PRIMARY KEY, entity integer)");
$pdo->exec("CREATE TABLE $products (rowid integer PRIMARY KEY, entity integer, ref varchar(40))");
$pdo->exec("CREATE TABLE $suppliers (rowid integer PRIMARY KEY, entity integer)");
$pdo->exec("CREATE TABLE $templates (rowid integer PRIMARY KEY, entity integer, type_template varchar(32), active integer, private integer, lang varchar(6), topic varchar(255), content text, label varchar(255), defaultfortype integer)");
$pdo->exec("INSERT INTO $templates VALUES (1,1,'dynamicsprices',1,0,'en_US','Daily report','Hello __DYNAMICPRICES_DIGEST__','Custom text',0)");
$pdo->exec("INSERT INTO $users VALUES (17,1), (18,1), (19,1), (20,2)");
$pdo->exec("INSERT INTO $products VALUES (41,1,'PRODUCT-41'), (42,2,'OTHER-ENTITY')");
$pdo->exec("INSERT INTO $suppliers VALUES (71,1), (72,2)");

$record = static function (int $id, int $entity, string $date, string $type, float $before, float $after) use ($pdo, $journal): void {
	$snapshot = static fn (float $p): string => json_encode(array('amount' => $p, 'quantity' => 1, 'currency' => '', 'foreign' => null));
	$sql = "INSERT INTO $journal (rowid, entity, fk_supplier_price, fk_product, fk_soc, revision, event_type, origin, date_event, date_creation, old_snapshot, new_snapshot) VALUES (?, ?, ?, ?, ?, 1, ?, 'scan', ?, ?, ?, ?)";
	$pdo->prepare($sql)->execute(array($id, $entity, $id, $entity === 1 ? 41 : 42, $entity === 1 ? 71 : 72, $type, $date, $date, $snapshot($before), $snapshot($after)));
};
$record(1, 1, '2026-03-29 05:30:00', 'increase', 100, 105);
$record(2, 1, '2026-03-29 05:32:00', 'decrease', 100, 95);
$record(3, 1, '2026-03-29 05:34:00', 'increase', 0, 100);
$record(4, 1, '2026-03-29 05:36:00', 'baseline', 0, 100);
$record(5, 2, '2026-03-29 05:38:00', 'increase', 100, 150);
$pdo->exec("INSERT INTO $proposals (entity, fk_product, fingerprint, status, snapshot, date_creation, fk_user_creat) VALUES (1,41,'test','pending','{}','2026-03-28 12:00:00',17)");

$input = array_replace(DynamicPricesDailyDigest::defaults(), array(
	'enabled' => true, 'time' => '08:00', 'timezone' => 'Europe/Paris', 'template' => 1, 'recipients' => array(17, 18, 19, 20),
));
$settings = array(DynamicPricesDailyDigest::SETTING => json_encode($input), 'MAIN_MAIL_EMAIL_FROM' => 'dolibarr@example.invalid');
$job = new Cron_DailyDigest($db);
$now = (int) strtotime('2026-03-29 05:59:00 UTC');
same(null, DynamicPricesDailyDigest::window($now, $input, null), 'First run waits for local send time');
same(0, $job->sendDailyDigest(), 'No delivery before 08:00 local');
same(0, count(CMailFile::$calls), 'Nothing sent early');
$now += 60;
$window = DynamicPricesDailyDigest::window($now, $input, null);
same(23 * 3600, $window['end'] - $window['start'], 'Cutoff follows the spring DST transition');
CMailFile::$answers = array('250', '451');
same(1, $job->sendDailyDigest(), 'Partial SMTP failure is reported');
same(array('sent', 'failed', 'skipped'), $pdo->query("SELECT status FROM $delivery ORDER BY rowid")->fetchAll(PDO::FETCH_COLUMN),
	'Shared address is deduplicated and another entity is excluded');
same(3, (int) $pdo->query("SELECT COUNT(*) FROM $events")->fetchColumn(), 'Only reportable observations in the entity are captured');
same(true, str_contains(CMailFile::$calls[0][2], 'DynamicPricesDigestSignals 1 1 1'), 'Thresholds and zero comparison are summarized');
same(true, str_contains(CMailFile::$calls[0][2], 'DynamicPricesDigestPending 1'), 'Pending sales are summarized');
same(false, str_contains(CMailFile::$calls[0][2], 'OTHER-ENTITY'), 'Other entity is absent from mail');
same(1, $job->sendDailyDigest(), 'Backoff keeps failure visible without an early retry');
same(2, count(CMailFile::$calls), 'An immediate replay sends nothing');

$record(6, 1, '2026-03-29 05:50:00', 'increase', 100, 150);
$now += 900;
same(1, $job->sendDailyDigest(), 'Skipped destination stays visible in the completed run');
same(CMailFile::$calls[1], CMailFile::$calls[2], 'Only failed recipient is retried with exactly the original message');
same(false, str_contains(CMailFile::$calls[2][2], 'DynamicPricesDigestChanges 4'), 'Late observation does not change the prepared report');
same(0, $job->sendDailyDigest(), 'Completed daily window is not reopened');

$input['recipients'] = array(17, 18);
$settings[DynamicPricesDailyDigest::SETTING] = json_encode($input);
$now = (int) strtotime('2026-04-02 07:00:00 UTC');
CMailFile::$answers = array('250', ''); // An ambiguous outcome must not be sent again.
same(1, $job->sendDailyDigest(), 'Uncertain delivery is reported');
same(1, (int) $pdo->query("SELECT COUNT(*) FROM $delivery WHERE status='uncertain'")->fetchColumn(), 'Unknown delivery is recorded');
same(2, (int) $pdo->query("SELECT COUNT(*) FROM $report")->fetchColumn(), 'Missed days are grouped into one window');
same(4, (int) $pdo->query("SELECT COUNT(*) FROM $events")->fetchColumn(), 'Late observation appears in the next report');
same(0, $job->sendDailyDigest(), 'Uncertain outcome is not automatically replayed');
same(5, count(CMailFile::$calls), 'Exactly five transport calls across both windows and one retry');

$pdo->exec("UPDATE $proposals SET status='approved' WHERE entity=1");
$now += 86400;
same(0, $job->sendDailyDigest(), 'Empty digest skipped by default');
same(5, count(CMailFile::$calls), 'No mail for empty digest');
$input['empty'] = true;
$input['recipients'] = array(17, 18);
$settings[DynamicPricesDailyDigest::SETTING] = json_encode($input);
User::$denied = array(18);
$now += 86400;
same(1, $job->sendDailyDigest(), 'Configured empty digest skips recipient after access is revoked');
same(6, count(CMailFile::$calls), 'Only authorized recipient receives the empty digest');

$conf->entity = 2;
$input['template'] = 1;
$input['recipients'] = array(20);
$input['empty'] = false;
$settings[DynamicPricesDailyDigest::SETTING] = json_encode($input);
$now = (int) strtotime('2026-03-29 06:00:00 UTC');
same(1, $job->sendDailyDigest(), 'A template from another entity is refused');
$input['template'] = 0;
$settings[DynamicPricesDailyDigest::SETTING] = json_encode($input);
same(1, $job->sendDailyDigest(), 'A missing default never falls back to another entity');
$pdo->prepare("INSERT INTO $templates VALUES (2,2,'dynamicsprices',1,0,'en_US','__DYNAMICPRICES_TITLE__',?,'Default HTML',1)")
	->execute(array(file_get_contents(__DIR__.'/../core/templates/daily_digest.html')));
$pdo->exec("UPDATE $products SET ref='OTHER-ENTITY <b> & price' WHERE rowid=42");
$settings[DynamicPricesDailyDigest::SETTING] = json_encode($input);
if ($sqlite) {
	$db->available = false;
} else {
	$other = new PDO($dsn, getenv('SUPPLIER_JOURNAL_TEST_USER'), getenv('SUPPLIER_JOURNAL_TEST_PASSWORD'));
	$lock = "SHA2(CONCAT(DATABASE(), ':".MAIN_DB_PREFIX."dp_digest:', 2), 256)";
	same('1', (string) $other->query("SELECT GET_LOCK($lock, 0)")->fetchColumn(), 'A second database connection gets the digest lock');
}
same(0, $job->sendDailyDigest(), 'An overlapping run returns without claiming deliveries');
same(6, count(CMailFile::$calls), 'A locked report cannot send');
if ($sqlite) {
	$db->available = true;
} else {
	$other->query("SELECT RELEASE_LOCK($lock)")->closeCursor();
}
$settings['MAIN_MAIL_ADD_INLINE_IMAGES_IF_DATA'] = '1';
$conf->dynamicsprices = (object) array('multidir_output' => array(2 => DOL_DOCUMENT_ROOT.'/entity2'));
same(0, $job->sendDailyDigest(), 'Entity 2 can send its own report for the same day');
same('20@example.invalid', CMailFile::$calls[6][0], 'Only the recipient of entity 2 receives its digest');
same(true, str_contains(CMailFile::$calls[6][2], 'OTHER-ENTITY'), 'Its own product appears in its digest');
same(false, str_contains(CMailFile::$calls[6][2], 'PRODUCT-41'), 'Entity 1 data is excluded');
same(0, CMailFile::$calls[0][3], 'Existing custom text remains plain text');
same(1, CMailFile::$calls[6][3], 'The default newsletter is sent as HTML');
same(true, str_contains(CMailFile::$calls[6][2], 'max-width:900px'), 'Newsletter keeps its requested maximum width');
same(true, str_contains(CMailFile::$calls[6][2], 'OTHER-ENTITY &lt;b&gt; &amp; price'), 'Product references are escaped before HTML rendering');
same(true, str_contains(CMailFile::$calls[6][2], 'src="data:image/png;base64,'.base64_encode(file_get_contents(__DIR__.'/../img/logo.png')).'"'), 'The module logo is passed to the native MIME converter');
same(DOL_DOCUMENT_ROOT.'/entity2/temp', CMailFile::$calls[6][4], 'The MIME converter uses the recipient entity temporary directory');
same(false, str_contains(CMailFile::$calls[6][2], '__DYNAMICPRICES_'), 'Newsletter placeholders are fully expanded');
same(0, $job->sendDailyDigest(), 'A replay of the HTML report completes without delivery');
same(7, count(CMailFile::$calls), 'HTML report is sent once');
same(null, DynamicPricesDailyDigest::validate(array_replace($input, array('time' => '24:00'))), 'Invalid schedule rejected');
same(null, DynamicPricesDailyDigest::validate(array_replace($input, array('recipients' => array('17,18')))), 'Invalid recipient ID rejected');
same('failed', Cron_DailyDigest::mailOutcome(false, '', true, true), 'Definitive socket connection failure is retryable');
same('uncertain', Cron_DailyDigest::mailOutcome(true, '', true), 'A success without SMTP acknowledgement is ambiguous');

print "Daily price digest tests passed (".$pdo->getAttribute(PDO::ATTR_DRIVER_NAME).", simulated mail).\n";
