<?php
/* Copyright (C) 2023       Laurent Destailleur         <eldy@users.sourceforge.net>
 * Copyright (C) 2025       Pierre Ardoin                <developpeur@lesmetiersdubatiment.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    core/triggers/interface_99_modMyModule_MyModuleTriggers.class.php
 * \ingroup mymodule
 * \brief   Example of trigger file.
 *
 * You can create other triggered files by copying this one.
 * - File name should be either:
 *      - interface_99_modMyModule_MyTrigger.class.php
 *      - interface_99_all_MyTrigger.class.php
 * - The file must stay in core/triggers
 * - The class name must be InterfaceMyTrigger
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';


/**
 *  Class of triggers for MyModule module
 */
class InterfaceDynamicsPricesTriggers extends DolibarrTriggers
{
	/**
	 * Keep track of products already processed during the current request.
	 *
	 * @var array<int,bool>
	 */
	private static $processedProductsInRequest = array();

	/**
	* Constructor
	*
	* @param DoliDB $db Database handler
	*/
	public function __construct($db)
	{
		parent::__construct($db);
		$this->family = "product";
		$this->description = "Dynamicsprices triggers.";
		$this->version = self::VERSIONS['dev'];
		$this->picto = 'logo.png@dynamicsprices';
	}

	/**
	* Function called when a Dolibarr business event is done.
	* All functions "runTrigger" are triggered if the file is inside the directory core/triggers
	*
	* @param string        $action     Event action code
	* @param CommonObject  $object     Object
	* @param User          $user       Object user
	* @param Translate     $langs      Object langs
	* @param Conf          $conf       Object conf
	* @return int                      Return integer <0 if KO, 0 if no triggered ran, >0 if OK
	*/
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
		if (!isModEnabled('dynamicsprices')) {
			return 0; // If module is not enabled, we do nothing
		}

		if ($action === 'ORDER_SUPPLIER_SUBMIT' && isset($object->context['dynamicsprices_supplier_updates'])) {
			require_once __DIR__.'/../../class/actions_dynamicsprices.class.php';
			$priceActions = new ActionsDynamicsPrices($this->db);
			$result = $priceActions->applySupplierPriceUpdates($object);
			if ($result < 0) {
				$this->error = $priceActions->error;
				$this->errors = $priceActions->errors;
				return -1;
			}
			return $result;
		}

		// Put here code you want to execute when a Dolibarr business events occurs.
		// Data and type of action are stored into $object and $action

		global $db;

		require_once __DIR__.'/../../lib/dynamicsprices.lib.php';
		require_once __DIR__.'/../../class/dynamicpricescostservice.class.php';
		$updateFunction = getDolGlobalString('LMDB_COST_PRICE_ONLY') ? 'update_customer_prices_from_cost_price' : 'update_customer_prices_from_suppliers';
		$buyPriceActions = array('SUPPLIER_PRODUCT_BUYPRICE_CREATE', 'SUPPLIER_PRODUCT_BUYPRICE_MODIFY', 'SUPPLIER_PRODUCT_BUYPRICE_DELETE', 'PRODUCT_BUYPRICE_CREATE', 'PRODUCT_BUYPRICE_MODIFY', 'PRODUCT_BUYPRICE_DELETE');
		if (in_array($action, $buyPriceActions, true) && $object instanceof ProductFournisseur) {
			$this->observeSupplierTariff($action, $object, $user, $conf);
		}
		if (getDolGlobalString('LMDB_SUPPLIER_BUYPRICE_ALTERED') && in_array($action, $buyPriceActions, true)) {
			dol_include_once('/product/class/product.class.php');
			$productId = $this->resolveProductIdFromTriggerAction($db, $action, $object);
			if (!$this->shouldProcessProductForAction($productId)) {
				dol_syslog(__METHOD__." - Skip duplicated recompute for product ".$productId." on action ".$action, LOG_DEBUG);
				return 0;
			}
			$product = new Product($db);
			if ($productId > 0 && $product->fetch($productId) > 0) {
				if (!in_array((int) $product->type, array(Product::TYPE_PRODUCT, Product::TYPE_SERVICE), true)) {
					return 0;
				}
			}
			if ($productId > 0) {
				call_user_func($updateFunction, $db, $user, $langs, $conf, $productId);
				$pendingParentKits = getDolGlobalInt('DYNAMICPRICES_COST_RECALC_KITS', 1) ? dynamicsprices_get_parent_kits($db, $productId) : array();
				while (!empty($pendingParentKits)) {
					$kitId = (int) array_shift($pendingParentKits);
					if (!$this->shouldProcessProductForAction($kitId)) {
						dol_syslog(__METHOD__." - Skip duplicated recompute for parent kit ".$kitId." after product ".$productId, LOG_DEBUG);
						continue;
					}
					call_user_func($updateFunction, $db, $user, $langs, $conf, $kitId);
					foreach (dynamicsprices_get_parent_kits($db, $kitId) as $parentKitId) {
						$pendingParentKits[] = (int) $parentKitId;
					}
				}
			}
		}

