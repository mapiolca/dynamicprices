<?php
/* Copyright (C) 2026		Pierre Ardoin		<developpeur@lesmetiersdubatiment.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

require_once DOL_DOCUMENT_ROOT.'/core/class/commonhookactions.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.commande.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.product.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once __DIR__.'/../lib/dynamicsprices.lib.php';
require_once __DIR__.'/dynamicpricescostservice.class.php';

/**
 * Hooks for DynamicsPrices module.
 */
class ActionsDynamicsPrices extends CommonHookActions
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';
	/** @var string[] */
	public $errors = array();
	/** @var string[] */
	public $warnings = array();

	/**
	 * Constructor.
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Execute hook actions.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject $object Current object
	 * @param string $action Current action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function doActions($parameters, &$object, &$action, $hookmanager)
	{
		if ($this->isHookContext($parameters, 'productpricecard') && $action === 'dynamicsprices_set_sales_management') {
			$result = $this->doSalesManagementAction($object);
			if ($result < 0) {
				$action = '';
			}
			return $result;
		}
		dol_syslog(__METHOD__.' - Start doActions with action='.$action, LOG_DEBUG);

		if ($this->isProductCostContext($parameters)) {
			return $this->doProductCostActions($parameters, $object, $action, $hookmanager);
		}

		if (!$this->isHookContext($parameters, 'ordersuppliercard')) {
			dol_syslog(__METHOD__.' - Skip: unsupported context', LOG_DEBUG);
			return 0;
		}

		if (!getDolGlobalInt('LMDB_ADD_UPDATE_SUPPLIER_PRICE_ON_SUBMIT')) {
			dol_syslog(__METHOD__.' - Skip: option LMDB_ADD_UPDATE_SUPPLIER_PRICE_ON_SUBMIT disabled', LOG_DEBUG);
			return 0;
		}

		global $conf, $user;
		// Recent native cards submit directly from their order modal.
		// Insert the optional tariff proposal before the native transaction starts.
		if ($action === 'confirm_commande' && GETPOST('confirm', 'alpha') === 'yes'
			&& $object instanceof CommandeFournisseur && (int) $object->entity === (int) $conf->entity
			&& $user->hasRight('fournisseur', 'lire') && $user->hasRight('fournisseur', 'commande', 'commander')
			&& empty($user->socid)
			&& in_array((int) $object->status, array(CommandeFournisseur::STATUS_VALIDATED, CommandeFournisseur::STATUS_ACCEPTED), true)) {
			try {
				if ($this->filterPriceDifferences($this->getOrderSupplierPriceDifferences($object, true))) {
					$action = 'commande';
				}
			} catch (Throwable $exception) {
				$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceWriteFailed');
				return -1;
			}
			return 0;
		}
		if ($action !== 'dynamicsprices_confirm_commande') {
			dol_syslog(__METHOD__.' - Skip: action is not dynamicsprices_confirm_commande', LOG_DEBUG);
			return 0;
		}
		if (GETPOST('dynamicsprices_modal', 'alpha') !== '1') {
			dol_syslog(__METHOD__.' - Skip: request is not from dynamicsprices modal', LOG_DEBUG);
			return 0;
		}

		if (!isModEnabled('dynamicsprices') || !$object instanceof CommandeFournisseur
			|| (int) $object->id <= 0 || (int) $object->entity !== (int) $conf->entity
			|| !in_array((int) $object->status, array(CommandeFournisseur::STATUS_VALIDATED, CommandeFournisseur::STATUS_ACCEPTED), true)
			|| !$user->hasRight('fournisseur', 'commande', 'commander') || !empty($user->socid)) {
			$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceAccessDenied');
			return -1;
		}
		// main.inc.php validates the token before hooks run; refuse missing tokens as well.
		if (GETPOST('token', 'alphanohtml') === '') {
			$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceAccessDenied');
			return -1;
		}
		$confirm = GETPOST('dynamicsprices_update_prices', 'alpha');
		if (!in_array($confirm, array('yes', 'no'), true)) {
			$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceInvalidInput');
			return -1;
		}
		if ($confirm === 'no' || GETPOST('dynamicsprices_skip_update', 'alpha') === '1') {
			$action = 'confirm_commande';
			$_POST['confirm'] = 'yes';
			$_REQUEST['confirm'] = 'yes';
			return 0;
		}

		$selectedRows = GETPOST('dynamicsprices_apply_line', 'array');
		if (!is_array($selectedRows)) {
			$selectedRows = array();
		}
		$postedRowsData = GETPOST('dynamicsprices_data', 'array');
		if (!is_array($postedRowsData)) {
			$postedRowsData = array();
		}
		dol_syslog(__METHOD__.' - Selected supplier price lines='.implode(',', array_keys($selectedRows)), LOG_DEBUG);

		try {
			$differences = $this->getOrderSupplierPriceDifferences($object, true);
		} catch (Throwable $exception) {
			$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceWriteFailed');
			return -1;
		}
		$updates = array();
		foreach ($differences as $lineId => $diff) {
			if (!isset($selectedRows[$lineId])) {
				continue;
			}
			if (!isset($postedRowsData[$lineId]) || !is_array($postedRowsData[$lineId])) {
				$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceInvalidInput');
				return -1;
			}
			foreach (array('qty', 'unitquantity', 'vat', 'unitprice', 'discount', 'supplier_ref') as $field) {
				if (!isset($postedRowsData[$lineId][$field]) || !is_scalar($postedRowsData[$lineId][$field])) {
					$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceInvalidInput');
					return -1;
				}
			}
			if (!isset($postedRowsData[$lineId]['expected_unitprice'], $postedRowsData[$lineId]['current_rowid'])
				|| !is_scalar($postedRowsData[$lineId]['expected_unitprice'])
				|| !is_scalar($postedRowsData[$lineId]['current_rowid'])
				|| (int) $postedRowsData[$lineId]['current_rowid'] !== (int) $diff['current_rowid']
				|| !$this->areDecimalValuesEqual($postedRowsData[$lineId]['expected_unitprice'], $diff['current_unitprice'])) {
				$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceConcurrentChange');
				return -1;
			}
			$preparedDiff = $this->applyPostedValuesToDiff((int) $lineId, $diff, $postedRowsData);
			if ($this->hasSupplierPricePersistChange($preparedDiff)) {
				$updates[(int) $lineId] = $preparedDiff;
			}
		}
		// Only the native submission trigger writes prices, inside the order transaction.
		$object->context['dynamicsprices_supplier_updates'] = $updates;
		$action = 'confirm_commande';
		dol_syslog(__METHOD__.' supplier updates prepared order='.(int) $object->id.' entity='.(int) $object->entity.' count='.count($updates), LOG_INFO);
		return 0;
	}

	/**
	 * Persist prepared prices in the native ORDER_SUPPLIER_SUBMIT transaction.
	 * No request/session data is read here; the caller owns the final commit.
	 *
	 * @param CommandeFournisseur $object Submitted supplier order
	 * @return int Negative on error, positive on success
	 */
	public function applySupplierPriceUpdates($object)
	{
		global $conf, $user;
		$updates = $object->context['dynamicsprices_supplier_updates'] ?? array();
		unset($object->context['dynamicsprices_supplier_updates']);
		if (!is_array($updates) || (int) $object->entity !== (int) $conf->entity
			|| !$user->hasRight('fournisseur', 'commande', 'commander') || !empty($user->socid)) {
			$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceAccessDenied');
			return -1;
		}
		try {
			foreach ($updates as $lineId => $diff) {
				if (!is_array($diff) || (int) ($diff['fk_soc'] ?? 0) !== (int) $object->socid
					|| $this->upsertSupplierPriceFromDiff($diff) < 0) {
					if (!$this->error) {
						$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceInvalidInput');
					}
					return -1;
				}
				dol_syslog(__METHOD__.' supplier update staged order='.(int) $object->id.' entity='.(int) $object->entity.' line='.(int) $lineId.' product='.(int) $diff['fk_product'].' new='.price2num($diff['unitprice'], 'MU').' awaiting native order commit', LOG_INFO);
			}
		} catch (Throwable $exception) {
			$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceWriteFailed');
			dol_syslog(__METHOD__.' supplier update failed order='.(int) $object->id.' exception='.get_class($exception), LOG_ERR);
			return -1;
		}
		return 1;
	}

	/**
	 * @param array<string,mixed> $parameters Native email templates hook parameters
	 * @return int
	 */
	public function emailElementlist($parameters)
	{
		global $langs, $user;
		if (isModEnabled('dynamicsprices') && $user->hasRight('dynamicsprices', 'supplierjournal', 'configure')) {
			require_once __DIR__.'/../core/modules/modDynamicsPrices.class.php';
			$langs->load('dynamicsprices@dynamicsprices');
			$this->results['dynamicsprices'] = img_picto('', modDynamicsPrices::PICTO, 'class="pictofixedwidth"')
				.dol_escape_htmltag($langs->transnoentities('ModuleDynamicsPricesName'));
		}
		return 0;
	}

	/**
	 * Display DynamicPrices cost block in the native supplier prices tab form.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject $object Current object
	 * @param string $action Current action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function formObjectOptions($parameters, &$object, &$action, $hookmanager)
	{
		if ($this->isHookContext($parameters, 'productpricecard')) {
			$this->resprints = ($this->resprints ?? '').$this->renderSalesManagement($object, true);
			return 0;
		}
		if (!$this->isProductCostContext($parameters)) {
			return 0;
		}

		global $conf, $langs, $user;
		$langs->load('dynamicsprices@dynamicsprices');

		if (!$this->canUseCost($user, 'read')) {
			return 0;
		}

		$productId = $this->getProductIdFromObject($object);
		if ($productId <= 0) {
			return 0;
		}

		$service = new DynamicPricesCostService($this->db);
		$record = $service->getDynamicCostRecord($productId, (int) $conf->entity);
		$product = $this->fetchProductForCostDisplay($productId);
		$this->resprints .= $this->renderProductCostBlock(is_object($product) ? $product : $object, $record, true);

		return 0;
	}

	/**
	 * Display DynamicPrices cost block on supplier prices tab view.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject $object Current object
	 * @param string $action Current action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function addMoreActionsButtons($parameters, &$object, &$action, $hookmanager)
	{
		if ($this->isHookContext($parameters, 'productpricecard')) {
			print $this->renderSalesManagement($object, false);
			return 0;
		}
		if (!$this->isProductCostContext($parameters)) {
			return 0;
		}
		if (in_array($action, array('create_price', 'edit_price'), true)) {
			return 0;
		}

		global $conf, $langs, $user;
		$langs->load('dynamicsprices@dynamicsprices');

		if (!$this->canUseCost($user, 'read')) {
			return 0;
		}

		$productId = $this->getProductIdFromObject($object);
		if ($productId <= 0) {
			return 0;
		}

		$service = new DynamicPricesCostService($this->db);
		$record = $service->getDynamicCostRecord($productId, (int) $conf->entity);
		$product = $this->fetchProductForCostDisplay($productId);

		print $this->renderProductCostBlock(is_object($product) ? $product : $object, $record, false);

		return 0;
	}

	/**
	 * Execute the explicit sales-management POST. main.inc.php also checks CSRF.
	 *
	 * @param CommonObject $object Current product
	 * @return int
	 */
	private function doSalesManagementAction($object)
	{
		global $langs, $user;
		$langs->load('dynamicsprices@dynamicsprices');
		if (!isModEnabled('dynamicsprices') || !empty($user->socid) || !$user->hasRight('dynamicsprices', 'cost', 'write')) {
			accessforbidden();
		}
		$token = GETPOST('token', 'alphanohtml');
		$managed = GETPOST('managed', 'alpha');
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($token) || $token === ''
			|| !isset($_SESSION['token']) || !is_string($_SESSION['token']) || !hash_equals($_SESSION['token'], $token)) {
			accessforbidden($langs->trans('ErrorBadToken'));
		}
		if (!in_array($managed, array('0', '1'), true) || !($object instanceof Product) || (int) $object->id <= 0) {
			accessforbidden();
		}
		require_once __DIR__.'/dynamicpricessalesmanagement.class.php';
		$management = new DynamicPricesSalesManagement($this->db);
		if ($management->setManaged((int) $object->id, $managed === '1', $user) < 0) {
			setEventMessages($langs->trans($management->error), null, 'errors');
			return -1;
		}
		setEventMessages($langs->trans('RecordSaved'), null, 'mesgs');
		header('Location: '.DOL_URL_ROOT.'/product/price.php?id='.((int) $object->id));
		exit;
	}

	/**
	 * Native switch pictograms and a standard POST form; no parallel AJAX field writer.
	 * Editing a native price shows a read-only row instead of nesting another form.
	 *
	 * @param CommonObject $product Current product
	 * @param bool $asRow Render inside the native edit form
	 * @return string
	 */
	private function renderSalesManagement($product, $asRow)
	{
		global $langs, $user;
		if (!isModEnabled('dynamicsprices') || !empty($user->socid) || !($product instanceof Product)
			|| (!$user->hasRight('dynamicsprices', 'cost', 'read') && !$user->hasRight('dynamicsprices', 'cost', 'write'))) {
			return '';
		}
		$nativePermission = (int) $product->type === Product::TYPE_SERVICE ? 'service' : 'produit';
		if (!checkUserAccessToObject($user, array($nativePermission), $product, 'product&product')) {
			return '';
		}
		$langs->load('dynamicsprices@dynamicsprices');
		require_once __DIR__.'/dynamicpricessalesmanagement.class.php';
		$management = new DynamicPricesSalesManagement($this->db);
		$state = $management->getState($product);
		$canChange = !$asRow && !$state['locked'] && $user->hasRight('dynamicsprices', 'cost', 'write')
			&& $user->hasRight($nativePermission, 'creer') && dynamicsprices_can_update_shared_selling_prices('sales_management_ui');
		$title = $langs->trans('DynamicPricesSalesManagedLabel');
		$reason = $langs->trans($state['reason']);
		$showReason = !$state['managed'];
		$label = dol_escape_htmltag($title);
		if (!$state['locked'] && !dynamicsprices_can_update_shared_selling_prices('sales_management_ui')) {
			$reason = $langs->transnoentities('DynamicPricesSalesSharedReadOnly');
			$form = new Form($this->db);
			$label = $form->textwithpicto($label, dol_escape_htmltag($reason), 1, 'info', 'valignmiddle', 0, 3, 'dynamicpricessharedsales'.$product->id);
			$showReason = false;
		}
		$icon = img_picto($reason, $state['managed'] ? 'switch_on' : 'switch_off');
		$label = '<span data-dynamicsprices-sales-label>'.$label.'</span>';
		$html = $asRow ? '<tr><td class="titlefield">'.$label.'</td><td>' : '<div class="inline-block marginbottomonly" data-dynamicsprices-sales-management>'.$label.' ';
		if ($canChange) {
			$html .= '<form class="inline-block" method="POST" action="'.DOL_URL_ROOT.'/product/price.php">';
			$html .= '<input type="hidden" name="token" value="'.newToken().'">';
			$html .= '<input type="hidden" name="id" value="'.((int) $product->id).'">';
			$html .= '<input type="hidden" name="action" value="dynamicsprices_set_sales_management">';
			$html .= '<input type="hidden" name="managed" value="'.($state['managed'] ? '0' : '1').'">';
			$html .= '<button type="submit" class="bordertransp nopadding cursorpointer valignmiddle" role="switch" aria-checked="'.($state['managed'] ? 'true' : 'false').'" aria-label="'.dol_escape_htmltag($title).'">';
			$html .= $icon.'</button></form>';
		} else {
			$html .= '<span role="switch" aria-disabled="true" aria-checked="'.($state['managed'] ? 'true' : 'false').'" aria-label="'.dol_escape_htmltag($title).'">';
			$html .= $icon.'</span>';
		}
		if ($showReason) {
			$html .= ' <span class="opacitymedium">'.dol_escape_htmltag($reason).'</span>';
		}
		$html .= $asRow ? '</td></tr>' : '</div>';
		if (!$asRow) {
			// The native view has no hook between the VAT row and the selling prices.
			// Keep the original form usable if JavaScript or the expected layout is absent.
			$vatLabel = json_encode($langs->transnoentities('DefaultTaxRate'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
			$html .= '<script>
				(() => {
					const control = document.currentScript.previousElementSibling;
					const fields = document.querySelectorAll(".fichecenter > .underbanner + table.tableforfield");
					if (!control || fields.length !== 1 || fields[0].closest("form")) return;
					const vatRow = Array.from(fields[0].rows).find(row => row.cells[0]?.textContent.trim() === '.$vatLabel.');
					const label = control.querySelector("[data-dynamicsprices-sales-label]");
					if (!vatRow || !label) return;
					const row = document.createElement("tr");
					const labelCell = row.insertCell();
					labelCell.className = vatRow.cells[0].className;
					labelCell.append(label);
					const valueCell = row.insertCell();
					valueCell.colSpan = Array.from(vatRow.cells).slice(1).reduce((count, item) => count + item.colSpan, 0);
					vatRow.after(row);
					valueCell.append(control);
					control.classList.remove("marginbottomonly");
				})();
			</script>';
		}
		return $html;
	}

	/**
	 * Execute product cost actions.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject $object Current object
	 * @param string $action Current action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	private function doProductCostActions($parameters, &$object, &$action, $hookmanager)
	{
		global $conf, $langs, $user;

		if (!in_array($action, array('dynamicsprices_recalculate_cost', 'dynamicsprices_preview_cost'), true)) {
			return 0;
		}

		$langs->load('dynamicsprices@dynamicsprices');
		$productId = $this->getProductIdFromObject($object);
		if ($productId <= 0) {
			return 0;
		}

		$service = new DynamicPricesCostService($this->db);
		$entity = (int) $conf->entity;

		if ($action === 'dynamicsprices_preview_cost') {
			if (!$this->canUseCost($user, 'read')) {
				accessforbidden();
			}
			$calculation = $service->calculateProductCost($productId, array('entity' => $entity, 'calculation_context' => 'pricesuppliercard_preview'));
			if (array_key_exists('dynamic_cost_price', $calculation) && $calculation['dynamic_cost_price'] !== null) {
				setEventMessages($langs->trans('DynamicPricesCostPreviewResult', price($calculation['dynamic_cost_price'])), null, 'mesgs');
			} else {
				$message = !empty($calculation['calculation_message']) ? $langs->trans($calculation['calculation_message']) : $langs->trans('DynamicPricesCostNoSource');
				setEventMessages($message, null, 'warnings');
			}

			return 0;
		}

		if (!$this->canUseCost($user, 'write')) {
			accessforbidden();
		}
		if (GETPOST('token', 'alphanohtml') === '') {
			accessforbidden($langs->trans('ErrorBadToken'));
		}

		$result = $service->recalculateProductCost($productId, $user, array('entity' => $entity, 'calculation_context' => 'pricesuppliercard'));
		if ($result < 0) {
			setEventMessages($service->error, $service->errors, 'errors');
			return -1;
		}
		if ($result === 0) {
			$record = $service->getDynamicCostRecord($productId, $entity);
			$message = is_object($record) && !empty($record->calculation_message) ? $langs->trans($record->calculation_message) : $langs->trans('DynamicPricesCostNoSource');
			setEventMessages($message, null, 'warnings');
			$url = $_SERVER['PHP_SELF'].'?id='.$productId;
			header('Location: '.$url);
			exit;
		}
		$priceUpdateResult = dynamicsprices_update_sales_prices_from_dynamic_cost($this->db, $user, $productId, $entity);
		if ($priceUpdateResult < 0) {
			setEventMessages($langs->trans('Error'), null, 'errors');
			return -1;
		}

		setEventMessages($langs->trans('DynamicPricesCostRecalculated'), null, 'mesgs');
		$url = $_SERVER['PHP_SELF'].'?id='.$productId;
		header('Location: '.$url);
		exit;
	}

	/**
	 * Build a confirmation modal with supplier prices to add/update.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject $object Current object
	 * @param string $action Current action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function formConfirm($parameters, &$object, &$action, $hookmanager)
	{
		global $conf, $langs, $user;
		dol_syslog(__METHOD__.' - Start formConfirm with action='.$action, LOG_DEBUG);

		if (!$this->isHookContext($parameters, 'ordersuppliercard')) {
			dol_syslog(__METHOD__.' - Skip: unsupported context', LOG_DEBUG);
			return 0;
		}

		if (!getDolGlobalInt('LMDB_ADD_UPDATE_SUPPLIER_PRICE_ON_SUBMIT')) {
			dol_syslog(__METHOD__.' - Skip: option LMDB_ADD_UPDATE_SUPPLIER_PRICE_ON_SUBMIT disabled', LOG_DEBUG);
			return 0;
		}

		if ($action !== 'commande') {
			dol_syslog(__METHOD__.' - Skip: action is not commande', LOG_DEBUG);
			return 0;
		}

		if (!$object instanceof CommandeFournisseur || (int) $object->entity !== (int) $conf->entity
			|| !$user->hasRight('fournisseur', 'lire') || !$user->hasRight('fournisseur', 'commande', 'commander')
			|| !empty($user->socid)) {
			return 0;
		}

		try {
			$differences = $this->getOrderSupplierPriceDifferences($object, true);
		} catch (Throwable $exception) {
			$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceWriteFailed');
			// The native card ignores negative formConfirm returns and opens its own dialog.
			$this->resprints = '<div class="error">'.dol_escape_htmltag($this->error).'</div>';
			return 1;
		}
		$priceDifferences = $this->filterPriceDifferences($differences);
		if (empty($priceDifferences)) {
			dol_syslog(__METHOD__.' - No supplier unit price difference found, native confirmation will be used', LOG_DEBUG);
			return 0;
		}
		$displayDifferences = $differences;
		dol_syslog(__METHOD__.' - Prepare modal with '.count($displayDifferences).' line(s), including unchanged lines, because at least one supplier unit price differs', LOG_DEBUG);

		$langs->load('dynamicsprices@dynamicsprices');
		$url = $_SERVER['PHP_SELF'].'?id='.(int) $object->id;
		$datecommande = dol_mktime(
			GETPOSTINT('rehour'),
			GETPOSTINT('remin'),
			GETPOSTINT('resec'),
			GETPOSTINT('remonth'),
			GETPOSTINT('reday'),
			GETPOSTINT('reyear')
		);
		if (GETPOSTINT('datecommande') > 0) {
			$datecommande = GETPOSTINT('datecommande');
		}
		$dateParts = dol_getdate($datecommande);
		$methodecommande = GETPOST('methodecommande', 'alpha');
		$comment = GETPOST('comment', 'alphanohtml');
		$csrfToken = newToken();
		$url .= '&token='.$csrfToken;

		$html = '<div id="dynamicsprices_diff_wrapper" class="div-table-responsive-no-min">';
		$html .= '<table class="noborder">';
		$html .= '<tr class="liste_titre">';
		$html .= '<td>&nbsp;</td>';
		$html .= '<td>'.$langs->trans('ProductRef').'</td>';
		$html .= '<td class="center maxwidth100">'.$langs->trans('LMDB_SupplierRef').'</td>';
		$html .= '<td class="center maxwidth50">'.$langs->trans('QtyMin').'</td>';
		$html .= '<td class="center maxwidth100">'.$langs->trans('LMDB_QuantityPackaging').'</td>';
		$html .= '<td class="center maxwidth50">'.$langs->trans('VATRate').'</td>';
		$html .= '<td class="center maxwidth50">'.$langs->trans('LMDB_CurrentUnitPriceHT').'</td>';
		$html .= '<td class="center maxwidth50">'.$langs->trans('LMDB_ProposedUnitPriceHT').'</td>';
		$html .= '<td class="center maxwidth50">'.$langs->trans('LMDB_PriceDeltaHT').'</td>';
		$html .= '<td class="center maxwidth50">'.$langs->trans('LMDB_PriceDirection').'</td>';
		$html .= '<td class="center maxwidth50">'.$langs->trans('Discount').' (%)</td>';
		$html .= '</tr>';

		foreach ($displayDifferences as $lineId => $diff) {
			$html .= '<tr class="oddeven">';
			$html .= '<td><input type="checkbox" name="dynamicsprices_apply_line['.$lineId.']" value="1" checked></td>';
			$html .= '<td>'.$this->getProductNomUrl((int) $diff['fk_product'], $diff['ref']).'</td>';
			$html .= '<td><input class="width100 maxwidth100" type="text" name="dynamicsprices_data['.$lineId.'][supplier_ref]" value="'.dol_escape_htmltag($diff['supplier_ref']).'" required="required"></td>';
			$html .= '<td class="right"><input class="center width50" type="text" name="dynamicsprices_data['.$lineId.'][qty]" value="'.dol_escape_htmltag((string) $diff['qty']).'"></td>';
			$html .= '<td class="right"><input class="center width100" type="text" name="dynamicsprices_data['.$lineId.'][unitquantity]" value="'.dol_escape_htmltag((string) $diff['unitquantity']).'"></td>';
			$html .= '<td class="right"><input class="center width50" type="text" name="dynamicsprices_data['.$lineId.'][vat]" value="'.dol_escape_htmltag((string) $diff['vat']).'"></td>';
			$html .= '<td class="right">'.dol_escape_htmltag((string) $diff['current_unitprice']).'</td>';
			$html .= '<td class="right"><input class="center width50" type="text" name="dynamicsprices_data['.$lineId.'][unitprice]" value="'.dol_escape_htmltag((string) $diff['new_unitprice']).'"></td>';
			$html .= '<td class="right">'.dol_escape_htmltag($this->getPriceDeltaLabel($diff)).'</td>';
			$html .= '<td class="center">'.$this->getPriceDirectionBadgeHtml($diff['price_direction']).'</td>';
			$html .= '<td class="right"><input class="center width50" type="text" name="dynamicsprices_data['.$lineId.'][discount]" value="'.dol_escape_htmltag((string) $diff['discount']).'" placeholder="%"></td>';
			$html .= '<input type="hidden" name="dynamicsprices_data['.$lineId.'][fk_product]" value="'.((int) $diff['fk_product']).'">';
			$html .= '<input type="hidden" name="dynamicsprices_data['.$lineId.'][fk_soc]" value="'.((int) $diff['fk_soc']).'">';
			$html .= '<input type="hidden" name="dynamicsprices_data['.$lineId.'][expected_unitprice]" value="'.dol_escape_htmltag((string) $diff['current_unitprice']).'">';
			$html .= '<input type="hidden" name="dynamicsprices_data['.$lineId.'][current_rowid]" value="'.((int) $diff['current_rowid']).'">';
			$html .= '<input type="hidden" name="dynamicsprices_data['.$lineId.'][fk_availability]" value="'.((int) $diff['fk_availability']).'">';
			$html .= '<input type="hidden" name="dynamicsprices_data['.$lineId.'][delivery_time_days]" value="'.dol_escape_htmltag($diff['delivery_time_days'] === null ? '' : (string) $diff['delivery_time_days']).'">';
			$html .= '<input type="hidden" name="dynamicsprices_data['.$lineId.'][supplier_reputation]" value="'.dol_escape_htmltag((string) $diff['supplier_reputation']).'">';
			$html .= '</tr>';
		}

		$html .= '</table>';
		$html .= '</div>';

		require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
		$form = new Form($this->db);
		$formquestion = array(
			array('type' => 'other', 'name' => 'dynamicsprices_instruction', 'label' => '', 'value' => '<div class="confirmtext">'.dol_escape_htmltag($langs->trans('LMDB_SupplierPriceModalDescription')).'</div>'),
			array('type' => 'other', 'name' => 'dynamicsprices_diff_table', 'label' => '', 'value' => $html),
			array('type' => 'hidden', 'name' => 'dynamicsprices_modal', 'value' => '1'),
			array('type' => 'hidden', 'name' => 'datecommande', 'value' => $datecommande),
			array('type' => 'hidden', 'name' => 'reyear', 'value' => $dateParts['year']),
			array('type' => 'hidden', 'name' => 'remonth', 'value' => $dateParts['mon']),
			array('type' => 'hidden', 'name' => 'reday', 'value' => $dateParts['mday']),
			array('type' => 'hidden', 'name' => 'rehour', 'value' => $dateParts['hours']),
			array('type' => 'hidden', 'name' => 'remin', 'value' => $dateParts['minutes']),
			array('type' => 'hidden', 'name' => 'resec', 'value' => $dateParts['seconds']),
			array('type' => 'hidden', 'name' => 'methodecommande', 'value' => $methodecommande),
			array('type' => 'hidden', 'name' => 'methode', 'value' => $methodecommande),
			array('type' => 'hidden', 'name' => 'comment', 'value' => $comment),
			array('type' => 'hidden', 'name' => 'manual_trigger_send', 'value' => GETPOST('manual_trigger_send', 'alpha')),
		);

		$this->resprints = $form->formconfirm(
			$url,
			$langs->trans('LMDB_SupplierPriceModalTitle'),
			'',
			'dynamicsprices_confirm_commande',
			$formquestion,
			'yes',
			0,
			'auto',
			'auto',
			0,
			$langs->trans('Validate'),
			$langs->trans('LMDB_Ignore')
		);

		// Checked lines are the only update choice. The core caches confirm before
		// doActions, so preserve its confirmation separately from the line selection.
		$this->resprints = preg_replace('/<select\b[^>]*name="confirm"[^>]*>.*?<\/select>/s', '', $this->resprints);
		$this->resprints = str_replace('</form>', '<input type="hidden" name="confirm" value="yes"><input type="hidden" name="dynamicsprices_update_prices" value="yes"></form>', $this->resprints);
		// The dialog already carries the title; the confirmation body is neutral.
		$this->resprints = str_replace('<div class="valid">', '<div>', $this->resprints);
		$this->resprints = preg_replace('/<div class="validtitre">.*?<\/div>\s*/s', '', $this->resprints);
		$this->resprints = str_replace(array('<div style="padding-top: 20px;"></div>', '<div class="inline-block"></div>', "</form>\n<br>"), array('', '', "</form>\n"), $this->resprints);
		// Keep the native POST form intact inside the native jQuery UI dialog.
		// Closing the dialog has no handler and never submits the order.
		$this->resprints = '<div id="dynamicsprices_supplier_confirmation">'.$this->resprints.'</div>';
		if (!empty($conf->use_javascript_ajax)) {
			$dialogTitle = json_encode($langs->transnoentities('LMDB_SupplierPriceModalTitle'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
			$validateLabel = json_encode($langs->transnoentities('Validate'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
			$cancelLabel = json_encode($langs->transnoentities('Cancel'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
			$this->resprints .= '<script nonce="'.getNonce().'">jQuery(function ($) {
				var dialog = $("#dynamicsprices_supplier_confirmation");
				if (typeof $.fn.dialog !== "function" || dialog.hasClass("ui-dialog-content")) { return; }
				var form = dialog.find("form");
				form.find("input[type=submit]").parent(".inline-block").hide();
				dialog.dialog({modal: true, title: '.$dialogTitle.', width: Math.min(1200, $(window).width() - 32),
					maxHeight: $(window).height() - 64, height: "auto", closeOnEscape: true,
					buttons: [
						{text: '.$validateLabel.', click: function () { form[0].requestSubmit(); }},
						{text: '.$cancelLabel.', click: function () { dialog.dialog("close"); }}
					]});
				form.on("submit.dynamicsprices", function () {
					dialog.dialog("widget").find(".ui-dialog-buttonpane button").prop("disabled", true);
				});
			});</script>';
		}

		dol_syslog(__METHOD__.' - Custom confirmation modal rendered', LOG_DEBUG);
		return 1;
	}

	/**
	 * Get supplier price differences between order lines and current supplier prices.
	 *
	 * @param CommandeFournisseur $object Supplier order
	 * @param bool $includeUnchanged Include unchanged lines for display purposes
	 * @return array<int,array<string,mixed>>
	 */
	private function getOrderSupplierPriceDifferences($object, $includeUnchanged = false)
	{
		global $user;
		$differences = array();
		if (empty($object->id) || empty($object->socid)) {
			dol_syslog(__METHOD__.' - Skip comparison: missing order id or supplier id', LOG_DEBUG);
			return $differences;
		}

		if (empty($object->lines) || !is_array($object->lines)) {
			$object->fetch_lines();
		}

		foreach ($object->lines as $line) {
			if (empty($line->fk_product)) {
				dol_syslog(__METHOD__.' - Skip line without product id', LOG_DEBUG);
				continue;
			}

			$product = new ProductFournisseur($this->db);
			if ($product->fetch((int) $line->fk_product) <= 0
				|| !$user->hasRight('fournisseur', 'lire')
				|| !in_array((int) $product->entity, array_map('intval', explode(',', getEntity('product'))), true)
				|| restrictedArea($user, 'produit|service', $product, 'product&product', '', '', 'rowid', 0, 1) <= 0) {
				throw new RuntimeException('Supplier price product access denied');
			}

			$orderQty = price2num((float) $line->qty, 'MS');
			$orderPackaging = $this->getSupplierPackagingFromOrderLine($line);
			$vat = price2num((float) $line->tva_tx, 'MS');
			$discount = price2num((float) $line->remise_percent, 'MS');
			$unitprice = $this->getLineUnitPrice($line);
			$fkAvailability = isset($line->fk_availability) ? (int) $line->fk_availability : 0;
			$deliveryTimeDays = null;
			if (isset($line->delivery_time_days) && $line->delivery_time_days !== '') {
				$deliveryTimeDays = (int) $line->delivery_time_days;
			}
			$reputation = isset($line->supplier_reputation) ? price2num((float) $line->supplier_reputation, 'MS') : 0;

			$linkedSupplierPriceId = $this->getSupplierPriceIdFromOrderLine($line, (int) $object->id);
			$current = $this->getCurrentSupplierPrice((int) $line->fk_product, (int) $object->socid, $orderQty, $linkedSupplierPriceId);
			$supplierReference = $this->getSupplierReferenceFromLine($line, (int) $object->socid);
			$qty = !empty($current['quantity']) ? price2num((float) $current['quantity'], 'MS') : $orderQty;
			$unitquantity = (isset($current['packaging']) && (float) $current['packaging'] > 0) ? price2num((float) $current['packaging'], 'MS') : $orderPackaging;
			$referenceSupplierRef = (isset($current['ref_fourn']) && (string) $current['ref_fourn'] !== '') ? (string) $current['ref_fourn'] : $supplierReference;
			$currentUnitprice = !empty($current) ? price2num((float) $current['unitprice'], 'MS') : 0;
			$newUnitprice = price2num((float) $unitprice, 'MS');
			$priceDelta = price2num($newUnitprice - $currentUnitprice, 'MS');
			$priceDirection = $this->getPriceDirection($currentUnitprice, $newUnitprice);
			$priceDeltaPercent = null;
			if ($currentUnitprice != 0) {
				$priceDeltaPercent = price2num(($priceDelta / $currentUnitprice) * 100, 'MS');
			}

			$isPriceDifferent = empty($current) || $priceDirection !== 'same';
			$isOtherFieldsDifferent = empty($current)
				|| price2num((float) $current['tva_tx'], 'MS') !== $vat
				|| price2num((float) $current['remise_percent'], 'MS') !== $discount
				|| (int) $current['fk_availability'] !== $fkAvailability
				|| ($deliveryTimeDays !== null && (int) $current['delivery_time_days'] !== $deliveryTimeDays)
				|| price2num((float) $current['supplier_reputation'], 'MS') !== $reputation;
			$isDifferent = $isPriceDifferent || $isOtherFieldsDifferent;

			if (!$isDifferent && !$includeUnchanged) {
				continue;
			}

			$differences[(int) $line->id] = array(
				'lineid' => (int) $line->id,
				'fk_product' => (int) $line->fk_product,
				'fk_soc' => (int) $object->socid,
				'qty' => $qty,
				'unitquantity' => $unitquantity,
				'vat' => $vat,
				'unitprice' => $newUnitprice,
				'current_unitprice' => $currentUnitprice,
				'new_unitprice' => $newUnitprice,
				'price_delta' => $priceDelta,
				'price_delta_percent' => $priceDeltaPercent,
				'price_direction' => $priceDirection,
				'is_price_different' => $isPriceDifferent ? 1 : 0,
				'is_other_fields_different' => $isOtherFieldsDifferent ? 1 : 0,
				'discount' => $discount,
				'fk_availability' => $fkAvailability,
				'delivery_time_days' => $deliveryTimeDays,
				'supplier_reputation' => $reputation,
				'current_rowid' => !empty($current['rowid']) ? (int) $current['rowid'] : 0,
				'reference_qty' => $qty,
				'reference_unitquantity' => $unitquantity,
				'reference_supplier_ref' => $referenceSupplierRef,
				'ref' => isset($line->ref) ? $line->ref : '',
				'supplier_ref' => $supplierReference,
				'label' => isset($line->product_label) ? $line->product_label : (isset($line->desc) ? $line->desc : ''),
			);
			dol_syslog(__METHOD__.' - Supplier price diff detected order='.(int) $object->id.' line='.(int) $line->id.' product='.(int) $line->fk_product.' supplier='.(int) $object->socid.' current='.$currentUnitprice.' proposed='.$newUnitprice.' delta='.$priceDelta.' direction='.$priceDirection.' fk_availability='.$fkAvailability.' delivery_time_days='.($deliveryTimeDays === null ? 'null' : $deliveryTimeDays), LOG_DEBUG);
		}
		dol_syslog(__METHOD__.' - Comparison completed with '.count($differences).' difference(s)', LOG_DEBUG);

		return $differences;
	}

	/**
	 * Keep only differences where supplier unit price changed.
	 *
	 * @param array<int,array<string,mixed>> $differences Raw differences
	 * @return array<int,array<string,mixed>>
	 */
	private function filterPriceDifferences(array $differences)
	{
		$priceDifferences = array();
		foreach ($differences as $lineId => $diff) {
			if (!empty($diff['is_price_different'])) {
				$priceDifferences[(int) $lineId] = $diff;
			}
		}

		return $priceDifferences;
	}

	/**
	 * Return current supplier price line for a product/supplier/minimum quantity.
	 *
	 * @param int $fkProduct Product id
	 * @param int $fkSoc Supplier thirdparty id
	 * @param float $qty Minimum quantity
	 * @param int $preferredRowid Preferred supplier price rowid linked to the order line
	 * @param bool $lock Lock the preferred row within the submission transaction
	 * @return array<string,mixed>
	 */
	private function getCurrentSupplierPrice($fkProduct, $fkSoc, $qty, $preferredRowid = 0, $lock = false)
	{
		global $conf;
		$hasPackagingField = $this->hasSupplierPricePackagingField();
		$packagingSelect = $hasPackagingField ? ', packaging' : '';
		if (!empty($preferredRowid)) {
			$sql = 'SELECT rowid, ref_fourn, quantity, unitprice, tva_tx, remise_percent, fk_availability, delivery_time_days, supplier_reputation'.$packagingSelect;
			$sql .= ' FROM '.MAIN_DB_PREFIX.'product_fournisseur_price';
			$sql .= ' WHERE rowid = '.((int) $preferredRowid);
			$sql .= ' AND fk_product = '.((int) $fkProduct);
			$sql .= ' AND fk_soc = '.((int) $fkSoc);
			$sql .= ' AND entity = '.((int) $conf->entity);
			$sql .= ' LIMIT 1'.($lock ? ' FOR UPDATE' : '');

			$resql = $this->db->query($sql);
			if (!$resql) {
				throw new RuntimeException('Supplier price lookup failed');
			}
			if ($resql && $this->db->num_rows($resql) > 0) {
				$obj = $this->db->fetch_object($resql);
				if ($obj) {
					return array(
						'rowid' => (int) $obj->rowid,
						'ref_fourn' => (string) $obj->ref_fourn,
						'quantity' => (float) $obj->quantity,
						'unitprice' => (float) $obj->unitprice,
						'tva_tx' => (float) $obj->tva_tx,
						'remise_percent' => (float) $obj->remise_percent,
						'fk_availability' => (int) $obj->fk_availability,
						'delivery_time_days' => ($obj->delivery_time_days !== null ? (int) $obj->delivery_time_days : null),
						'supplier_reputation' => (float) $obj->supplier_reputation,
						'packaging' => ($hasPackagingField && isset($obj->packaging) ? (float) $obj->packaging : null),
					);
				}
			}
		}

		$sql = 'SELECT rowid, ref_fourn, quantity, unitprice, tva_tx, remise_percent, fk_availability, delivery_time_days, supplier_reputation'.$packagingSelect;
		$sql .= ' FROM '.MAIN_DB_PREFIX.'product_fournisseur_price';
		$sql .= ' WHERE fk_product = '.((int) $fkProduct);
		$sql .= ' AND fk_soc = '.((int) $fkSoc);
		$sql .= ' AND quantity = '.price2num((float) $qty, 'MS');
		$sql .= ' AND entity = '.((int) $conf->entity);
		$sql .= ' ORDER BY rowid DESC';

		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Supplier price lookup failed');
		}
		if (!$resql || !$this->db->num_rows($resql)) {
			return array();
		}

		$obj = $this->db->fetch_object($resql);
		if (!$obj) {
			return array();
		}

		return array(
			'rowid' => (int) $obj->rowid,
			'ref_fourn' => (string) $obj->ref_fourn,
			'quantity' => (float) $obj->quantity,
			'unitprice' => (float) $obj->unitprice,
			'tva_tx' => (float) $obj->tva_tx,
			'remise_percent' => (float) $obj->remise_percent,
			'fk_availability' => (int) $obj->fk_availability,
			'delivery_time_days' => ($obj->delivery_time_days !== null ? (int) $obj->delivery_time_days : null),
			'supplier_reputation' => (float) $obj->supplier_reputation,
			'packaging' => ($hasPackagingField && isset($obj->packaging) ? (float) $obj->packaging : null),
		);
	}

	/**
	 * Check whether supplier price packaging column is available.
	 *
	 * @return bool
	 */
	private function hasSupplierPricePackagingField()
	{
		static $hasPackagingField = null;
		if ($hasPackagingField !== null) {
			return $hasPackagingField;
		}

		$sql = "SHOW COLUMNS FROM ".MAIN_DB_PREFIX."product_fournisseur_price LIKE 'packaging'";
		$resql = $this->db->query($sql);
		$hasPackagingField = ($resql && $this->db->num_rows($resql) > 0);

		return $hasPackagingField;
	}

	/**
	 * Resolve supplier price rowid linked to a supplier order line.
	 *
	 * @param CommonObjectLine $line Supplier order line
	 * @param int $orderId Supplier order id
	 * @return int
	 */
	private function getSupplierPriceIdFromOrderLine($line, $orderId)
	{
		$propertyCandidates = array('fk_prod_fourn_price', 'fk_fournprice');
		foreach ($propertyCandidates as $propertyName) {
			if (!empty($line->{$propertyName})) {
				return (int) $line->{$propertyName};
			}
		}

		$lineId = !empty($line->id) ? (int) $line->id : 0;
		if (empty($lineId) || empty($orderId)) {
			return 0;
		}

		$lineSupplierPriceField = $this->getSupplierPriceFieldNameOnOrderLineTable();
		if (empty($lineSupplierPriceField)) {
			return 0;
		}

		$sql = 'SELECT '.$lineSupplierPriceField.' as linked_supplier_price_id';
		$sql .= ' FROM '.MAIN_DB_PREFIX.'commande_fournisseurdet';
		$sql .= ' WHERE rowid = '.$lineId;
		$sql .= ' AND fk_commande = '.((int) $orderId);
		$sql .= ' LIMIT 1';

		$resql = $this->db->query($sql);
		if ($resql && $this->db->num_rows($resql) > 0) {
			$obj = $this->db->fetch_object($resql);
			if ($obj && !empty($obj->linked_supplier_price_id)) {
				return (int) $obj->linked_supplier_price_id;
			}
		}

		return 0;
	}

	/**
	 * Get supplier price field name on commande_fournisseurdet table.
	 *
	 * @return string
	 */
	private function getSupplierPriceFieldNameOnOrderLineTable()
	{
		static $cachedFieldName = null;
		if ($cachedFieldName !== null) {
			return $cachedFieldName;
		}

		$fieldCandidates = array('fk_prod_fourn_price', 'fk_fournprice');
		foreach ($fieldCandidates as $fieldName) {
			$sql = "SHOW COLUMNS FROM ".MAIN_DB_PREFIX."commande_fournisseurdet LIKE '".$this->db->escape($fieldName)."'";
			$resql = $this->db->query($sql);
			if ($resql && $this->db->num_rows($resql) > 0) {
				$cachedFieldName = $fieldName;
				return $cachedFieldName;
			}
		}

		$cachedFieldName = '';
		return $cachedFieldName;
	}

	/**
	 * Get unit purchase price from supplier order line.
	 *
	 * @param CommonObjectLine $line Supplier order line
	 * @return float
	 */
	private function getLineUnitPrice($line)
	{
		if (isset($line->subprice)) {
			return price2num((float) $line->subprice, 'MS');
		}

		if (isset($line->pu_ht)) {
			return price2num((float) $line->pu_ht, 'MS');
		}

		return 0.0;
	}

	/**
	 * Get supplier packaging from an order line.
	 *
	 * @param CommonObjectLine $line Supplier order line
	 * @return float
	 */
	private function getSupplierPackagingFromOrderLine($line)
	{
		$propertyCandidates = array('packaging', 'unitquantity', 'qty');
		foreach ($propertyCandidates as $propertyName) {
			if (isset($line->{$propertyName}) && $line->{$propertyName} !== '') {
				$value = price2num((float) $line->{$propertyName}, 'MS');
				if ($value > 0) {
					return $value;
				}
			}
		}

		return 1.0;
	}

	/**
	 * Get price direction between current supplier price and order line price.
	 *
	 * @param float $currentUnitprice Current supplier unit price
	 * @param float $newUnitprice New unit price from order line
	 * @return string
	 */
	private function getPriceDirection($currentUnitprice, $newUnitprice)
	{
		$delta = price2num((float) $newUnitprice - (float) $currentUnitprice, 'MS');
		if (abs($delta) < 0.000001) {
			return 'same';
		}

		return ($delta > 0 ? 'up' : 'down');
	}

	/**
	 * Build display label for the price delta.
	 *
	 * @param array<string,mixed> $diff Difference payload
	 * @return string
	 */
	private function getPriceDeltaLabel(array $diff)
	{
		$delta = isset($diff['price_delta']) ? price2num($diff['price_delta'], 'MS') : 0;
		$prefix = ($delta > 0 ? '+' : '');
		$label = $prefix.$delta;

		if (isset($diff['price_delta_percent']) && $diff['price_delta_percent'] !== null && $diff['price_delta_percent'] !== '') {
			$percent = price2num($diff['price_delta_percent'], 'MS');
			$label .= ' ('.$prefix.$percent.'%)';
		}

		return $label;
	}

	/**
	 * Build badge HTML for the price direction.
	 *
	 * @param string $direction Direction key up|down|same
	 * @return string
	 */
	private function getPriceDirectionBadgeHtml($direction)
	{
		global $langs;

		$direction = (string) $direction;
		$cssClass = 'badge';
		$labelKey = 'LMDB_PriceDirectionSame';
		if ($direction === 'up') {
			$cssClass .= ' badge-status4';
			$labelKey = 'LMDB_PriceDirectionUp';
		} elseif ($direction === 'down') {
			$cssClass .= ' badge-status1';
			$labelKey = 'LMDB_PriceDirectionDown';
		} else {
			$cssClass .= ' badge-status6';
		}

		return '<span class="'.$cssClass.'">'.$langs->trans($labelKey).'</span>';
	}

	/**
	 * Insert or update supplier price line from a difference.
	 *
	 * @param array<string,mixed> $diff Difference payload
	 * @return int
	 */
	private function upsertSupplierPriceFromDiff(array $diff)
	{
		global $conf, $langs, $user;

		$productFournisseur = new ProductFournisseur($this->db);
		$resultFetchProduct = $productFournisseur->fetch((int) $diff['fk_product']);
		if ($resultFetchProduct <= 0) {
			$this->error = 'Unable to load product id='.((int) $diff['fk_product']).' to update supplier price.';
			$this->errors[] = $this->error;
			dol_syslog(__METHOD__.' - '.$this->error, LOG_ERR);
			return -1;
		}

		$supplier = new Societe($this->db);
		$resultFetchSupplier = $supplier->fetch((int) $diff['fk_soc']);
		if ($resultFetchSupplier <= 0) {
			$this->error = 'Unable to load supplier id='.((int) $diff['fk_soc']).' to update supplier price.';
			$this->errors[] = $this->error;
			dol_syslog(__METHOD__.' - '.$this->error, LOG_ERR);
			return -1;
		}

		$canWritePrice = (int) $productFournisseur->type === 0
			? $user->hasRight('produit', 'creer') : $user->hasRight('service', 'creer');
		if (version_compare(DOL_VERSION, '23.0.0', '>=') && getDolGlobalInt('MAIN_USE_ADVANCED_PERMS')) {
			$canWritePrice = $user->hasRight('product', 'product_advance', 'write_supplier_prices');
		}
		if (!$canWritePrice || !$user->hasRight('fournisseur', 'lire')
			|| !in_array((int) $productFournisseur->entity, array_map('intval', explode(',', getEntity('product'))), true)
			|| !in_array((int) $supplier->entity, array_map('intval', explode(',', getEntity('societe'))), true)
			|| restrictedArea($user, 'produit|service', $productFournisseur, 'product&product', '', '', 'rowid', 0, 1) <= 0
			|| restrictedArea($user, 'societe', $supplier, '&societe', '', 'fk_soc', 'rowid', 0, 1) <= 0) {
			$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceAccessDenied');
			return -1;
		}
		foreach (array('qty', 'unitquantity', 'vat', 'unitprice', 'discount') as $field) {
			if (!isset($diff[$field]) || !is_scalar($diff[$field]) || !is_numeric($diff[$field])
				|| !is_finite((float) $diff[$field]) || (float) $diff[$field] < 0) {
				$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceInvalidInput');
				return -1;
			}
		}
		if ((float) $diff['discount'] > 100 || (float) $diff['unitquantity'] <= 0) {
			$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceInvalidInput');
			return -1;
		}

		if ((int) $diff['current_rowid'] > 0) {
			$current = $this->getCurrentSupplierPrice((int) $diff['fk_product'], (int) $diff['fk_soc'], $diff['reference_qty'], (int) $diff['current_rowid'], true);
			if (empty($current) || (int) $current['rowid'] !== (int) $diff['current_rowid']
				|| !$this->areDecimalValuesEqual($current['unitprice'], $diff['current_unitprice'])
				|| !$this->areDecimalValuesEqual($current['quantity'], $diff['reference_qty'])
				|| (string) $current['ref_fourn'] !== (string) $diff['reference_supplier_ref']) {
				$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceConcurrentChange');
				return -1;
			}
		}

		$qtyForApi = price2num((float) $diff['qty'], 'MS');
		$unitpriceForApi = price2num((float) $diff['unitprice'], 'MU');
		if ($qtyForApi <= 0) {
			if (is_object($langs)) {
				$langs->load('errors');
				$this->error = $langs->trans('ErrorFieldRequired', $langs->transnoentities('QtyMin'));
			} else {
				$this->error = 'ErrorFieldRequired';
			}
			$this->errors[] = $this->error;
			dol_syslog(__METHOD__.' - Invalid supplier price quantity for product='.(int) $diff['fk_product'].' supplier='.(int) $diff['fk_soc'], LOG_ERR);
			return -1;
		}

		$supplierRef = isset($diff['supplier_ref']) ? trim(dol_string_nohtmltag((string) $diff['supplier_ref'], 1)) : '';
		if ($supplierRef === '') {
			if (is_object($langs)) {
				$langs->loadLangs(array('errors', 'dynamicsprices@dynamicsprices'));
				$this->error = $langs->trans('ErrorFieldRequired', $langs->transnoentities('LMDB_SupplierRef'));
			} else {
				$this->error = 'ErrorFieldRequired';
			}
			$this->errors[] = $this->error;
			dol_syslog(__METHOD__.' - Refuse empty supplier reference for product='.(int) $diff['fk_product'].' supplier='.(int) $diff['fk_soc'], LOG_ERR);
			return -1;
		}
		$packagingForApi = isset($diff['unitquantity']) ? price2num((float) $diff['unitquantity'], 'MS') : 0;
		if ($packagingForApi <= 0) {
			$packagingForApi = 1;
		}
		// Native supplier price is a tariff for the minimum quantity (MU), not a commercial total.
		$buypriceForApi = price2num($unitpriceForApi * $qtyForApi, 'MU');

		$referenceRowId = !empty($diff['current_rowid']) ? (int) $diff['current_rowid'] : 0;
		$referenceQty = isset($diff['reference_qty']) ? price2num((float) $diff['reference_qty'], 'MS') : $qtyForApi;
		$referencePackaging = isset($diff['reference_unitquantity']) ? price2num((float) $diff['reference_unitquantity'], 'MS') : $packagingForApi;
		$referenceSupplierRef = isset($diff['reference_supplier_ref']) ? dol_string_nohtmltag((string) $diff['reference_supplier_ref'], 1) : $supplierRef;
		$packagingIsPersistent = $this->shouldPersistSupplierPackaging();
		$isQuantityChangedFromReference = !$this->areDecimalValuesEqual($qtyForApi, $referenceQty);
		$isPackagingChangedFromReference = $packagingIsPersistent && !$this->areDecimalValuesEqual($packagingForApi, $referencePackaging);
		$isSupplierRefChangedFromReference = ((string) $supplierRef !== (string) $referenceSupplierRef);
		$mustUseDistinctSupplierPrice = ($referenceRowId <= 0 || $isQuantityChangedFromReference || $isPackagingChangedFromReference);

		$targetSupplierPriceRowId = $referenceRowId;
		if ($mustUseDistinctSupplierPrice) {
			$targetSupplierPrice = $this->getSupplierPriceByUniqueKey((int) $diff['fk_soc'], $supplierRef, $qtyForApi);
			if (!empty($targetSupplierPrice)) {
				if ((int) $targetSupplierPrice['fk_product'] !== (int) $diff['fk_product']) {
					$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceUniqueKeyProductConflict');
					dol_syslog(__METHOD__.' - Refuse supplier price write: native unique key already belongs to another product', LOG_ERR);
					return -1;
				}
				if ($referenceRowId > 0 && (int) $targetSupplierPrice['rowid'] === $referenceRowId && $isPackagingChangedFromReference && !$isQuantityChangedFromReference && !$isSupplierRefChangedFromReference) {
					$this->setSupplierPriceTranslatedError('LMDB_SupplierPricePackagingOnlyConflict');
					dol_syslog(__METHOD__.' - Refuse supplier price write: packaging-only change conflicts with native supplier price unique key', LOG_ERR);
					return -1;
				}
				$targetSupplierPriceRowId = (int) $targetSupplierPrice['rowid'];
			} else {
				if ($referenceRowId > 0 && $isPackagingChangedFromReference && !$isQuantityChangedFromReference && !$isSupplierRefChangedFromReference) {
					$this->setSupplierPriceTranslatedError('LMDB_SupplierPricePackagingOnlyConflict');
					dol_syslog(__METHOD__.' - Refuse supplier price create: packaging-only change cannot create a native distinct supplier price', LOG_ERR);
					return -1;
				}

				return $this->createSupplierPriceFromDiff($productFournisseur, $diff, $qtyForApi, $unitpriceForApi, $buypriceForApi, $packagingForApi, $supplierRef);
			}
		} elseif ($targetSupplierPriceRowId > 0) {
			$targetSupplierPrice = $this->getCurrentSupplierPrice((int) $diff['fk_product'], (int) $diff['fk_soc'], $referenceQty, $targetSupplierPriceRowId);
			if (empty($targetSupplierPrice)) {
				return $this->createSupplierPriceFromDiff($productFournisseur, $diff, $qtyForApi, $unitpriceForApi, $buypriceForApi, $packagingForApi, $supplierRef);
			}
		}

		$resultUpdate = $this->updateSupplierPriceWithNativeApi($productFournisseur, $supplier, $diff, $targetSupplierPriceRowId, $qtyForApi, $unitpriceForApi, $buypriceForApi, $packagingForApi, $supplierRef);
		if ($resultUpdate < 0) {
			return -1;
		}

		return 1;
	}

	/**
	 * Update an existing supplier price with the Dolibarr native business API.
	 *
	 * @param ProductFournisseur $productFournisseur Supplier product object
	 * @param Societe $supplier Supplier thirdparty
	 * @param array<string,mixed> $diff Difference payload
	 * @param int $targetSupplierPriceRowId Native supplier price rowid to update
	 * @param float $qtyForApi Minimum quantity
	 * @param float $unitpriceForApi Unit price
	 * @param float $buypriceForApi Price for minimum quantity
	 * @param float $packagingForApi Supplier packaging
	 * @param string $supplierRef Supplier reference
	 * @return int
	 */
	private function updateSupplierPriceWithNativeApi($productFournisseur, $supplier, array $diff, $targetSupplierPriceRowId, $qtyForApi, $unitpriceForApi, $buypriceForApi, $packagingForApi, $supplierRef)
	{
		global $user;

		$productFournisseur->product_fourn_price_id = (int) $targetSupplierPriceRowId;
		$productFournisseur->product_fourn_packaging = $packagingForApi;
		$productFournisseur->packaging = $packagingForApi;

		dol_syslog(__METHOD__.' - Update supplier price through ProductFournisseur::update_buyprice product='.(int) $diff['fk_product'].' supplier='.(int) $diff['fk_soc'].' target_rowid='.(int) $targetSupplierPriceRowId.' qty='.$qtyForApi.' packaging='.$packagingForApi.' unitprice='.$unitpriceForApi.' buyprice_for_api='.$buypriceForApi, LOG_DEBUG);

		$resultUpdate = $productFournisseur->update_buyprice(
			$qtyForApi,
			$buypriceForApi,
			$user,
			'HT',
			$supplier,
			((int) $diff['fk_availability']),
			$supplierRef,
			price2num((float) $diff['vat'], 'MS'),
			0,
			price2num((float) $diff['discount'], 'MS'),
			0,
			0,
			(isset($diff['delivery_time_days']) && $diff['delivery_time_days'] !== null ? (int) $diff['delivery_time_days'] : ''),
			price2num((float) $diff['supplier_reputation'], 'MS')
		);
		if ($resultUpdate <= 0) {
			$this->error = !empty($productFournisseur->error) ? $productFournisseur->error : 'Error while updating supplier price through ProductFournisseur::update_buyprice';
			$this->errors = !empty($productFournisseur->errors) ? $productFournisseur->errors : $this->errors;
			$this->errors[] = $this->error;
			dol_syslog(__METHOD__.' - Business API error: '.$this->error, LOG_ERR);
			return -1;
		}

		dol_syslog(__METHOD__.' - Business API supplier price update successful with rowid='.$resultUpdate, LOG_DEBUG);

		return 1;
	}

	/**
	 * Create a supplier price without using ProductFournisseur::update_buyprice insert branch.
	 *
	 * The native insert branch deletes rows sharing supplier, reference, quantity and entity before inserting.
	 * This targeted create path preserves the reference row when a distinct supplier price must be created.
	 *
	 * @param ProductFournisseur $productFournisseur Supplier product object
	 * @param array<string,mixed> $diff Difference payload
	 * @param float $qtyForApi Minimum quantity
	 * @param float $unitpriceForApi Unit price
	 * @param float $buypriceForApi Price for minimum quantity
	 * @param float $packagingForApi Supplier packaging
	 * @param string $supplierRef Supplier reference
	 * @return int
	 */
	private function createSupplierPriceFromDiff($productFournisseur, array $diff, $qtyForApi, $unitpriceForApi, $buypriceForApi, $packagingForApi, $supplierRef)
	{
		global $conf, $user;

		$deliveryTimeDays = (isset($diff['delivery_time_days']) && $diff['delivery_time_days'] !== null ? (int) $diff['delivery_time_days'] : null);
		$supplierReputation = isset($diff['supplier_reputation']) ? (string) $diff['supplier_reputation'] : '';
		$supplierReputationSql = (!empty($supplierReputation) && $supplierReputation !== '-1') ? "'".$this->db->escape($supplierReputation)."'" : 'NULL';
		$now = dol_now();

		$columns = array(
			'multicurrency_price',
			'multicurrency_unitprice',
			'multicurrency_tx',
			'fk_multicurrency',
			'multicurrency_code',
			'datec',
			'fk_product',
			'fk_soc',
			'ref_fourn',
			'desc_fourn',
			'fk_user',
			'price',
			'quantity',
			'remise_percent',
			'remise',
			'unitprice',
			'tva_tx',
			'charges',
			'fk_availability',
			'default_vat_code',
			'info_bits',
			'entity',
			'delivery_time_days',
			'supplier_reputation',
			'barcode',
			'fk_barcode_type',
		);
		$values = array(
			'NULL',
			'NULL',
			'1',
			'NULL',
			'NULL',
			"'".$this->db->idate($now)."'",
			((string) ((int) $diff['fk_product'])),
			((string) ((int) $diff['fk_soc'])),
			"'".$this->db->escape($supplierRef)."'",
			"''",
			((string) ((int) $user->id)),
			((string) price2num($buypriceForApi, 'MU')),
			((string) price2num($qtyForApi, 'MS')),
			((string) price2num((float) $diff['discount'], 'MS')),
			'0',
			((string) price2num($unitpriceForApi, 'MU')),
			((string) price2num((float) $diff['vat'], 'MS')),
			'0',
			((string) ((int) $diff['fk_availability'])),
			'NULL',
			'0',
			((string) ((int) $conf->entity)),
			($deliveryTimeDays !== null ? (string) $deliveryTimeDays : 'NULL'),
			$supplierReputationSql,
			'NULL',
			'NULL',
		);

		if ($this->shouldPersistSupplierPackaging()) {
			$columns[] = 'packaging';
			$values[] = ((string) price2num($packagingForApi, 'MS'));
		}

		if (!$this->db->begin()) {
			$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceWriteFailed');
			return -1;
		}
		try {
			$sql = 'INSERT INTO '.MAIN_DB_PREFIX.'product_fournisseur_price ('.implode(', ', $columns).') VALUES ('.implode(', ', $values).')';
			$resql = $this->db->query($sql);
			if (!$resql) {
				$this->error = $this->db->lasterror();
				$this->errors[] = $this->error;
				$this->db->rollback();
				dol_syslog(__METHOD__.' - SQL error while creating supplier price: '.$this->error, LOG_ERR);
				return -1;
			}

			$newSupplierPriceRowId = (int) $this->db->last_insert_id(MAIN_DB_PREFIX.'product_fournisseur_price');
			$productFournisseur->product_fourn_price_id = $newSupplierPriceRowId;
			if (!getDolGlobalString('PRODUCT_PRICE_SUPPLIER_NO_LOG') && $this->insertSupplierPriceLog($newSupplierPriceRowId, $now, $buypriceForApi, $qtyForApi) < 0) {
				$this->db->rollback();
				return -1;
			}

			$resultFetchPrice = $productFournisseur->fetch_product_fournisseur_price($newSupplierPriceRowId);
			if ($resultFetchPrice <= 0) {
				$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceCreatedReloadError');
				$this->db->rollback();
				dol_syslog(__METHOD__.' - '.$this->error, LOG_ERR);
				return -1;
			}

			$resultTrigger = $productFournisseur->call_trigger('PRODUCT_BUYPRICE_CREATE', $user);
			if ($resultTrigger < 0) {
				if (!empty($productFournisseur->error)) {
					$this->error = $productFournisseur->error;
					$this->errors = !empty($productFournisseur->errors) ? $productFournisseur->errors : $this->errors;
					$this->errors[] = $this->error;
				} else {
					$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceCreateTriggerError');
				}
				$this->db->rollback();
				dol_syslog(__METHOD__.' - Trigger error while creating supplier price: '.$this->error, LOG_ERR);
				return -1;
			}

			if (!$this->db->commit()) {
				$this->db->rollback();
				$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceWriteFailed');
				return -1;
			}
			dol_syslog(__METHOD__.' - Supplier price created with rowid='.$newSupplierPriceRowId.' product='.(int) $diff['fk_product'].' supplier='.(int) $diff['fk_soc'].' qty='.$qtyForApi.' packaging='.$packagingForApi, LOG_DEBUG);

			return 1;
		} catch (Throwable $exception) {
			$this->db->rollback();
			$this->setSupplierPriceTranslatedError('LMDB_SupplierPriceWriteFailed');
			return -1;
		}
	}

	/**
	 * Insert supplier price history in the native log table.
	 *
	 * @param int $supplierPriceRowId Supplier price rowid
	 * @param int $dateCreation Creation timestamp
	 * @param float $buyprice Price for minimum quantity
	 * @param float $qty Minimum quantity
	 * @return int
	 */
	private function insertSupplierPriceLog($supplierPriceRowId, $dateCreation, $buyprice, $qty)
	{
		global $user;

		$sql = 'INSERT INTO '.MAIN_DB_PREFIX.'product_fournisseur_price_log (datec, fk_product_fournisseur, fk_user, price, quantity)';
		$sql .= " VALUES ('".$this->db->idate($dateCreation)."', ".((int) $supplierPriceRowId).', '.((int) $user->id).', '.price2num($buyprice, 'MU').', '.price2num($qty, 'MS').')';
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			$this->errors[] = $this->error;
			dol_syslog(__METHOD__.' - SQL error while logging supplier price: '.$this->error, LOG_ERR);
			return -1;
		}

		return 1;
	}

	/**
	 * Find a supplier price by the native unique key.
	 *
	 * @param int $fkSoc Supplier thirdparty id
	 * @param string $supplierRef Supplier reference
	 * @param float $qty Minimum quantity
	 * @return array<string,mixed>
	 */
	private function getSupplierPriceByUniqueKey($fkSoc, $supplierRef, $qty)
	{
		global $conf;

		$hasPackagingField = $this->hasSupplierPricePackagingField();
		$packagingSelect = $hasPackagingField ? ', packaging' : '';
		$sql = 'SELECT rowid, fk_product, ref_fourn, quantity'.$packagingSelect;
		$sql .= ' FROM '.MAIN_DB_PREFIX.'product_fournisseur_price';
		$sql .= ' WHERE fk_soc = '.((int) $fkSoc);
		$sql .= " AND ref_fourn = '".$this->db->escape($supplierRef)."'";
		$sql .= ' AND quantity = '.price2num((float) $qty, 'MS');
		$sql .= ' AND entity = '.((int) $conf->entity);
		$sql .= ' LIMIT 1';

		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Supplier price lookup failed');
		}
		if (!$resql || !$this->db->num_rows($resql)) {
			return array();
		}

		$obj = $this->db->fetch_object($resql);
		if (!$obj) {
			return array();
		}

		return array(
			'rowid' => (int) $obj->rowid,
			'fk_product' => (int) $obj->fk_product,
			'ref_fourn' => (string) $obj->ref_fourn,
			'quantity' => (float) $obj->quantity,
			'packaging' => ($hasPackagingField && isset($obj->packaging) ? (float) $obj->packaging : null),
		);
	}

	/**
	 * Check whether submitted values require a supplier price write.
	 *
	 * @param array<string,mixed> $diff Difference payload
	 * @return bool
	 */
	private function hasSupplierPricePersistChange(array $diff)
	{
		if (!empty($diff['is_price_different']) || !empty($diff['is_other_fields_different'])) {
			return true;
		}

		$qty = isset($diff['qty']) ? price2num((float) $diff['qty'], 'MS') : 0;
		$referenceQty = isset($diff['reference_qty']) ? price2num((float) $diff['reference_qty'], 'MS') : $qty;
		if (!$this->areDecimalValuesEqual($qty, $referenceQty)) {
			return true;
		}

		if ($this->shouldPersistSupplierPackaging()) {
			$packaging = isset($diff['unitquantity']) ? price2num((float) $diff['unitquantity'], 'MS') : 1;
			$referencePackaging = isset($diff['reference_unitquantity']) ? price2num((float) $diff['reference_unitquantity'], 'MS') : $packaging;
			if (!$this->areDecimalValuesEqual($packaging, $referencePackaging)) {
				return true;
			}
		}

		$supplierRef = isset($diff['supplier_ref']) ? (string) $diff['supplier_ref'] : '';
		$referenceSupplierRef = isset($diff['reference_supplier_ref']) ? (string) $diff['reference_supplier_ref'] : $supplierRef;

		return $supplierRef !== $referenceSupplierRef;
	}

	/**
	 * Check whether supplier packaging is persisted by the current Dolibarr instance.
	 *
	 * @return bool
	 */
	private function shouldPersistSupplierPackaging()
	{
		return getDolGlobalInt('PRODUCT_USE_SUPPLIER_PACKAGING') > 0 && $this->hasSupplierPricePackagingField();
	}

	/**
	 * Compare normalized decimal values.
	 *
	 * @param float|string|int $left Left value
	 * @param float|string|int $right Right value
	 * @return bool
	 */
	private function areDecimalValuesEqual($left, $right)
	{
		return (string) price2num($left, 'MS') === (string) price2num($right, 'MS');
	}

	/**
	 * Set a translated supplier price error.
	 *
	 * @param string $translationKey Translation key
	 * @return void
	 */
	private function setSupplierPriceTranslatedError($translationKey)
	{
		global $langs;

		if (is_object($langs)) {
			$langs->load('dynamicsprices@dynamicsprices');
			$this->error = $langs->trans($translationKey);
		} else {
			$this->error = $translationKey;
		}
		$this->errors = array();
	}

	/**
	 * Normalize supplier price hook errors for Dolibarr HookManager propagation.
	 *
	 * @return void
	 */
	private function normalizeSupplierPriceHookErrors()
	{
		$messages = $this->getUniqueSupplierPriceErrors();
		if (empty($messages)) {
			return;
		}

		$this->error = array_shift($messages);
		$this->errors = $messages;
	}

	/**
	 * Return supplier price errors without duplicated messages.
	 *
	 * @return array<int,string>
	 */
	private function getUniqueSupplierPriceErrors()
	{
		$messages = array();
		$candidates = array();
		if (!empty($this->errors) && is_array($this->errors)) {
			$candidates = $this->errors;
		}
		if (!empty($this->error)) {
			$candidates[] = $this->error;
		}

		foreach ($candidates as $message) {
			if (!is_scalar($message)) {
				continue;
			}
			$message = trim((string) $message);
			if ($message === '' || in_array($message, $messages, true)) {
				continue;
			}
			$messages[] = $message;
		}

		return $messages;
	}

	/**
	 * Merge posted form values into difference payload.
	 *
	 * @param int $lineId Line id
	 * @param array<string,mixed> $diff Computed difference
	 * @param array<string,mixed> $postedRowsData Submitted rows data
	 * @return array<string,mixed>
	 */
	private function applyPostedValuesToDiff($lineId, array $diff, array $postedRowsData)
	{
		if (empty($postedRowsData[$lineId]) || !is_array($postedRowsData[$lineId])) {
			return $diff;
		}

		$rowData = $postedRowsData[$lineId];
		$originalDiff = $diff;

		$diff['qty'] = isset($rowData['qty']) ? price2num($rowData['qty'], 'MS') : $diff['qty'];
		$diff['unitquantity'] = isset($rowData['unitquantity']) ? price2num($rowData['unitquantity'], 'MS') : $diff['unitquantity'];
		$diff['vat'] = isset($rowData['vat']) ? price2num($rowData['vat'], 'MS') : $diff['vat'];
		$diff['unitprice'] = isset($rowData['unitprice']) ? price2num($rowData['unitprice'], 'MS') : $diff['unitprice'];
		$diff['discount'] = isset($rowData['discount']) ? price2num($rowData['discount'], 'MS') : $diff['discount'];
		$diff['supplier_ref'] = isset($rowData['supplier_ref']) ? trim(dol_string_nohtmltag((string) $rowData['supplier_ref'], 1)) : $diff['supplier_ref'];
		$diff['is_price_different'] = !empty($diff['is_price_different']) || !$this->areDecimalValuesEqual($diff['unitprice'], $diff['new_unitprice']);
		foreach (array('vat', 'discount') as $field) {
			if (!$this->areDecimalValuesEqual($diff[$field], $originalDiff[$field])) {
				$diff['is_other_fields_different'] = true;
			}
		}
		$diff['new_unitprice'] = $diff['unitprice'];

		if (isset($diff['current_unitprice'])) {
			$currentUnitprice = price2num((float) $diff['current_unitprice'], 'MS');
			$newUnitprice = price2num((float) $diff['new_unitprice'], 'MS');
			$diff['price_delta'] = price2num($newUnitprice - $currentUnitprice, 'MS');
			$diff['price_direction'] = $this->getPriceDirection($currentUnitprice, $newUnitprice);
			$diff['price_delta_percent'] = null;
			if ($currentUnitprice != 0) {
				$diff['price_delta_percent'] = price2num(($diff['price_delta'] / $currentUnitprice) * 100, 'MS');
			}
		}

		return $diff;
	}

	/**
	 * Check hook context.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param string $contextName Expected context
	 * @return bool
	 */
	private function isHookContext($parameters, $contextName)
	{
		$context = !empty($parameters['context']) ? (string) $parameters['context'] : '';
		return in_array($contextName, explode(':', $context), true);
	}

	/**
	 * Check whether current hook context is the native supplier prices product tab.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @return bool
	 */
	private function isProductCostContext($parameters)
	{
		return $this->isHookContext($parameters, 'pricesuppliercard');
	}

	/**
	 * Check DynamicPrices cost permission with admin elevation.
	 *
	 * @param User $user User
	 * @param string $action Permission action
	 * @return bool
	 */
	private function canUseCost($user, $action)
	{
		if (!is_object($user)) {
			return false;
		}
		if (!empty($user->admin)) {
			return true;
		}

		return $user->hasRight('dynamicsprices', 'cost', $action);
	}

	/**
	 * Resolve product id from hook object.
	 *
	 * @param CommonObject|stdClass $object Current object
	 * @return int
	 */
	private function getProductIdFromObject($object)
	{
		if (!is_object($object)) {
			return 0;
		}
		if (!empty($object->id)) {
			return (int) $object->id;
		}
		if (!empty($object->rowid)) {
			return (int) $object->rowid;
		}

		return 0;
	}

	/**
	 * Load the canonical product object used for native cost display.
	 *
	 * @param int $productId Product id
	 * @return Product|null
	 */
	private function fetchProductForCostDisplay($productId)
	{
		$productId = (int) $productId;
		if ($productId <= 0) {
			return null;
		}

		dol_include_once('/product/class/product.class.php');
		$product = new Product($this->db);
		$result = $product->fetch($productId);
		if ($result <= 0) {
			return null;
		}

		return $product;
	}

	/**
	 * Render product DynamicPrices cost block.
	 *
	 * @param Product|stdClass $product Product object
	 * @param stdClass|null $record Current DynamicPrices cost record
	 * @param bool $asTableRow Return as a table row for formObjectOptions
	 * @return string
	 */
	private function renderProductCostBlock($product, $record, $asTableRow = true)
	{
		global $conf, $langs, $user;

		$productId = $this->getProductIdFromObject($product);
		$nativeCost = isset($product->cost_price) && $product->cost_price !== null ? price($product->cost_price) : $langs->trans('NotAvailable');
		$pmp = isset($product->pmp) && $product->pmp !== null ? price($product->pmp) : $langs->trans('NotAvailable');
		$recordHasValidCost = is_object($record) && $record->dynamic_cost_price !== null && (int) $record->calculation_status > 0 && (int) $record->status > 0;
		$dynamicCost = $recordHasValidCost ? price($record->dynamic_cost_price) : $langs->trans('NotAvailable');
		$sourceType = is_object($record) && !empty($record->source_type) ? $langs->trans('DynamicPricesCostSource_'.$record->source_type) : $langs->trans('NotAvailable');
		$coefficient = is_object($record) && $record->coefficient !== null ? price($record->coefficient) : $langs->trans('NotAvailable');
		$ruleCode = is_object($record) && !empty($record->rule_code) ? dol_escape_htmltag($record->rule_code) : $langs->trans('NotAvailable');
		$dateCalculation = is_object($record) && !empty($record->date_calculation) ? dol_print_date($this->db->jdate($record->date_calculation), 'dayhour') : $langs->trans('NotAvailable');
		$status = is_object($record) ? $this->getCalculationStatusLabel((int) $record->calculation_status) : $langs->trans('NotAvailable');
		$message = is_object($record) && !empty($record->calculation_message) ? $langs->trans($record->calculation_message) : $langs->trans('NotAvailable');

		$baseUrl = $_SERVER['PHP_SELF'].'?id='.$productId;
		$historyUrl = dol_buildpath('/dynamicsprices/product_cost_history.php', 1).'?id='.$productId;
		$previewUrl = $baseUrl.'&action=dynamicsprices_preview_cost&token='.newToken();
		$recalculateUrl = $baseUrl.'&action=dynamicsprices_recalculate_cost&token='.newToken();

		$html = '';
		if ($asTableRow) {
			$html .= '<tr class="oddeven">';
			$html .= '<td colspan="4">';
		}
		$html .= '<div class="div-table-responsive-no-min dynamicsprices-cost-block">';
		$html .= '<div class="liste_titre">'.$langs->trans('DynamicPricesCostBlockTitle').'</div>';
		$html .= '<table class="noborder centpercent">';
		$html .= '<tr class="liste_titre">';
		$html .= '<th>'.$langs->trans('DynamicPricesNativeCostPrice').'</th>';
		$html .= '<th>'.$langs->trans('DynamicPricesPmp').'</th>';
		$html .= '<th>'.$langs->trans('DynamicPricesDynamicCostPrice').'</th>';
		$html .= '<th>'.$langs->trans('DynamicPricesCostSource').'</th>';
		$html .= '<th>'.$langs->trans('DynamicPricesCostCoefficient').'</th>';
		$html .= '<th>'.$langs->trans('DynamicPricesCostRule').'</th>';
		$html .= '<th>'.$langs->trans('DynamicPricesCostLastCalculation').'</th>';
		$html .= '<th>'.$langs->trans('DynamicPricesCostStatus').'</th>';
		$html .= '<th>'.$langs->trans('DynamicPricesCostLastMessage').'</th>';
		$html .= '</tr>';
		$html .= '<tr class="oddeven">';
		$html .= '<td class="right">'.$nativeCost.'</td>';
		$html .= '<td class="right">'.$pmp.'</td>';
		$html .= '<td class="right">'.$dynamicCost.'</td>';
		$html .= '<td>'.$sourceType.'</td>';
		$html .= '<td class="right">'.$coefficient.'</td>';
		$html .= '<td>'.$ruleCode.'</td>';
		$html .= '<td>'.$dateCalculation.'</td>';
		$html .= '<td>'.$status.'</td>';
		$html .= '<td>'.dol_escape_htmltag($message).'</td>';
		$html .= '</tr>';
		$html .= '</table>';
		$service = new DynamicPricesCostService($this->db);
		$invalidSupplierPriceCount = $service->getInvalidSupplierPriceCount($productId, (int) $conf->entity);
		if ($invalidSupplierPriceCount > 0) {
			$html .= '<div class="warning">'.dol_escape_htmltag($langs->trans('DynamicPricesInvalidSupplierPricesIgnored', $invalidSupplierPriceCount)).'</div>';
		}
		$html .= '<div class="tabsAction right">';
		$html .= '<a class="butAction" href="'.$historyUrl.'">'.$langs->trans('DynamicPricesCostHistory').'</a>';
		$html .= ' <a class="butAction" href="'.$previewUrl.'">'.$langs->trans('DynamicPricesCostPreview').'</a>';
		if ($this->canUseCost($user, 'write')) {
			$html .= ' <a class="butAction" href="'.$recalculateUrl.'">'.$langs->trans('DynamicPricesCostRecalculate').'</a>';
		}
		$html .= '</div>';
		$html .= '</div>';
		if ($asTableRow) {
			$html .= '</td>';
			$html .= '</tr>';
		}

		return $html;
	}

	/**
	 * Return calculation status label.
	 *
	 * @param int $status Status
	 * @return string
	 */
	private function getCalculationStatusLabel($status)
	{
		global $langs;

		if ($status > 0) {
			return '<span class="badge badge-status4">'.$langs->trans('DynamicPricesCostStatusOk').'</span>';
		}
		if ($status < 0) {
			return '<span class="badge badge-status8">'.$langs->trans('DynamicPricesCostStatusError').'</span>';
		}

		return '<span class="badge badge-status0">'.$langs->trans('DynamicPricesCostStatusDisabled').'</span>';
	}

	/**
	 * Get supplier reference to display next to product internal ref.
	 *
	 * @param CommonObjectLine $line Order line
	 * @param int $socid Supplier id
	 * @return string
	 */
	private function getSupplierReferenceFromLine($line, $socid)
	{
		global $conf;
		if (!empty($line->ref_fourn)) {
			return (string) $line->ref_fourn;
		}
		if (!empty($line->ref_supplier)) {
			return (string) $line->ref_supplier;
		}
		if (empty($line->fk_product) || empty($socid)) {
			return '';
		}

		$sql = 'SELECT ref_fourn FROM '.MAIN_DB_PREFIX.'product_fournisseur_price';
		$sql .= ' WHERE fk_product = '.((int) $line->fk_product);
		$sql .= ' AND fk_soc = '.((int) $socid);
		$sql .= ' AND ref_fourn IS NOT NULL AND ref_fourn <> \'\'';
		$sql .= ' AND entity = '.((int) $conf->entity);
		$sql .= ' ORDER BY rowid DESC';
		$sql .= ' LIMIT 1';
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Supplier price lookup failed');
		}
		if ($resql && $this->db->num_rows($resql) > 0) {
			$obj = $this->db->fetch_object($resql);
			if ($obj && isset($obj->ref_fourn)) {
				return (string) $obj->ref_fourn;
			}
		}

		return '';
	}

	/**
	 * Build product ref output with getNomUrl for modal display.
	 *
	 * @param int $fkProduct Product id
	 * @param string $fallbackRef Fallback ref
	 * @return string
	 */
	private function getProductNomUrl($fkProduct, $fallbackRef = '')
	{
		static $cache = array();
		if (isset($cache[$fkProduct])) {
			return $cache[$fkProduct];
		}

		if ($fkProduct <= 0) {
			return dol_escape_htmltag($fallbackRef);
		}

		dol_include_once('/product/class/product.class.php');
		$product = new Product($this->db);
		if ($product->fetch($fkProduct) > 0) {
			$cache[$fkProduct] = $product->getNomUrl(1);
			return $cache[$fkProduct];
		}

		$cache[$fkProduct] = dol_escape_htmltag($fallbackRef);
		return $cache[$fkProduct];
	}
}
