<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr> */

require_once __DIR__.'/jpsuncustomerdepositreport.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/discount.class.php';

/**
 * Associate deposits through native links or apply existing converted deposit credits.
 */
class JpsunCustomerDepositAssociation
{
	/** @var DoliDB Database handler */
	private $db;

	/** @param DoliDB $db Database handler */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * @param User     $user   Actor
	 * @param stdClass $line   Deposit selected through the scoped report
	 * @param int      $cutoff Report cutoff
	 * @return array<string,array<string,string>> Options grouped by object type
	 */
	public function getTargets($user, $line, $cutoff)
	{
		global $conf;

		if (!$user->hasRight('facture', 'lire') || !$user->hasRight('facture', 'creer')) {
			return array();
		}
		$targets = array();
		$conditions = array();
		if (isModEnabled('order') && $user->hasRight('commande', 'lire') && $user->hasRight('commande', 'creer')) {
			$conditions['commande'] = " AND date_commande <= '".$this->db->escape($this->db->idate(dol_get_last_hour($cutoff)))."'";
		}
		$conditions['facture'] = ' AND type IN ('.JpsunCustomerDepositReport::CONSUMING_INVOICE_TYPES.')';
		foreach ($conditions as $table => $condition) {
			$resql = $this->db->query('SELECT rowid, ref, fk_statut FROM '.$this->db->prefix().$table
				.' WHERE entity = '.((int) $conf->entity).' AND fk_soc = '.((int) $line->fk_soc).$condition
				.$this->db->order('ref', 'ASC'));
			if (!$resql) {
				continue;
			}
			while (is_object($target = $this->db->fetch_object($resql))) {
				if ($table === 'commande' || ($line->calculation['status'] === 'DepositControlOutstanding' && (int) $target->fk_statut === Facture::STATUS_DRAFT)) {
					$targets[$table][$table.'_'.(int) $target->rowid] = $target->ref;
				}
				if ($table === 'facture' && in_array((int) $target->fk_statut, array(Facture::STATUS_DRAFT, Facture::STATUS_VALIDATED, Facture::STATUS_CLOSED), true)) {
					$targets['facturehistory']['facturehistory_'.(int) $target->rowid] = $target->ref;
				}
			}
			$this->db->free($resql);
		}
		return $targets;
	}

