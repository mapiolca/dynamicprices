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
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
require_once __DIR__.'/../lib/dynamicsprices.lib.php';
require_once __DIR__.'/../class/dynamicpricesdailydigest.class.php';

if (!isModEnabled('dynamicsprices') || !$user->admin || !empty($user->socid) || (int) $conf->entity <= 0
	|| !$user->hasRight('dynamicsprices', 'supplierjournal', 'configure')) {
	accessforbidden();
}

$langs->loadLangs(array('admin', 'cron', 'users', 'errors', 'dynamicsprices@dynamicsprices'));
$entity = (int) $conf->entity;
$url = dol_buildpath('/dynamicsprices/admin/daily_digest.php', 1);
$digest = new DynamicPricesDailyDigest($db);
$settings = DynamicPricesDailyDigest::current();
$validSettings = $settings !== null;
$settings = $settings ?? DynamicPricesDailyDigest::defaults();
$action = GETPOST('action', 'aZ09');
$hookmanager->initHooks(array('dynamicspricesdailydigest', 'globalsetup'));

if ($action === 'savedigest') {
	$token = GETPOST('token', 'alphanohtml', 2);
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $token === '' || !hash_equals(currentToken(), $token)) {
		accessforbidden($langs->trans('ErrorBadToken'));
	}
	$input = $settings;
	$input['time'] = GETPOST('send_time', 'alphanohtml', 2);
	$input['timezone'] = GETPOST('timezone', 'alphanohtml', 2);
	$input['template'] = GETPOSTINT('template', 2);
	if ($input['template'] === -1) {
		$input['template'] = 0;
	}
	$input['recipients'] = GETPOST('recipients', 'array', 2) ?: array();
	$toggle = GETPOST('toggle', 'aZ09', 2);
	if ($toggle === 'enabled' || $toggle === 'empty') {
		$input[$toggle] = !$input[$toggle];
	}
	$validated = DynamicPricesDailyDigest::validate($input);
	try {
		if ($validated === null || ($validated['enabled'] && $digest->template($entity, $validated['template']) === null)) {
			setEventMessages($langs->trans('DynamicPricesDigestInvalid'), null, 'errors');
		} else {
			foreach ($validated['enabled'] ? $validated['recipients'] : array() as $id) {
				if ($digest->recipient($entity, $id) === null) {
					$validated = null;
					break;
				}
			}
			if ($validated === null) {
				setEventMessages($langs->trans('DynamicPricesDigestInvalidRecipient'), null, 'errors');
			} elseif (dolibarr_set_const($db, DynamicPricesDailyDigest::SETTING, json_encode($validated, JSON_THROW_ON_ERROR), 'chaine', 0, '', $entity) <= 0) {
				setEventMessages($langs->trans('Error'), null, 'errors');
			} else {
				setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
			}
		}
	} catch (Throwable $e) {
		setEventMessages($langs->trans('Error'), null, 'errors');
	}
	header('Location: '.$url);
	exit;
}

$cron = array();
$templates = array();
$deliveries = array();
$eligibleIds = array();
$readError = false;
try {
	$templates = $digest->templates($entity);
	$defaultTemplate = $digest->template($entity, 0);
	if ($defaultTemplate !== null) {
		$templates = array(0 => $langs->transnoentities('DynamicPricesDigestDefaultTemplate', $defaultTemplate->label)) + $templates;
	}
	foreach ($digest->rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'user WHERE entity = '.$entity
		." AND statut = 1 AND (fk_soc IS NULL OR fk_soc = 0) AND email <> ''") as $candidate) {
		$eligibleIds[] = (int) $candidate->rowid;
	}
	if (isModEnabled('cron')) {
		require_once DOL_DOCUMENT_ROOT.'/cron/class/cronjob.class.php';
		$cron = $digest->rows('SELECT rowid FROM '.MAIN_DB_PREFIX."cronjob WHERE entity = ".$entity
			." AND module_name = 'dynamicsprices' AND objectname = 'Cron_DailyDigest' AND methodename = '".DynamicPricesDailyDigest::JOB."'"
			.' AND status = '.Cronjob::STATUS_ENABLED.' LIMIT 1');
	}
	$deliveries = $digest->rows('SELECT r.report_day, d.status, d.attempts, d.date_attempt, u.login'
		.' FROM '.MAIN_DB_PREFIX.DynamicPricesDailyDigest::DELIVERY.' AS d'
		.' INNER JOIN '.MAIN_DB_PREFIX.DynamicPricesDailyDigest::REPORT.' AS r ON r.rowid = d.fk_digest AND r.entity = d.entity'
		.' LEFT JOIN '.MAIN_DB_PREFIX.'user AS u ON u.rowid = d.fk_user AND u.entity = d.entity'
		.' WHERE d.entity = '.$entity.' ORDER BY d.rowid DESC LIMIT 20');
} catch (Throwable $e) {
	$readError = true;
}