		$lineCostResult = $this->applyDynamicCostToCommercialLine($db, $action, $object, $user);
		if ($lineCostResult < 0) {
			return -1;
		}

		// You can isolate code for each action in a separate method: this method should be named like the trigger in camelCase.
		// For example : COMPANY_CREATE => public function companyCreate($action, $object, User $user, Translate $langs, Conf $conf)
		$methodName = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', strtolower($action)))));
		$callback = array($this, $methodName);
		if (is_callable($callback)) {
			dol_syslog(
				"Trigger '".$this->name."' for action '$action' launched by ".__FILE__.". id=".$object->id
			);

			return call_user_func($callback, $action, $object, $user, $langs, $conf);


		}

		// Or you can execute some code here
		switch ($action) {  // @phan-suppress-current-line PhanNoopSwitchCases
			// Users
			//case 'USER_CREATE':
			//case 'USER_MODIFY':
			//case 'USER_NEW_PASSWORD':
			//case 'USER_ENABLEDISABLE':
			//case 'USER_DELETE':

			// Actions
			//case 'ACTION_MODIFY':
			//case 'ACTION_CREATE':
			//case 'ACTION_DELETE':

			// Groups
			//case 'USERGROUP_CREATE':
			//case 'USERGROUP_MODIFY':
			//case 'USERGROUP_DELETE':

			// Companies
			//case 'COMPANY_CREATE':
			//case 'COMPANY_MODIFY':
			//case 'COMPANY_DELETE':

			// Contacts
			//case 'CONTACT_CREATE':
			//case 'CONTACT_MODIFY':
			//case 'CONTACT_DELETE':
			//case 'CONTACT_ENABLEDISABLE':

			// Products
			//case 'PRODUCT_CREATE':
			//case 'PRODUCT_MODIFY':
			//case 'PRODUCT_DELETE':
			//case 'PRODUCT_PRICE_MODIFY':
			//case 'PRODUCT_SET_MULTILANGS':
			//case 'PRODUCT_DEL_MULTILANGS':

			//Stock movement
			//case 'STOCK_MOVEMENT':

			//MYECMDIR
			//case 'MYECMDIR_CREATE':
			//case 'MYECMDIR_MODIFY':
			//case 'MYECMDIR_DELETE':

			// Sales orders
			//case 'ORDER_CREATE':
			//case 'ORDER_MODIFY':
			//case 'ORDER_VALIDATE':
			//case 'ORDER_DELETE':
			//case 'ORDER_CANCEL':
			//case 'ORDER_SENTBYMAIL':
			//case 'ORDER_CLASSIFY_BILLED':     // TODO Replace it with ORDER_BILLED
			//case 'ORDER_CLASSIFY_UNBILLED':   // TODO Replace it with ORDER_UNBILLED
			//case 'ORDER_SETDRAFT':
			//case 'LINEORDER_INSERT':
			//case 'LINEORDER_MODIFY':
			//case 'LINEORDER_DELETE':

			// Supplier orders
			//case 'ORDER_SUPPLIER_CREATE':
			//case 'ORDER_SUPPLIER_MODIFY':
			//case 'ORDER_SUPPLIER_VALIDATE':
			//case 'ORDER_SUPPLIER_DELETE':
			//case 'ORDER_SUPPLIER_APPROVE':
			//case 'ORDER_SUPPLIER_CLASSIFY_BILLED':        // TODO Replace with ORDER_SUPPLIER_BILLED
			//case 'ORDER_SUPPLIER_CLASSIFY_UNBILLED':      // TODO Replace with ORDER_SUPPLIER_UNBILLED
			//case 'ORDER_SUPPLIER_REFUSE':
			//case 'ORDER_SUPPLIER_CANCEL':
			//case 'ORDER_SUPPLIER_SENTBYMAIL':
			//case 'ORDER_SUPPLIER_RECEIVE':
			//case 'LINEORDER_SUPPLIER_DISPATCH':
			//case 'LINEORDER_SUPPLIER_CREATE':
			//case 'LINEORDER_SUPPLIER_MODIFY':
			//case 'LINEORDER_SUPPLIER_DELETE':

			// Proposals
			//case 'PROPAL_CREATE':
			//case 'PROPAL_MODIFY':
			//case 'PROPAL_VALIDATE':
			//case 'PROPAL_SENTBYMAIL':
			//case 'PROPAL_CLASSIFY_BILLED':        // TODO Replace it with PROPAL_BILLED
			//case 'PROPAL_CLASSIFY_UNBILLED':      // TODO Replace it with PROPAL_UNBILLED
			//case 'PROPAL_CLOSE_SIGNED':
			//case 'PROPAL_CLOSE_REFUSED':
			//case 'PROPAL_DELETE':
			//case 'LINEPROPAL_INSERT':
			//case 'LINEPROPAL_MODIFY':
			//case 'LINEPROPAL_DELETE':

			// SupplierProposal
			//case 'SUPPLIER_PROPOSAL_CREATE':
			//case 'SUPPLIER_PROPOSAL_MODIFY':
			//case 'SUPPLIER_PROPOSAL_VALIDATE':
			//case 'SUPPLIER_PROPOSAL_SENTBYMAIL':
			//case 'SUPPLIER_PROPOSAL_CLOSE_SIGNED':
			//case 'SUPPLIER_PROPOSAL_CLOSE_REFUSED':
			//case 'SUPPLIER_PROPOSAL_DELETE':
			//case 'LINESUPPLIER_PROPOSAL_INSERT':
			//case 'LINESUPPLIER_PROPOSAL_MODIFY':
			//case 'LINESUPPLIER_PROPOSAL_DELETE':

			// Contracts
			//case 'CONTRACT_CREATE':
			//case 'CONTRACT_MODIFY':
			//case 'CONTRACT_ACTIVATE':
			//case 'CONTRACT_CANCEL':
			//case 'CONTRACT_CLOSE':
			//case 'CONTRACT_DELETE':
			//case 'LINECONTRACT_INSERT':
			//case 'LINECONTRACT_MODIFY':
			//case 'LINECONTRACT_DELETE':

			// Bills
			//case 'BILL_CREATE':
			//case 'BILL_MODIFY':
			//case 'BILL_VALIDATE':
			//case 'BILL_UNVALIDATE':
			//case 'BILL_SENTBYMAIL':
			//case 'BILL_CANCEL':
			//case 'BILL_DELETE':
			//case 'BILL_PAYED':
			//case 'LINEBILL_INSERT':
			//case 'LINEBILL_MODIFY':
			//case 'LINEBILL_DELETE':

			// Recurring Bills
			//case 'BILLREC_MODIFY':
			//case 'BILLREC_DELETE':
			//case 'BILLREC_AUTOCREATEBILL':
			//case 'LINEBILLREC_MODIFY':
			//case 'LINEBILLREC_DELETE':

			//Supplier Bill
			//case 'BILL_SUPPLIER_CREATE':
			//case 'BILL_SUPPLIER_MODIFY':
			//case 'BILL_SUPPLIER_DELETE':
			//case 'BILL_SUPPLIER_PAYED':
			//case 'BILL_SUPPLIER_UNPAYED':
			//case 'BILL_SUPPLIER_VALIDATE':
			//case 'BILL_SUPPLIER_UNVALIDATE':
			//case 'LINEBILL_SUPPLIER_CREATE':
			//case 'LINEBILL_SUPPLIER_MODIFY':
			//case 'LINEBILL_SUPPLIER_DELETE':

			// Payments
			//case 'PAYMENT_CUSTOMER_CREATE':
			//case 'PAYMENT_SUPPLIER_CREATE':
			//case 'PAYMENT_ADD_TO_BANK':
			//case 'PAYMENT_DELETE':

			// Online
			//case 'PAYMENT_PAYBOX_OK':
			//case 'PAYMENT_PAYPAL_OK':
			//case 'PAYMENT_STRIPE_OK':

			// Donation
			//case 'DON_CREATE':
			//case 'DON_MODIFY':
			//case 'DON_DELETE':

			// Interventions
			//case 'FICHINTER_CREATE':
			//case 'FICHINTER_MODIFY':
			//case 'FICHINTER_VALIDATE':
			//case 'FICHINTER_CLASSIFY_BILLED':         // TODO Replace it with FICHINTER_BILLED
			//case 'FICHINTER_CLASSIFY_UNBILLED':       // TODO Replace it with FICHINTER_UNBILLED
			//case 'FICHINTER_DELETE':
			//case 'LINEFICHINTER_CREATE':
			//case 'LINEFICHINTER_MODIFY':
			//case 'LINEFICHINTER_DELETE':

			// Members
			//case 'MEMBER_CREATE':
			//case 'MEMBER_VALIDATE':
			//case 'MEMBER_SUBSCRIPTION':
			//case 'MEMBER_MODIFY':
			//case 'MEMBER_NEW_PASSWORD':
			//case 'MEMBER_RESILIATE':
			//case 'MEMBER_DELETE':

			// Categories
			//case 'CATEGORY_CREATE':
			//case 'CATEGORY_MODIFY':
			//case 'CATEGORY_DELETE':
			//case 'CATEGORY_SET_MULTILANGS':

			// Projects
			//case 'PROJECT_CREATE':
			//case 'PROJECT_MODIFY':
			//case 'PROJECT_DELETE':

			// Project tasks
			//case 'TASK_CREATE':
			//case 'TASK_MODIFY':
			//case 'TASK_DELETE':

			// Task time spent
			//case 'TASK_TIMESPENT_CREATE':
			//case 'TASK_TIMESPENT_MODIFY':
			//case 'TASK_TIMESPENT_DELETE':
			//case 'PROJECT_ADD_CONTACT':
			//case 'PROJECT_DELETE_CONTACT':
			//case 'PROJECT_DELETE_RESOURCE':

			// Shipping
			//case 'SHIPPING_CREATE':
			//case 'SHIPPING_MODIFY':
			//case 'SHIPPING_VALIDATE':
			//case 'SHIPPING_SENTBYMAIL':
			//case 'SHIPPING_BILLED':
			//case 'SHIPPING_CLOSED':
			//case 'SHIPPING_REOPEN':
			//case 'SHIPPING_DELETE':

			// and more...

			default:
				dol_syslog("Trigger '".$this->name."' for action '".$action."' launched by ".__FILE__.". id=".$object->id);
				break;
		}

