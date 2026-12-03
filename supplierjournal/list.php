<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

$res = 0;
if (!empty($_SERVER['CONTEXT_DOCUMENT_ROOT'])) {
	$res = @include $_SERVER['CONTEXT_DOCUMENT_ROOT'].'/main.inc.php';
}
if (!$res && is_file(__DIR__.'/../../main.inc.php')) {
	$res = require __DIR__.'/../../main.inc.php';
}
if (!$res && is_file(__DIR__.'/../../../main.inc.php')) {
	$res = require __DIR__.'/../../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once __DIR__.'/../class/dynamicpricessupplierjournal.class.php';
require_once __DIR__.'/../class/dynamicpricessalespolicy.class.php';

$journalScope = GETPOST('journal_scope', 'alphanohtml');
$readProducts = $user->hasRight('produit', 'lire');
$readServices = $user->hasRight('service', 'lire');
if (!isModEnabled('dynamicsprices') || $user->socid > 0 || !$user->hasRight('dynamicsprices', 'supplierjournal', 'read')
	|| !$user->hasRight('fournisseur', 'lire') || (!$readProducts && !$readServices)
	|| !in_array($journalScope, array('', 'product', 'service'), true)
	|| ($journalScope === 'product' && (!$readProducts || !isModEnabled('product')))
	|| ($journalScope === 'service' && (!$readServices || !isModEnabled('service')))) {
	accessforbidden();
}

$langs->loadLangs(array('dynamicsprices@dynamicsprices', 'products', 'suppliers', 'companies', 'errors'));
$form = new Form($db);
$action = GETPOST('action', 'aZ09');
$contextpage = 'dynamicspricessupplierjournal';
$hookmanager->initHooks(array($contextpage, 'globallist'));
$object = new Product($db);

$arrayfields = array(
	'j.date_event' => array('label' => 'Date', 'checked' => 1),
	'p.ref' => array('label' => $journalScope === 'service' ? 'Service' : 'Product', 'checked' => 1),
	's.nom' => array('label' => 'Supplier', 'checked' => 1),
	'j.event_type' => array('label' => 'Type', 'checked' => 1),
	'j.old_snapshot' => array('label' => 'DynamicPricesSupplierPrevious', 'checked' => 1),
	'j.new_snapshot' => array('label' => 'DynamicPricesSupplierCurrent', 'checked' => 1),
	'j.origin' => array('label' => 'Origin', 'checked' => 1),
	'u.login' => array('label' => 'Author', 'checked' => 1),
);
$eventLabels = array(
	'create' => $langs->trans('DynamicPricesSupplierCreated'),
	'initial' => $langs->trans('DynamicPricesSupplierInitial'),
	'increase' => $langs->trans('DynamicPricesSupplierIncrease'),
	'decrease' => $langs->trans('DynamicPricesSupplierDecrease'),
	'change' => $langs->trans('DynamicPricesSupplierChanged'),
	'delete' => $langs->trans('DynamicPricesSupplierDeleted'),
);
$eventBadges = array('create' => 'info', 'initial' => 'info', 'increase' => 'warning', 'decrease' => 'success', 'change' => 'info', 'delete' => 'danger');
$originLabels = array(
	'dolibarr' => $langs->trans('DynamicPricesSupplierNativeTrigger'),
	'api' => $langs->trans('DynamicPricesSupplierApi'),
	'native_log' => $langs->trans('DynamicPricesSupplierNativeLog'),
	'scan' => $langs->trans('DynamicPricesSupplierScan'),
);

$parameters = array('arrayfields' => &$arrayfields);
$reshook = $hookmanager->executeHooks('doActions', $parameters, $object, $action);
if ($reshook < 0) {
	setEventMessages($hookmanager->error, $hookmanager->errors, 'errors');
}
if (empty($reshook)) {
	include DOL_DOCUMENT_ROOT.'/core/actions_changeselectedfields.inc.php';
}

$searchProduct = GETPOST('search_product', 'alphanohtml');
$searchSupplier = GETPOST('search_supplier', 'alphanohtml');
$searchAuthor = GETPOST('search_author', 'alphanohtml');
$searchType = GETPOST('search_type', 'aZ09');
$searchOrigin = GETPOST('search_origin', 'aZ09');
$year = GETPOSTINT('search_dateyear');
$month = GETPOSTINT('search_datemonth');
$day = GETPOSTINT('search_dateday');
$date = checkdate($month, $day, $year) ? dol_mktime(0, 0, 0, $month, $day, $year) : '';
if (GETPOSTISSET('button_removefilter') || GETPOSTISSET('button_removefilter_x') || GETPOSTISSET('button_removefilter.x')) {
	$searchProduct = $searchSupplier = $searchAuthor = $searchType = $searchOrigin = $date = '';
}
$sortfield = GETPOST('sortfield', 'aZ09comma');
$sortable = array('j.date_event', 'p.ref', 's.nom', 'j.event_type', 'j.origin', 'u.login');
if (!in_array($sortfield, $sortable, true)) {
	$sortfield = 'j.date_event';
}
$sortorder = strtoupper(GETPOST('sortorder', 'alpha')) === 'ASC' ? 'ASC' : 'DESC';
$limit = max(1, min(1000, GETPOSTINT('limit') ?: (int) $conf->liste_limit));
$page = max(0, GETPOSTINT('page'));

$param = $journalScope === '' ? '' : '&journal_scope='.$journalScope;
$search = array('search_product' => $searchProduct, 'search_supplier' => $searchSupplier, 'search_author' => $searchAuthor, 'search_type' => $searchType, 'search_origin' => $searchOrigin);
if ($date !== '') {
	$search += array('search_dateyear' => $year, 'search_datemonth' => $month, 'search_dateday' => $day);
}
foreach ($search as $key => $value) {
	if ($value !== '') {
		$param .= '&'.$key.'='.urlencode((string) $value);
	}
}

$entity = (int) $conf->entity;
$sqlFrom = ' FROM '.MAIN_DB_PREFIX.DynamicPricesSupplierJournal::TABLE.' AS j';
$sqlFrom .= ' INNER JOIN '.MAIN_DB_PREFIX.'product AS p ON p.rowid = j.fk_product AND p.entity IN ('.$db->sanitize(getEntity('product')).')';
$sqlFrom .= ' INNER JOIN '.MAIN_DB_PREFIX.'societe AS s ON s.rowid = j.fk_soc AND s.entity IN ('.$db->sanitize(getEntity('societe')).')';
$sqlFrom .= ' LEFT JOIN '.MAIN_DB_PREFIX.'user AS u ON u.rowid = j.fk_user_author AND u.entity IN (0, '.$entity.')';
$where = ' WHERE j.entity = '.$entity." AND j.event_type NOT IN ('baseline', 'checkpoint')";
if ($journalScope === 'product' || !$readServices) {
	$where .= ' AND p.fk_product_type = '.Product::TYPE_PRODUCT;
} elseif ($journalScope === 'service' || !$readProducts) {
	$where .= ' AND p.fk_product_type = '.Product::TYPE_SERVICE;
}
if (!$user->hasRight('societe', 'client', 'voir')) {
	$where .= ' AND EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'societe_commerciaux AS sc WHERE sc.fk_soc = s.rowid AND sc.fk_user = '.((int) $user->id).')';
}
if (trim($searchProduct) !== '') {
	$where .= natural_search('p.ref', $searchProduct);
}
if (trim($searchSupplier) !== '') {
	$where .= natural_search('s.nom', $searchSupplier);
}
if (trim($searchAuthor) !== '') {
	$where .= natural_search('u.login', $searchAuthor);
}
if (isset($eventLabels[$searchType])) {
	$where .= " AND j.event_type = '".$db->escape($searchType)."'";
}
if (isset($originLabels[$searchOrigin])) {
	$where .= " AND j.origin = '".$db->escape($searchOrigin)."'";
}
if ($date !== '') {
	$endDate = dol_mktime(0, 0, 0, $month, $day + 1, $year, 'auto', 0);
	$where .= " AND j.date_event >= '".$db->escape($db->idate($date))."' AND j.date_event < '".$db->escape($db->idate($endDate))."'";
}

