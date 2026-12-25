<?php
/* Copyright (C) 2002-2007  Rodolphe Quiedeville    <rodolphe@quiedeville.org>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * Native scheduled recalculation of DynamicPrices costs and managed sales prices.
 */
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';

class Cron_DynamicsPrices
{
	/** @var DoliDB */
	public $db;
	/** @var int Entity assigned by the native scheduler */
	public $entity = 0;
	/** @var string */
	public $error = '';
	/** @var string */
	public $output = '';

	/** @param DoliDB $db Database connection */
	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	/** @return int 0 on success, 1 on failure (native cron contract) */
	public function updatePrices()
	{
		global $conf, $user, $langs;
		$this->error = '';
		$this->output = '';
		$langs->load('dynamicsprices@dynamicsprices');
		if (!isModEnabled('dynamicsprices')) {
			return 0;
		}
		if ((int) $conf->entity <= 0 || ($this->entity > 0 && (int) $this->entity !== (int) $conf->entity)
			|| empty($user->id) || !empty($user->socid)) {
			$this->error = $langs->trans('NotEnoughPermissions');
			return 1;
		}
		if ($this->db->begin() <= 0) {
			$this->error = $langs->trans('DynamicPricesSalesSaveFailed');
			return 1;
		}
		try {
			require_once __DIR__.'/../lib/dynamicsprices.lib.php';
			// Only the native job entry point selects scheduled execution.
			if (getDolGlobalString('LMDB_COST_PRICE_ONLY')) {
				$result = update_customer_prices_from_cost_price($this->db, $user, $langs, $conf, 0, true);
			} else {
				$result = update_customer_prices_from_suppliers($this->db, $user, $langs, $conf, 0, true);
			}
			if ($result < 0 || $this->db->commit() <= 0) {
				throw new RuntimeException($langs->trans('DynamicPricesSalesSaveFailed'));
			}
		} catch (Throwable $e) {
			$this->db->rollback();
			$this->error = $langs->trans('DynamicPricesSalesSaveFailed');
			dol_syslog(__METHOD__.' '.$e->getMessage(), LOG_ERR);
			return 1;
		}
		$this->output = $langs->trans('LMDB_NbLinesUpdated').' '.$result.'.';
		return 0;
	}
}
