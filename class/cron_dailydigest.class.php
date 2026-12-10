<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once __DIR__.'/dynamicpricesdailydigest.class.php';

/**
 * @phpstan-import-type DigestSettings from DynamicPricesDailyDigest
 * @phpstan-import-type SalesPolicy from DynamicPricesSalesPolicy
 */
class Cron_DailyDigest
{
	private const HTML_PREFIX = '<!-- DYNAMICPRICES_HTML -->';
	private const SAMPLE_SIZE = 25;
	private const SEND_BATCH = 5;
	private const RETRY_INTERVAL = 900;

	public string $output = '';
	public string $error = '';
	private DynamicPricesDailyDigest $digest;

	public function __construct(private DoliDB $db)
	{
		$this->digest = new DynamicPricesDailyDigest($db);
	}

	/** Native scheduled job. The scheduler account is used by Dolibarr for traceability. */
	public function sendDailyDigest(): int
	{
		global $conf, $langs;

		$this->output = $this->error = '';
		if (!isModEnabled('dynamicsprices') || !isModEnabled('cron')) {
			return 0;
		}
		$langs->load('dynamicsprices@dynamicsprices');
		$settings = DynamicPricesDailyDigest::current();
		if ($settings === null || (int) $conf->entity <= 0) {
			return $this->fail('digest_settings');
		}
		if (!$settings['enabled']) {
			$this->output = $langs->trans('DynamicPricesDigestDisabled');
			return 0;
		}

		$entity = (int) $conf->entity;
		// Hold a connection-level lock across committed claims and SMTP calls.
		// Scope the lock to this DB, table prefix and entity.
		$key = "SHA2(CONCAT(DATABASE(), ':".$this->db->escape(MAIN_DB_PREFIX)."dp_digest:', ".$entity."), 256)";
		try {
			$lock = $this->digest->rows('SELECT GET_LOCK('.$key.', 0) AS acquired')[0] ?? null;
			if ($lock === null || $lock->acquired === null) {
				return $this->fail('digest_lock');
			}
			if ((int) $lock->acquired !== 1) {
				$this->output = $langs->trans('DynamicPricesDigestBusy');
				return 0;
			}
			try {
				return $this->run($entity, $settings, dol_now());
			} finally {
				$this->digest->rows('SELECT RELEASE_LOCK('.$key.')');
			}
		} catch (Throwable $e) {
			// A DB or mail-library exception can contain addresses or credentials.
			$reason = $e->getMessage();
			return $this->fail(preg_match('/^digest_[a-z_]+$/D', $reason) ? $reason : 'digest_execution');
		}
	}

	/** @param DigestSettings $settings */
	private function run(int $entity, array $settings, int $now): int
	{
		global $langs;

		$reports = MAIN_DB_PREFIX.DynamicPricesDailyDigest::REPORT;
		$report = $this->digest->rows('SELECT rowid, status, report_day, date_end, subject, body FROM '.$reports
			.' WHERE entity = '.$entity.' ORDER BY rowid DESC LIMIT 1')[0] ?? null;
		if ($report === null || $report->status === 'done') {
			$end = $report === null ? null : $this->db->jdate($report->date_end);
			$window = DynamicPricesDailyDigest::window($now, $settings, $end);
			if ($window === null || ($report !== null && $window['day'] <= $report->report_day)) {
				$this->output = $langs->trans('DynamicPricesDigestNotDue');
				return 0;
			}
			$report = $this->prepare($entity, $settings, $window);
		}

		$id = (int) $report->rowid;
		$table = MAIN_DB_PREFIX.DynamicPricesDailyDigest::DELIVERY;
		$scope = ' WHERE entity = '.$entity.' AND fk_digest = '.$id;
		// A previous claimant disappeared before recording the mail outcome.
		$this->write('UPDATE '.$table." SET status = 'uncertain'".$scope." AND status = 'sending'");
		$deliveries = $this->digest->rows('SELECT rowid, fk_user, address_hash FROM '.$table.$scope
			." AND (status = 'pending' OR (status = 'failed' AND date_attempt <= '".$this->db->idate($now - self::RETRY_INTERVAL)."'))"
			.' ORDER BY date_attempt, rowid LIMIT '.self::SEND_BATCH);
		foreach ($deliveries as $delivery) {
			$this->deliver($entity, $settings, $report, $delivery, $now);
		}

		$counts = array_fill_keys(array('sent', 'pending', 'failed', 'skipped', 'uncertain', 'sending'), 0);
		foreach ($this->digest->rows('SELECT status, COUNT(*) AS total FROM '.$table.$scope.' GROUP BY status') as $row) {
			$counts[(string) $row->status] = (int) $row->total;
		}
		if (!$counts['failed'] && !$counts['pending'] && !$counts['sending']) {
			$this->write('UPDATE '.$reports." SET status = 'done' WHERE entity = ".$entity.' AND rowid = '.$id);
		}
		$this->output = $langs->trans('DynamicPricesDigestResult', (string) $report->report_day, $counts['sent'],
			$counts['pending'], $counts['failed']).' '.$langs->trans('DynamicPricesDigestExceptions', $counts['uncertain'], $counts['skipped']);
		return $counts['failed'] || $counts['uncertain'] || $counts['skipped'] ? 1 : 0;
	}

