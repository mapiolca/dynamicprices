<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once __DIR__.'/dynamicpricessalespolicy.class.php';

/**
 * Append-only supplier tariff journal. The latest revision also checkpoints the observed state.
 *
 * @phpstan-import-type SalesPolicy from DynamicPricesSalesPolicy
 * @phpstan-type Snapshot array{amount: ?float, quantity: ?float, currency: string, foreign: ?float}
 */
class DynamicPricesSupplierJournal
{
	public const TABLE = 'dynamicprices_supplier_price_log';
	private const NATIVE_BATCH_SIZE = 100;

	public string $error = '';

	public function __construct(private DoliDB $db)
	{
	}

	/** Return an active internal recipient with unrestricted journal read access in this entity. */
	public function recipient(int $entity, int $id): ?User
	{
		require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
		// Native User::fetch() can present a single-entity admin as entity 0.
		$result = $this->db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'user WHERE entity = '.$entity.' AND rowid = '.$id);
		if (!$result) {
			throw new RuntimeException('journal_recipient_read');
		}
		$row = $this->db->fetch_object($result);
		$this->db->free($result);
		if (!is_object($row)) {
			return null;
		}

		$recipient = new User($this->db);
		$result = $recipient->fetch($id, '', '', 0, $entity);
		if ($result < 0) {
			throw new RuntimeException('journal_recipient_read');
		}
		$now = dol_now();
		if ($result === 0 || (int) $recipient->statut !== 1 || !empty($recipient->socid)
			|| ($recipient->datestartvalidity > 0 && $recipient->datestartvalidity > $now)
			|| ($recipient->dateendvalidity > 0 && $recipient->dateendvalidity < $now)) {
			return null;
		}
		$recipient->loadRights('', 1);
		if (!$recipient->hasRight('dynamicsprices', 'supplierjournal', 'read')
			|| !$recipient->hasRight('fournisseur', 'lire') || !$recipient->hasRight('societe', 'client', 'voir')
			|| !$recipient->hasRight('produit', 'lire') || !$recipient->hasRight('service', 'lire')) {
			return null;
		}
		return $recipient;
	}

	/**
	 * @param SalesPolicy $policy
	 * @return 'increase'|'decrease'|'anomaly'|'other'
	 */
	public static function classify(string $type, ?string $before, ?string $after, array $policy): string
	{
		$old = self::decodeSnapshot($before);
		$new = self::decodeSnapshot($after);
		$previous = $old === null ? null : self::unitPrice($old);
		$next = $new === null ? null : self::unitPrice($new);
		if ($type === 'delete' || ($old === null && in_array($type, array('create', 'initial'), true) && $next !== null)) {
			return 'other';
		}
		if ($old === null || $new === null || $previous === null || $next === null
			|| ($old['foreign'] === null ? '' : $old['currency']) !== ($new['foreign'] === null ? '' : $new['currency'])
			|| ($previous == 0.0 && $next != 0.0)) {
			return 'anomaly';
		}
		if (!DynamicPricesSalesPolicy::signalsPurchase($policy, $previous, $next)) {
			return 'other';
		}
		return $next > $previous ? 'increase' : 'decrease';
	}

	/**
	 * Run inside the caller's transaction, on the same connection as the native mutation.
	 * All revisions for this observation are appended in a single statement so a failed
	 * journal write cannot advance the checkpoint or require rolling back the caller.
	 *
	 * @param int    $entity          Owner of the supplier tariff
	 * @param int    $priceId         Native supplier tariff row ID, never a product ID
	 * @param string $operation       create, modify or scan
	 * @param int    $actorId         Native trigger actor, zero if unknown
	 * @param int    $productId       Expected product when called from a native trigger
	 * @param string $origin          Native observation channel
	 * @return int Number of visible events, or -1 on failure
	 */
	public function observe(int $entity, int $priceId, string $operation, int $actorId = 0, int $productId = 0, string $origin = 'dolibarr'): int
	{
		$this->error = '';
		if ($entity <= 0 || $priceId <= 0 || !in_array($operation, array('create', 'modify', 'scan'), true)) {
			$this->error = 'invalid_observation';
			return -1;
		}

		$table = MAIN_DB_PREFIX.self::TABLE;
		$nativeTable = MAIN_DB_PREFIX.'product_fournisseur_price';
		$sql = 'SELECT p.fk_product, p.fk_soc, p.price, p.quantity, p.multicurrency_price, p.multicurrency_code';
		$sql .= ' FROM '.$nativeTable.' AS p WHERE p.rowid = '.$priceId.' AND p.entity = '.$entity.' FOR UPDATE';
		$res = $this->db->query($sql);
		if (!$res) {
			$this->error = 'read_supplier_tariff';
			return -1;
		}
		$live = $this->db->fetch_object($res);
		$this->db->free($res);
		$exists = is_object($live);
		if ($operation !== 'scan' && (!$exists || ($productId > 0 && (int) $live->fk_product !== $productId))) {
			return 0;
		}

		// A native caller may already have a consistent-read snapshot. If it is stale,
		// the unique revision index rejects the append and the next scan retries it.
		$sql = 'SELECT j.fk_product, j.fk_soc, j.revision, j.event_type, j.new_snapshot, j.native_cursor';
		$sql .= ' FROM '.$table.' AS j WHERE j.entity = '.$entity.' AND j.fk_supplier_price = '.$priceId;
		$sql .= ' ORDER BY j.revision DESC LIMIT 1';
		$res = $this->db->query($sql);
		if (!$res) {
			$this->error = 'read_journal_checkpoint';
			return -1;
		}
		$last = $this->db->fetch_object($res);
		$this->db->free($res);
		$tracked = is_object($last);
		if (!$exists && (!$tracked || $last->event_type === 'delete')) {
			return 0;
		}

		$subject = $exists ? $live : $last;
		$fkProduct = (int) $subject->fk_product;
		$fkSoc = (int) $subject->fk_soc;
		if ($fkProduct <= 0 || $fkSoc <= 0) {
			$this->error = 'invalid_supplier_tariff';
			return -1;
		}

		$old = $tracked && $last->new_snapshot !== null ? self::decodeSnapshot($last->new_snapshot) : null;
		if ($tracked && $last->new_snapshot !== null && $old === null) {
			$this->error = 'invalid_journal_snapshot';
			return -1;
		}
		$current = $exists ? self::snapshot($live) : null;
		$revision = $tracked ? (int) $last->revision : 0;
		$cursor = $tracked ? (int) $last->native_cursor : 0;
		$values = array();
		$events = 0;
		$now = $this->db->idate(dol_now());

		if ($exists) {
			// MODIFY runs before the new core log, CREATE after it. Process committed
			// native observations in rowid order and coalesce equal successive values.
			$sql = 'SELECT l.rowid, l.datec, l.fk_user, l.price, l.quantity, l.multicurrency_price, l.multicurrency_code';
			$sql .= ' FROM '.MAIN_DB_PREFIX.'product_fournisseur_price_log AS l';
			$sql .= ' INNER JOIN '.$nativeTable.' AS p ON p.rowid = l.fk_product_fournisseur AND p.entity = '.$entity;
			$sql .= ' WHERE l.fk_product_fournisseur = '.$priceId.' AND l.rowid > '.$cursor;
			$sql .= $tracked ? ' ORDER BY l.rowid ASC LIMIT '.self::NATIVE_BATCH_SIZE : ' ORDER BY l.rowid DESC LIMIT 1';
			$res = $this->db->query($sql);
			if (!$res) {
				$this->error = 'read_native_price_log';
				return -1;
			}
			$nativeCount = 0;
			$previousCursor = $cursor;
			while (is_object($row = $this->db->fetch_object($res))) {
				$nativeCount++;
				$cursor = (int) $row->rowid;
				$logged = self::snapshot($row);
				if (!$tracked) {
					// Existing tariffs start with a baseline. On the first MODIFY,
					// the latest native log is the available before-image.
					if ($operation === 'modify') {
						$old = $logged;
					}
				} elseif ($old !== $logged) {
					$values[] = $this->entry($entity, $priceId, $fkProduct, $fkSoc, ++$revision, self::eventType($old, $logged), 'native_log', (int) $row->fk_user, $row->datec ?: $now, $now, $old, $logged, $cursor);
					$old = $logged;
					$events++;
					$previousCursor = $cursor;
				}
			}
			$this->db->free($res);

			if ($nativeCount === self::NATIVE_BATCH_SIZE) {
				// Later native entries must be replayed before comparing the live value.
				$current = $old ?? $current;
			}
			if ($tracked && $old === $current && $cursor > $previousCursor) {
				$values[] = $this->entry($entity, $priceId, $fkProduct, $fkSoc, ++$revision, 'checkpoint', 'native_log', 0, $now, $now, null, $current, $cursor);
			}
		}

		// A missing row after a prior observation is a confirmed deletion.
		if (!$exists) {
			$type = 'delete';
		} elseif (!$tracked && $old === null && $operation !== 'create') {
			// The native purchase form inserts an empty tariff and then emits
			// MODIFY. The same trigger can update an older tariff without history.
			$type = $operation === 'modify' ? 'initial' : 'baseline';
		} elseif ($current !== null && $old !== $current) {
			$type = self::eventType($old, $current);
		} elseif (!$tracked) {
			$type = 'baseline';
		} else {
			$type = '';
		}
		if ($type !== '') {
			$source = $operation === 'scan' ? 'scan' : $origin;
			$values[] = $this->entry($entity, $priceId, $fkProduct, $fkSoc, ++$revision, $type, $source, $actorId, $now, $now, $old, $current, $cursor);
			$events += (int) ($type !== 'baseline');
		}
		if (!$values) {
			return 0;
		}

		$sql = 'INSERT INTO '.$table.' (entity, fk_supplier_price, fk_product, fk_soc, revision, event_type, origin,';
		$sql .= ' fk_user_author, date_event, date_creation, old_snapshot, new_snapshot, native_cursor) VALUES '.implode(', ', $values);
		if (!$this->db->query($sql)) {
			$this->error = 'append_journal';
			return -1;
		}

		return $events;
	}

	/** @return Snapshot */
	private static function snapshot(object $row): array
	{
		$currency = (string) ($row->multicurrency_code ?? '');
		return array(
			'amount' => $row->price === null ? null : (float) $row->price,
			'quantity' => $row->quantity === null ? null : (float) $row->quantity,
			'currency' => $currency,
			'foreign' => $currency === '' || $row->multicurrency_price === null ? null : (float) $row->multicurrency_price,
		);
	}

	/** @return Snapshot|null */
	public static function decodeSnapshot(?string $json): ?array
	{
		$data = $json === null ? null : json_decode($json, true);
		if (!is_array($data) || !isset($data['currency']) || !is_string($data['currency'])) {
			return null;
		}
		foreach (array('amount', 'quantity', 'foreign') as $key) {
			if (!array_key_exists($key, $data) || ($data[$key] !== null && !is_int($data[$key]) && !is_float($data[$key]))) {
				return null;
			}
		}
		return self::snapshot((object) array(
			'price' => $data['amount'], 'quantity' => $data['quantity'],
			'multicurrency_code' => $data['currency'], 'multicurrency_price' => $data['foreign'],
		));
	}

	/** @param Snapshot $snapshot */
	public static function unitPrice(array $snapshot): ?float
	{
		$amount = $snapshot['foreign'] ?? $snapshot['amount'];
		if ($amount === null || $snapshot['quantity'] === null || $snapshot['quantity'] <= 0) {
			return null;
		}
		return (float) price2num($amount / $snapshot['quantity'], 'MU');
	}

	/**
	 * @param Snapshot|null $old
	 * @param Snapshot $new
	 */
	private static function eventType(?array $old, array $new): string
	{
		if ($old === null) {
			return 'create';
		}
		$before = self::unitPrice($old);
		$after = self::unitPrice($new);
		if ($before === null || $after === null || $old['currency'] !== $new['currency']
			|| ($old['foreign'] === null) !== ($new['foreign'] === null) || $before === $after) {
			return 'change';
		}
		return $after > $before ? 'increase' : 'decrease';
	}

	/**
	 * @param Snapshot|null $old
	 * @param Snapshot|null $new
	 */
	private function entry(int $entity, int $priceId, int $productId, int $supplierId, int $revision, string $type, string $origin, int $author, string $date, string $now, ?array $old, ?array $new, int $cursor): string
	{
		$oldValue = $old === null ? 'NULL' : "'".$this->db->escape(json_encode($old, JSON_THROW_ON_ERROR))."'";
		$newValue = $new === null ? 'NULL' : "'".$this->db->escape(json_encode($new, JSON_THROW_ON_ERROR))."'";
		return '('.$entity.', '.$priceId.', '.$productId.', '.$supplierId.', '.$revision.", '".$this->db->escape($type)."', '".$this->db->escape($origin)."', "
			.($author > 0 ? (string) $author : 'NULL').", '".$this->db->escape($date)."', '".$this->db->escape($now)."', ".$oldValue.', '.$newValue.', '.$cursor.')';
	}
}