$title = $langs->trans('DynamicPricesDailyDigest');
$back = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?search_keyword=dynamicsprices">'.$langs->trans('BackToModuleList').'</a>';
$form = new Form($db);
llxHeader('', $title);
print load_fiche_titre($title, $back, 'title_setup');
print dol_get_fiche_head(dynamicspricesAdminPrepareHead(), 'daily_digest', $title, -1);
if (!$validSettings || $readError) {
	print info_admin($langs->trans(!$validSettings ? 'DynamicPricesDigestInvalid' : 'DynamicPricesDigestReadError'), 0, 0, 'warning');
}
if (!$cron) {
	print info_admin($langs->trans('DynamicPricesDigestCronInactive'), 0, 0, 'warning');
}
print '<p>'.dol_escape_htmltag($langs->transnoentities('DynamicPricesDigestHelp', $langs->transnoentities('ModuleDynamicsPricesName'))).'</p>';
print '<form method="post" action="'.dol_escape_htmltag($url).'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="savedigest">';
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><th>'.$langs->trans('Parameter').'</th><th>'.$langs->trans('Value').'</th></tr>';
foreach (array('enabled' => 'DynamicPricesDigestEnable', 'empty' => 'DynamicPricesDigestSendEmpty') as $key => $label) {
	$name = $langs->trans($label);
	$active = $settings[$key];
	print '<tr class="oddeven"><td>'.$name.'</td><td><button type="submit" class="bordertransp nopadding cursorpointer" name="toggle" value="'.$key.'" role="switch" aria-label="';
	print dol_escape_htmltag($langs->transnoentities($label)).'" aria-checked="'.($active ? 'true' : 'false').'">';
	print img_picto('', $active ? 'switch_on' : 'switch_off').'</button></td></tr>';
}
print '<tr class="oddeven"><td><label for="send_time">'.$langs->trans('DynamicPricesDigestTime').'</label></td><td>';
print '<input class="flat width75" id="send_time" name="send_time" type="time" required value="'.dol_escape_htmltag($settings['time']).'"></td></tr>';
$zones = DateTimeZone::listIdentifiers();
print '<tr class="oddeven"><td><label for="timezone">'.$langs->trans('DynamicPricesDigestTimezone').'</label></td><td>';
print $form->selectarray('timezone', array_combine($zones, $zones), $settings['timezone'], 0, 0, 0, '', 0, 0, 0, '', 'minwidth200', 1).'</td></tr>';
print '<tr class="oddeven"><td><label for="recipients">'.$langs->trans('DynamicPricesDigestRecipients').'</label></td><td>';
print $form->select_dolusers($settings['recipients'], 'recipients', 0, null, 0, $eligibleIds ?: array(-1), '', (string) $entity, 0, 0, '', 0, '', 'minwidth200', 1, 0, true);
print '</td></tr>';
print '<tr class="oddeven"><td><label for="template">'.$langs->trans('EmailTemplate').'</label></td><td>';
print $form->selectarray('template', $templates, $settings['template'], isset($templates[0]) ? 0 : 1, 0, 0, '', 0, 0, 0, '', 'minwidth200', 1);
print ' <a href="'.DOL_URL_ROOT.'/admin/mails_templates.php">'.$langs->trans('EMailTemplates').'</a></td></tr>';
print '</table></div><div class="center"><button type="submit" class="button">'.$langs->trans('Save').'</button></div></form>';

print load_fiche_titre($langs->trans('DynamicPricesDigestDeliveries'), '', '');
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><th>'.$langs->trans('Date').'</th><th>'.$langs->trans('User').'</th><th>'.$langs->trans('Status').'</th>';
print '<th>'.$langs->trans('DynamicPricesDigestAttempts').'</th><th>'.$langs->trans('DynamicPricesDigestLastAttempt').'</th></tr>';
$statuses = array('pending' => 'info', 'sending' => 'info', 'sent' => 'success', 'failed' => 'danger', 'uncertain' => 'warning', 'skipped' => 'secondary');
foreach ($deliveries as $delivery) {
	$status = (string) $delivery->status;
	$badge = isset($statuses[$status]) ? dolGetBadge($langs->trans('DynamicPricesDigestStatus'.ucfirst($status)), '', $statuses[$status]) : '';
	print '<tr class="oddeven"><td>'.dol_escape_htmltag((string) $delivery->report_day).'</td>';
	print '<td>'.dol_escape_htmltag((string) $delivery->login).'</td><td>'.$badge.'</td><td>'.(int) $delivery->attempts.'</td>';
	print '<td>'.($delivery->date_attempt ? dol_print_date($db->jdate($delivery->date_attempt), 'dayhour') : '').'</td></tr>';
}
if (!$deliveries) {
	print '<tr class="oddeven"><td colspan="5"><span class="opacitymedium">'.$langs->trans('NoRecordFound').'</span></td></tr>';
}
print '</table></div>';
print dol_get_fiche_end();
llxFooter();
$db->close();