$parameters = array('arrayfields' => $arrayfields);
$hookmanager->executeHooks('printFieldListWhere', $parameters, $object, $action);
$where .= $hookmanager->resPrint;
$parameters = array('arrayfields' => $arrayfields);
$hookmanager->executeHooks('printFieldListSelect', $parameters, $object, $action);
$extraSelect = $hookmanager->resPrint;

$res = $db->query('SELECT COUNT(*) AS total'.$sqlFrom.$where);
$total = $res ? $db->fetch_object($res) : null;
if (!is_object($total)) {
	dol_print_error($db);
	exit;
}
$nbtotalofrecords = (int) $total->total;
if ($page * $limit >= $nbtotalofrecords) {
	$page = 0;
}
$sql = 'SELECT j.rowid, j.fk_product, j.fk_soc, j.date_event, j.old_snapshot, j.new_snapshot, j.event_type, j.origin, p.ref, p.fk_product_type, s.nom, u.login';
$sql .= $extraSelect.$sqlFrom.$where.$db->order($sortfield, $sortorder).', j.rowid '.$sortorder.$db->plimit($limit, $page * $limit);
$res = $db->query($sql);
if (!$res) {
	dol_print_error($db);
	exit;
}
$num = $db->num_rows($res);
$title = $langs->trans('DynamicPricesSupplierJournal');
if ($journalScope !== '') {
	$title .= ' — '.$langs->trans($journalScope === 'product' ? 'Products' : 'Services');
}
$url = dol_buildpath('/dynamicsprices/supplierjournal/list.php', 1);
$filterOnLeft = !empty($conf->main_checkbox_left_column);

