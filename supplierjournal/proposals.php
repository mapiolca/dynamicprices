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
require_once __DIR__.'/../lib/dynamicsprices.lib.php';
require_once __DIR__.'/../class/dynamicpricessalesapproval.class.php';

$readProducts = $user->hasRight('produit', 'lire');
$readServices = $user->hasRight('service', 'lire');
if (!isModEnabled('dynamicsprices') || !empty($user->socid) || !$user->hasRight('dynamicsprices', 'supplierjournal', 'read')
	|| !$user->hasRight('fournisseur', 'lire') || (!$readProducts && !$readServices)) {
	accessforbidden();
}

$langs->loadLangs(array('dynamicsprices@dynamicsprices', 'products', 'companies', 'errors', 'margins'));
$entity = (int) $conf->entity;
$url = dol_buildpath('/dynamicsprices/supplierjournal/proposals.php', 1);
$id = GETPOSTINT('id');
$action = GETPOST('action', 'aZ09');
$workflow = new DynamicPricesSalesApproval($db);
$row = null;
$product = new Product($db);
if ($id > 0) {
	$row = $workflow->find($id, $entity);
	if (!is_object($row) || $product->fetch((int) $row->fk_product) <= 0
		|| !in_array((int) $product->entity, dynamicsprices_get_entity_ids_for_element('product'), true)) {
		accessforbidden();
	}
	$feature = (int) $product->type === Product::TYPE_SERVICE ? 'service' : 'produit';
	if (!$user->hasRight($feature, 'lire') || !checkUserAccessToObject($user, array($feature), $product, 'product&product')) {
		accessforbidden();
	}
}
$canDecide = $user->hasRight('dynamicsprices', 'supplierjournal', 'approve');
if ($action === 'decide') {
	$token = GETPOST('token', 'alphanohtml', 2);
	$decision = GETPOST('decision', 'aZ09', 2);
	$note = trim(GETPOST('note', 'alphanohtml', 2));
	if (!is_object($row) || !$canDecide || $_SERVER['REQUEST_METHOD'] !== 'POST'
		|| $token === '' || !hash_equals(currentToken(), $token)
		|| !in_array($decision, array('approve', 'reject'), true)) {
		accessforbidden();
	}
	if (($decision === 'reject' && $note === '') || dol_strlen($note) > 255) {
		setEventMessages($langs->trans('DynamicPricesDecisionReasonRequired'), null, 'errors');
	} else {
		$result = $workflow->decide($id, $product, $user, $entity, $decision === 'approve', $note);
		$messages = array(-1 => 'Error', 0 => 'DynamicPricesProposalUnavailable', 1 => 'RecordSaved', 2 => 'DynamicPricesProposalObsolete');
		setEventMessages($langs->trans($messages[$result]), null, $result === 1 ? 'mesgs' : ($result === 2 ? 'warnings' : 'errors'));
	}
	header('Location: '.$url.'?id='.$id);
	exit;
}

$states = array(
	'pending' => array('DynamicPricesProposalPending', 'warning'),
	'attention' => array('DynamicPricesProposalAttention', 'warning'),
	'signalled' => array('DynamicPricesProposalSignalled', 'info'),
	'approved' => array('DynamicPricesProposalApproved', 'success'),
	'rejected' => array('DynamicPricesProposalRejected', 'danger'),
	'obsolete' => array('DynamicPricesProposalObsolete', 'secondary'),
);
$title = $langs->trans('DynamicPricesSalesProposals');
$journalUrl = dol_buildpath('/dynamicsprices/supplierjournal/list.php', 1);
$formatAmount = static fn ($value) => $value === null ? '–' : price((float) $value);
llxHeader('', $title);

