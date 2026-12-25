<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once __DIR__.'/dynamicpricessupplierjournal.class.php';

class Cron_SupplierJournal
{
	private const BATCH_SIZE = 500;
	private const CURSOR = 'DYNAMICPRICES_SUPPLIER_JOURNAL_CURSOR';

	public string $error = '';
	public string $output = '';

	public function __construct(private DoliDB $db)
	{
	}

	/** @return int 0 on success, 1 if the scheduler should report an error */
	public function reconcile()
	{
		global $conf, $langs;

		$this->error = $this->output = '';
		if (!isModEnabled('dynamicsprices')) {
			return 0;
		}
		$entity = (int) $conf->entity;
		if ($entity <= 0) {
			return $this->fail('invalid_entity');
		}
		$cursor = max(0, getDolGlobalInt(self::CURSOR));
		$table = MAIN_DB_PREFIX.DynamicPricesSupplierJournal::TABLE;
		$native = MAIN_DB_PREFIX.'product_fournisseur_price';
		$scope = ' WHERE entity = '.$entity;
		// Include previously seen tariffs to detect deletions, including the native
		// DELETE trigger paths that do not supply the deleted tariff ID.
		$live = 'SELECT rowid AS id FROM '.$native.$scope.' AND rowid > '.$cursor.' ORDER BY rowid LIMIT '.self::BATCH_SIZE;
		$seen = 'SELECT DISTINCT fk_supplier_price AS id FROM '.$table.$scope.' AND fk_supplier_price > '.$cursor.' ORDER BY fk_supplier_price LIMIT '.self::BATCH_SIZE;
		$sql = 'SELECT id FROM (SELECT id FROM ('.$live.') AS live_rows UNION SELECT id FROM ('.$seen.') AS seen_rows) AS candidates';
		$sql .= ' ORDER BY id LIMIT '.self::BATCH_SIZE;
		$res = $this->db->query($sql);
		if (!$res) {
			return $this->fail('read_candidates');
		}
		$ids = array();
		while (is_object($row = $this->db->fetch_object($res))) {
			$ids[] = (int) $row->id;
		}
		$this->db->free($res);

		$journal = new DynamicPricesSupplierJournal($this->db);
		$events = 0;
		$failures = 0;
		foreach ($ids as $id) {
			if (!$this->db->begin()) {
				return $this->fail('begin_observation');
			}
			try {
				$result = $journal->observe($entity, $id, 'scan');
				if ($result >= 0 && $this->db->commit()) {
					$events += $result;
					continue;
				}
				$this->fail($result < 0 ? $journal->error : 'commit_observation', $id);
			} catch (Throwable $e) {
				$this->fail('observation_exception', $id);
			}
			if (!$this->db->rollback()) {
				return $this->fail('rollback_observation', $id);
			}
			$failures++;
		}

		// Errors are retried on the next sweep. A bad row cannot starve later tariffs.
		$next = count($ids) === self::BATCH_SIZE ? $ids[count($ids) - 1] : 0;
		if ($next !== $cursor) {
			require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
			if (dolibarr_set_const($this->db, self::CURSOR, (string) $next, 'chaine', 0, '', $entity) <= 0) {
				return $this->fail('save_scan_cursor');
			}
		}
		$langs->load('dynamicsprices@dynamicsprices');
		$this->output = $langs->trans('DynamicPricesSupplierJournalCronResult', count($ids), $events, $failures);
		return $failures > 0 ? 1 : 0;
	}

	private function fail(string $reason, int $priceId = 0): int
	{
		$this->error = $reason;
		dol_syslog(__METHOD__.' '.$reason.' tariff='.$priceId, LOG_ERR);
		return 1;
	}
}
