<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr> */

require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';
require_once __DIR__.'/../lib/dynamicsprices.lib.php';

/**
 * Entity-local preference and effective sales management policy.
 * PriceList locks never overwrite an explicit preference. No request-local state cache:
 * every writer must see changes made earlier in the same request.
 *
 * @phpstan-type SalesManagementState array{managed:bool,preference:bool,locked:bool,error:bool,reason:string}
 */
class DynamicPricesSalesManagement
{
	/** @var DoliDB */
	private $db;
	/** @var string Translation key, never a raw SQL error. */
	public $error = '';

	/** @param DoliDB $db Database connection */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Resolve the current preference and PriceList exclusion. Caller checks permissions.
	 * $lock is used inside a transaction immediately before changing sales prices.
	 *
	 * @param Product $product Loaded product
	 * @param bool $lock Lock the preference and applicable PriceList rows
	 * @return SalesManagementState
	 */
	public function getState($product, $lock = false)
	{
		global $conf;
		$state = array('managed' => false, 'preference' => true, 'locked' => true, 'error' => true, 'reason' => 'DynamicPricesSalesUnavailable');
		if (!isModEnabled('dynamicsprices') || !defined('DOL_VERSION') || version_compare(DOL_VERSION, '20.0.0', '<')
			|| (int) $conf->entity <= 0 || (int) $product->id <= 0
			|| !in_array((int) $product->entity, array_map('intval', explode(',', getEntity('product'))), true)) {
			return $state;
		}
		$sql = 'SELECT managed FROM '.MAIN_DB_PREFIX.'dynamicprices_sales_management';
		$sql .= ' WHERE entity = '.((int) $conf->entity).' AND fk_product = '.((int) $product->id);
		if ($lock) {
			$sql .= ' FOR UPDATE';
		}
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' preference read failed: '.$this->db->lasterror(), LOG_ERR);
			return $state;
		}
		$row = $this->db->fetch_object($resql);
		$this->db->free($resql);
		if (is_object($row)) {
			if (!in_array((string) $row->managed, array('0', '1'), true)) {
				return $state;
			}
			$state['preference'] = (int) $row->managed === 1;
		}
		$availability = $this->getPriceListAvailability();
		if (!$availability['available']) {
			$state['reason'] = $availability['reason'];
			return $state;
		}
		if (isModEnabled('pricelist')) {
			// The verified PriceList schema has no active/status/date window: persisted sales rules are active.
			// Include customer/category rules. Cost-only rows are not sales tariffs; zero is valid.
			$sql = 'SELECT rowid FROM '.MAIN_DB_PREFIX.'pricelist';
			$sql .= ' WHERE fk_product = '.((int) $product->id);
			$sql .= ' AND entity IN ('.$this->db->sanitize(getEntity('productprice')).')';
			$sql .= ' AND (price IS NOT NULL OR tx_discount IS NOT NULL)';
			$sql .= $this->db->plimit(1, 0);
			if ($lock) {
				$sql .= ' FOR UPDATE';
			}
			$resql = $this->db->query($sql);
			if (!$resql) {
				dol_syslog(__METHOD__.' PriceList read failed: '.$this->db->lasterror(), LOG_ERR);
				$state['reason'] = 'DynamicPricesSalesPriceListUnavailable';
				return $state;
			}
			$found = is_object($this->db->fetch_object($resql));
			$this->db->free($resql);
			if ($found) {
				$state['error'] = false;
				$state['reason'] = 'DynamicPricesSalesLockedPriceList';
				return $state;
			}
		}
		$state['error'] = false;
		$state['locked'] = false;
		$state['managed'] = $state['preference'];
		$state['reason'] = $state['managed'] ? 'DynamicPricesSalesEnabled' : 'DynamicPricesSalesDisabled';
		return $state;
	}

	/**
	 * Verify the optional schema contract, without loading PriceList or changing its settings.
	 * Unknown activation semantics must not be mistaken for absence of active tariffs.
	 *
	 * @return array{available:bool,reason:string}
	 */
	public function getPriceListAvailability()
	{
		if (!isModEnabled('pricelist')) {
			return array('available' => true, 'reason' => 'DynamicPricesSalesPriceListNotRequired');
		}
		$resql = $this->db->query('SHOW COLUMNS FROM '.MAIN_DB_PREFIX.'pricelist');
		if (!$resql) {
			return array('available' => false, 'reason' => 'DynamicPricesSalesPriceListUnavailable');
		}
		$columns = array();
		while (is_object($row = $this->db->fetch_object($resql))) {
			if (!isset($row->Field) || !is_string($row->Field)) {
				$this->db->free($resql);
				return array('available' => false, 'reason' => 'DynamicPricesSalesPriceListUnavailable');
			}
			$columns[] = $row->Field;
		}
		$this->db->free($resql);
		$required = array('rowid', 'entity', 'fk_product', 'from_qty', 'price', 'tx_discount');
		$known = array_merge($required, array('fk_soc', 'fk_cat', 'fk_cat_propal', 'fk_cat_order', 'fk_cat_invoice',
			'fk_cat_contract', 'cost_price', 'cost_price_source', 'use_product_cost_price', 'fk_user_creation', 'import_key'));
		$available = !array_diff($required, $columns) && !array_diff($columns, $known);
		return array('available' => $available, 'reason' => $available ? 'DynamicPricesSalesPriceListContract' : 'DynamicPricesSalesPriceListUnavailable');
	}

	/**
	 * Persist an explicit choice and recalculate immediately on a real disabled->enabled change.
	 * Atomic with the recalculation: a failed reactivation preserves the previous preference.
	 *
	 * @param int $productId Product id
	 * @param bool $managed Requested preference
	 * @param User $user Actor (administrators require the same functional rights)
	 * @return int 1 on success, -1 on refusal/error
	 */
	public function setManaged($productId, bool $managed, $user)
	{
		global $conf;
		$this->error = '';
		if (!isModEnabled('dynamicsprices') || !empty($user->socid) || !$user->hasRight('dynamicsprices', 'cost', 'write')) {
			$this->error = 'NotEnoughPermissions';
			return -1;
		}
		$product = new Product($this->db);
		if ((int) $productId <= 0 || $product->fetch((int) $productId) <= 0) {
			$this->error = 'DynamicPricesCostProductNotFound';
			return -1;
		}
		$nativePermission = (int) $product->type === Product::TYPE_SERVICE ? 'service' : 'produit';
		if (!in_array((int) $product->type, array(Product::TYPE_PRODUCT, Product::TYPE_SERVICE), true)
			|| !$user->hasRight($nativePermission, 'creer')
			|| !in_array((int) $product->entity, array_map('intval', explode(',', getEntity('product'))), true)
			|| !checkUserAccessToObject($user, array($nativePermission), $product, 'product&product')) {
			$this->error = 'NotEnoughPermissions';
			return -1;
		}
		if ($this->db->begin() <= 0) {
			$this->error = 'DynamicPricesSalesSaveFailed';
			return -1;
		}
		try {
			// Serialize module writes even when the preference has not been created yet.
			$resql = $this->db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'product WHERE rowid = '.((int) $product->id)
				.' AND entity IN ('.$this->db->sanitize(getEntity('product')).') FOR UPDATE');
			if (!$resql || !is_object($this->db->fetch_object($resql))) {
				$this->db->rollback();
				$this->error = 'DynamicPricesSalesSaveFailed';
				return -1;
			}
			$this->db->free($resql);
			$state = $this->getState($product, true);
			if ($state['locked'] || !dynamicsprices_can_update_shared_selling_prices('sales_management')) {
				$this->db->rollback();
				$this->error = $state['locked'] ? $state['reason'] : 'DynamicPricesSalesSharedReadOnly';
				return -1;
			}
			$now = $this->db->idate(dol_now());
			$sql = 'INSERT INTO '.MAIN_DB_PREFIX.'dynamicprices_sales_management';
			$sql .= ' (entity, fk_product, managed, date_creation, fk_user_creat, fk_user_modif) VALUES (';
			$sql .= ((int) $conf->entity).', '.((int) $product->id).', '.($managed ? 1 : 0);
			$sql .= ", '".$this->db->escape($now)."', ".((int) $user->id).', '.((int) $user->id).')';
			$sql .= ' ON DUPLICATE KEY UPDATE managed = VALUES(managed), fk_user_modif = VALUES(fk_user_modif)';
			if (!$this->db->query($sql) || ($managed && !$state['preference'] && $this->recalculateOnEnable($product, $user) < 0)) {
				$this->db->rollback();
				if ($this->error === '') {
					$this->error = 'DynamicPricesSalesSaveFailed';
				}
				return -1;
			}
			$finalState = $this->getState($product, true);
			if ($finalState['locked']) {
				$this->db->rollback();
				$this->error = $finalState['reason'];
				return -1;
			}
			if ($this->db->commit() <= 0) {
				$this->db->rollback();
				$this->error = 'DynamicPricesSalesSaveFailed';
				return -1;
			}
			return 1;
		} catch (Throwable $e) {
			$this->db->rollback();
			$this->error = 'DynamicPricesSalesSaveFailed';
			dol_syslog(__METHOD__.' mutation failed: '.get_class($e), LOG_ERR);
			return -1;
		}
	}

	/**
	 * Use the existing cost engine and sales/kit rules, without publishing stale saved costs.
	 * Lot C will introduce proposal approval here; no approval workflow is claimed in lot A.
	 *
	 * @param Product $product Loaded product
	 * @param User $user Actor
	 * @return int Number of updated sales rows, -1 on error
	 */
	private function recalculateOnEnable($product, $user)
	{
		global $conf;
		require_once __DIR__.'/dynamicpricescostservice.class.php';
		// Validate linked products before the cost engine reads their protected costs.
		$components = dynamicsprices_get_kit_components($this->db, $product->id);
		foreach ($components as $component) {
			$linked = new Product($this->db);
			if ($linked->fetch((int) $component['id']) <= 0
				|| !in_array((int) $linked->entity, array_map('intval', explode(',', getEntity('product'))), true)) {
				$this->error = 'DynamicPricesSalesSaveFailed';
				return -1;
			}
			$feature = (int) $linked->type === Product::TYPE_SERVICE ? 'service' : 'produit';
			if (!$user->hasRight($feature, 'lire') || !checkUserAccessToObject($user, array($feature), $linked, 'product&product')) {
				$this->error = 'NotEnoughPermissions';
				return -1;
			}
		}
		$service = new DynamicPricesCostService($this->db);
		$context = array('entity' => (int) $conf->entity, 'calculation_context' => 'sales_management_enable');
		$calculation = $service->calculateProductCost((int) $product->id, $context);
		if ((int) $calculation['calculation_status'] <= 0 || $calculation['dynamic_cost_price'] === null) {
			$this->error = 'DynamicPricesSalesReactivationNoCost';
			return -1;
		}
		if ($service->saveProductCost((int) $product->id, $calculation, $user, $context) < 0) {
			$this->error = 'DynamicPricesSalesSaveFailed';
			return -1;
		}
		$isKit = $calculation['source_type'] === 'kit_components';
		if ($isKit && getDolGlobalInt('LMDB_KIT_PRICE_FROM_COMPONENTS')) {
			$components = dynamicsprices_get_kit_components($this->db, $product->id);
			if (!$components) {
				$this->error = 'DynamicPricesSalesSaveFailed';
				return -1;
			}
			return dynamicsprices_update_kit_prices_from_components($this->db, $user, $product,
				$components, (float) $product->tva_tx, (int) $conf->entity);
		}
		$base = $isKit || getDolGlobalInt('LMDB_COST_PRICE_ONLY') ? $calculation['dynamic_cost_price'] : $calculation['source_value'];
		$rules = dynamicsprices_get_price_rules($this->db, (string) $calculation['rule_code']);
		if ($rules === false) {
			$this->error = 'DynamicPricesSalesSaveFailed';
			return -1;
		}
		return dynamicsprices_update_prices_from_base($this->db, $user, $product, $base, $rules, (float) $product->tva_tx, (int) $conf->entity);
	}
}
