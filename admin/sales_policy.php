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

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once __DIR__.'/../lib/dynamicsprices.lib.php';
require_once __DIR__.'/../class/dynamicpricessalespolicy.class.php';

if (!isModEnabled('dynamicsprices') || !$user->admin || !empty($user->socid)
	|| !$user->hasRight('dynamicsprices', 'supplierjournal', 'configure')) {
	accessforbidden();
}

$langs->loadLangs(array('admin', 'dynamicsprices@dynamicsprices'));
$url = dol_buildpath('/dynamicsprices/admin/sales_policy.php', 1);
if (GETPOST('action', 'aZ09') === 'setpolicy') {
	$token = GETPOST('token', 'alphanohtml', 2);
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $token === '' || !hash_equals(currentToken(), $token)) {
		accessforbidden($langs->trans('ErrorBadToken'));
	}

	$input = array('mode' => GETPOST('mode', 'aZ09', 2));
	foreach (DynamicPricesSalesPolicy::THRESHOLDS as $key => $label) {
		$value = trim(GETPOST($key, 'alphanohtml', 2));
		$input[$key] = $value === '' ? null : str_replace(',', '.', $value);
	}
	$current = DynamicPricesSalesPolicy::current();
	$input['revision'] = $current['revision'] ?? '';
	$policy = DynamicPricesSalesPolicy::validate($input);
	if ($policy !== null && $policy !== $current) {
		$policy['revision'] = bin2hex(random_bytes(16));
	}
	if ($policy === null) {
		setEventMessages($langs->trans('DynamicPricesPolicyInvalid'), null, 'errors');
	} elseif (dolibarr_set_const($db, DynamicPricesSalesPolicy::SETTING, json_encode($policy), 'chaine', 0, '', (int) $conf->entity) < 0) {
		setEventMessages($langs->trans('Error'), null, 'errors');
	} else {
		setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
	}
	header('Location: '.$url);
	exit;
}

$policy = DynamicPricesSalesPolicy::current();
$form = new Form($db);
$title = $langs->trans('DynamicPricesSalesPolicy');
$back = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?search_keyword=dynamicsprices">'.$langs->trans('BackToModuleList').'</a>';
llxHeader('', $title);
print load_fiche_titre($title, $back, 'title_setup');
print dol_get_fiche_head(dynamicspricesAdminPrepareHead(), 'sales_policy', $title, -1, 'logo.png@dynamicsprices');
if ($policy === null) {
	print info_admin($langs->trans('DynamicPricesPolicyInvalid'), 0, 0, 'warning');
	$policy = DynamicPricesSalesPolicy::DEFAULTS;
}
print '<p>'.dol_escape_htmltag($langs->trans('DynamicPricesPolicyHelp')).'</p>';
print '<form method="post" action="'.dol_escape_htmltag($url).'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="setpolicy">';
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><th>'.$langs->trans('Parameter').'</th><th>'.$langs->trans('Value').'</th></tr>';
$modes = array_map(static fn ($label) => $langs->trans($label), DynamicPricesSalesPolicy::MODES);
print '<tr class="oddeven"><td><label for="mode">'.$langs->trans('Mode').'</label></td><td>';
print $form->selectarray('mode', $modes, $policy['mode'], 0, 0, 0, '', 1);
print '</td></tr>';
foreach (DynamicPricesSalesPolicy::THRESHOLDS as $key => $label) {
	print '<tr class="oddeven"><td><label for="'.$key.'">'.$langs->trans($label).'</label></td>';
	print '<td><input class="flat width75" id="'.$key.'" name="'.$key.'" inputmode="decimal" required value="';
	print dol_escape_htmltag((string) $policy[$key]).'"> %</td></tr>';
}
print '</table></div><div class="center"><button type="submit" class="button">'.$langs->trans('Save').'</button></div></form>';
print dol_get_fiche_end();
llxFooter();
$db->close();