$reconciliationActive = false;
if (isModEnabled('cron')) {
	require_once DOL_DOCUMENT_ROOT.'/cron/class/cronjob.class.php';
	$cronQuery = 'SELECT rowid FROM '.MAIN_DB_PREFIX."cronjob WHERE entity = ".$entity;
	$cronQuery .= " AND module_name = 'dynamicsprices' AND objectname = 'Cron_SupplierJournal' AND methodename = 'reconcile'";
	$cronQuery .= ' AND status = '.Cronjob::STATUS_ENABLED.' LIMIT 1';
	$cronResult = $db->query($cronQuery);
	$reconciliationActive = $cronResult && $db->num_rows($cronResult) > 0;
}

llxHeader('', $title);
if (!$reconciliationActive) {
	print info_admin($langs->trans('DynamicPricesSupplierJournalCronInactive'), 0, 0, 'warning', '', '', 'warning');
}
print '<form method="POST" action="'.dol_escape_htmltag($url).'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="formfilteraction" value="list">';
if ($journalScope !== '') {
	print '<input type="hidden" name="journal_scope" value="'.dol_escape_htmltag($journalScope).'">';
}
print '<input type="hidden" name="sortfield" value="'.$sortfield.'">';
print '<input type="hidden" name="sortorder" value="'.$sortorder.'">';
$proposalUrl = dol_buildpath('/dynamicsprices/supplierjournal/proposals.php', 1);
$proposalLink = '<a href="'.dol_escape_htmltag($proposalUrl).'">'.$langs->trans('DynamicPricesSalesProposals').'</a>';
print_barre_liste($title, $page, $url, $param, $sortfield, $sortorder, '', $num, $nbtotalofrecords, $journalScope === 'service' ? 'service' : 'product', 0, $proposalLink, '', $limit);
$selectedFields = $form->multiSelectArrayWithCheckbox('selectedfields', $arrayfields, $contextpage, $filterOnLeft ? 'left' : '');
$visible = array_filter($arrayfields, static fn (array $field): bool => !empty($field['checked']));
$searchControls = '<td class="liste_titre center maxwidthsearch">'.$form->showFilterButtons($filterOnLeft ? 'left' : '').'</td>';
$columnControls = getTitleFieldOfList($selectedFields, 0, $url, '', '', '', '', $sortfield, $sortorder, 'center maxwidthsearch ');

print '<div class="div-table-responsive-no-min"><table class="tagtable liste centpercent">';
print '<tr class="liste_titre_filter">';
if ($filterOnLeft) {
	print $searchControls;
}
foreach ($visible as $key => $field) {
	print '<td class="liste_titre">';
	switch ($key) {
		case 'j.date_event':
			print $form->selectDate($date, 'search_date', 0, 0, 1, '', 1, 0);
			break;
		case 'p.ref':
		case 's.nom':
		case 'u.login':
			$name = array('p.ref' => 'search_product', 's.nom' => 'search_supplier', 'u.login' => 'search_author')[$key];
			print '<input class="flat maxwidth125" name="'.$name.'" value="'.dol_escape_htmltag($search[$name]).'" aria-label="'.dol_escape_htmltag($langs->trans($field['label'])).'">';
			break;
		case 'j.event_type':
			print $form->selectarray('search_type', $eventLabels, $searchType, 1, 0, 0, '', 1);
			break;
		case 'j.origin':
			print $form->selectarray('search_origin', $originLabels, $searchOrigin, 1, 0, 0, '', 1);
			break;
	}
	print '</td>';
}
if (!$filterOnLeft) {
	print $searchControls;
}
print '</tr><tr class="liste_titre">';
if ($filterOnLeft) {
	print $columnControls;
}
foreach ($visible as $key => $field) {
	print_liste_field_titre($field['label'], $url, in_array($key, $sortable, true) ? $key : '', '', $param, '', $sortfield, $sortorder);
}
$hookmanager->executeHooks('printFieldListTitle', $parameters, $object, $action);
print $hookmanager->resPrint;
if (!$filterOnLeft) {
	print $columnControls;
}
print '</tr>';