	/**
	 * @param User $user Actor
	 * @param list<int> $depositids Selected deposits
	 * @param string $type Native target table name
	 * @param int $cutoff Report cutoff
	 * @return array{lines:array<int,stdClass>,targets:array<string,string>,error:string}
	 */
	public function getSelection($user, $depositids, $type, $cutoff)
	{
		global $conf;

		$selection = array('lines' => array(), 'targets' => array(), 'error' => 'DepositControlInvalidAssociation');
		if (!$depositids || !in_array($type, array('facture', 'commande'), true)
			|| !$user->hasRight('facture', 'lire') || !$user->hasRight('facture', 'creer')
			|| ($type === 'commande' && (!isModEnabled('order') || !$user->hasRight('commande', 'lire') || !$user->hasRight('commande', 'creer')))) {
			return $selection;
		}

		$report = new JpsunCustomerDepositReport($this->db);
		foreach ($depositids as $depositid) {
			if ($report->fetchAll($user, $cutoff, array('deposit_id' => $depositid), 1) <= 0) {
				return $selection;
			}
			$selection['lines'][$depositid] = $report->lines[$depositid];
		}

		$ids = $this->db->sanitize(implode(',', $depositids));
		$entity = (int) $conf->entity;
		// A discount linked to an invoice blocks reuse even outside the report cutoff.
		$sql = "SELECT 1 FROM ".$this->db->prefix()."societe_remise_except";
		$sql .= " WHERE entity = ".$entity." AND discount_type = 0 AND fk_facture_source IN (".$ids.")";
		$sql .= " AND (fk_facture > 0 OR fk_facture_line > 0)";
		$resql = $this->db->query($sql.$this->db->plimit(1));
		if (!$resql) {
			$selection['error'] = 'Error';
			return $selection;
		}
		$alreadyassociated = $this->db->fetch_object($resql);
		$this->db->free($resql);
		if ($alreadyassociated) {
			$selection['error'] = 'DepositControlAlreadyConsumed';
			return $selection;
		}

		if ($type === 'commande') {
			$sql = "SELECT 1 FROM ".$this->db->prefix()."element_element";
			$sql .= " WHERE (targettype = 'facture' AND fk_target IN (".$ids.") AND sourcetype = 'commande')";
			$sql .= " OR (sourcetype = 'facture' AND fk_source IN (".$ids.") AND targettype = 'commande')";
			$resql = $this->db->query($sql.$this->db->plimit(1));
			if (!$resql) {
				$selection['error'] = 'Error';
				return $selection;
			}
			$alreadyassociated = $this->db->fetch_object($resql);
			$this->db->free($resql);
			if ($alreadyassociated) {
				$selection['error'] = 'DepositControlAlreadyLinkedOrder';
				return $selection;
			}
		}
		$linkedInvoices = array();
		if ($type === 'facture') {
			$sql = "SELECT target.rowid FROM ".$this->db->prefix()."element_element AS ee";
			$sql .= ' INNER JOIN '.$this->db->prefix().'facture AS source ON source.rowid = ee.fk_target';
			$sql .= JpsunCustomerDepositReport::historicalInvoiceJoin($this->db->prefix());
			$sql .= " WHERE ee.fk_target IN (".$ids.") AND source.entity = ".$entity;
			$resql = $this->db->query($sql);
			if (!$resql) {
				$selection['error'] = 'Error';
				return $selection;
			}
			while (is_object($linked = $this->db->fetch_object($resql))) {
				$linkedInvoices['facturehistory_'.(int) $linked->rowid] = true;
			}
			$this->db->free($resql);
		}

		$first = reset($selection['lines']);
		$canapply = true;
		foreach ($selection['lines'] as $line) {
			if ((int) $line->fk_soc !== (int) $first->fk_soc) {
				$selection['error'] = 'DepositControlSameCustomer';
				return $selection;
			}
			$canapply = $canapply && $line->calculation['status'] === 'DepositControlOutstanding';
		}
		$targets = $this->getTargets($user, $first, $cutoff);
		$selection['targets'] = $targets[$type] ?? array();
		if ($type === 'facture') {
			$historicalTargets = count($depositids) === 1 ? ($targets['facturehistory'] ?? array()) : array();
			if ($linkedInvoices) {
				// Complete an older documentary match only on its recorded invoice.
				$selection['targets'] = array_intersect_key($historicalTargets, $linkedInvoices);
				$selection['error'] = $selection['targets'] ? '' : 'DepositControlAlreadyLinkedInvoice';
				return $selection;
			}
			$selection['targets'] = ($canapply ? $selection['targets'] : array()) + $historicalTargets;
		}
		$selection['error'] = $selection['targets'] ? '' : 'DepositControlNoAssociationTarget';
		return $selection;
	}

	/**
	 * @param User $user Actor
	 * @param list<int> $depositids Source deposits
	 * @param string $target Selected target
	 * @param int $cutoff Report cutoff
	 * @param int $lineid Existing invoice line for a historical application
	 * @return string Empty on success, otherwise a translation key
	 */
	public function associate($user, $depositids, $target, $cutoff, $lineid = 0)
	{
		global $conf;

		if (!$depositids || min($depositids) <= 0 || !$user->hasRight('facture', 'lire') || !$user->hasRight('facture', 'creer')
			|| !preg_match('/^(commande|facture|facturehistory)_([1-9][0-9]*)$/D', $target, $parts)) {
			return 'DepositControlInvalidAssociation';
		}
		$historical = $parts[1] === 'facturehistory';
		$type = $historical ? 'facture' : $parts[1];
		$targetid = (int) $parts[2];
		if ($historical && (count($depositids) !== 1 || $lineid <= 0)) {
			return 'DepositControlSelectHistoryLine';
		}
		if ($type === 'commande' && (!isModEnabled('order') || !$user->hasRight('commande', 'lire') || !$user->hasRight('commande', 'creer'))) {
			return 'NotEnoughPermissions';
		}
		$entity = (int) $conf->entity;
		if (!$this->db->begin()) {
			return 'Error';
		}
		// Lock the sources in a stable order before checking their associations.
		$ids = $this->db->sanitize(implode(',', $depositids));
		$sql = 'SELECT rowid FROM '.$this->db->prefix().'facture WHERE rowid IN ('.$ids.') AND entity = '.$entity.' ORDER BY rowid FOR UPDATE';
		$source = $this->db->query($sql);
		$sql = 'SELECT rowid FROM '.$this->db->prefix().$type.' WHERE rowid = '.$targetid.' AND entity = '.$entity.' FOR UPDATE';
		$destination = $this->db->query($sql);
		$locked = $source && $destination && $this->db->num_rows($source) === count($depositids) && $this->db->fetch_object($destination);
		if ($source) {
			$this->db->free($source);
		}
		if ($destination) {
			$this->db->free($destination);
		}
		if (!$locked) {
			$this->db->rollback();
			return 'DepositControlInvalidAssociation';
		}
		$selection = $this->getSelection($user, $depositids, $type, $cutoff);
		if ($selection['error'] || !isset($selection['targets'][$target])) {
			$this->db->rollback();
			return $selection['error'] ?: 'DepositControlInvalidAssociation';
		}
		foreach ($selection['lines'] as $depositid => $line) {
			$deposit = new Facture($this->db);
			if ($deposit->fetch($depositid) <= 0) {
				$this->db->rollback();
				return 'Error';
			}
			if ($historical) {
				$result = $this->consumeHistoricalCredit($user, $deposit, $targetid, $lineid);
				if ($result !== '') {
					$this->db->rollback();
					return $result;
				}
				continue;
			}
			$result = $type === 'commande' ? $deposit->add_object_linked($type, $targetid, $user)
				: $this->applyAvailableCredit($deposit, $targetid, $entity, $line, $user);
			if ($result <= 0) {
				$this->db->rollback();
				return $type === 'facture' && $result === 0 ? 'DepositControlUnavailableCredit' : 'Error';
			}
		}
		if (!$this->db->commit()) {
			$this->db->rollback();
			return 'Error';
		}
		return '';
	}

