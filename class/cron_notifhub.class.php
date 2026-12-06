<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once __DIR__.'/dynamicpricessupplierjournal.class.php';

/**
 * Delivers committed supplier tariff events through the optional NotifHub module.
 *
 * @phpstan-type NotifHubSettings array{mode:string,recipients:list<int>,after:int}
 */
class Cron_NotifHub
{
	public const SETTING = 'DYNAMICPRICES_NOTIFHUB';
	public const MODES = array(
		'off' => 'Disabled',
		'anomalies' => 'DynamicPricesNotifHubAnomalies',
		'significant' => 'DynamicPricesNotifHubSignificant',
		'all' => 'DynamicPricesNotifHubAll',
	);
	public const MAX_RECIPIENTS = 20;
	private const BATCH_SIZE = 100;
	private const PROCESSED = 'dynamicprices_notifhub_event';

	public string $output = '';
	public string $error = '';

	public function __construct(private DoliDB $db)
	{
	}

	/** @return NotifHubSettings|null */
	public static function current(): ?array
	{
		$raw = getDolGlobalString(self::SETTING);
		if ($raw === '') {
			return array('mode' => 'off', 'recipients' => array(), 'after' => 0);
		}
		$value = json_decode($raw, true);
		if (!is_array($value) || !is_string($value['mode'] ?? null) || !is_array($value['recipients'] ?? null)
			|| !is_int($value['after'] ?? null)) {
			return null;
		}
		return self::validate($value['mode'], $value['recipients'], $value['after']);
	}

