<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once __DIR__.'/dynamicpricessalespolicy.class.php';
require_once __DIR__.'/dynamicpricessalesmanagement.class.php';
require_once __DIR__.'/dynamicpricescostservice.class.php';
require_once __DIR__.'/dynamicpricessupplierjournal.class.php';

/**
 * Coordinates decisions and publication under the same product lock.
 *
 * @phpstan-import-type SalesPolicy from DynamicPricesSalesPolicy
 * @phpstan-import-type SalesLevel from DynamicPricesSalesPolicy
 * @phpstan-type ObservedLevel SalesLevel&array{price_id:int}
 * @phpstan-type SalesTargets array<int,array{price:float,price_min:float}>
 */
class DynamicPricesSalesApproval
{
	public const TABLE = 'dynamicprices_sale_proposal';

	/** @var DoliDB */
	private $db;

	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Submit prices calculated by the existing product or kit engine.
	 * The caller owns the transaction and product lock.
	 *
	 * @param Product $product
	 * @param User $actor
	 * @param SalesTargets $targets
	 * @param int $entity
	 * @param float $vat
	 * @param bool $scheduled Trusted native job execution
	 * @return int Published level count, or -1 on technical failure.
	 */
	public function submit($product, $actor, array $targets, int $entity, float $vat, bool $scheduled = false): int
	{
		$policy = DynamicPricesSalesPolicy::current();
		if ($policy === null) {
			return -1;
		}

		$levels = $this->levels($product, $targets, $vat);
		if ($levels === null) {
			return -1;
		}
		if (!$levels) {
			return $policy['mode'] === 'approval' ? $this->obsoletePending($entity, (int) $product->id) : 0;
		}

		$decision = DynamicPricesSalesPolicy::decision($policy, $levels);
		if ($decision === 'publish') {
			if ($policy['mode'] === 'approval' && $this->obsoletePending($entity, (int) $product->id) < 0) {
				return -1;
			}
			return $this->publish($product, $actor, $levels, $vat);
		}

		$inputs = $this->inputs($product, $actor, $entity, $scheduled);
		if ($inputs === null) {
			return -1;
		}
		$snapshot = json_encode(array(
			'policy' => $policy, 'inputs' => $inputs, 'levels' => $levels,
			'vat' => $vat,
		), JSON_PRESERVE_ZERO_FRACTION);
		if (!is_string($snapshot)) {
			return -1;
		}
		$fingerprint = hash('sha256', $snapshot);
		if ($this->obsoletePending($entity, (int) $product->id, $fingerprint) < 0) {
			return -1;
		}
		if ($decision === 'pending') {
			// An obsolete proposal keeps its snapshot and audit trail. Release only
			// its deduplication key under the product lock, also for existing rows.
			$sql = 'UPDATE '.MAIN_DB_PREFIX.self::TABLE." SET fingerprint = CONCAT('obsolete:', rowid)";
			$sql .= ' WHERE entity = '.$entity.' AND fk_product = '.(int) $product->id;
			$sql .= " AND fingerprint = '".$fingerprint."' AND status = 'obsolete'";
			if (!$this->db->query($sql)) {
				return -1;
			}
		}
		$sql = 'INSERT INTO '.MAIN_DB_PREFIX.self::TABLE;
		$sql .= ' (entity,fk_product,fingerprint,status,snapshot,date_creation,fk_user_creat) VALUES (';
		$sql .= $entity.','.(int) $product->id.",'".$fingerprint."','".$decision."','".$this->db->escape($snapshot)."',";
		$sql .= "'".$this->db->idate(dol_now())."',".(int) $actor->id.') ON DUPLICATE KEY UPDATE rowid = rowid';
		if (!$this->db->query($sql)) {
			return -1;
		}
		if ($decision === 'pending') {
			return 0;
		}

		return $this->publish($product, $actor, $levels, $vat);
	}