		return 0;
	}

	/**
	 * Ensure a product is recalculated only once per request for trigger actions.
	 *
	 * @param int    $productId Product id
	 * @return bool
	 */
	private function shouldProcessProductForAction($productId)
	{
		if ($productId <= 0) {
			return false;
		}

		if (!isset(self::$processedProductsInRequest[$productId])) {
			self::$processedProductsInRequest[$productId] = true;
			return true;
		}

		return false;
	}

	/**
	 * Apply DynamicPrices cost to supported commercial line triggers.
	 *
	 * @param DoliDB $db Database handler
	 * @param string $action Trigger action
	 * @param CommonObject $object Trigger object
	 * @param User $user User
	 * @return int
	 */
	private function applyDynamicCostToCommercialLine($db, $action, $object, User $user)
	{
		global $langs;

		// Editing an existing line never applies the automatic source priority.
		if (!getDolGlobalInt('DYNAMICPRICES_COST_USE_FOR_SALES', 0)
			|| getDolGlobalString('DYNAMICPRICES_COST_LINE_STRATEGY', 'on_create_only') === 'never') {
			return 0;
		}
		$mapping = array(
			'LINEPROPAL_INSERT' => 'propal',
			'LINEORDER_INSERT' => 'commande',
			'LINEBILL_INSERT' => 'facture',
		);
		if (empty($mapping[$action])) {
			return 0;
		}

		$lineId = !empty($object->id) ? (int) $object->id : (!empty($object->rowid) ? (int) $object->rowid : 0);
		if ($lineId <= 0) {
			return 0;
		}

		$documentType = $mapping[$action];
		$definition = DynamicPricesCostService::getCommercialDocumentTypes()[$documentType];
		$langs->load('dynamicsprices@dynamicsprices');
		if (!$user->hasRight($documentType, 'creer')) {
			// Native workflows may create documents without granting manual creation rights.
			// Leave the native cost untouched and skip only this optional enrichment.
			dol_syslog(__METHOD__.' skip automatic cost recalculation: missing create permission for '.$documentType, LOG_DEBUG);
			return 0;
		}
		$service = new DynamicPricesCostService($db);
		$costColumn = $service->resolveCommercialLineCostColumn($definition['line_table']);
		if ($costColumn === '') {
			dol_syslog(__METHOD__.' no purchase cost column found for table '.MAIN_DB_PREFIX.$definition['line_table'], LOG_WARNING);
			return 0;
		}

		$sql = "SELECT l.rowid, l.fk_product, l.qty, l.".$costColumn." AS pa_ht, l.".$definition['parent_field']." as fk_parent, p.entity";
		$sql .= " FROM ".MAIN_DB_PREFIX.$definition['line_table']." AS l";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX.$documentType." AS p ON p.rowid = l.".$definition['parent_field'];
		$sql .= " WHERE l.rowid = ".$lineId;
		$sql .= " AND p.entity IN (".$db->sanitize(getEntity($documentType)).")";
		$sql .= " LIMIT 1";

		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$db->lasterror(), LOG_ERR);
			return -1;
		}

		$obj = $db->fetch_object($resql);
		if (!is_object($obj)) {
			$object->error = $langs->trans('DynamicPricesCostAccessDenied');
			return -1;
		}
		if (empty($obj->fk_product)) {
			return 0;
		}
		require_once DOL_DOCUMENT_ROOT.$definition['file'];
		require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';
		$parent = new $definition['class']($db);
		if ($parent->fetch((int) $obj->fk_parent) <= 0
			|| (int) $parent->entity !== (int) $obj->entity
			|| !checkUserAccessToObject($user, array($documentType), $parent, $documentType, '', 'fk_soc')
			|| $parent->fetch_thirdparty() <= 0 || !is_object($parent->thirdparty)
			|| !checkUserAccessToObject($user, array('societe'), $parent->thirdparty, 'societe', '', '')) {
			$object->error = $langs->trans('DynamicPricesCostAccessDenied');
			return -1;
		}

		$line = new stdClass();
		$line->id = (int) $obj->rowid;
		$line->rowid = (int) $obj->rowid;
		$line->fk_product = (int) $obj->fk_product;
		$line->pa_ht = $obj->pa_ht !== null ? (float) $obj->pa_ht : null;
		$line->qty = (float) $obj->qty;

		$result = $service->applyCostToCommercialLine($definition['line_table'], $line, $parent, $user, array(
			'entity' => (int) $obj->entity,
			'line_action' => 'create',
			'line_table' => $definition['line_table'],
			'calculation_context' => 'commercial_line_trigger',
			'cost_source_mode' => GETPOST('dynamicsprices_cost_source_mode', 'alpha'),
			'cost_source' => GETPOST('dynamicsprices_cost_source', 'alphanohtml'),
			'manual_cost' => GETPOST('dynamicsprices_manual_cost', 'alphanohtml'),
			'from_source_document' => !empty($object->origin_id),
		));
		if ($result < 0) {
			$object->error = $service->error;
			dol_syslog(__METHOD__.' '.$service->error, LOG_ERR);
			return -1;
		}
		if ($result > 0) {
			$object->pa_ht = $line->pa_ht;
		}

		return $result;
	}

	/**
	 * Observe a native purchase event without publishing prices or affecting the purchase result.
	 */
	private function observeSupplierTariff(string $action, ProductFournisseur $object, User $user, Conf $conf): void
	{
		// remove_product_fournisseur_price() receives the tariff ID as a method
		// parameter and does not pass it to the trigger. A reused object can even
		// carry another tariff ID. Reconcile the confirmed disappearance instead.
		if (str_ends_with($action, '_DELETE')) {
			return;
		}
		$priceId = (int) $object->product_fourn_price_id;
		if ($priceId <= 0 || (int) $object->id <= 0) {
			return;
		}
		require_once __DIR__.'/../../class/dynamicpricessupplierjournal.class.php';
		$journal = new DynamicPricesSupplierJournal($this->db);
		$operation = str_ends_with($action, '_CREATE') ? 'create' : 'modify';
		$origin = class_exists('DolibarrApiAccess', false) && DolibarrApiAccess::$user === $user ? 'api' : 'dolibarr';
		try {
			$result = $journal->observe((int) $conf->entity, $priceId, $operation, (int) $user->id, (int) $object->id, $origin);
			if ($result < 0) {
				dol_syslog(__METHOD__.' '.$journal->error.' tariff='.$priceId, LOG_ERR);
			}
		} catch (Throwable $e) {
			dol_syslog(__METHOD__.' observation_exception tariff='.$priceId, LOG_ERR);
		}
	}

	/**
	 * Resolve related product id from trigger context.
	 *
	 * @param DoliDB      $db     Database handler
	 * @param string      $action Trigger action
	 * @param CommonObject $object Trigger object
	 * @return int
	 */
	private function resolveProductIdFromTriggerAction($db, $action, $object)
	{
		if (!empty($object->fk_product)) {
			return (int) $object->fk_product;
		}

		if (in_array($action, array('PRODUCT_CREATE', 'PRODUCT_MODIFY', 'PRODUCT_CLONE', 'PRODUCT_SUBPRODUCT_ADD', 'PRODUCT_SUBPRODUCT_UPDATE', 'PRODUCT_SUBPRODUCT_DELETE'), true) && !empty($object->id)) {
			return (int) $object->id;
		}

		if (in_array($action, array('PRODUCT_PRICE_CREATE', 'PRODUCT_PRICE_MODIFY', 'PRODUCT_PRICE_DELETE'), true) && !empty($object->id)) {
			$sql = "SELECT fk_product FROM ".MAIN_DB_PREFIX."product_price WHERE rowid = ".((int) $object->id);
			$resql = $db->query($sql);
			if ($resql) {
				$obj = $db->fetch_object($resql);
				if (!empty($obj->fk_product)) {
					return (int) $obj->fk_product;
				}
			}
		}

		if (in_array($action, array('SUPPLIER_PRODUCT_BUYPRICE_CREATE', 'SUPPLIER_PRODUCT_BUYPRICE_MODIFY', 'SUPPLIER_PRODUCT_BUYPRICE_DELETE', 'PRODUCT_BUYPRICE_CREATE', 'PRODUCT_BUYPRICE_MODIFY', 'PRODUCT_BUYPRICE_DELETE'), true)) {
			$priceRowId = 0;
			if (!empty($object->product_fourn_price_id)) {
				$priceRowId = (int) $object->product_fourn_price_id;
			} elseif (!empty($object->id)) {
				$priceRowId = (int) $object->id;
			}

			if ($priceRowId > 0) {
				$sql = "SELECT fk_product FROM ".MAIN_DB_PREFIX."product_fournisseur_price WHERE rowid = ".$priceRowId;
				$resql = $db->query($sql);
				if ($resql) {
					$obj = $db->fetch_object($resql);
					if (!empty($obj->fk_product)) {
						return (int) $obj->fk_product;
					}
				}
			}
		}

		return 0;
	}
}
