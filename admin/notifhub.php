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
require_once __DIR__.'/../class/cron_notifhub.class.php';

$entity = (int) $conf->entity;
if (!isModEnabled('dynamicsprices') || !$user->admin || !empty($user->socid) || $entity <= 0
	|| !$user->hasRight('dynamicsprices', 'supplierjournal', 'configure')) {
	accessforbidden();
}

$langs->loadLangs(array('admin', 'cron', 'users', 'errors', 'dynamicsprices@dynamicsprices'));
$hookmanager->initHooks(array('dynamicspricesnotifhub', 'globalsetup'));
$url = dol_buildpath('/dynamicsprices/admin/notifhub.php', 1);
$settings = Cron_NotifHub::current();
$mode = $settings['mode'] ?? 'off';
$journal = new DynamicPricesSupplierJournal($db);

if (GETPOST('action', 'aZ09') === 'savenotifhub') {
	$token = GETPOST('token', 'alphanohtml', 2);
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $token === '' || !hash_equals(currentToken(), $token)) {
		accessforbidden($langs->trans('ErrorBadToken'));
	}

	try {
		$next = Cron_NotifHub::validate(GETPOST('mode', 'aZ09', 2), GETPOST('recipients', 'array', 2) ?: array(), $settings['after'] ?? 0);
		if ($next === null) {
			setEventMessages($langs->trans('DynamicPricesNotifHubInvalid'), null, 'errors');
		} else {
			if ($next['mode'] !== 'off') {
				foreach ($next['recipients'] as $id) {
					if ($journal->recipient($entity, $id) === null) {
						setEventMessages($langs->trans('DynamicPricesNotifHubInvalid'), null, 'errors');
						header('Location: '.$url);
						exit;
					}
				}
				if ($mode === 'off') {
					$next['after'] = (new Cron_NotifHub($db))->lastEventId($entity);
				}
			}
			if (dolibarr_set_const($db, Cron_NotifHub::SETTING, json_encode($next, JSON_THROW_ON_ERROR), 'chaine', 0, '', $entity) <= 0) {
				throw new RuntimeException('notifhub_settings');
			}
			setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
		}
	} catch (Throwable $e) {
		setEventMessages($langs->trans('Error'), null, 'errors');
	}
	header('Location: '.$url);
	exit;
}

$modes = array_map(static function (string $key) use ($langs): string {
	return $langs->trans($key);
}, Cron_NotifHub::MODES);
$ids = array();
$sql = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'user WHERE entity = '.$entity.' AND statut = 1 AND (fk_soc IS NULL OR fk_soc = 0)';
$result = $db->query($sql);
if ($result) {
	while (is_object($row = $db->fetch_object($result))) {
		$ids[] = (int) $row->rowid;
	}
	$db->free($result);
}

$title = $langs->trans('DynamicPricesNotifHub');
$back = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?search_keyword=dynamicsprices">'.$langs->trans('BackToModuleList').'</a>';
$form = new Form($db);
llxHeader('', $title);
print load_fiche_titre($title, $back, 'title_setup');
print dol_get_fiche_head(dynamicspricesAdminPrepareHead(), 'notifhub', $title, -1);
if ($settings === null || !$result) {
	print info_admin($langs->trans('DynamicPricesNotifHubError'), 0, 0, 'warning');
}
if (!isModEnabled('notifhub')) {
	print info_admin($langs->trans('DynamicPricesNotifHubUnavailable'), 0, 0, 'warning');
}
print '<p>'.dol_escape_htmltag($langs->transnoentities('DynamicPricesNotifHubHelp')).'</p>';
if (isModEnabled('cron')) {
	print '<p><a href="'.DOL_URL_ROOT.'/cron/list.php">'.$langs->trans('DynamicPricesNotifHubCronLink').'</a></p>';
} else {
	print info_admin($langs->trans('DynamicPricesNotifHubCronUnavailable'), 0, 0, 'warning');
}
print '<form method="post" action="'.dol_escape_htmltag($url).'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="savenotifhub">';
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><th>'.$langs->trans('Parameter').'</th><th>'.$langs->trans('Value').'</th></tr>';
print '<tr class="oddeven"><td><label for="mode">'.$langs->trans('DynamicPricesNotifHubMode').'</label></td><td>';
print $form->selectarray('mode', $modes, $mode, 0, 0, 0, '', 0, 0, 0, '', 'minwidth200', 1).'</td></tr>';
print '<tr class="oddeven"><td><label for="recipients">'.$langs->trans('DynamicPricesDigestRecipients').'</label></td><td>';
print $form->select_dolusers($settings['recipients'] ?? array(), 'recipients', 0, null, 0, $ids ?: array(-1), '', (string) $entity, 0, 0, '', 0, '', 'minwidth200', 1, 0, true);
print '</td></tr></table></div><div class="center"><button type="submit" class="button">'.$langs->trans('Save').'</button></div></form>';
print dol_get_fiche_end();
llxFooter();
$db->close();
