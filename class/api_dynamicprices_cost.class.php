<?php
/* Copyright (C) 2026		Pierre Ardoin		<developpeur@lesmetiersdubatiment.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

use Luracast\Restler\RestException;

require_once DOL_DOCUMENT_ROOT.'/api/class/api.class.php';
require_once __DIR__.'/dynamicpricescostservice.class.php';

/**
 * DynamicPrices cost REST API.
 *
 * @access protected
 * @class  DolibarrApiAccess {@requires user,external}
 */
class DynamicsPricesCostApi extends DolibarrApi
{
	/** @var DoliDB */
	public $db;

	/** @var DynamicPricesCostService */
	private $service;

	/** @var array<string,mixed> Body supplied by callers of the legacy no-argument methods. */
	public $request_data = array();

	/**
	 * Constructor.
	 */
	public function __construct()
	{
		global $db;

		$this->db = $db;
		$this->service = new DynamicPricesCostService($db);
	}

	/**
	 * Get current DynamicPrices cost for a product.
	 *
	 * @url GET /costs/{product_id}
	 *
	 * @param int $product_id Product id
	 * @return array<string,mixed>
	 *
	 * @throws RestException
	 */
	public function getCost($product_id)
	{
		$this->checkAccess('read');

		$record = $this->service->getDynamicCostRecord((int) $product_id);
		if (!is_object($record)) {
			throw new RestException(404, 'DynamicPrices cost not found');
		}

		return $this->recordToArray($record);
	}

	/**
	 * Get DynamicPrices cost history for a product.
	 *
	 * @url GET /costs/{product_id}/history
	 *
	 * @param int $product_id Product id
	 * @return array<int,array<string,mixed>>
	 *
	 * @throws RestException
	 */
	public function getCostHistory($product_id)
	{
		global $conf;

		$this->checkAccess('history');

		$sql = "SELECT rowid, entity, fk_product, old_dynamic_cost_price, new_dynamic_cost_price, source_type, source_value, rule_code, coefficient, calculation_context, diff_abs, diff_percent, date_creation, fk_user_author";
		$sql .= " FROM ".MAIN_DB_PREFIX."dynamicprices_product_cost_log";
		$sql .= " WHERE fk_product = ".((int) $product_id);
		$sql .= " AND entity = ".((int) $conf->entity);
		$sql .= " ORDER BY date_creation DESC, rowid DESC";

		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(500, $this->db->lasterror());
		}

		$rows = array();
		while (is_object($obj = $this->db->fetch_object($resql))) {
			$rows[] = $this->recordToArray($obj);
		}