	/** @return object|null|false */
	public function find(int $id, int $entity, bool $lock = false)
	{
		$sql = 'SELECT rowid, fk_product, status, snapshot, fk_user_decision, date_decision, decision_note FROM '.MAIN_DB_PREFIX.self::TABLE;
		$sql .= ' WHERE rowid = '.$id.' AND entity = '.$entity;
		if ($lock) {
			$sql .= ' FOR UPDATE';
		}
		$res = $this->db->query($sql);
		if (!$res) {
			return false;
		}
		$row = $this->db->fetch_object($res);
		$this->db->free($res);
		return is_object($row) ? $row : null;
	}

	/**
	 * @param Product $product
	 * @param User $actor
	 * @return int -1 failure, 0 already decided or inaccessible, 1 decided, 2 obsolete.
	 */
	public function decide(int $id, $product, $actor, int $entity, bool $approve, string $note): int
	{
		global $conf;
		$feature = (int) $product->type === Product::TYPE_SERVICE ? 'service' : 'produit';
		if (!isModEnabled('dynamicsprices') || $entity !== (int) $conf->entity || !empty($actor->socid)
			|| !$actor->hasRight('dynamicsprices', 'supplierjournal', 'read')
			|| !$actor->hasRight('dynamicsprices', 'supplierjournal', 'approve') || !$actor->hasRight('fournisseur', 'lire')
			|| !$actor->hasRight($feature, 'lire') || ($approve && !$actor->hasRight($feature, 'creer'))
			|| !checkUserAccessToObject($actor, array($feature), $product, 'product&product')
			|| (!$approve && trim($note) === '') || dol_strlen($note) > 255) {
			return 0;
		}
		if ($this->db->begin() <= 0) {
			return -1;
		}

		try {
			if (!$this->lockProduct((int) $product->id)) {
				throw new RuntimeException('Product lock failed');
			}
			$row = $this->find($id, $entity, true);
			if ($row === false) {
				throw new RuntimeException('Proposal read failed');
			}
			if ($row === null || (int) $row->fk_product !== (int) $product->id || $row->status !== 'pending') {
				$this->db->rollback();
				return 0;
			}
			$status = 'rejected';
			if ($approve) {
				$status = $this->approve($row, $product, $actor, $entity);
			}
			if (!$this->db->query('UPDATE '.MAIN_DB_PREFIX.self::TABLE." SET status = '".$status."', fk_user_decision = "
				.(int) $actor->id.", date_decision = '".$this->db->idate(dol_now())."', decision_note = '".$this->db->escape($note)."'"
				.' WHERE entity = '.$entity.' AND rowid = '.$id." AND status = 'pending'")
				|| $this->db->commit() <= 0) {
				throw new RuntimeException('Proposal decision failed');
			}
			return $status === 'obsolete' ? 2 : 1;
		} catch (Throwable $e) {
			$this->db->rollback();
			dol_syslog(__METHOD__.' '.$e->getMessage(), LOG_ERR);
			return -1;
		}
	}