	/**
	 * @param int $invoiceid Invoice already checked against the selected deposit
	 * @param int $depositid Deposit selected in the report
	 * @return array{options:array<int,string>,blocked:list<string>}|null Invoice lines, or null on query failure
	 */
	public function getHistoricalLines($invoiceid, $depositid)
	{
		global $langs;
		$options = array();
		$blocked = array();
		$resql = $this->db->query($this->historicalLinesSql($invoiceid, $depositid).' ORDER BY l.rang, l.rowid');
		if (!$resql) {
			return null;
		}
		while (is_object($line = $this->db->fetch_object($resql))) {
			$label = trim(dol_string_nohtmltag((string) ($line->description ?: $line->label)));
			$label = $langs->transnoentities('Line').' '.$line->rang.' — '.dol_trunc($label, 60)
				.' — '.$langs->transnoentities('TotalHT').' '.price((float) $line->total_ht);
			$legacy = $this->isLegacyConsumedCredit($line);
			$error = $this->getHistoricalLineError($line, $legacy);
			if ($error === '') {
				if ($legacy) {
					$label .= ' — '.$langs->transnoentities('DepositControlHistoryAttachUsedCredit');
				}
				$options[(int) $line->rowid] = $label;
			} else {
				$blocked[] = $label.' — '.$langs->transnoentities($error);
			}
		}
		$this->db->free($resql);
		return array('options' => $options, 'blocked' => $blocked);
	}

	/**
	 * Include negative lines even when their credit flags prevent an association.
	 * @param int $invoiceid Scoped invoice
	 * @param int $depositid Scoped deposit
	 * @return string Candidate query shared by selection and confirmation
	 */
	private function historicalLinesSql($invoiceid, $depositid)
	{
		global $conf;
		$prefix = $this->db->prefix();
		$sql = 'SELECT l.rowid, l.rang, l.description, l.label, l.total_ht, l.total_tva, l.total_ttc,';
		$sql .= ' l.total_localtax1, l.total_localtax2, l.tva_tx, l.vat_src_code, l.fk_remise_except, i.multicurrency_code, d.ref AS deposit_ref, d.datef AS deposit_date,';
		$sql .= ' CASE WHEN r.entity = i.entity AND r.fk_soc = i.fk_soc AND r.discount_type = 0 AND COALESCE(r.fk_facture_source, 0) = 0';
		$sql .= ' AND (r.fk_facture_line = l.rowid OR (COALESCE(r.fk_facture_line, 0) = 0 AND r.fk_facture = i.rowid))';
		$sql .= ' AND (COALESCE(r.fk_facture, 0) = 0 OR r.fk_facture = i.rowid) THEN r.description END AS legacy_reason,';
		$sql .= ' CASE WHEN COALESCE(l.fk_remise_except, 0) > 0 AND r.rowid IS NULL THEN 1 ELSE 0 END AS orphan_credit,';
		$sql .= " CASE WHEN r.rowid IS NOT NULL AND COALESCE(r.entity, 0) = i.entity AND COALESCE(r.fk_soc, 0) = i.fk_soc";
		$sql .= " AND r.fk_facture_source = d.rowid AND r.discount_type = 0 AND r.description LIKE '(DEPOSIT)%' THEN 1 ELSE 0 END AS matching_credit,";
		$sql .= ' CASE WHEN COALESCE(r.fk_facture, 0) > 0 OR COALESCE(r.fk_facture_line, 0) > 0';
		$sql .= ' OR EXISTS (SELECT 1 FROM '.$prefix.'societe_remise_except AS consumed';
		$sql .= ' WHERE consumed.fk_facture_line = l.rowid AND consumed.entity = i.entity AND consumed.discount_type = 0)';
		$sql .= ' THEN 1 ELSE 0 END AS used_credit';
		$sql .= ' FROM '.$prefix.'facturedet AS l';
		$sql .= ' INNER JOIN '.$prefix.'facture AS i ON i.rowid = l.fk_facture';
		$sql .= ' INNER JOIN '.$prefix.'facture AS d ON d.rowid = '.$depositid.' AND d.entity = i.entity AND d.fk_soc = i.fk_soc';
		$sql .= ' LEFT JOIN '.$prefix.'societe_remise_except AS r ON r.rowid = l.fk_remise_except';
		$sql .= ' WHERE i.rowid = '.$invoiceid.' AND i.entity = '.((int) $conf->entity);
		$sql .= ' AND (l.total_ht < 0 OR l.total_ttc < 0)';
		return $sql;
	}