		return $rows;
	}

	/**
	 * Recalculate one product cost.
	 *
	 * @url POST /costs/{product_id}/recalculate
	 *
	 * @param int $product_id Product id
	 * @return array<string,mixed>
	 *
	 * @throws RestException
	 */
	public function recalculateCost($product_id)
	{
		global $user;

		$this->checkAccess('write');

		$result = $this->service->recalculateProductCost((int) $product_id, $user, array('calculation_context' => 'api'));
		if ($result < 0) {
			throw new RestException(500, $this->service->error);
		}

		$record = $this->service->getDynamicCostRecord((int) $product_id);
		return is_object($record) ? $this->recordToArray($record) : array();
	}

	/**
	 * Recalculate several product costs.
	 *
	 * @url POST /costs/recalculate
	 * @param array<string,mixed>|null $request_data Request body
	 * @return array{updated:int}
	 * @throws RestException
	 */
	public function recalculateCosts($request_data = null)
	{
		global $user;

		if (!isModEnabled('dynamicsprices') || !empty($user->socid) || !$user->hasRight('dynamicsprices', 'cost', 'massupdate')) {
			throw new RestException(403, 'Forbidden');
		}

		$request_data = $request_data ?? ($this->request_data ?? array());
		$productIds = $request_data['product_ids'] ?? null;
		if (!is_array($productIds) || !$productIds) {
			throw new RestException(400, 'product_ids is required');
		}

		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
		require_once __DIR__.'/../lib/dynamicsprices.lib.php';
		$entities = dynamicsprices_get_entity_ids_for_element('product');
		$kitsByProductId = array();
		foreach ($productIds as $value) {
			if ((!is_string($value) && !is_int($value))
				|| ($productId = filter_var($value, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)))) === false) {
				throw new RestException(400, 'Invalid product ID');
			}
			$product = new Product($this->db);
			$fetched = $product->fetch($productId);
			if ($fetched < 0) {
				throw new RestException(500, 'Product lookup failed');
			}
			if ($fetched === 0 || !in_array((int) $product->entity, $entities, true)) {
				throw new RestException(404, 'Product not found');
			}
			$kitsByProductId[$productId] = dynamicsprices_is_kit($this->db, $productId);
		}

		if ($this->db->begin() <= 0) {
			throw new RestException(500, 'Cost batch could not start');
		}
		$updated = 0;
		$context = array('calculation_context' => 'api_mass');
		try {
			foreach ($this->service->calculateProductCosts($kitsByProductId, $context) as $productId => $calculation) {
				if ($this->service->saveProductCost($productId, $calculation, $user, $context) < 0) {
					throw new RuntimeException($this->service->error);
				}
				if ($calculation['calculation_status'] > 0 && $calculation['dynamic_cost_price'] !== null) {
					$updated++;
				}
			}
			if ($this->db->commit() <= 0) {
				throw new RuntimeException('Cost batch could not commit');
			}
		} catch (Throwable $e) {
			$this->db->rollback();
			dol_syslog(__METHOD__.' '.$e->getMessage(), LOG_ERR);
			throw new RestException(500, 'Cost batch could not be saved');
		}

		return array('updated' => $updated);
	}

	/**
	 * Set manual DynamicPrices cost.
	 *
	 * @url POST /costs/{product_id}/manual
	 *
	 * @param int $product_id Product id
	 * @return array<string,mixed>
	 *
	 * @throws RestException
	 */
	public function setManualCost($product_id)
	{
		global $conf, $user;

		$this->checkAccess('override');

		if (!isset($this->request_data['dynamic_cost_price']) || !is_numeric($this->request_data['dynamic_cost_price'])) {
			throw new RestException(400, 'dynamic_cost_price is required');
		}

		$cost = price2num($this->request_data['dynamic_cost_price'], 'MU');
		$hashPayload = json_encode(array('product' => (int) $product_id, 'source' => 'manual', 'value' => $cost));
		$calculation = array(
			'entity' => (int) $conf->entity,
			'fk_product' => (int) $product_id,
			'dynamic_cost_price' => (float) $cost,
			'price_base_type' => 'HT',
			'source_type' => 'manual',
			'source_value' => (float) $cost,
			'source_details' => '',
			'rule_code' => '',
			'coefficient' => 1,
			'rounding_rule' => 'dolibarr',
			'calculation_hash' => hash('sha256', is_string($hashPayload) ? $hashPayload : ''),
			'calculation_status' => 1,
			'calculation_message' => 'DynamicPricesCostCalculated',
			'status' => 1,
		);

		$result = $this->service->saveProductCost((int) $product_id, $calculation, $user, array('calculation_context' => 'api_manual'));
		if ($result < 0) {
			throw new RestException(500, $this->service->error);
		}

		$record = $this->service->getDynamicCostRecord((int) $product_id);
		return is_object($record) ? $this->recordToArray($record) : array();
	}

	/**
	 * Remove manual DynamicPrices cost.
	 *
	 * @url DELETE /costs/{product_id}/manual
	 *
	 * @param int $product_id Product id
	 * @return array<string,mixed>
	 *
	 * @throws RestException
	 */
	public function deleteManualCost($product_id)
	{
		global $conf, $user;

		$this->checkAccess('override');

		$calculation = array(
			'entity' => (int) $conf->entity,
			'fk_product' => (int) $product_id,
			'dynamic_cost_price' => null,
			'price_base_type' => 'HT',
			'source_type' => 'manual',
			'source_value' => null,
			'source_details' => '',
			'rule_code' => '',
			'coefficient' => null,
			'rounding_rule' => 'dolibarr',
			'calculation_hash' => '',
			'calculation_status' => 0,
			'calculation_message' => 'DynamicPricesManualCostRemoved',
			'status' => 0,
		);

		$result = $this->service->saveProductCost((int) $product_id, $calculation, $user, array('calculation_context' => 'api_manual_delete'));
		if ($result < 0) {
			throw new RestException(500, $this->service->error);
		}

		return array('deleted' => true);
	}

	/**
	 * Check module and permission.
	 *
	 * @param string $right Right action
	 * @return void
	 *
	 * @throws RestException
	 */
	private function checkAccess($right)
	{
		global $user;

		if (!isModEnabled('dynamicsprices')) {
			throw new RestException(403, 'DynamicPrices module is disabled');
		}
		if (empty($user->admin) && !$user->hasRight('dynamicsprices', 'cost', $right)) {
			throw new RestException(403, 'Forbidden');
		}
	}

	/**
	 * Convert database record to API array.
	 *
	 * @param stdClass $record Record
	 * @return array<string,mixed>
	 */
	private function recordToArray($record)
	{
		$json = json_encode($record);
		if (!is_string($json)) {
			return array();
		}

		$data = json_decode($json, true);
		return is_array($data) ? $data : array();
	}
}