	/**
	 * @param DigestSettings $settings
	 * @param array{day:string,start:int,end:int} $window
	 */
	private function prepare(int $entity, array $settings, array $window): object
	{
		$template = $this->digest->template($entity, $settings['template']);
		$policy = DynamicPricesSalesPolicy::current();
		if ($template === null || $policy === null) {
			throw new RuntimeException('digest_template_or_policy');
		}

		$destinations = array();
		foreach ($settings['recipients'] as $id) {
			$recipient = $this->digest->recipient($entity, $id);
			$hash = $recipient === null ? hash('sha256', 'user:'.$id) : self::addressHash((string) $recipient->email);
			if (!isset($destinations[$hash])) {
				$destinations[$hash] = array('user' => $id, 'status' => $recipient === null ? 'skipped' : 'pending');
			}
		}

		$reports = MAIN_DB_PREFIX.DynamicPricesDailyDigest::REPORT;
		$start = $this->db->idate($window['start']);
		$end = $this->db->idate($window['end']);
		if ($this->db->begin() <= 0) {
			throw new RuntimeException('digest_begin');
		}
		try {
			$this->write('INSERT INTO '.$reports." (entity, report_day, date_start, date_end, status, subject, body) VALUES ("
				.$entity.", '".$window['day']."', '".$start."', '".$end."', 'pending', '', '')");
			$id = (int) $this->db->last_insert_id($reports);
			if ($id <= 0) {
				throw new RuntimeException('digest_identity');
			}
			$this->capture($entity, $id, $end);
			$message = $this->message($entity, $id, $window, $settings, $template, $policy);
			if ($message !== null) {
				$this->write('UPDATE '.$reports." SET subject = '".$this->db->escape($message['subject'])."', body = '"
					.$this->db->escape($message['body'])."' WHERE entity = ".$entity.' AND rowid = '.$id);
				foreach ($destinations as $hash => $destination) {
					$this->write('INSERT INTO '.MAIN_DB_PREFIX.DynamicPricesDailyDigest::DELIVERY
						." (entity, fk_digest, fk_user, address_hash, status) VALUES (".$entity.', '.$id.', '.$destination['user'].", '".$hash."', '".$destination['status']."')");
				}
			}
			if ($this->db->commit() <= 0) {
				throw new RuntimeException('digest_commit');
			}
		} catch (Throwable $e) {
			$this->db->rollback();
			throw $e;
		}
		return (object) array('rowid' => $id, 'report_day' => $window['day'], 'subject' => $message['subject'] ?? '', 'body' => $message['body'] ?? '');
	}