	public function lockProduct(int $id): bool
	{
		$res = $this->db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'product WHERE rowid = '.$id
			.' AND entity IN ('.$this->db->sanitize(getEntity('product')).') FOR UPDATE');
		if (!$res) {
			return false;
		}
		$found = is_object($this->db->fetch_object($res));
		$this->db->free($res);
		return $found;
	}

	/**
	 * @param Product $product
	 * @param SalesTargets $targets
	 * @return array<int,ObservedLevel>|null
	 */
	private function levels($product, array $targets, float $vat): ?array
	{
		ksort($targets, SORT_NUMERIC);
		$levels = array();
		foreach ($targets as $level => $target) {
			$before = dynamicsprices_get_latest_price_for_level($this->db, $product->id, $level);
			if ($before === false || $level < 1 || !is_finite($target['price']) || !is_finite($target['price_min'])
				|| $target['price_min'] > $target['price']) {
				return null;
			}

			$previous = $before === null ? null : array(
				'price' => (float) price2num($before->price, 'MU'),
				'price_ttc' => (float) price2num($before->price_ttc, 'MU'),
				'price_min' => (float) price2num($before->price_min, 'MU'),
				'price_min_ttc' => (float) price2num($before->price_min_ttc, 'MU'),
			);
			$price = (float) price2num($target['price'], 'MU');
			$minimum = (float) price2num($target['price_min'], 'MU');
			$next = array(
				'price' => $price,
				'price_ttc' => (float) price2num($price * (1 + (empty($product->tva_npr) ? $vat : 0) / 100), 'MU'),
				'price_min' => $minimum,
				'price_min_ttc' => (float) price2num($minimum * (1 + $vat / 100), 'MU'),
			);
			if ($previous !== $next || ($before !== null && (float) ($before->tva_tx ?? $vat) !== $vat)) {
				$levels[$level] = array('before' => $previous, 'after' => $next, 'price_id' => (int) ($before->rowid ?? 0));
			}
		}
		return $levels;
	}

	/** @return array<string,mixed>|null */
	private function inputs($product, $actor, int $entity, bool $scheduled = false): ?array
	{
		$id = (int) $product->id;
		$cost = new DynamicPricesCostService($this->db);
		$record = $cost->getDynamicCostRecord($id, $entity);
		$category = dynamicsprices_get_product_commercial_category($this->db, $id);
		$rules = dynamicsprices_get_price_rules($this->db, $category);
		$components = dynamicsprices_get_kit_components($this->db, $id);
		$componentPrices = array();
		foreach ($components as $component) {
			$linked = new Product($this->db);
			if ($linked->fetch((int) $component['id']) <= 0
				|| !in_array((int) $linked->entity, dynamicsprices_get_entity_ids_for_element('product'), true)) {
				return null;
			}
			$right = (int) $linked->type === Product::TYPE_SERVICE ? 'service' : 'produit';
			if (!$scheduled && (!$actor->hasRight($right, 'lire') || !checkUserAccessToObject($actor, array($right), $linked, 'product&product'))) {
				return null;
			}
			$prices = dynamicsprices_get_component_prices_by_level($this->db, (int) $component['id']);
			if ($prices === false) {
				return null;
			}
			ksort($prices, SORT_NUMERIC);
			$componentPrices[(int) $component['id']] = $prices;
		}
		$calculation = $cost->calculateProductCost($id, array('entity' => $entity));
		$journalResult = $this->db->query('SELECT MAX(rowid) AS last_observation FROM '.MAIN_DB_PREFIX.DynamicPricesSupplierJournal::TABLE
			.' WHERE entity = '.$entity.' AND fk_product = '.$id." AND event_type NOT IN ('baseline', 'checkpoint')");
		$journal = $journalResult ? $this->db->fetch_object($journalResult) : null;
		if ($journalResult) {
			$this->db->free($journalResult);
		}
		if ($rules === false || $cost->error !== '' || !is_object($journal)) {
			return null;
		}
		ksort($rules, SORT_NUMERIC);
		ksort($componentPrices, SORT_NUMERIC);
		usort($components, static fn (array $a, array $b) => array($a['id'], $a['qty']) <=> array($b['id'], $b['qty']));
		return array(
			'cost' => isset($record->dynamic_cost_price) ? (float) $record->dynamic_cost_price : null,
			'cost_hash' => (string) ($record->calculation_hash ?? ''),
			'last_purchase_observation' => (int) $journal->last_observation,
			'live_cost_hash' => (string) ($calculation['calculation_hash'] ?? ''),
			'category' => $category, 'rules' => $rules, 'components' => $components, 'component_prices' => $componentPrices,
			'kit_pricing' => getDolGlobalInt('LMDB_KIT_PRICE_FROM_COMPONENTS'),
			'cost_only' => getDolGlobalInt('LMDB_COST_PRICE_ONLY'),
			'default_price' => (float) ($product->price ?? 0),
			'default_min_price' => (float) ($product->price_min ?? 0),
			'vat_code' => (string) ($product->default_vat_code ?? ''),
			'vat_npr' => (int) ($product->tva_npr ?? 0),
		);
	}

	/** @return string */
	private function approve($row, $product, $actor, int $entity): string
	{
		$fresh = new Product($this->db);
		if ($fresh->fetch((int) $product->id) <= 0) {
			throw new RuntimeException('Product read failed');
		}
		$management = new DynamicPricesSalesManagement($this->db);
		$state = $management->getState($fresh, true);
		if ($state['error']) {
			throw new RuntimeException('Sales management check failed');
		}
		if (!$state['managed'] || !dynamicsprices_can_update_shared_selling_prices('sales_approval')
			|| ((int) $fresh->entity !== $entity && count(dynamicsprices_get_entity_ids_for_element('productprice')) <= 1)) {
			return 'obsolete';
		}
		$feature = (int) $fresh->type === Product::TYPE_SERVICE ? 'service' : 'produit';
		if (!$actor->hasRight($feature, 'lire') || !$actor->hasRight($feature, 'creer')
			|| !checkUserAccessToObject($actor, array($feature), $fresh, 'product&product')) {
			throw new RuntimeException('Product access changed');
		}

		$snapshot = json_decode((string) $row->snapshot, true, 512, JSON_THROW_ON_ERROR);
		$inputs = $this->inputs($fresh, $actor, $entity);
		$policy = DynamicPricesSalesPolicy::current();
		$vat = (float) $fresh->tva_tx;
		if ($inputs === null || $policy === null || !is_array($snapshot) || !is_array($snapshot['levels'] ?? null)) {
			throw new RuntimeException('Proposal snapshot unavailable');
		}

		$targets = array();
		foreach ($snapshot['levels'] as $level => $values) {
			$targets[(int) $level] = array('price' => (float) $values['after']['price'], 'price_min' => (float) $values['after']['price_min']);
		}
		$levels = $this->levels($fresh, $targets, $vat);
		if ($levels === null) {
			throw new RuntimeException('Current prices unavailable');
		}
		if ($snapshot['policy'] !== $policy || $snapshot['inputs'] !== $inputs || (float) $snapshot['vat'] !== $vat
			|| $snapshot['levels'] !== $levels) {
			return 'obsolete';
		}

		if ($this->publish($fresh, $actor, $levels, $vat) < 0) {
			throw new RuntimeException('Native sales publication failed');
		}
		return 'approved';
	}

	/**
	 * @param Product $product
	 * @param User $actor
	 * @param array<int,ObservedLevel> $levels
	 * @return int
	 */
	private function publish($product, $actor, array $levels, float $vat): int
	{
		foreach ($levels as $level => $values) {
			$price = $values['after'];
			$product->error = '';
			$localTaxes = array(
				(string) ($product->localtax1_type ?? ''), (float) ($product->localtax1_tx ?? 0),
				(string) ($product->localtax2_type ?? ''), (float) ($product->localtax2_tx ?? 0),
			);
			$result = $product->updatePrice($price['price'], 'HT', $actor, $vat, $price['price_min'], $level,
				(int) ($product->tva_npr ?? 0), (int) ($product->price_by_qty ?? 0), 1, $localTaxes,
				(string) ($product->default_vat_code ?? ''), (string) ($product->price_label ?? ''));
			if ($result <= 0 || !empty($product->error)) {
				return -1;
			}
		}
		return count($levels);
	}

	private function obsoletePending(int $entity, int $id, string $except = ''): int
	{
		$sql = 'UPDATE '.MAIN_DB_PREFIX.self::TABLE." SET status = 'obsolete', date_decision = '".$this->db->idate(dol_now())."'";
		$sql .= ' WHERE entity = '.$entity.' AND fk_product = '.$id." AND status = 'pending'";
		if ($except !== '') {
			$sql .= " AND fingerprint <> '".$this->db->escape($except)."'";
		}
		return $this->db->query($sql) ? 0 : -1;
	}
}
