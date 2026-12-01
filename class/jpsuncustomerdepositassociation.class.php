<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr> */

require_once __DIR__.'/jpsuncustomerdepositreport.class.php';

/**
 * Associate a deposit through Dolibarr's order links or existing converted deposit credits.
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
		if ($line->calculation['status'] === 'DepositControlOutstanding') {
			$conditions['facture'] = ' AND fk_statut = '.Facture::STATUS_DRAFT.' AND type IN ('.Facture::TYPE_STANDARD.','.Facture::TYPE_REPLACEMENT.','.Facture::TYPE_SITUATION.')';
		}
		foreach ($conditions as $table => $condition) {
			$resql = $this->db->query('SELECT rowid, ref FROM '.$this->db->prefix().$table
				.' WHERE entity = '.((int) $conf->entity).' AND fk_soc = '.((int) $line->fk_soc).$condition
				.$this->db->order('ref', 'ASC'));
			if (!$resql) {
				continue;
			}
			while (is_object($target = $this->db->fetch_object($resql))) {
				$targets[$table][$table.'_'.(int) $target->rowid] = $target->ref;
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

		$first = reset($selection['lines']);
		foreach ($selection['lines'] as $line) {
			if ((int) $line->fk_soc !== (int) $first->fk_soc) {
				$selection['error'] = 'DepositControlSameCustomer';
				return $selection;
			}
			if ($type === 'facture' && $line->calculation['status'] !== 'DepositControlOutstanding') {
				$selection['error'] = 'DepositControlUnavailableCredit';
				return $selection;
			}
		}
		$selection['targets'] = $this->getTargets($user, $first, $cutoff)[$type] ?? array();
		$selection['error'] = $selection['targets'] ? '' : 'DepositControlNoAssociationTarget';
		return $selection;
	}

	/**
	 * @param User $user Actor
	 * @param list<int> $depositids Source deposits
	 * @param string $target Selected target
	 * @param int $cutoff Report cutoff
	 * @return string Empty on success, otherwise a translation key
	 */
	public function associate($user, $depositids, $target, $cutoff)
	{
		global $conf;

		if (!$depositids || min($depositids) <= 0 || !$user->hasRight('facture', 'lire') || !$user->hasRight('facture', 'creer')
			|| !preg_match('/^(commande|facture)_([1-9][0-9]*)$/D', $target, $parts)) {
			return 'DepositControlInvalidAssociation';
		}
		$type = $parts[1];
		$targetid = (int) $parts[2];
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
			$result = $type === 'commande' ? $deposit->add_object_linked('commande', $targetid, $user)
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
		$sql = 'SELECT rowid, amount_ttc, description FROM '.$this->db->prefix().'societe_remise_except';
		$sql .= ' WHERE entity = '.$entity.' AND discount_type = 0 AND fk_facture_source = '.((int) $deposit->id);
		$sql .= ' AND fk_soc = '.((int) $deposit->socid).' AND COALESCE(fk_facture_line, 0) = 0 AND COALESCE(fk_facture, 0) = 0';
		$sql .= ' ORDER BY rowid FOR UPDATE';
		$resql = $this->db->query($sql);
		if (!$resql) {
			return -1;
		}
		$credits = array();
		$total = 0.0;
		while (is_object($credit = $this->db->fetch_object($resql))) {
			if (strpos((string) $credit->description, '(DEPOSIT)') === 0 && (float) $credit->amount_ttc > 0) {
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