	private function capture(int $entity, int $id, string $end): void
	{
		$membership = MAIN_DB_PREFIX.DynamicPricesDailyDigest::EVENT;
		$reports = MAIN_DB_PREFIX.DynamicPricesDailyDigest::REPORT;
		$journal = MAIN_DB_PREFIX.DynamicPricesSupplierJournal::TABLE;
		// Include observations committed late, even if their creation date is before
		// the previous cutoff. Membership gives each observation one report only.
		$sql = 'INSERT INTO '.$membership.' (entity, fk_event, fk_digest)';
		$sql .= ' SELECT j.entity, j.rowid, '.$id.' FROM '.$journal.' AS j';
		$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'product AS p ON p.rowid = j.fk_product AND p.entity = j.entity';
		$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'societe AS s ON s.rowid = j.fk_soc AND s.entity = j.entity';
		$sql .= ' LEFT JOIN '.$membership.' AS m ON m.entity = j.entity AND m.fk_event = j.rowid';
		$sql .= ' WHERE j.entity = '.$entity." AND j.event_type NOT IN ('baseline', 'checkpoint') AND m.fk_event IS NULL";
		$sql .= ' AND j.date_creation >= (SELECT MIN(date_start) FROM '.$reports.' WHERE entity = '.$entity.')';
		$sql .= " AND j.date_creation < '".$this->db->escape($end)."'";
		$this->write($sql);
	}

