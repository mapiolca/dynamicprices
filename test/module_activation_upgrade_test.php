<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit;
}

$phase = $argv[1] ?? '';
$core = realpath((string) getenv('SUPPLIER_JOURNAL_TEST_CORE'));
if (!in_array($phase, array('seed', 'upgrade'), true) || !$core || getenv('GITHUB_ACTIONS') !== 'true') {
	throw new RuntimeException('Run this test only on the disposable Dolibarr installation in CI.');
}

define('NOREQUIRESOC', 1);
require $core.'/master.inc.php';
if ($conf->db->host !== '127.0.0.1' || $conf->db->name !== 'dynamicprices_test' || MAIN_DB_PREFIX !== 'llx_') {
	throw new RuntimeException('Unexpected test database.');
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
require_once DOL_DOCUMENT_ROOT.'/custom/dynamicsprices/core/modules/modDynamicsPrices.class.php';

function checkActivationUpgrade(bool $condition, string $failure): void
{
	if (!$condition) {
		throw new RuntimeException($failure);
	}
}

function activationQuery(string $sql)
{
	global $db;

	$result = $db->query($sql);
	if (!$result) {
		throw new RuntimeException('Fixture query failed: '.$db->lasterror());
	}
	return $result;
}

function readActivationSchedule(): array
{
	global $db;

	$result = activationQuery('SELECT rowid, entity, status, frequency, unitfrequency FROM '.MAIN_DB_PREFIX."cronjob WHERE module_name = 'dynamicsprices' AND methodename = 'updatePrices'");
	$schedule = $db->fetch_array($result);
	checkActivationUpgrade($db->num_rows($result) === 1 && is_array($schedule), 'The sales recalculation must have one global job.');
	return $schedule;
}

const ACTIVATION_ENTITIES = array(1, 2);
$user = new User($db);
activationQuery('INSERT IGNORE INTO '.MAIN_DB_PREFIX."user (rowid, login, entity, admin, statut) VALUES (93001, 'dynamicprices-ci', 0, 0, 1)");
checkActivationUpgrade($user->fetch(93001) > 0, 'Cannot load the fixture user.');

if ($phase === 'seed') {
	foreach (ACTIVATION_ENTITIES as $entity) {
		$conf->setEntityValues($db, $entity);
		$module = new modDynamicsPrices($db);
		checkActivationUpgrade($module->version === '3.0.4' && $module->init() === 1, 'Cannot activate DynamicPrices 3.0.4 in entity '.$entity.': '.$module->error);
		dolibarr_set_const($db, 'DYNAMICPRICES_COST_ENABLE', '0', 'yesno', 1, '', $entity);
		// The native setter deletes the row when passed an empty string. Preserve an explicit blank in the fixture.
		activationQuery('UPDATE '.MAIN_DB_PREFIX."const SET value = '' WHERE name = 'DYNAMICPRICES_COST_SOURCE_PRIORITY' AND entity = ".$entity);
		activationQuery('INSERT INTO '.MAIN_DB_PREFIX.'user_rights (entity, fk_user, fk_id) VALUES ('.$entity.', 93001, 45000201)');
		activationQuery('INSERT INTO '.MAIN_DB_PREFIX."c_email_templates (entity, module, type_template, label, defaultfortype, topic, content, datec) VALUES (".$entity.", 'dynamicsprices', 'dynamicsprices', 'Recette ".$entity."', 1, 'Sujet existant', 'Corps existant', NOW())");
	}
	readActivationSchedule();
	activationQuery('UPDATE '.MAIN_DB_PREFIX."cronjob SET status = 0, frequency = 9, unitfrequency = '3600' WHERE module_name = 'dynamicsprices' AND methodename = 'updatePrices'");
	print "Activated 3.0.4 and configured two entities.\n";
	exit;
}

$schedule = readActivationSchedule();
checkActivationUpgrade((int) $schedule['status'] === 0 && (int) $schedule['frequency'] === 9 && (int) $schedule['unitfrequency'] === 3600, 'The fixture schedule must differ from its default.');
for ($run = 1; $run <= 2; $run++) {
	foreach (ACTIVATION_ENTITIES as $entity) {
		$conf->setEntityValues($db, $entity);
		$module = new modDynamicsPrices($db);
		checkActivationUpgrade($module->remove('newboxdefonly') === 1 && !isModEnabled('dynamicsprices'), 'Cannot unload DynamicPrices in entity '.$entity.': '.$module->error);
		$module = new modDynamicsPrices($db);
		checkActivationUpgrade($module->init() === 1 && isModEnabled('dynamicsprices'), 'Cannot reload DynamicPrices in entity '.$entity.': '.$module->error);

		$conf->setValues($db);
		checkActivationUpgrade(getDolGlobalString('DYNAMICPRICES_COST_ENABLE', 'missing') === '0', 'A disabled setting was reset.');
		checkActivationUpgrade(getDolGlobalString('DYNAMICPRICES_COST_SOURCE_PRIORITY', 'missing') === '', 'An empty setting was reset.');
		$existing = activationQuery('SELECT label, topic, content FROM '.MAIN_DB_PREFIX."c_email_templates WHERE entity = ".$entity." AND type_template = 'dynamicsprices'");
		$row = $db->fetch_object($existing);
		checkActivationUpgrade($db->num_rows($existing) === 1 && is_object($row) && $row->label === 'Recette '.$entity && $row->topic === 'Sujet existant' && $row->content === 'Corps existant', 'An existing template was duplicated or changed.');
		$permission = activationQuery('SELECT fk_id FROM '.MAIN_DB_PREFIX.'user_rights WHERE entity = '.$entity.' AND fk_user = 93001 AND fk_id = 45000201');
		checkActivationUpgrade($db->num_rows($permission) === 1, 'The existing user grant was lost.');
		$jobs = activationQuery('SELECT methodename FROM '.MAIN_DB_PREFIX."cronjob WHERE entity = ".$entity." AND module_name = 'dynamicsprices' AND status = 0 AND methodename IN ('reconcile', 'sendDailyDigest', 'sendNotifications')");
		$methods = array();
		while ($job = $db->fetch_object($jobs)) {
			$methods[] = $job->methodename;
		}
		checkActivationUpgrade($db->num_rows($jobs) === 3 && count(array_unique($methods)) === 3, 'The new entity jobs must be installed and disabled.');
		checkActivationUpgrade(readActivationSchedule() === $schedule, 'The existing sales schedule was replaced or changed.');
	}
}

print "Native activation replay: existing configuration, mail templates, user grants and sales schedule retained in both entities.\n";