	/**
	 * Older consumed discounts may name the deposit in their reason while lacking its native source ID.
	 * @param stdClass $line Row from historicalLinesSql()
	 * @return bool
	 */
	private function isLegacyConsumedCredit($line)
	{
		return is_string($line->legacy_reason)
			&& preg_match('/^Acompte n°\h+'.preg_quote((string) $line->deposit_ref, '/').'\h+En date du\h+(\d{2})\/(\d{2})\/(\d{4})$/Du', trim($line->legacy_reason), $date) === 1
			&& $date[3].'-'.$date[2].'-'.$date[1] === substr((string) $line->deposit_date, 0, 10);
	}

	/**
	 * @param stdClass $line Row from historicalLinesSql()
	 * @param bool $legacy Whether the native discount already consumes this line and names the selected deposit
	 * @return string Blocking explanation, or empty for a selectable line
	 */
	private function getHistoricalLineError($line, $legacy)
	{
		if ($legacy) {
			return '';
		}
		if ((int) $line->fk_remise_except > 0 && !(int) $line->orphan_credit && !(int) $line->matching_credit) {
			return 'DepositControlHistoryLineOtherCredit';
		}
		return (int) $line->used_credit ? 'DepositControlHistoryLineUsedCredit' : '';
	}

	/**
	 * Link an existing reduction using the two native references used by Facture::insert_discount().
	 * @param User $user Actor
	 * @param Facture $deposit Scoped source
	 * @param int $invoiceid Scoped invoice
	 * @param int $lineid Selected line
	 * @return string Empty on success or a translation key
	 */
	private function consumeHistoricalCredit($user, $deposit, $invoiceid, $lineid)
	{
		global $conf;
		$sql = $this->historicalLinesSql($invoiceid, (int) $deposit->id).' AND l.rowid = '.$lineid.' FOR UPDATE';
		$resql = $this->db->query($sql);
		if (!$resql) {
			return 'Error';
		}
		$line = $this->db->fetch_object($resql);
		$this->db->free($resql);
		if (!$line || (!empty($line->multicurrency_code) && $line->multicurrency_code !== $conf->currency)
			|| (!empty($deposit->multicurrency_code) && $deposit->multicurrency_code !== $conf->currency)) {
			return 'DepositControlHistoryLineMismatch';
		}
		$legacy = $this->isLegacyConsumedCredit($line);
		$error = $this->getHistoricalLineError($line, $legacy);
		if ($error !== '') {
			return $error;
		}

		$sql = 'SELECT rowid, fk_soc, fk_facture, fk_facture_line FROM '.$this->db->prefix().'societe_remise_except';
		$sql .= ' WHERE discount_type = 0 AND entity = '.((int) $conf->entity);
		$sql .= ' AND (fk_facture_source = '.((int) $deposit->id).' OR fk_facture_line = '.$lineid;
		if ($legacy) {
			$sql .= ' OR rowid = '.((int) $line->fk_remise_except);
		}
		$sql .= ') FOR UPDATE';
		$resql = $this->db->query($sql);
		if (!$resql) {
			return 'Error';
		}
		$count = $this->db->num_rows($resql);
		$existing = $this->db->fetch_object($resql);
		$this->db->free($resql);
		if (!$legacy && $existing && (!empty($existing->fk_facture) || !empty($existing->fk_facture_line))) {
			return 'DepositControlAlreadyConsumed';
		}
		if ($count > 1 || ($existing && (int) $existing->fk_soc !== (int) $deposit->socid)) {
			return 'DepositControlHistorySingleCredit';
		}
		if ($legacy && (!$existing || (int) $existing->rowid !== (int) $line->fk_remise_except)) {
			return 'DepositControlHistoryLineMismatch';
		}
		$credit = new DiscountAbsolute($this->db);
		if ($existing) {
			if ((int) $line->matching_credit && (int) $line->fk_remise_except !== (int) $existing->rowid) {
				return 'DepositControlHistoryLineMismatch';
			}
			$sql = 'SELECT l.rowid FROM '.$this->db->prefix().'facturedet AS l';
			$sql .= ' INNER JOIN '.$this->db->prefix().'facture AS i ON i.rowid = l.fk_facture';
			$sql .= ' WHERE i.entity = '.((int) $conf->entity).' AND l.fk_remise_except = '.((int) $existing->rowid).' AND l.rowid <> '.$lineid;
			$resql = $this->db->query($sql.$this->db->plimit(1).' FOR UPDATE');
			if (!$resql) {
				return 'Error';
			}
			$used = $this->db->fetch_object($resql);
			$this->db->free($resql);
			if ($used) {
				return 'DepositControlAlreadyConsumed';
			}
			if ($credit->fetch((int) $existing->rowid) <= 0) {
				return 'Error';
			}
		} else {
			$error = $this->prepareHistoricalCredit($deposit, $credit);
			if ($error !== '') {
				return $error;
			}
		}
		if ((!$legacy && strpos((string) $credit->description, '(DEPOSIT)') !== 0)
			|| (float) $line->total_localtax1 !== 0.0 || (float) $line->total_localtax2 !== 0.0
			|| (float) $credit->tva_tx !== (float) $line->tva_tx
			|| (string) $credit->vat_src_code !== (string) $line->vat_src_code
			|| (float) price2num($credit->amount_ht + $line->total_ht, 'MT') !== 0.0
			|| (float) price2num($credit->amount_tva + $line->total_tva, 'MT') !== 0.0
			|| (float) price2num($credit->amount_ttc + $line->total_ttc, 'MT') !== 0.0) {
			return 'DepositControlHistoryLineMismatch';
		}
		if ($legacy) {
			if ((int) $credit->fk_facture_source !== 0
				|| (float) price2num($credit->amount_ht - $deposit->total_ht, 'MT') !== 0.0
				|| (float) price2num($credit->amount_tva - $deposit->total_tva, 'MT') !== 0.0
				|| (float) price2num($credit->amount_ttc - $deposit->total_ttc, 'MT') !== 0.0) {
				return 'DepositControlHistoryLineMismatch';
			}
			// The credit is already consumed by this invoice. Complete only its source reference.
			return $credit->setValueFrom('fk_facture_source', $deposit->id, 'societe_remise_except', $credit->id, 'int', 'rowid', $user, '', '') < 0 ? 'Error' : '';
		}
		// The existing invoice line proves the application, not the receipt of a payment.
		$invoiceLine = new FactureLigne($this->db);
		if ((!$existing && $credit->create($user) <= 0)
			|| ((int) $line->fk_remise_except !== (int) $credit->id
				&& $invoiceLine->setValueFrom('fk_remise_except', $credit->id, '', $lineid, 'int', '', $user, '', '') < 0)
			|| $credit->link_to_invoice($lineid, 0) <= 0) {
			return 'Error';
		}
		return '';
	}