$supplier = new Societe($db);
$policy = DynamicPricesSalesPolicy::current();
while (is_object($row = $db->fetch_object($res))) {
	print '<tr class="oddeven">';
	if ($filterOnLeft) {
		print '<td></td>';
	}
	foreach ($visible as $key => $field) {
		print '<td>';
		switch ($key) {
			case 'j.date_event':
				print dol_print_date($db->jdate($row->date_event), 'dayhour');
				break;
			case 'p.ref':
				$object->id = (int) $row->fk_product;
				$object->ref = $row->ref;
				$object->type = (int) $row->fk_product_type;
				print $object->getNomUrl(1, '', 0, 0, 1);
				break;
			case 's.nom':
				$supplier->id = (int) $row->fk_soc;
				$supplier->name = $row->nom;
				print $supplier->getNomUrl(1, 'supplier', 0, 1);
				break;
			case 'j.event_type':
				$eventLabel = $eventLabels[$row->event_type] ?? $langs->trans('Unknown');
				$eventBadge = $eventBadges[$row->event_type] ?? 'secondary';
				$badgeParams = array();
				$before = DynamicPricesSupplierJournal::decodeSnapshot($row->old_snapshot);
				$after = DynamicPricesSupplierJournal::decodeSnapshot($row->new_snapshot);
				if ($policy !== null && $before !== null && $after !== null
					&& ($before['foreign'] === null ? '' : $before['currency']) === ($after['foreign'] === null ? '' : $after['currency'])) {
					$previous = DynamicPricesSupplierJournal::unitPrice($before);
					$next = DynamicPricesSupplierJournal::unitPrice($after);
					if ($previous !== null && $next !== null && DynamicPricesSalesPolicy::signalsPurchase($policy, $previous, $next)) {
						$eventLabel = $langs->trans('DynamicPricesEventThresholdReached', $eventLabel);
						$eventBadge = 'warning';
						$badgeParams['attr'] = array('title' => $langs->transnoentities('DynamicPricesCurrentThresholdReached'));
					}
				}
				print dolGetBadge($eventLabel, '', $eventBadge, '', '', $badgeParams);
				break;
			case 'j.old_snapshot':
			case 'j.new_snapshot':
				$column = $key === 'j.old_snapshot' ? 'old_snapshot' : 'new_snapshot';
				$snapshot = DynamicPricesSupplierJournal::decodeSnapshot($row->{$column});
				$unit = $snapshot === null ? null : DynamicPricesSupplierJournal::unitPrice($snapshot);
				if ($snapshot === null || $unit === null) {
					print '–';
				} else {
					$currency = $snapshot['foreign'] === null ? $conf->currency : $snapshot['currency'];
					$currency = preg_match('/^[A-Z]{3}$/D', $currency) ? $currency : '';
					print price($unit, 0, $langs, 1, -1, -1, $currency).' / '.price($snapshot['quantity']);
				}
				break;
			case 'j.origin':
				print $originLabels[$row->origin] ?? $langs->trans('Unknown');
				break;
			case 'u.login':
				print $row->login === null ? '–' : dol_escape_htmltag($row->login);
				break;
		}
		print '</td>';
	}
	$parameters['obj'] = $row;
	$hookmanager->executeHooks('printFieldListValue', $parameters, $object, $action);
	print $hookmanager->resPrint;
	if (!$filterOnLeft) {
		print '<td></td>';
	}
	print '</tr>';
}
if (!$num) {
	print '<tr class="oddeven"><td colspan="'.(count($visible) + 1).'"><span class="opacitymedium">'.$langs->trans('NoRecordFound').'</span></td></tr>';
}
print '</table></div></form>';
llxFooter();
$db->close();