if (is_object($row)) {
	print load_fiche_titre($title, '<a href="'.dol_escape_htmltag($url).'">'.$langs->trans('BackToList').'</a>', 'product');
	[$label, $color] = $states[$row->status];
	print '<p>'.$product->getNomUrl(1).' '.dolGetBadge($langs->trans($label), '', $color).'</p>';
	if (!empty($row->date_decision)) {
		$decisionAuthor = new User($db);
		$author = $row->fk_user_decision > 0 && $decisionAuthor->fetch((int) $row->fk_user_decision) > 0
			&& in_array((int) $decisionAuthor->entity, array(0, $entity), true) ? $decisionAuthor->getFullName($langs) : '–';
		print '<p>'.dol_print_date($db->jdate($row->date_decision), 'dayhour').' · '.dol_escape_htmltag($author);
		if ($row->decision_note !== null && $row->decision_note !== '') {
			print ' · '.dol_escape_htmltag($row->decision_note);
		}
		print '</p>';
	}
	$snapshot = json_decode((string) $row->snapshot, true);
	if (!is_array($snapshot) || !is_array($snapshot['levels'] ?? null)) {
		print info_admin($langs->trans('Error'), 0, 0, 'warning');
	} else {
		$cost = $snapshot['inputs']['cost'] ?? null;
		print '<p>'.$langs->trans('DynamicPricesProposalCost').' '.$formatAmount($cost);
		print ' · '.$langs->trans('VAT').' '.price((float) $snapshot['vat']).' %</p>';
		print '<p>'.$langs->trans('DynamicPricesProposalMarginComparison').'</p>';
		print '<div class="div-table-responsive-no-min"><table class="tagtable liste centpercent"><tr class="liste_titre">';
		foreach (array('PriceLevel', 'DynamicPricesPreviousSales', 'DynamicPricesProposedSales',
			'DynamicPricesPreviousMinimum', 'DynamicPricesProposedMinimum', 'DynamicPricesProposalMargin',
			'DynamicPricesProposalMarginOnCost', 'DynamicPricesProposalMarginOnSales') as $column) {
			print '<th>'.$langs->trans($column).'</th>';
		}
		print '</tr>';
		foreach ($snapshot['levels'] as $level => $line) {
			$before = $line['before'];
			$after = $line['after'];
			$marginColumns = array();
			foreach (array($before['price'] ?? null, $after['price']) as $sellingPrice) {
				$margin = $cost === null || $sellingPrice === null ? null : (float) price2num($sellingPrice - $cost, 'MU');
				$marginColumns[] = array(
					$formatAmount($margin),
					$margin === null || (float) $cost == 0 ? '–' : price($margin / $cost * 100).' %',
					$margin === null || (float) $sellingPrice == 0 ? '–' : price($margin / $sellingPrice * 100).' %',
				);
			}
			print '<tr class="oddeven"><td>'.(int) $level.'</td><td>'.$formatAmount($before['price'] ?? null).'</td>';
			print '<td>'.$formatAmount($after['price']).'</td><td>'.$formatAmount($before['price_min'] ?? null).'</td>';
			print '<td>'.$formatAmount($after['price_min']).'</td>';
			foreach ($marginColumns[0] as $index => $beforeMargin) {
				print '<td>'.$beforeMargin.' → '.$marginColumns[1][$index].'</td>';
			}
			print '</tr>';
		}
		print '</table></div>';
		if ($canDecide && $row->status === 'pending') {
			print '<form method="post" action="'.dol_escape_htmltag($url).'" class="tabsAction">';
			print '<input type="hidden" name="token" value="'.newToken().'">';
			print '<input type="hidden" name="action" value="decide"><input type="hidden" name="id" value="'.$id.'">';
			print '<label for="decision_note">'.$langs->trans('Reason').'</label> ';
			print '<input id="decision_note" name="note" class="flat minwidth150" maxlength="255"> ';
			if ($user->hasRight($feature, 'creer')) {
				print '<button class="button" type="submit" name="decision" value="approve">'.$langs->trans('Approve').'</button> ';
			}
			print '<button class="button" type="submit" name="decision" value="reject">'.$langs->trans('DynamicPricesRejectProposal').'</button>';
			print '</form>';
		}
	}
} else {
	$searchStatus = GETPOST('search_status', 'aZ09');
	if (GETPOSTISSET('button_removefilter') || GETPOSTISSET('button_removefilter.x') || GETPOSTISSET('button_removefilter_x')) {
		$searchStatus = '';
	}
	$filter = isset($states[$searchStatus]) ? $searchStatus : '';
	$limit = min(1000, max(1, GETPOSTINT('limit') ?: (int) $conf->liste_limit));
	$page = max(0, GETPOSTINT('page'));
	$from = ' FROM '.MAIN_DB_PREFIX.DynamicPricesSalesApproval::TABLE.' AS j';
	$from .= ' INNER JOIN '.MAIN_DB_PREFIX.'product AS p ON p.rowid = j.fk_product';
	$from .= ' WHERE j.entity = '.$entity.' AND p.entity IN ('.$db->sanitize(getEntity('product')).')';
	if (!$readProducts || !$readServices) {
		$from .= ' AND p.fk_product_type = '.($readProducts ? Product::TYPE_PRODUCT : Product::TYPE_SERVICE);
	}
	if ($filter !== '') {
		$from .= " AND j.status = '".$db->escape($filter)."'";
	}
	$countResult = $db->query('SELECT COUNT(*) AS total'.$from);
	$countRow = $countResult ? $db->fetch_object($countResult) : null;
	if (!is_object($countRow)) {
		dol_print_error($db);
		exit;
	}
	$total = (int) $countRow->total;
	$page = $page * $limit >= $total ? 0 : $page;
	$result = $db->query('SELECT j.rowid, j.date_creation, j.status, p.ref'.$from.' ORDER BY j.rowid DESC'.$db->plimit($limit, $page * $limit));
	if (!$result) {
		dol_print_error($db);
		exit;
	}
	print '<form method="post" action="'.dol_escape_htmltag($url).'"><input type="hidden" name="token" value="'.newToken().'">';
	print_barre_liste($title, $page, $url, '&search_status='.urlencode($filter), '', '', '', $db->num_rows($result), $total, 'product',
		0, '<a href="'.dol_escape_htmltag($journalUrl).'">'.$langs->trans('DynamicPricesSupplierJournal').'</a>', '', $limit);
	print '<div class="div-table-responsive-no-min"><table class="tagtable liste centpercent">';
	$form = new Form($db);
	print '<tr class="liste_titre_filter"><td></td><td></td><td>';
	print $form->selectarray('search_status', array_map(static fn ($state) => $langs->trans($state[0]), $states), $filter, 1, 0, 0, '', 1);
	print '</td><td class="center">'.$form->showFilterButtons().'</td></tr>';
	print '<tr class="liste_titre"><th>'.$langs->trans('Date').'</th><th>'.$langs->trans('Product').'</th><th>'.$langs->trans('Status').'</th><th></th></tr>';
	while (is_object($entry = $db->fetch_object($result))) {
		[$label, $color] = $states[$entry->status];
		print '<tr class="oddeven"><td>'.dol_print_date($db->jdate($entry->date_creation), 'dayhour').'</td>';
		print '<td><a href="'.dol_escape_htmltag($url.'?id='.(int) $entry->rowid).'">'.dol_escape_htmltag($entry->ref).'</a></td>';
		print '<td>'.dolGetBadge($langs->trans($label), '', $color).'</td><td></td></tr>';
	}
	if ($total === 0) {
		print '<tr class="oddeven"><td colspan="4" class="opacitymedium">'.$langs->trans('NoRecordFound').'</td></tr>';
	}
	print '</table></div></form>';
}

llxFooter();
$db->close();