	/**
	 * Prepare one native credit for the historical application.
	 * @param Facture $deposit Scoped source deposit
	 * @param DiscountAbsolute $credit New native credit
	 * @return string Empty on success or a translation key
	 */
	private function prepareHistoricalCredit($deposit, $credit)
	{
		if (!in_array((int) $deposit->status, array(Facture::STATUS_VALIDATED, Facture::STATUS_CLOSED), true)
			|| (float) price2num($deposit->total_ttc, 'MT') <= 0
			|| (float) $deposit->total_localtax1 !== 0.0 || (float) $deposit->total_localtax2 !== 0.0) {
			return 'DepositControlUnavailableCredit';
		}
		$vat = array();
		foreach ($deposit->lines as $line) {
			if ((int) $line->product_type >= 9 || (float) $line->total_ht === 0.0) {
				continue;
			}
			$vat[(string) $line->tva_tx.'|'.(string) $line->vat_src_code] = $line;
		}
		if (count($vat) !== 1) {
			return 'DepositControlHistorySingleCredit';
		}
		$group = reset($vat);
		$credit->description = '(DEPOSIT)';
		$credit->socid = $credit->fk_soc = $deposit->socid;
		$credit->fk_facture_source = $deposit->id;
		$credit->vat_src_code = (string) $group->vat_src_code;
		$credit->tva_tx = $group->tva_tx;
		$credit->amount_ht = $credit->total_ht = $deposit->total_ht;
		$credit->amount_tva = $credit->total_tva = $deposit->total_tva;
		$credit->amount_ttc = $credit->total_ttc = $deposit->total_ttc;
		$credit->multicurrency_amount_ht = $credit->multicurrency_total_ht = $deposit->multicurrency_total_ht;
		$credit->multicurrency_amount_tva = $credit->multicurrency_total_tva = $deposit->multicurrency_total_tva;
		$credit->multicurrency_amount_ttc = $credit->multicurrency_total_ttc = $deposit->multicurrency_total_ttc;
		return '';
	}