	/**
	 * @param array{day:string,start:int,end:int} $window
	 * @param DigestSettings $settings
	 * @param object $template
	 * @param SalesPolicy $policy
	 * @return array{subject:string,body:string}|null
	 */
	private function message(int $entity, int $id, array $window, array $settings, $template, array $policy): ?array
	{
		global $conf, $langs;

		$journal = MAIN_DB_PREFIX.DynamicPricesSupplierJournal::TABLE;
		$membership = MAIN_DB_PREFIX.DynamicPricesDailyDigest::EVENT;
		$source = ' FROM '.$membership.' AS m INNER JOIN '.$journal.' AS j ON j.rowid = m.fk_event AND j.entity = m.entity';
		$scope = ' WHERE m.entity = '.$entity.' AND m.fk_digest = '.$id;
		$totals = $this->digest->rows('SELECT COUNT(*) AS events, COUNT(DISTINCT j.fk_product) AS products'.$source.$scope)[0];
		$pending = $this->digest->rows('SELECT COUNT(*) AS total FROM '.MAIN_DB_PREFIX.'dynamicprices_sale_proposal AS a'
			.' INNER JOIN '.MAIN_DB_PREFIX.'product AS p ON p.rowid = a.fk_product AND p.entity = a.entity'
			.' WHERE a.entity = '.$entity." AND a.status = 'pending'")[0];
		if ((int) $totals->events === 0 && (int) $pending->total === 0 && !$settings['empty']) {
			return null;
		}

		$counts = array_fill_keys(array('increase', 'decrease', 'anomaly', 'other'), 0);
		$cursor = 0;
		do {
			$events = $this->digest->rows('SELECT j.rowid, j.event_type, j.old_snapshot, j.new_snapshot'.$source.$scope
				.' AND m.fk_event > '.$cursor.' ORDER BY m.fk_event LIMIT 500');
			foreach ($events as $event) {
				$counts[DynamicPricesSupplierJournal::classify($event->event_type, $event->old_snapshot, $event->new_snapshot, $policy)]++;
				$cursor = (int) $event->rowid;
			}
		} while (count($events) === 500);

		$products = $this->digest->rows('SELECT DISTINCT p.ref'.$source.' INNER JOIN '.MAIN_DB_PREFIX.'product AS p ON p.rowid = j.fk_product AND p.entity = j.entity'
			.$scope.' ORDER BY p.ref LIMIT '.self::SAMPLE_SIZE);
		$outputlangs = new Translate('', $conf);
		$outputlangs->setDefaultLang((string) ($template->lang ?: $langs->getDefaultLang()));
		$outputlangs->load('dynamicsprices@dynamicsprices');
		$zone = new DateTimeZone($settings['timezone']);
		$start = $window['start'] + $zone->getOffset(new DateTimeImmutable('@'.$window['start']));
		$end = $window['end'] + $zone->getOffset(new DateTimeImmutable('@'.$window['end']));
		$summary = array(
			$outputlangs->transnoentities('DynamicPricesDigestWindow', dol_print_date($start, 'dayhour', 'gmt', $outputlangs),
				dol_print_date($end, 'dayhour', 'gmt', $outputlangs), $zone->getName()),
			$outputlangs->transnoentities('DynamicPricesDigestChanges', $totals->events, $totals->products),
			$outputlangs->transnoentities('DynamicPricesDigestSignals', $counts['increase'], $counts['decrease'], $counts['anomaly']),
			$outputlangs->transnoentities('DynamicPricesDigestPending', $pending->total),
		);
		if ($products) {
			$summary[] = $outputlangs->transnoentities('DynamicPricesDigestProducts', implode(', ', array_column($products, 'ref')));
		}
		$journalUrl = dol_buildpath('/dynamicsprices/supplierjournal/list.php', 2);
		$title = $outputlangs->transnoentities('DynamicPricesDailyDigest');
		$subject = str_replace('__DYNAMICPRICES_TITLE__', $title, (string) $template->topic);
		$subject = trim(str_replace(array("\r", "\n"), ' ', $subject));
		if ($subject === '' || dol_strlen($subject) > 255) {
			throw new RuntimeException('digest_subject');
		}

		$content = (string) $template->content;
		if (strpos($content, '__DYNAMICPRICES_DIGEST_HTML__') !== false) {
			$report = '<p>'.implode('<br>', array_map('dol_escape_htmltag', $summary)).'</p>';
			$report .= '<p><a href="'.dol_escape_htmltag($journalUrl).'" style="background-color:#253449; color:#ffffff; display:inline-block; padding:12px 18px; border-radius:6px; text-decoration:none">'
				.dol_escape_htmltag($outputlangs->transnoentities('DynamicPricesSupplierJournal')).'</a></p>';
			$body = strtr($content, array(
				'__DYNAMICPRICES_DIGEST_HTML__' => $report,
				'__DYNAMICPRICES_TITLE__' => dol_escape_htmltag($title),
				'__DYNAMICPRICES_LOGO_URL__' => dol_escape_htmltag(dol_buildpath('/dynamicsprices/img/logo.png', 2)),
			));
			// Store the format together with the frozen body so retries preserve it.
			$body = self::HTML_PREFIX.dol_htmlwithnojs($body, 1);
		} else {
			$summary[] = $journalUrl;
			$report = implode("\n", $summary);
			$body = trim(dol_string_nohtmltag(dol_htmlentitiesbr_decode($content), 0, 'UTF-8', 1));
			$placeholder = '__DYNAMICPRICES_DIGEST__';
			$body = strpos($body, $placeholder) === false ? trim($body."\n\n".$report) : str_replace($placeholder, $report, $body);
		}
		return array('subject' => $subject, 'body' => $body);
	}