	/**
	 * @param array<mixed> $ids
	 * @return NotifHubSettings|null
	 */
	public static function validate(string $mode, array $ids, int $after): ?array
	{
		if (!isset(self::MODES[$mode]) || $after < 0 || count($ids) > self::MAX_RECIPIENTS || ($mode !== 'off' && !$ids)) {
			return null;
		}
		$recipients = array();
		foreach ($ids as $id) {
			if ((!is_string($id) && !is_int($id)) || filter_var($id, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1))) === false) {
				return null;
			}
			$recipients[(int) $id] = (int) $id;
		}
		return array('mode' => $mode, 'recipients' => array_values($recipients), 'after' => $after);
	}

	public function lastEventId(int $entity): int
	{
		$rows = $this->rows('SELECT MAX(rowid) AS last_event FROM '.MAIN_DB_PREFIX.DynamicPricesSupplierJournal::TABLE.' WHERE entity = '.$entity);
		return (int) ($rows[0]->last_event ?? 0);
	}

	/** Native scheduled job. The scheduler account supplies the author for traceability. */
	public function sendNotifications(): int
	{
		global $conf, $langs;

		$this->output = $this->error = '';
		if (!isModEnabled('dynamicsprices') || !isModEnabled('cron') || !isModEnabled('notifhub')) {
			return 0;
		}
		$langs->load('dynamicsprices@dynamicsprices');
		$settings = self::current();
		$entity = (int) $conf->entity;
		if ($settings === null || $entity <= 0) {
			return $this->fail('notifhub_settings');
		}
		if ($settings['mode'] === 'off') {
			return 0;
		}

		try {
			dol_include_once('/notifhub/class/notifhubapi.class.php');
			$push = array('NotifHubApi', 'push');
			if (!is_callable($push)) {
				return $this->fail('notifhub_api');
			}
			$policy = DynamicPricesSalesPolicy::current();
			if ($policy === null) {
				return $this->fail('notifhub_sales_policy');
			}
			$table = MAIN_DB_PREFIX.DynamicPricesSupplierJournal::TABLE;
			$processed = MAIN_DB_PREFIX.self::PROCESSED;
			$events = $this->rows('SELECT j.rowid, j.event_type, j.old_snapshot, j.new_snapshot FROM '.$table.' AS j'
				.' LEFT JOIN '.$processed.' AS n ON n.entity = j.entity AND n.fk_event = j.rowid'
				.' WHERE j.entity = '.$entity.' AND j.rowid > '.$settings['after']
				." AND j.event_type NOT IN ('baseline', 'checkpoint') AND n.fk_event IS NULL"
				.' ORDER BY j.rowid LIMIT '.self::BATCH_SIZE);
			if (!$events) {
				return 0;
			}

			$journal = new DynamicPricesSupplierJournal($this->db);
			$recipients = array();
			foreach ($settings['recipients'] as $id) {
				if ($journal->recipient($entity, $id) !== null) {
					$recipients[] = $id;
				}
			}
			$url = dol_buildpath('/dynamicsprices/supplierjournal/list.php', 1);
			$title = $langs->transnoentities('DynamicPricesSupplierJournal');
			$sent = 0;
			foreach ($events as $event) {
				$kind = DynamicPricesSupplierJournal::classify($event->event_type, $event->old_snapshot, $event->new_snapshot, $policy);
				$notify = $settings['mode'] === 'all' || $kind === 'anomaly' || ($settings['mode'] === 'significant' && $kind !== 'other');
				$message = $langs->transnoentities('DynamicPricesNotifHubEvent'.ucfirst($kind));
				$sent += $this->process($entity, (int) $event->rowid, $notify ? $recipients : array(), $push, $kind === 'anomaly' ? 'warning' : 'info', $title, $message, $url);
			}
			$this->output = $langs->trans('DynamicPricesNotifHubSent', $sent);
			return 0;
		} catch (Throwable $e) {
			return $this->fail($e instanceof RuntimeException && strpos($e->getMessage(), 'notifhub_') === 0 ? $e->getMessage() : 'notifhub_processing');
		}
	}

	/** @param list<int> $recipients */
	private function process(int $entity, int $event, array $recipients, callable $push, string $type, string $title, string $message, string $url): int
	{
		if ($this->db->begin() <= 0) {
			throw new RuntimeException('notifhub_begin');
		}
		try {
			$scope = ' WHERE entity = '.$entity;
			// Serialize workers on the source row before the transaction takes its first read snapshot.
			$source = $this->rows('SELECT rowid FROM '.MAIN_DB_PREFIX.DynamicPricesSupplierJournal::TABLE.$scope.' AND rowid = '.$event.' FOR UPDATE');
			$table = MAIN_DB_PREFIX.self::PROCESSED;
			$sent = 0;
			if ($source && !$this->rows('SELECT fk_event FROM '.$table.$scope.' AND fk_event = '.$event)) {
				if (!$this->db->query('INSERT INTO '.$table.' (entity, fk_event) VALUES ('.$entity.', '.$event.')')) {
					throw new RuntimeException('notifhub_marker');
				}
				// NotifHub 1.2.1 inserts via this same DB connection in its InnoDB table.
				foreach ($recipients as $id) {
					if ($push($this->db, 'dynamicsprices', $type, $title, $message, $url, $id) <= 0) {
						throw new RuntimeException('notifhub_push');
					}
					$sent++;
				}
			}
			if ($this->db->commit() <= 0) {
				throw new RuntimeException('notifhub_commit');
			}
			return $sent;
		} catch (Throwable $e) {
			$this->db->rollback();
			throw $e;
		}
	}

	/** @return list<object> */
	private function rows(string $sql): array
	{
		$result = $this->db->query($sql);
		if (!$result) {
			throw new RuntimeException('notifhub_read');
		}
		$rows = array();
		while (is_object($row = $this->db->fetch_object($result))) {
			$rows[] = $row;
		}
		$this->db->free($result);
		return $rows;
	}

	private function fail(string $code): int
	{
		global $langs;

		dol_syslog('DynamicPrices NotifHub: '.$code, LOG_ERR);
		$this->output = $this->error = $langs->trans('DynamicPricesNotifHubError');
		return -1;
	}
}
