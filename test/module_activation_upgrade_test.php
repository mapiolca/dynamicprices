<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit;
}

$phase = $argv[1] ?? '';
$core = realpath((string) getenv('SUPPLIER_JOURNAL_TEST_CORE'));
if (!in_array($phase, array('seed', 'upgrade', 'cron', 'mass-seed', 'mass-before', 'mass-after', 'api-mass', 'supplier-seed', 'supplier-verify', 'digest-smtp', 'connector-replay'), true) || !$core || getenv('GITHUB_ACTIONS') !== 'true') {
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

function verifyNativeSalesCron(User $user): void
{
	global $db, $conf;

	require_once DOL_DOCUMENT_ROOT.'/cron/class/cronjob.class.php';
	require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
	require_once DOL_DOCUMENT_ROOT.'/custom/pricelist/core/modules/modPriceList.class.php';
	require_once DOL_DOCUMENT_ROOT.'/custom/dynamicsprices/class/dynamicpricessalesmanagement.class.php';

	$priceList = new modPriceList($db);
	checkActivationUpgrade($priceList->init() === 1 && isModEnabled('pricelist'), 'Cannot activate PriceList: '.$priceList->error);
	checkActivationUpgrade(!$user->hasRight('dynamicsprices', 'cost', 'massupdate') && !$user->hasRight('produit', 'creer'), 'The cron account must lack sale and mass recalculation rights.');
	$prefix = MAIN_DB_PREFIX;
	activationQuery("INSERT INTO ".$prefix."product (rowid, entity, ref, label, price, price_ttc, price_min, cost_price, tosell) VALUES
		(93100, 1, 'DP-CRON-CI', 'Article de recette', 31, 31, 20, 7, 1),
		(93101, 1, 'DP-KIT-CI', 'Kit de recette', 99, 99, 60, 9, 1),
		(93102, 2, 'DP-FOREIGN-CI', 'Article de l’autre entité', 61, 61, 30, 11, 1)");
	activationQuery("INSERT INTO ".$prefix."product_association (fk_product_pere, fk_product_fils, qty) VALUES (93101, 93100, 2)");
	activationQuery("INSERT INTO ".$prefix."societe (rowid, entity, nom, fournisseur) VALUES (93100, 1, 'Fournisseur de recette', 1)");
	activationQuery("INSERT INTO ".$prefix."product_fournisseur_price (entity, fk_product, fk_soc, ref_fourn, quantity, unitprice, price, tva_tx, status)
		VALUES (1, 93100, 93100, 'DP-CRON-BUY-CI', 1, 20, 20, 0, 1)");
	activationQuery("INSERT INTO ".$prefix."product_price (entity, fk_product, date_price, price_level, price, price_ttc, price_min, price_min_ttc)
		VALUES (1, 93100, NOW(), 1, 31, 31, 20, 20), (1, 93101, NOW(), 1, 99, 99, 60, 60)");
	activationQuery("INSERT INTO ".$prefix."pricelist (entity, fk_product, from_qty, price, fk_user_creation)
		VALUES (1, 93100, 5, 25, ".((int) $user->id).")");
	activationQuery("INSERT INTO ".$prefix."c_coefprice (entity, code_commercial_category, pricelevel, targetrate, minrate)
		VALUES (1, '', 1, 25, 0)");
	activationQuery("INSERT INTO ".$prefix."dynamicprices_sales_management (entity, fk_product, managed, date_creation, fk_user_creat, fk_user_modif)
		VALUES (1, 93100, 1, NOW(), ".((int) $user->id).", ".((int) $user->id).")");

	$product = new Product($db);
	checkActivationUpgrade($product->fetch(93100) > 0, 'Cannot load the fictitious article.');
	$management = new DynamicPricesSalesManagement($db);
	checkActivationUpgrade($management->getState($product)['reason'] === 'DynamicPricesSalesLockedPriceList', 'The PriceList quantity rule must lock sales.');
	$schedule = readActivationSchedule();
	checkActivationUpgrade((int) $schedule['entity'] === 1, 'A different entity owns the fixture job.');
	activationQuery('UPDATE '.$prefix.'cronjob SET status = 1 WHERE rowid = '.((int) $schedule['rowid']));
	dolibarr_set_const($db, 'DYNAMICPRICES_COST_ENABLE', '1', 'yesno', 1, '', 1);
	$job = new Cronjob($db);
	foreach (array(0 => 62.0, 1 => 50.0) as $fromCost => $kitSale) {
		dolibarr_set_const($db, 'LMDB_COST_PRICE_ONLY', (string) $fromCost, 'yesno', 0, '', 1);
		dolibarr_set_const($db, 'LMDB_KIT_PRICE_FROM_COMPONENTS', (string) (1 - $fromCost), 'yesno', 0, '', 1);
		checkActivationUpgrade($job->fetch((int) $schedule['rowid']) > 0, 'Cannot load the native sales job.');
		$result = $job->run_jobs($user->login);
		checkActivationUpgrade($result > 0 && (string) $job->lastresult === '0', 'The native sales job failed: '.$job->error);

		$costs = activationQuery('SELECT entity, fk_product, dynamic_cost_price FROM '.$prefix.'dynamicprices_product_cost ORDER BY fk_product');
		checkActivationUpgrade($db->num_rows($costs) === 2, 'The job must recalculate only the article and kit in its own entity.');
		foreach (array(93100 => 20.0, 93101 => 40.0) as $id => $expectedCost) {
			$row = $db->fetch_object($costs);
			checkActivationUpgrade((int) $row->entity === 1 && (int) $row->fk_product === $id && (float) $row->dynamic_cost_price === $expectedCost, 'Unexpected DynamicPrices cost for '.$id);
		}
		$locked = activationQuery('SELECT price FROM '.$prefix.'product_price WHERE entity = 1 AND fk_product = 93100');
		checkActivationUpgrade($db->num_rows($locked) === 1 && (float) $db->fetch_object($locked)->price === 31.0, 'The locked sales history was changed.');
		$kit = $db->fetch_object(activationQuery('SELECT price, fk_user_author FROM '.$prefix.'product_price WHERE entity = 1 AND fk_product = 93101 ORDER BY rowid DESC LIMIT 1'));
		checkActivationUpgrade((float) $kit->price === $kitSale && (int) $kit->fk_user_author === (int) $user->id, 'The kit sale or its cron actor is incorrect.');
	}

	activationQuery('DELETE FROM '.$prefix.'pricelist WHERE entity = 1 AND fk_product = 93100');
	checkActivationUpgrade($management->getState($product)['managed'], 'Removing the tariff must restore the prior preference.');
	print "Native sales cron: PriceList lock, two kit modes, job actor without business rights and entity isolation verified.\n";
}

const ACTIVATION_ENTITIES = array(1, 2);
$user = new User($db);
activationQuery('INSERT IGNORE INTO '.MAIN_DB_PREFIX."user (rowid, login, entity, admin, statut) VALUES (93001, 'dynamicprices-ci', 0, 0, 1)");
checkActivationUpgrade($user->fetch(93001) > 0, 'Cannot load the fixture user.');

if ($phase === 'supplier-seed' || $phase === 'supplier-verify') {
	require_once DOL_DOCUMENT_ROOT.'/core/modules/modProduct.class.php';
	require_once DOL_DOCUMENT_ROOT.'/core/modules/modApi.class.php';
	require_once DOL_DOCUMENT_ROOT.'/custom/rexelsync/class/rexelsync.class.php';
	require_once DOL_DOCUMENT_ROOT.'/custom/dynamicsprices/class/cron_supplierjournal.class.php';

	$prefix = MAIN_DB_PREFIX;
	$journalCron = new Cron_SupplierJournal($db);
	$rexelsync = new RexelSync($db);
	// Exercise the real Dolibarr writer; the remote Rexel catalogue is represented by fixture values.
	$writeRexelTariff = new ReflectionMethod($rexelsync, 'updateSupplierPrice');
	$tariff = array(
		'fk_product' => 93100, 'price_line_id' => 93201, 'ref_fourn' => 'DP-JOURNAL-CI',
		'quantity' => 1, 'fk_availability' => 0, 'tva_tx' => 0, 'charges' => 0,
		'remise_percent' => 0, 'remise' => 0, 'delivery_time_days' => 0,
		'supplier_reputation' => '', 'desc_fourn' => '',
	);

	if ($phase === 'supplier-seed') {
		$apiModule = new modApi($db);
		$productModule = new modProduct($db);
		checkActivationUpgrade((isModEnabled('product') || $productModule->init() === 1) && $apiModule->init() === 1, 'Cannot activate the native Products API.');
		activationQuery('INSERT IGNORE INTO '.$prefix.'user_rights (entity, fk_user, fk_id) VALUES (1, 93002, 31), (1, 93002, 32)');
		$apiKey = (string) getenv('DYNAMICPRICES_RECIPE_API_KEY');
		checkActivationUpgrade(strlen($apiKey) >= 32, 'The fixture requires its own generated API key.');
		activationQuery('UPDATE '.$prefix."user SET api_key = '".$db->escape($apiKey)."' WHERE rowid = 93002");
		dolibarr_set_const($db, 'API_IN_TOKEN_TABLE', '0', 'yesno', 1, '', 1);
		dolibarr_set_const($db, 'LMDB_SUPPLIER_BUYPRICE_ALTERED', '1', 'yesno', 1, '', 1);
		activationQuery('INSERT INTO '.$prefix."societe (rowid, entity, nom, fournisseur) VALUES (93102, 2, 'Fournisseur autre entité', 1)");
		activationQuery('INSERT INTO '.$prefix."product_fournisseur_price (rowid, entity, fk_product, fk_soc, ref_fourn, quantity, unitprice, price, tva_tx, status) VALUES
			(93201, 1, 93100, 93100, 'DP-JOURNAL-CI', 1, 40, 40, 0, 1),
			(93202, 2, 93102, 93102, 'DP-JOURNAL-CI', 1, 80, 80, 0, 1)");
		checkActivationUpgrade($journalCron->reconcile() === 0, 'Cannot initialize the tariff journal: '.$journalCron->error);
	}

	checkActivationUpgrade($user->fetch(93002) > 0 && $user->getrights() >= 0, 'Cannot load the authorized supplier test user.');
	$config = array('supplier_id' => 93100);
	if ($phase === 'supplier-verify') {
		$apiCost = $db->fetch_object(activationQuery('SELECT dynamic_cost_price FROM '.$prefix.'dynamicprices_product_cost WHERE entity = 1 AND fk_product = 93100'));
		checkActivationUpgrade((float) $apiCost->dynamic_cost_price === 42.5, 'The purchase API did not recalculate the locked product before the next connector run.');
	}
	$result = $writeRexelTariff->invoke($rexelsync, $tariff, $phase === 'supplier-seed' ? 50.0 : 45.0, $config, $user);
	checkActivationUpgrade($result > 0, 'RexelSync did not write the fixture tariff: '.$rexelsync->error);
	if ($phase === 'supplier-seed') {
		$rexelsyncCost = $db->fetch_object(activationQuery('SELECT dynamic_cost_price FROM '.$prefix.'dynamicprices_product_cost WHERE entity = 1 AND fk_product = 93100'));
		checkActivationUpgrade((float) $rexelsyncCost->dynamic_cost_price === 45.0, 'RexelSync did not recalculate the cost while the sale was locked.');
		exit;
	}

	for ($run = 1; $run <= 2; $run++) {
		checkActivationUpgrade($journalCron->reconcile() === 0, 'Native reconciliation failed: '.$journalCron->error);
		$events = activationQuery('SELECT origin, event_type, old_snapshot, new_snapshot FROM '.$prefix."dynamicprices_supplier_price_log
			WHERE fk_supplier_price = 93201 AND event_type NOT IN ('baseline', 'checkpoint') ORDER BY revision");
		checkActivationUpgrade($db->num_rows($events) === 2, 'The journal must contain exactly two real changes after pass '.$run.'.');
		foreach (array(array('dolibarr', 'increase', 40.0, 50.0), array('api', 'decrease', 50.0, 45.0)) as $expected) {
			$row = $db->fetch_object($events);
			$before = DynamicPricesSupplierJournal::decodeSnapshot($row->old_snapshot);
			$after = DynamicPricesSupplierJournal::decodeSnapshot($row->new_snapshot);
			checkActivationUpgrade(array($row->origin, $row->event_type, $before['amount'], $after['amount']) === $expected, 'The journal must keep the original sequence and channels.');
		}
	}
	$foreign = activationQuery('SELECT rowid FROM '.$prefix.'dynamicprices_supplier_price_log WHERE fk_supplier_price = 93202');
	checkActivationUpgrade($db->num_rows($foreign) === 0, 'The reconciliation selected a tariff from another entity.');
	checkActivationUpgrade($writeRexelTariff->invoke($rexelsync, $tariff, 60.0, $config, $user) > 0, 'The second connector write in one run failed.');
	$purchase = $db->fetch_object(activationQuery('SELECT price FROM '.$prefix.'product_fournisseur_price WHERE entity = 1 AND rowid = 93201'));
	checkActivationUpgrade((float) $purchase->price === 60.0, 'PriceList must not prevent the purchase write.');
	$recalculated = $db->fetch_object(activationQuery('SELECT dynamic_cost_price FROM '.$prefix.'dynamicprices_product_cost WHERE entity = 1 AND fk_product = 93100'));
	checkActivationUpgrade((float) $recalculated->dynamic_cost_price === 50.0, 'A second supplier write in the same run must recalculate the cost from both purchase tariffs.');
	$kits = activationQuery('SELECT fk_product, dynamic_cost_price FROM '.$prefix.'dynamicprices_product_cost WHERE entity = 1 AND fk_product IN (93101, 93103) ORDER BY fk_product');
	foreach (array(93101 => 100.0, 93103 => 300.0) as $kitId => $cost) {
		$kit = $db->fetch_object($kits);
		checkActivationUpgrade(is_object($kit) && (int) $kit->fk_product === $kitId && (float) $kit->dynamic_cost_price === $cost, 'The purchase change did not propagate to kit '.$kitId);
	}
	$events = activationQuery('SELECT revision FROM '.$prefix."dynamicprices_supplier_price_log WHERE entity = 1 AND fk_supplier_price = 93201 AND event_type NOT IN ('baseline', 'checkpoint')");
	checkActivationUpgrade($db->num_rows($events) === 3, 'Only the three real price changes should be visible after both writes in the same process.');
	$sale = activationQuery('SELECT price FROM '.$prefix.'product_price WHERE entity = 1 AND fk_product = 93100');
	checkActivationUpgrade($db->num_rows($sale) === 1 && (float) $db->fetch_object($sale)->price === 31.0, 'The purchase writes must preserve the locked sales history.');
	print "Supplier journal: real RexelSync writer, native REST replay, two reconciliations and entity isolation verified.\n";
	print "Purchase trigger: both writes in one run recalculate the cost and preserve the PriceList lock.\n";

	require_once DOL_DOCUMENT_ROOT.'/core/modules/modFournisseur.class.php';
	$supplierModule = new modFournisseur($db);
	checkActivationUpgrade(isModEnabled('fournisseur') || $supplierModule->init() === 1, 'Cannot activate native supplier rights.');
	activationQuery('INSERT IGNORE INTO '.$prefix.'user_rights (entity, fk_user, fk_id) VALUES (1, 93002, 1181), (1, 93002, 45000207), (1, 93002, 45000208)');
	$user = new User($db);
	checkActivationUpgrade($user->fetch(93002) > 0 && $user->getrights() >= 0, 'Cannot reload the sales reviewer.');
	checkActivationUpgrade($user->hasRight('fournisseur', 'lire') && $user->hasRight('dynamicsprices', 'supplierjournal', 'approve'), 'The sales reviewer lacks its native permissions.');
	activationQuery('DELETE FROM '.$prefix.'pricelist WHERE entity = 1 AND fk_product = 93100');

	$approval = new DynamicPricesSalesApproval($db);
	$product = new Product($db);
	checkActivationUpgrade($product->fetch(93100) > 0, 'Cannot load the article for review.');
	$policy = array_replace(DynamicPricesSalesPolicy::DEFAULTS, array('mode' => 'approval'));
	checkActivationUpgrade(dolibarr_set_const($db, DynamicPricesSalesPolicy::SETTING, json_encode($policy), 'chaine', 0, '', 1) > 0, 'Cannot set approval mode.');
	$proposalQuery = 'SELECT rowid, status, fk_user_creat, fk_user_decision FROM '.$prefix.'dynamicprices_sale_proposal WHERE entity = 1 AND fk_product = 93100 ORDER BY rowid';

	checkActivationUpgrade($writeRexelTariff->invoke($rexelsync, $tariff, 70.0, $config, $user) > 0, 'The purchase triggering the first proposal failed.');
	$rows = activationQuery($proposalQuery);
	$first = $db->fetch_object($rows);
	checkActivationUpgrade($db->num_rows($rows) === 1 && $first->status === 'pending' && (int) $first->fk_user_creat === 93002, 'The purchase must open one attributed proposal.');
	checkActivationUpgrade($approval->decide((int) $first->rowid, $product, $user, 1, false, 'Recette du rejet') === 1, 'The reviewer must be able to reject a proposal.');
	checkActivationUpgrade(update_customer_prices_from_cost_price($db, $user, $langs, $conf, 93100) === 0, 'A replay of a rejected proposal must have no effect.');
	$rows = activationQuery($proposalQuery);
	$rejected = $db->fetch_object($rows);
	checkActivationUpgrade($db->num_rows($rows) === 1 && $rejected->status === 'rejected' && (int) $rejected->fk_user_decision === 93002, 'Replaying a rejection must keep only the original decision.');

	checkActivationUpgrade($writeRexelTariff->invoke($rexelsync, $tariff, 80.0, $config, $user) > 0, 'The purchase triggering the second proposal failed.');
	$rows = activationQuery($proposalQuery);
	$db->fetch_object($rows);
	$stale = $db->fetch_object($rows);
	checkActivationUpgrade($db->num_rows($rows) === 2 && $stale->status === 'pending', 'A different purchase must open a new proposal.');

	$changedPolicy = array_replace($policy, array('revision' => str_repeat('a', 32)));
	checkActivationUpgrade(dolibarr_set_const($db, DynamicPricesSalesPolicy::SETTING, json_encode($changedPolicy), 'chaine', 0, '', 1) > 0, 'Cannot change the approval policy.');
	checkActivationUpgrade($approval->decide((int) $stale->rowid, $product, $user, 1, true, '') === 2, 'Approval must mark a proposal obsolete when the policy changed.');
	checkActivationUpgrade(dolibarr_set_const($db, DynamicPricesSalesPolicy::SETTING, json_encode($policy), 'chaine', 0, '', 1) > 0, 'Cannot restore the initial proposal inputs.');
	for ($run = 1; $run <= 2; $run++) {
		checkActivationUpgrade(update_customer_prices_from_cost_price($db, $user, $langs, $conf, 93100) === 0, 'Recalculation before approval failed.');
		$rows = activationQuery($proposalQuery);
		$db->fetch_object($rows);
		$obsolete = $db->fetch_object($rows);
		$replacement = $db->fetch_object($rows);
		checkActivationUpgrade($db->num_rows($rows) === 3 && $obsolete->status === 'obsolete' && $replacement->status === 'pending',
			'Recalculation must keep the obsolete decision and produce exactly one replacement, pass '.$run.'.');
	}
	checkActivationUpgrade($db->num_rows(activationQuery('SELECT rowid FROM '.$prefix.'product_price WHERE entity = 1 AND fk_product = 93100')) === 1,
		'A rejection, obsolescence or recalculation must not publish the sale.');
	$httpResult = 1;
	passthru('python3 '.escapeshellarg(__DIR__.'/dolibarr_mass_update_http.py').' approval '.((int) $replacement->rowid), $httpResult);
	checkActivationUpgrade($httpResult === 0, 'The new proposal must display the margin comparison and accept a native HTTP approval.');
	checkActivationUpgrade($approval->decide((int) $replacement->rowid, $product, $user, 1, true, '') === 0, 'An already approved proposal must not publish again.');
	$sales = activationQuery('SELECT price, fk_user_author FROM '.$prefix.'product_price WHERE entity = 1 AND fk_product = 93100 ORDER BY rowid DESC');
	$published = $db->fetch_object($sales);
	checkActivationUpgrade($db->num_rows($sales) === 2 && (float) $published->price === 75.0 && (int) $published->fk_user_author === 93002,
		'The reviewer must have published 75 exactly once in the native sales history.');
	print "Sale approval: rejection, obsolescence, exactly one replacement after two recalculations and one native publication verified.\n";

	activationQuery('INSERT IGNORE INTO '.$prefix.'user_rights (entity, fk_user, fk_id) VALUES (1, 93002, 45000202)');
	checkActivationUpgrade(dolibarr_set_const($db, DynamicPricesSalesPolicy::SETTING, json_encode(DynamicPricesSalesPolicy::DEFAULTS), 'chaine', 0, '', 1) > 0,
		'Cannot set automatic mode for the switch fixture.');
	activationQuery("INSERT INTO ".$prefix."product (rowid, entity, ref, label, price, price_ttc, price_min, tosell) VALUES
		(93104, 1, 'DP-SWITCH-CI', 'Article de recette de l’interrupteur', 40, 40, 20, 1)");
	activationQuery('INSERT INTO '.$prefix.'product_price (entity, fk_product, date_price, price_level, price, price_ttc, price_min, price_min_ttc)
		VALUES (1, 93104, NOW(), 1, 40, 40, 20, 20)');
	activationQuery("INSERT INTO ".$prefix."product_fournisseur_price (entity, fk_product, fk_soc, ref_fourn, quantity, unitprice, price, tva_tx, status)
		VALUES (1, 93104, 93100, 'DP-SWITCH-BUY-CI', 1, 40, 40, 0, 1)");
	activationQuery('INSERT INTO '.$prefix.'pricelist (entity, fk_product, from_qty, price, fk_user_creation) VALUES (1, 93100, 5, 25, 93002)');
	passthru('python3 '.escapeshellarg(__DIR__.'/dolibarr_mass_update_http.py').' sales-switch', $httpResult);
	checkActivationUpgrade($httpResult === 0, 'The native switch HTTP test failed.');
	$sale = activationQuery('SELECT price, fk_user_author FROM '.$prefix.'product_price WHERE entity = 1 AND fk_product = 93104 ORDER BY rowid DESC');
	$recalculatedSale = $db->fetch_object($sale);
	checkActivationUpgrade($db->num_rows($sale) === 2 && (float) $recalculatedSale->price === 50.0 && (int) $recalculatedSale->fk_user_author === 93002,
		'Enabling the switch must immediately publish the calculated sale exactly once.');
	$preferences = activationQuery('SELECT fk_product, managed, fk_user_modif FROM '.$prefix.'dynamicprices_sales_management WHERE entity = 1 AND fk_product IN (93100, 93104) ORDER BY fk_product');
	foreach (array(93100 => 93001, 93104 => 93002) as $fixtureId => $author) {
		$preference = $db->fetch_object($preferences);
		checkActivationUpgrade(is_object($preference) && (int) $preference->fk_product === $fixtureId && (int) $preference->managed === 1
			&& (int) $preference->fk_user_modif === $author, 'Incorrect switch preference or author for fixture product '.$fixtureId);
	}
	print "Sale switch: re-enable published once, and the locked preference and author were preserved.\n";
	exit;
}

if ($phase === 'connector-replay') {
	require_once DOL_DOCUMENT_ROOT.'/custom/powrsync/core/modules/modPowrSync.class.php';
	require_once DOL_DOCUMENT_ROOT.'/custom/powrsync/class/powrsync.class.php';
	require_once DOL_DOCUMENT_ROOT.'/custom/rexelsync/class/rexelsync.class.php';
	require_once DOL_DOCUMENT_ROOT.'/custom/dynamicsprices/class/cron_supplierjournal.class.php';

	$module = new modPowrSync($db);
	checkActivationUpgrade($module->init() === 1 && isModEnabled('powrsync'), 'Cannot activate native PowrSync: '.$module->error);
	$prefix = MAIN_DB_PREFIX;
	activationQuery('INSERT IGNORE INTO '.$prefix.'user_rights (entity, fk_user, fk_id) VALUES (1, 93002, 45001302)');
	checkActivationUpgrade($user->fetch(93002) > 0 && $user->getrights() >= 0, 'Cannot load the authorized connector account.');
	dolibarr_set_const($db, 'POWRSYNC_DEFAULT_VAT_RATE', '0', 'chaine', 0, '', 1);
	$powr = new PowrSync($db);
	$rexel = new RexelSync($db);
	$writeRexel = new ReflectionMethod($rexel, 'updateSupplierPrice');
	$tariff = array(
		'fk_product' => 93100, 'price_line_id' => 93201, 'ref_fourn' => 'DP-JOURNAL-CI',
		'quantity' => 1, 'fk_availability' => 0, 'tva_tx' => 0, 'charges' => 0,
		'remise_percent' => 0, 'remise' => 0, 'delivery_time_days' => 0,
		'supplier_reputation' => '', 'desc_fourn' => '',
	);
	$boundary = $db->fetch_object(activationQuery('SELECT MAX(rowid) AS last_event FROM '.$prefix.'dynamicprices_supplier_price_log'));
	checkActivationUpgrade($powr->updateSupplierPrice(93202, 93102, 93102, 'DP-JOURNAL-CI', 95.0, $user) === -1, 'PowrSync accepted a foreign tariff.');
	checkActivationUpgrade($powr->updateSupplierPrice(93201, 93100, 93100, 'DP-JOURNAL-CI', 85.0, $user) === 1, 'PowrSync could not write the existing line: '.$powr->error);
	foreach (array(85.0, 90.0, 90.0) as $amount) {
		checkActivationUpgrade($writeRexel->invoke($rexel, $tariff, $amount, array('supplier_id' => 93100), $user) > 0,
			'RexelSync could not write or replay the same line: '.$rexel->error);
	}
	checkActivationUpgrade($powr->updateSupplierPrice(93201, 93100, 93100, 'DP-JOURNAL-CI', 90.0, $user) === 0, 'PowrSync repeated an identical write.');
	$cron = new Cron_SupplierJournal($db);
	for ($run = 1; $run <= 2; $run++) {
		checkActivationUpgrade($cron->reconcile() === 0, 'Reconciliation after the connector replay failed: '.$cron->error);
		$events = activationQuery('SELECT old_snapshot, new_snapshot FROM '.$prefix."dynamicprices_supplier_price_log
			WHERE fk_supplier_price = 93201 AND entity = 1 AND event_type NOT IN ('baseline', 'checkpoint')
			AND rowid > ".((int) $boundary->last_event).' ORDER BY rowid');
		checkActivationUpgrade($db->num_rows($events) === 2, 'The same tariff must retain just two real changes after pass '.$run.'.');
		foreach (array(array(80.0, 85.0), array(85.0, 90.0)) as $expected) {
			$event = $db->fetch_object($events);
			$before = DynamicPricesSupplierJournal::decodeSnapshot($event->old_snapshot);
			$after = DynamicPricesSupplierJournal::decodeSnapshot($event->new_snapshot);
			checkActivationUpgrade(array($before['amount'], $after['amount']) === $expected, 'The connector replay changed the actual history.');
		}
	}
	$rows = activationQuery('SELECT rowid, unitprice FROM '.$prefix."product_fournisseur_price WHERE fk_product = 93100 AND fk_soc = 93100 AND entity = 1 AND ref_fourn = 'DP-JOURNAL-CI'");
	$row = $db->fetch_object($rows);
	checkActivationUpgrade($db->num_rows($rows) === 1 && (int) $row->rowid === 93201 && (float) $row->unitprice === 90.0,
		'Both connectors must update the same native tariff without inserting a second line.');
	print "PowrSync and RexelSync: same fictitious tariff, exactly two genuine changes, no duplicate after two reconciliations.\n";
	exit;
}

if ($phase === 'digest-smtp') {
	require_once DOL_DOCUMENT_ROOT.'/cron/class/cronjob.class.php';
	require_once DOL_DOCUMENT_ROOT.'/core/modules/modCron.class.php';
	require_once DOL_DOCUMENT_ROOT.'/core/modules/modService.class.php';
	require_once DOL_DOCUMENT_ROOT.'/core/modules/modSociete.class.php';
	require_once DOL_DOCUMENT_ROOT.'/custom/dynamicsprices/class/dynamicpricesdailydigest.class.php';

	checkActivationUpgrade(!isModEnabled('notifhub'), 'The SMTP scenario requires a fresh installation without NotifHub.');
	$cronModule = new modCron($db);
	checkActivationUpgrade(isModEnabled('cron') || ($cronModule->init() === 1 && isModEnabled('cron')),
		'The digest requires the native Scheduled Jobs module.');
	$serviceModule = new modService($db);
	$thirdPartyModule = new modSociete($db);
	checkActivationUpgrade((isModEnabled('service') || $serviceModule->init() === 1)
		&& (isModEnabled('societe') || $thirdPartyModule->init() === 1), 'Cannot register the native recipient permissions.');
	$prefix = MAIN_DB_PREFIX;
	activationQuery('INSERT IGNORE INTO '.$prefix.'user_rights (entity, fk_user, fk_id) VALUES (1, 93002, 531), (1, 93002, 262)');
	activationQuery('UPDATE '.$prefix."user SET email = 'digest-recipient@example.test' WHERE rowid = 93002 AND entity = 1");
	$digest = new DynamicPricesDailyDigest($db);
	checkActivationUpgrade($digest->recipient(1, 93002) !== null, 'The fixture recipient does not have the journal rights.');

	$settings = array_replace(DynamicPricesDailyDigest::defaults(), array(
		'enabled' => true, 'time' => '00:00', 'timezone' => 'UTC', 'recipients' => array(93002),
	));
	$window = DynamicPricesDailyDigest::window(dol_now(), $settings, null);
	checkActivationUpgrade($window !== null, 'Cannot calculate the daily cutoff.');
	$eventDate = $db->idate($window['end'] - 60);
	activationQuery('UPDATE '.$prefix."dynamicprices_supplier_price_log SET date_creation = '".$eventDate."'"
		." WHERE entity = 1 AND fk_supplier_price = 93201 AND event_type IN ('increase', 'decrease')");
	$template = file_get_contents(DOL_DOCUMENT_ROOT.'/custom/dynamicsprices/core/templates/daily_digest.html');
	checkActivationUpgrade(is_string($template) && $template !== '', 'Cannot load the module email template.');
	activationQuery('UPDATE '.$prefix."c_email_templates SET topic = '__DYNAMICPRICES_TITLE__', content = '".$db->escape($template)."'"
		." WHERE entity = 1 AND type_template = 'dynamicsprices' AND defaultfortype = 1");

	$smtpPort = (int) getenv('DYNAMICPRICES_RECIPE_SMTP_PORT');
	checkActivationUpgrade($smtpPort > 0 && $smtpPort <= 65535, 'The test requires its local SMTP sink.');
	foreach (array(
		DynamicPricesDailyDigest::SETTING => json_encode($settings),
		'MAIN_MAIL_SENDMODE' => 'smtps',
		// The native socket mailer rejects reserved IP literals before opening the connection.
		'MAIN_MAIL_SMTP_SERVER' => 'localhost',
		'MAIN_MAIL_SMTP_PORT' => (string) $smtpPort,
		'MAIN_MAIL_EMAIL_FROM' => 'dolibarr@example.test',
	) as $key => $value) {
		checkActivationUpgrade(dolibarr_set_const($db, $key, $value, 'chaine', 0, '', 1) > 0, 'Failed to set the isolated SMTP parameter '.$key);
	}

	$schedule = $db->fetch_object(activationQuery('SELECT rowid FROM '.$prefix."cronjob WHERE entity = 1 AND module_name = 'dynamicsprices' AND methodename = 'sendDailyDigest'"));
	checkActivationUpgrade(is_object($schedule), 'Cannot find the native digest job.');
	activationQuery('UPDATE '.$prefix.'cronjob SET status = 1 WHERE rowid = '.((int) $schedule->rowid));
	$job = new Cronjob($db);
	checkActivationUpgrade(!$user->hasRight('dynamicsprices', 'supplierjournal', 'read'), 'The scheduler must not inherit the recipient right.');
	for ($run = 1; $run <= 2; $run++) {
		checkActivationUpgrade($job->fetch((int) $schedule->rowid) > 0, 'Cannot load the native digest job.');
		checkActivationUpgrade($job->run_jobs($user->login) > 0 && (string) $job->lastresult === '0',
			'The native digest job failed on pass '.$run.': '.$job->error.' '.$job->lastoutput);
		$deliveries = activationQuery('SELECT fk_user, status, attempts FROM '.$prefix.'dynamicprices_digest_delivery WHERE entity = 1');
		$delivery = $db->fetch_object($deliveries);
		checkActivationUpgrade($db->num_rows($deliveries) === 1 && (int) $delivery->fk_user === 93002
			&& $delivery->status === 'sent' && (int) $delivery->attempts === 1,
			'Expected one recorded SMTP delivery after pass '.$run.'. Job: '.trim((string) $job->lastoutput)
			.' Rows: '.$db->num_rows($deliveries).'. Status: '.($delivery->status ?? 'absent').'. Attempts: '.($delivery->attempts ?? 0));
	}
	print "Native daily digest: two runs, one SMTP delivery and no NotifHub.\n";
	exit;
}

if ($phase === 'api-mass') {
	require_once DOL_DOCUMENT_ROOT.'/custom/dynamicsprices/class/api_dynamicprices_cost.class.php';
	checkActivationUpgrade($user->fetch(93002) > 0 && $user->getrights() >= 0, 'Cannot load the authorized cost user.');
	activationQuery('UPDATE '.MAIN_DB_PREFIX."product_fournisseur_price SET price = 40, unitprice = 40 WHERE entity = 1 AND ref_fourn = 'DP-CRON-BUY-CI'");
	$api = new DynamicsPricesCostApi();
	$api->request_data = array('product_ids' => array(93103, 93101, 93100));
	checkActivationUpgrade($api->recalculateCosts()['updated'] === 3, 'The cost API must process all three products.');
	$costs = activationQuery('SELECT fk_product, dynamic_cost_price FROM '.MAIN_DB_PREFIX.'dynamicprices_product_cost WHERE entity = 1 ORDER BY fk_product');
	foreach (array(93100 => 40.0, 93101 => 80.0, 93103 => 240.0) as $productId => $cost) {
		$row = $db->fetch_object($costs);
		checkActivationUpgrade(is_object($row) && (int) $row->fk_product === $productId && (float) $row->dynamic_cost_price === $cost, 'Unexpected API batch cost for '.$productId);
	}
	$history = activationQuery('SELECT price FROM '.MAIN_DB_PREFIX.'product_price WHERE entity = 1 AND fk_product = 93100');
	checkActivationUpgrade($db->num_rows($history) === 1 && (float) $db->fetch_object($history)->price === 31.0, 'Cost API batch changed the locked sales history.');
	print "Cost API class: reverse-order batch recalculates both kits and preserves the locked sale on MariaDB.\n";
	exit;
}

if ($phase === 'mass-seed') {
	$fixtureHash = password_hash('DynamicPrices-CI-fixture-2026!', PASSWORD_BCRYPT);
	activationQuery('INSERT INTO '.MAIN_DB_PREFIX."user (rowid, login, entity, admin, statut, pass_crypted) VALUES
		(93002, 'dynamicprices-mass-ci', 1, 0, 1, '".$db->escape($fixtureHash)."'),
		(93003, 'dynamicprices-admin-ci', 1, 1, 1, '".$db->escape($fixtureHash)."')");
	activationQuery('INSERT INTO '.MAIN_DB_PREFIX.'user_rights (entity, fk_user, fk_id) VALUES (1, 93002, 45000203)');
	dolibarr_set_const($db, 'MAIN_SECURITY_CSRF_WITH_TOKEN', '1', 'chaine', 0, '', 1);
	dolibarr_set_const($db, 'DYNAMICPRICES_COST_SOURCE_PRIORITY', 'supplier_average', 'chaine', 0, '', 1);
	activationQuery('INSERT INTO '.MAIN_DB_PREFIX.'pricelist (entity, fk_product, from_qty, price, fk_user_creation) VALUES (1, 93100, 5, 25, 93002)');
	activationQuery('UPDATE '.MAIN_DB_PREFIX."product_fournisseur_price SET price = 30, unitprice = 30 WHERE entity = 1 AND ref_fourn = 'DP-CRON-BUY-CI'");
	activationQuery('UPDATE '.MAIN_DB_PREFIX."product SET ref = 'DP-A-KIT-CI' WHERE entity = 1 AND rowid = 93101");
	activationQuery('INSERT INTO '.MAIN_DB_PREFIX."product (rowid, entity, ref, label, tosell) VALUES (93103, 1, 'DP-0-KIT-CI', 'Kit parent de recette', 1)");
	activationQuery('INSERT INTO '.MAIN_DB_PREFIX.'product_association (fk_product_pere, fk_product_fils, qty) VALUES (93103, 93101, 3)');
	exit;
}

if ($phase === 'mass-before' || $phase === 'mass-after') {
	$expectedCost = $phase === 'mass-before' ? 20.0 : 30.0;
	$prefix = MAIN_DB_PREFIX;
	$result = activationQuery('SELECT entity, fk_product, dynamic_cost_price, fk_user_modif FROM '.$prefix.'dynamicprices_product_cost ORDER BY fk_product');
	$expectedCosts = array(93100 => $expectedCost, 93101 => $expectedCost * 2);
	if ($phase === 'mass-after') {
		$expectedCosts[93103] = $expectedCost * 6;
	}
	checkActivationUpgrade($db->num_rows($result) === count($expectedCosts), 'The mass action changed the expected set of DynamicPrices costs.');
	foreach ($expectedCosts as $productId => $cost) {
		$row = $db->fetch_object($result);
		checkActivationUpgrade((int) $row->entity === 1 && (int) $row->fk_product === $productId && (float) $row->dynamic_cost_price === $cost, 'Unexpected mass recalculation result for '.$productId);
		if ($phase === 'mass-after') {
			checkActivationUpgrade((int) $row->fk_user_modif === 93002, 'The authorized account must be recorded as the actor.');
		}
	}
	$history = activationQuery('SELECT price FROM '.$prefix.'product_price WHERE entity = 1 AND fk_product = 93100');
	checkActivationUpgrade($db->num_rows($history) === 1 && (float) $db->fetch_object($history)->price === 31.0, 'Cost recalculation changed the locked sales history.');
	$native = $db->fetch_object(activationQuery('SELECT price, cost_price FROM '.$prefix.'product WHERE entity = 1 AND rowid = 93100'));
	checkActivationUpgrade((float) $native->price === 31.0 && (float) $native->cost_price === 7.0, 'Cost recalculation changed a native price.');
	if ($phase === 'mass-after') {
		print "Mass cost update: actual costs, actor and PriceList-protected selling history confirmed.\n";
	}
	exit;
}

if ($phase === 'cron') {
	verifyNativeSalesCron($user);
	exit;
}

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