	/** @param DigestSettings $settings */
	private function deliver(int $entity, array $settings, object $report, object $delivery, int $now): void
	{
		global $conf;

		require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';

		$id = (int) $delivery->rowid;
		$reportId = (int) $report->rowid;
		$userId = (int) $delivery->fk_user;
		$table = MAIN_DB_PREFIX.DynamicPricesDailyDigest::DELIVERY;
		$where = ' WHERE entity = '.$entity.' AND fk_digest = '.$reportId.' AND rowid = '.$id;
		$recipient = in_array($userId, $settings['recipients'], true) ? $this->digest->recipient($entity, $userId) : null;
		if ($recipient === null || !hash_equals((string) $delivery->address_hash, self::addressHash((string) $recipient->email))) {
			$this->write('UPDATE '.$table." SET status = 'skipped'".$where);
			return;
		}
		$attempt = 'date_attempt = \''.$this->db->idate($now)."', attempts = attempts + 1";
		$from = getDolGlobalString('MAIN_MAIL_EMAIL_FROM');
		if ($from === '' || getDolGlobalString('MAIN_DISABLE_ALL_MAILS')) {
			$this->write('UPDATE '.$table." SET status = 'failed', ".$attempt.$where);
			return;
		}

		try {
			$body = (string) $report->body;
			$isHtml = str_starts_with($body, self::HTML_PREFIX);
			$uploadDir = '';
			if ($isHtml) {
				$body = substr($body, strlen(self::HTML_PREFIX));
				$logoUrl = dol_escape_htmltag(dol_buildpath('/dynamicsprices/img/logo.png', 2));
				$logoSource = 'src="'.$logoUrl.'"';
				$outputDir = $conf->dynamicsprices->multidir_output[$entity] ?? '';
				if (getDolGlobalString('MAIN_MAIL_ADD_INLINE_IMAGES_IF_DATA') && str_contains($body, $logoSource)
					&& is_string($outputDir) && $outputDir !== '' && is_readable(__DIR__.'/../img/logo.png')) {
					$logo = file_get_contents(__DIR__.'/../img/logo.png');
					$tempDir = $outputDir.'/temp';
					if ($logo !== false && $logo !== '' && dol_mkdir($tempDir) >= 0 && is_writable($tempDir)) {
						// CMailFile converts this trusted image to an embedded MIME part.
						$body = str_replace($logoSource, 'src="data:image/png;base64,'.base64_encode($logo).'"', $body);
						$uploadDir = $tempDir;
					}
				}
			}
			$mail = new CMailFile((string) $report->subject, (string) $recipient->email, $from, $body,
				array(), array(), array(), '', '', 0, (int) $isHtml, '', '', '', '', 'standard', '', $uploadDir);
		} catch (Throwable $e) {
			$this->write('UPDATE '.$table." SET status = 'failed', ".$attempt.$where);
			return;
		}
		if (!empty($mail->error)) {
			$this->write('UPDATE '.$table." SET status = 'failed', ".$attempt.$where);
			return;
		}

		// The claim is committed before the external effect. An exception or
		// interrupted acknowledgement must never trigger a blind resend.
		$this->write('UPDATE '.$table." SET status = 'sending', ".$attempt.$where);
		try {
			$result = $mail->sendfile();
			$smtpCode = is_object($mail->smtps) ? (string) ($mail->smtps->lastretval ?? '') : '';
			$connectionFailed = is_object($mail->smtps) && !empty($mail->smtps->errno) && $smtpCode === '';
			$status = self::mailOutcome($result === true, $smtpCode, $mail->sendmode === 'smtps', $connectionFailed);
		} catch (Throwable $e) {
			$status = 'uncertain';
		}
		$this->write('UPDATE '.$table." SET status = '".$status."'"
			.($status === 'sent' ? ", date_sent = '".$this->db->idate(dol_now())."'" : '').$where);
	}

	public static function mailOutcome(bool $sent, string $smtpCode, bool $nativeSmtp, bool $connectionFailed = false): string
	{
		if ($nativeSmtp && ($connectionFailed || preg_match('/^[45][0-9]{2}$/D', $smtpCode))) {
			return 'failed';
		}
		if ($sent && (!$nativeSmtp || $smtpCode === '250')) {
			return 'sent';
		}
		return 'uncertain';
	}

	private static function addressHash(string $email): string
	{
		return hash('sha256', strtolower(trim($email)));
	}

	private function write(string $sql): void
	{
		if (!$this->db->query($sql)) {
			throw new RuntimeException('digest_write');
		}
	}

	private function fail(string $reason): int
	{
		global $langs;
		$this->error = $langs->trans('DynamicPricesDigestError', $reason);
		dol_syslog(__METHOD__.' '.$reason, LOG_ERR);
		return 1;
	}
}