	/**
	 * @param Facture  $deposit   Source deposit
	 * @param int      $targetid  Draft invoice
	 * @param int      $entity    Owner of both invoices
	 * @param stdClass $line      Deposit as of the selected cutoff
	 * @param User     $user      Actor
	 * @return int 1 on success, 0 for an ineligible credit, -1 on error
	 */
	private function applyAvailableCredit($deposit, $targetid, $entity, $line, $user)
	{
		global $conf;

		$invoice = new Facture($this->db);
		if ($invoice->fetch($targetid) <= 0) {
			return -1;
		}
		if ((!empty($invoice->multicurrency_code) && $invoice->multicurrency_code !== $conf->currency)
			|| (!empty($deposit->multicurrency_code) && $deposit->multicurrency_code !== $conf->currency)) {
			return 0;
		}
		$report = new JpsunCustomerDepositReport($this->db);
		$result = $report->fetchAll($user, dol_now(), array('deposit_id' => (int) $deposit->id), 1);
		if ($result < 0) {
			return -1;
		}
		$current = $report->lines[$deposit->id] ?? null;
		if (!$current || $current->calculation['status'] !== 'DepositControlOutstanding') {
			return 0;
		}
		$prefix = $this->db->prefix();
		$sql = 'SELECT r.rowid, r.amount_ttc, r.description, EXISTS (SELECT 1 FROM '.$prefix.'facturedet AS l';
		$sql .= ' INNER JOIN '.$prefix.'facture AS i ON i.rowid = l.fk_facture AND i.entity = r.entity';
		$sql .= ' WHERE l.fk_remise_except = r.rowid) AS has_line FROM '.$prefix.'societe_remise_except AS r';
		$sql .= ' WHERE r.entity = '.$entity.' AND r.discount_type = 0 AND r.fk_facture_source = '.((int) $deposit->id);
		$sql .= ' AND r.fk_soc = '.((int) $deposit->socid).' AND COALESCE(r.fk_facture_line, 0) = 0 AND COALESCE(r.fk_facture, 0) = 0';
		$sql .= ' ORDER BY r.rowid FOR UPDATE';
		$resql = $this->db->query($sql);
		if (!$resql) {
			return -1;
		}
		$credits = array();
		$total = 0.0;
		while (is_object($credit = $this->db->fetch_object($resql))) {
			if (strpos((string) $credit->description, '(DEPOSIT)') === 0 && (float) $credit->amount_ttc > 0) {
				if ((int) $credit->has_line > 0) {
					$this->db->free($resql);
					return 0;
				}
				$credits[] = (int) $credit->rowid;
				$total += (float) $credit->amount_ttc;
			}
		}
		$this->db->free($resql);
		$total = (float) price2num($total, 'MT');
		if (!$credits || $total <= 0 || $total > min($line->calculation['remaining'], $current->calculation['remaining'], (float) price2num($invoice->getRemainToPay(), 'MT'))) {
			return 0;
		}
		foreach ($credits as $creditid) {
			if ($invoice->fetch_lines() < 0 || $invoice->insert_discount($creditid) <= 0) {
				return -1;
			}
		}
		return 1;
	}
}
