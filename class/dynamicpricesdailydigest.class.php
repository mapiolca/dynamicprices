<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once __DIR__.'/dynamicpricessalespolicy.class.php';
require_once __DIR__.'/dynamicpricessupplierjournal.class.php';

/**
 * @phpstan-type DigestSettings array{enabled:bool,empty:bool,time:string,timezone:string,template:int,recipients:list<int>}
 * @phpstan-import-type SalesPolicy from DynamicPricesSalesPolicy
 */
class DynamicPricesDailyDigest
{
	public const SETTING = 'DYNAMICPRICES_DAILY_DIGEST';
	public const REPORT = 'dynamicprices_digest';
	public const DELIVERY = 'dynamicprices_digest_delivery';
	public const EVENT = 'dynamicprices_digest_event';
	public const JOB = 'sendDailyDigest';
	public const MAX_RECIPIENTS = 20;

	public function __construct(private DoliDB $db)
	{
	}

	/** @return DigestSettings */
	public static function defaults(): array
	{
		return array('enabled' => false, 'empty' => false, 'time' => '08:00', 'timezone' => date_default_timezone_get(),
			'template' => 0, 'recipients' => array());
	}

	/** @return DigestSettings|null */
	public static function current(): ?array
	{
		$stored = getDolGlobalString(self::SETTING);
		if ($stored === '') {
			return self::defaults();
		}
		$values = json_decode($stored, true);
		return is_array($values) ? self::validate($values) : null;
	}

	/**
	 * @param array<string,mixed> $values
	 * @return DigestSettings|null
	 */
	public static function validate(array $values): ?array
	{
		$time = $values['time'] ?? null;
		$zone = $values['timezone'] ?? null;
		$template = $values['template'] ?? null;
		$recipients = $values['recipients'] ?? null;
		if (!is_string($time) || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)
			|| !is_string($zone) || !in_array($zone, DateTimeZone::listIdentifiers(), true)
			|| !is_bool($values['enabled'] ?? null) || !is_bool($values['empty'] ?? null)
			|| !is_int($template) || $template < 0 || !is_array($recipients) || count($recipients) > self::MAX_RECIPIENTS) {
			return null;
		}

		$ids = array();
		foreach ($recipients as $id) {
			if ((!is_string($id) && !is_int($id)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string) $id) || (int) $id > 2147483647) {
				return null;
			}
			$ids[(int) $id] = (int) $id;
		}

		if ($values['enabled'] && !$ids) {
			return null;
		}
		return array('enabled' => $values['enabled'], 'empty' => $values['empty'], 'time' => $time,
			'timezone' => $zone, 'template' => $template, 'recipients' => array_values($ids));
	}

	/**
	 * Return the latest due local cutoff. The first run waits until the daily time.
	 * @param DigestSettings $settings
	 * @return array{day:string,start:int,end:int}|null
	 */
	public static function window(int $now, array $settings, ?int $previousEnd): ?array
	{
		$local = (new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone($settings['timezone']));
		$today = $local->format('Y-m-d');
		$cutoff = new DateTimeImmutable($today.' '.$settings['time'], $local->getTimezone());
		if ($cutoff->getTimestamp() > $now) {
			if ($previousEnd === null) {
				return null;
			}
			$today = $local->modify('-1 day')->format('Y-m-d');
			$cutoff = new DateTimeImmutable($today.' '.$settings['time'], $local->getTimezone());
		}
		$end = $cutoff->getTimestamp();
		if ($previousEnd !== null && $end <= $previousEnd) {
			return null;
		}
		$yesterday = $cutoff->modify('-1 day')->format('Y-m-d');
		$start = $previousEnd ?? (new DateTimeImmutable($yesterday.' '.$settings['time'], $local->getTimezone()))->getTimestamp();
		return array('day' => $today, 'start' => $start, 'end' => $end);
	}

	/** @return array<int,string> */
	public function templates(int $entity): array
	{
		$sql = "SELECT rowid, label FROM ".MAIN_DB_PREFIX."c_email_templates WHERE entity = ".$entity;
		$sql .= " AND type_template = 'dynamicsprices' AND active = 1 AND private = 0 ORDER BY label, rowid";
		$list = array();
		foreach ($this->rows($sql) as $row) {
			$list[(int) $row->rowid] = (string) $row->label;
		}
		return $list;
	}

	/** @return object|null */
	public function template(int $entity, int $id): ?object
	{
		// Match a public native template of this exact type and entity, independent
		// of the scheduler account and the native generic-template fallback.
		$sql = "SELECT topic, content, lang, label FROM ".MAIN_DB_PREFIX."c_email_templates WHERE entity = ".$entity;
		$sql .= " AND type_template = 'dynamicsprices' AND active = 1 AND private = 0";
		$sql .= $id === 0 ? " AND defaultfortype = 1 ORDER BY rowid LIMIT 1" : " AND rowid = ".$id;
		return $this->rows($sql)[0] ?? null;
	}

	/**
	 * A digest spans product/service and supplier data. Only an internal account
	 * in the report's own entity with full native read scope may receive it.
	 */
	public function recipient(int $entity, int $id): ?User
	{
		require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
		// Native User::fetch() can present a single-entity admin as entity 0.
		// Check the stored ownership before loading the native rights.
		if (!$this->rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'user WHERE entity = '.$entity.' AND rowid = '.$id)) {
			return null;
		}
		$recipient = new User($this->db);
		$result = $recipient->fetch($id, '', '', 0, $entity);
		if ($result < 0) {
			throw new RuntimeException('digest_recipient_read');
		}
		$now = dol_now();
		if ($result === 0 || (int) $recipient->statut !== 1 || !empty($recipient->socid)
			|| ($recipient->datestartvalidity > 0 && $recipient->datestartvalidity > $now)
			|| ($recipient->dateendvalidity > 0 && $recipient->dateendvalidity < $now)
			|| !isValidEmail((string) $recipient->email)) {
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
		$old = DynamicPricesSupplierJournal::decodeSnapshot($before);
		$new = DynamicPricesSupplierJournal::decodeSnapshot($after);
		$previous = $old === null ? null : DynamicPricesSupplierJournal::unitPrice($old);
		$next = $new === null ? null : DynamicPricesSupplierJournal::unitPrice($new);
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

	/** @return list<object> */
	public function rows(string $sql): array
	{
		$res = $this->db->query($sql);
		if (!$res) {
			throw new RuntimeException('digest_read');
		}
		$rows = array();
		while (is_object($row = $this->db->fetch_object($res))) {
			$rows[] = $row;
		}
		$this->db->free($res);
		return $rows;
	}
}
