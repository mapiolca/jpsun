<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    class/jpsuncustomerdepositreport.class.php
 * \ingroup jpsun
 * \brief   Read-only customer deposit control at a cutoff date
 */

require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once __DIR__.'/jpsuncustomerdepositcompatibility.class.php';

/**
 * Reconstruct dated receipts and applications from existing documents.
 * This report neither determines deferred revenue nor writes accounting entries.
 */
class JpsunCustomerDepositReport
{
	public const CONSUMING_INVOICE_TYPES = Facture::TYPE_STANDARD.','.Facture::TYPE_REPLACEMENT.','.Facture::TYPE_SITUATION;
	public const CONTROL_STATUSES = array('DepositControlUnpaid', 'DepositControlOutstanding', 'DepositControlCleared', 'DepositControlInconsistent');

	/** @var DoliDB Database handler */
	public $db;

	/** @var string Last error */
	public $error = '';

	/** @var stdClass[] Deposits on the current page */
	public $lines = array();

	/** @var int Number of matching deposits */
	public $num_total = 0;

	/** @var array<string,float> Amounts including tax on the current page */
	public $totals = array('received' => 0, 'applied' => 0, 'remaining' => 0);

	/**
	 * Constructor.
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Control a deposit without allocating its receipts to VAT rates or order lines.
	 * Credit notes cap the deposit; cash refunds reduce net receipts separately.
	 *
	 * @param float $invoiced Deposit including tax
	 * @param float $received Positive cash receipts including tax
	 * @param float $refunded Cash refunds including tax, expressed positively
	 * @param float $credited Credit notes on the deposit including tax, expressed positively
	 * @param float $applied Applications on dated, validated invoices including tax
	 * @return array{received:float,remaining:float,status:string}
	 */
	public static function calculate($invoiced, $received, $refunded, $credited, $applied)
	{
		$net = (float) price2num($received - $refunded, 'MT');
		$capacity = (float) price2num(max(0, $invoiced - $credited), 'MT');
		$available = min(max(0, $net), $capacity);
		$remaining = (float) price2num(max(0, $available - max(0, $applied)), 'MT');
		$status = $remaining > 0 ? 'DepositControlOutstanding' : 'DepositControlCleared';
		if ($net < 0 || (float) price2num($credited - $invoiced, 'MT') > 0 || $net > $capacity
			|| (float) price2num($applied - $available, 'MT') > 0 || $applied < 0) {
			$status = 'DepositControlInconsistent';
		} elseif ($received <= 0 && $capacity > 0) {
			$status = 'DepositControlUnpaid';
		}
		return array('received' => $net, 'remaining' => $remaining, 'status' => $status);
	}

	/**
	 * Fetch deposits issued by the cutoff, with independent aggregates to avoid multiplication.
	 * Accounting reports stay in the source entity, like the native sales journal.
	 *
	 * @param User $user Actor whose native accounting and commercial access is enforced
	 * @param int $date_cutoff Cutoff timestamp (end of the selected server calendar day)
	 * @param array<string,mixed> $filter Untrusted column text and server timestamps, reduced to typed maps below
	 * @param int $limit Maximum number of deposits
	 * @param int $offset Offset
	 * @param string $sortfield Sort column
	 * @param string $sortorder Sort direction
	 * @return int Number of fetched deposits, or -1 on error
	 */
	public function fetchAll($user, $date_cutoff, $filter = array(), $limit = 100, $offset = 0, $sortfield = 'f.datef', $sortorder = 'ASC')
	{
		global $langs;

		$this->lines = array();
		$this->num_total = 0;
		$this->totals = array('received' => 0, 'applied' => 0, 'remaining' => 0);
		$this->error = '';
		if (!JpsunCustomerDepositCompatibility::isAvailable() || $user->socid > 0
			|| !((isModEnabled('accounting') && $user->hasRight('accounting', 'comptarapport', 'lire'))
				|| (isModEnabled('comptabilite') && $user->hasRight('compta', 'resultat', 'lire')))) {
			$this->error = $langs->trans('NotEnoughPermissions');
			return -1;
		}
		$textfilters = array();
		$datefilters = array();
		$depositid = $filter['deposit_id'] ?? 0;
		if (!is_int($depositid) || $depositid < 0) {
			$this->error = $langs->trans('ErrorWrongValueForParameterX', 'deposit_id');
			return -1;
		}
		foreach (array('ref', 'thirdparty', 'status', 'control_status', 'invoiced', 'received', 'refunds', 'credited', 'applied', 'remaining', 'applications', 'orders') as $key) {
			$value = $filter[$key] ?? '';
			if (!is_string($value)) {
				$this->error = $langs->trans('ErrorWrongValueForParameterX', $key);
				return -1;
			}
			$textfilters[$key] = $value;
		}
		foreach (array('invoice_start', 'invoice_end', 'payment_start', 'payment_end') as $key) {
			$value = $filter[$key] ?? 0;
			if (!is_int($value)) {
				$this->error = $langs->trans('ErrorWrongValueForParameterX', $key);
				return -1;
			}
			$datefilters[$key] = $value;
		}
		$filter = $textfilters;
		foreach (array('invoice', 'payment') as $prefix) {
			if (!empty($datefilters[$prefix.'_start']) && !empty($datefilters[$prefix.'_end'])
				&& dol_get_first_hour($datefilters[$prefix.'_start']) > dol_get_last_hour($datefilters[$prefix.'_end'])) {
				$this->error = $langs->trans('ErrorWrongValueForParameterX', $prefix);
				return -1;
			}
		}
		if (isset($filter['control_status']) && $filter['control_status'] !== ''
			&& !in_array($filter['control_status'], self::CONTROL_STATUSES, true)) {
			$this->error = $langs->trans('ErrorWrongValueForParameterX', 'control_status');
			return -1;
		}
		if (isset($filter['orders']) && $filter['orders'] !== ''
			&& (!isModEnabled('order') || !$user->hasRight('commande', 'lire'))) {
			$this->error = $langs->trans('NotEnoughPermissions');
			return -1;
		}
		$cutoff = $this->db->idate(dol_get_last_hour($date_cutoff));
		$entities = getEntity('invoice', 0);
		$sourceidcondition = $depositid > 0 ? ' AND source.rowid = '.$depositid : '';
		// Native refunds are negative payments on either the deposit or its credit notes.
		$sqlpayments = 'SELECT source.rowid AS fk_facture, SUM(CASE WHEN paid.type = '.Facture::TYPE_DEPOSIT.' AND pf.amount > 0 THEN pf.amount ELSE 0 END) AS receipts,';
		$sqlpayments .= ' SUM(CASE WHEN pf.amount < 0 THEN -pf.amount ELSE 0 END) AS refunds, MAX(p.datep) AS last_payment';
		$sqlpayments .= ' FROM '.$this->db->prefix().'paiement_facture AS pf';
		$sqlpayments .= ' INNER JOIN '.$this->db->prefix().'paiement AS p ON p.rowid = pf.fk_paiement';
		$sqlpayments .= ' INNER JOIN '.$this->db->prefix().'facture AS paid ON paid.rowid = pf.fk_facture';
		$sqlpayments .= ' INNER JOIN '.$this->db->prefix().'facture AS source ON source.rowid = CASE WHEN paid.type = '.Facture::TYPE_CREDIT_NOTE.' THEN paid.fk_facture_source ELSE paid.rowid END';
		$sqlpayments .= ' WHERE source.type = '.Facture::TYPE_DEPOSIT.' AND source.entity IN ('.$this->db->sanitize($entities).')';
		$sqlpayments .= ' AND p.entity = source.entity AND paid.entity = source.entity AND paid.fk_soc = source.fk_soc';
		$sqlpayments .= " AND p.datep <= '".$this->db->escape($cutoff)."'";
		$sqlpayments .= ' AND (paid.type = '.Facture::TYPE_DEPOSIT.' OR (paid.type = '.Facture::TYPE_CREDIT_NOTE;
		$sqlpayments .= ' AND paid.fk_statut IN ('.Facture::STATUS_VALIDATED.','.Facture::STATUS_CLOSED.')';
		$sqlpayments .= " AND paid.datef <= '".$this->db->escape($cutoff)."' AND (paid.date_valid IS NULL OR paid.date_valid <= '".$this->db->escape($cutoff)."')))";
		$sqlpayments .= $sourceidcondition.' GROUP BY source.rowid';

		$sqlapplications = 'SELECT re.fk_facture_source, SUM(re.amount_ttc) AS applied';
		$sqlapplications .= ' FROM '.$this->db->prefix().'societe_remise_except AS re';
		$sqlapplications .= ' LEFT JOIN '.$this->db->prefix().'facturedet AS usedline ON usedline.rowid = re.fk_facture_line';
		$sqlapplications .= ' INNER JOIN '.$this->db->prefix().'facture AS usedinvoice ON usedinvoice.rowid = COALESCE(usedline.fk_facture, re.fk_facture)';
		$sqlapplications .= ' INNER JOIN '.$this->db->prefix().'facture AS source ON source.rowid = re.fk_facture_source';
		$sqlapplications .= ' WHERE re.discount_type = 0 AND re.entity = source.entity AND usedinvoice.entity = source.entity';
		$sqlapplications .= ' AND usedinvoice.fk_soc = source.fk_soc AND usedinvoice.entity IN ('.$this->db->sanitize($entities).')';
		$sqlapplications .= ' AND usedinvoice.fk_statut IN ('.Facture::STATUS_VALIDATED.','.Facture::STATUS_CLOSED.')';
		$sqlapplications .= " AND usedinvoice.datef <= '".$this->db->escape($cutoff)."'";
		$sqlapplications .= " AND (usedinvoice.date_valid IS NULL OR usedinvoice.date_valid <= '".$this->db->escape($cutoff)."')";
		$sqlapplications .= $sourceidcondition.' GROUP BY re.fk_facture_source';

		$sqlcredits = 'SELECT cn.fk_facture_source, SUM(ABS(cn.total_ttc)) AS credited';
		$sqlcredits .= ' FROM '.$this->db->prefix().'facture AS cn';
		$sqlcredits .= ' INNER JOIN '.$this->db->prefix().'facture AS source ON source.rowid = cn.fk_facture_source';
		$sqlcredits .= ' WHERE cn.type = '.Facture::TYPE_CREDIT_NOTE.' AND cn.entity IN ('.$this->db->sanitize($entities).')';
		$sqlcredits .= ' AND cn.entity = source.entity AND cn.fk_soc = source.fk_soc';
		$sqlcredits .= ' AND cn.fk_statut IN ('.Facture::STATUS_VALIDATED.','.Facture::STATUS_CLOSED.')';
		$sqlcredits .= " AND cn.datef <= '".$this->db->escape($cutoff)."' AND (cn.date_valid IS NULL OR cn.date_valid <= '".$this->db->escape($cutoff)."')";
		$sqlcredits .= $sourceidcondition.' GROUP BY cn.fk_facture_source';

		// Mirror calculate() at SQL filtering time, before counting or paginating.
		// Exact arithmetic at the native monetary column scale avoids DOUBLE tie rounding.
		$totalprecision = getDolGlobalInt('MAIN_MAX_DECIMALS_TOT');
		$receipts = 'COALESCE(pay.receipts, 0)';
		$refunds = 'COALESCE(pay.refunds, 0)';
		$sqlnet = 'ROUND(CAST('.$receipts.' AS DECIMAL(65,8)) - CAST('.$refunds.' AS DECIMAL(65,8)), '.$totalprecision.')';
		$sqlcapacity = 'ROUND(GREATEST(0, CAST(f.total_ttc AS DECIMAL(65,8)) - CAST(COALESCE(credit.credited, 0) AS DECIMAL(65,8))), '.$totalprecision.')';
		$sqlremaining = 'ROUND(GREATEST(0, LEAST(GREATEST(0, '.$sqlnet.'), '.$sqlcapacity.') - GREATEST(0, CAST(COALESCE(used.applied, 0) AS DECIMAL(65,8)))), '.$totalprecision.')';
		$sqlfrom = ' FROM '.$this->db->prefix().'facture AS f';
		$sqlfrom .= ' INNER JOIN '.$this->db->prefix().'societe AS s ON s.rowid = f.fk_soc';
		$sqlfrom .= ' LEFT JOIN ('.$sqlpayments.') AS pay ON pay.fk_facture = f.rowid';
		$sqlfrom .= ' LEFT JOIN ('.$sqlapplications.') AS used ON used.fk_facture_source = f.rowid';
		$sqlfrom .= ' LEFT JOIN ('.$sqlcredits.') AS credit ON credit.fk_facture_source = f.rowid';
		$sqlfrom .= ' WHERE f.entity IN ('.$this->db->sanitize($entities).') AND f.type = '.Facture::TYPE_DEPOSIT;
		// Keep abandoned deposits for review instead of silently losing an outstanding receipt.
		$sqlfrom .= ' AND (f.fk_statut IN ('.Facture::STATUS_VALIDATED.','.Facture::STATUS_CLOSED.')';
		$sqlfrom .= ' OR (f.fk_statut > '.Facture::STATUS_CLOSED.' AND '.$receipts.' > 0))';
		$sqlfrom .= " AND f.datef <= '".$this->db->escape($cutoff)."'";
		$sqlfrom .= " AND (f.date_valid IS NULL OR f.date_valid <= '".$this->db->escape($cutoff)."')";
		if ($depositid > 0) {
			$sqlfrom .= ' AND f.rowid = '.$depositid;
		}
		if (isset($filter['ref']) && $filter['ref'] !== '') {
			$sqlfrom .= natural_search('f.ref', $filter['ref']);
		}
		if (isset($filter['thirdparty']) && $filter['thirdparty'] !== '') {
			$sqlfrom .= natural_search('s.nom', $filter['thirdparty']);
		}
		if (!$user->hasRight('societe', 'client', 'voir')) {
			$sqlfrom .= ' AND EXISTS (SELECT sc.fk_soc FROM '.$this->db->prefix().'societe_commerciaux AS sc';
			$sqlfrom .= ' WHERE sc.fk_soc = f.fk_soc AND sc.fk_user = '.((int) $user->id).')';
		}
		if (isset($filter['status']) && $filter['status'] == 'outstanding') {
			$sqlfrom .= ' AND '.$sqlremaining.' > 0';
		} elseif (isset($filter['status']) && $filter['status'] == 'cleared') {
			$sqlfrom .= ' AND '.$sqlremaining.' = 0';
		}
		$amountfields = array(
			'invoiced' => 'ROUND(CAST(f.total_ttc AS DECIMAL(65,8)), '.$totalprecision.')',
			'received' => $sqlnet,
			'refunds' => 'ROUND(CAST('.$refunds.' AS DECIMAL(65,8)), '.$totalprecision.')',
			'credited' => 'ROUND(CAST(COALESCE(credit.credited, 0) AS DECIMAL(65,8)), '.$totalprecision.')',
			'applied' => 'ROUND(CAST(COALESCE(used.applied, 0) AS DECIMAL(65,8)), '.$totalprecision.')',
			'remaining' => $sqlremaining,
		);
		$columnconditions = '';
		foreach ($amountfields as $key => $expression) {
			if (isset($filter[$key]) && $filter[$key] !== '') {
				// Keep the native numeric search syntax, rejecting malformed operators before SQL.
				if (preg_match('/(?:^|[|\s])[!<>=]+\s*(?:[|]|$)/', $filter[$key])) {
					$this->error = $langs->trans('ErrorWrongValueForParameterX', $key);
					return -1;
				}
				preg_match_all('/[!<>=]+/', $filter[$key], $operators);
				foreach ($operators[0] as $operator) {
					if (!in_array($operator, array('=', '<', '>', '<=', '>=', '!=', '<>'), true)) {
						$this->error = $langs->trans('ErrorWrongValueForParameterX', $key);
						return -1;
					}
				}
				$columnconditions .= natural_search('deposits.filter_'.$key, $filter[$key], 1);
			}
		}
		foreach (array('invoice' => 'f.datef', 'payment' => 'pay.last_payment') as $prefix => $column) {
			foreach (array('start' => '>=', 'end' => '<=') as $bound => $operator) {
				$key = $prefix.'_'.$bound;
				if (!empty($datefilters[$key])) {
					$date = $this->db->idate($bound === 'start' ? dol_get_first_hour($datefilters[$key]) : dol_get_last_hour($datefilters[$key]));
					// f.datef is a native DATE column; payment timestamps retain their time bounds.
					if ($prefix === 'invoice') {
						$date = substr($date, 0, 10);
					}
					$sqlfrom .= ' AND '.$column.' '.$operator." '".$this->db->escape($date)."'";
				}
			}
		}
		if (isset($filter['applications']) && $filter['applications'] !== '') {
			$sqlfrom .= ' AND (EXISTS (SELECT 1 FROM '.$this->db->prefix().'societe_remise_except AS re';
			$sqlfrom .= ' LEFT JOIN '.$this->db->prefix().'facturedet AS usedline ON usedline.rowid = re.fk_facture_line';
			$sqlfrom .= ' INNER JOIN '.$this->db->prefix().'facture AS target ON target.rowid = COALESCE(usedline.fk_facture, re.fk_facture)';
			$sqlfrom .= ' WHERE re.fk_facture_source = f.rowid AND re.discount_type = 0';
			$sqlfrom .= ' AND re.entity = f.entity AND target.entity = f.entity AND target.fk_soc = f.fk_soc';
			$sqlfrom .= natural_search('target.ref', $filter['applications']).')';
			$sqlfrom .= ' OR EXISTS (SELECT 1 FROM '.$this->db->prefix().'element_element AS ee';
			$sqlfrom .= ' INNER JOIN '.$this->db->prefix().'facture AS source ON source.rowid = ee.fk_target';
			$sqlfrom .= self::historicalInvoiceJoin($this->db->prefix());
			$sqlfrom .= ' WHERE ee.fk_target = f.rowid'.natural_search('target.ref', $filter['applications']).'))';
		}
		if (isset($filter['orders']) && $filter['orders'] !== '') {
			$sqlfrom .= ' AND EXISTS (SELECT 1 FROM '.$this->db->prefix().'element_element AS ee';
			$sqlfrom .= ' INNER JOIN '.$this->db->prefix().'commande AS c ON c.rowid = ee.fk_source';
			$sqlfrom .= " WHERE ee.sourcetype = 'commande' AND ee.targettype = 'facture' AND ee.fk_target = f.rowid";
			$sqlfrom .= ' AND c.entity IN ('.$this->db->sanitize(getEntity('commande')).') AND c.fk_soc = f.fk_soc';
			$sqlfrom .= " AND c.date_commande <= '".$this->db->escape($cutoff)."'";
			$sqlfrom .= natural_search('c.ref', $filter['orders']).')';
		}
		$statuscolumn = '';
		if (isset($filter['control_status']) && $filter['control_status'] !== '') {
			$available = 'LEAST(GREATEST(0, '.$sqlnet.'), '.$sqlcapacity.')';
			$inconsistent = $sqlnet.' < 0 OR '.$sqlnet.' > '.$sqlcapacity;
			$inconsistent .= ' OR ROUND(CAST(COALESCE(credit.credited, 0) AS DECIMAL(65,8)) - CAST(f.total_ttc AS DECIMAL(65,8)), '.$totalprecision.') > 0';
			$inconsistent .= ' OR ROUND(CAST(COALESCE(used.applied, 0) AS DECIMAL(65,8)) - '.$available.', '.$totalprecision.') > 0';
			$inconsistent .= ' OR COALESCE(used.applied, 0) < 0 OR f.fk_statut > '.Facture::STATUS_CLOSED;
			$inconsistent .= " OR COALESCE(CAST(f.date_valid AS CHAR), '') IN ('', '0')";
			$status = "CASE WHEN (".$inconsistent.") THEN 'DepositControlInconsistent'";
			$status .= " WHEN ".$receipts." <= 0 AND ".$sqlcapacity." > 0 THEN 'DepositControlUnpaid'";
			$status .= " WHEN ".$sqlremaining." > 0 THEN 'DepositControlOutstanding' ELSE 'DepositControlCleared' END";
			$statuscolumn = ', ('.$status.') AS filter_status';
			$columnconditions .= " AND deposits.filter_status = '".$this->db->escape($filter['control_status'])."'";
		}
		// Native numeric search sanitizes identifiers, so expose calculated values as real columns.
		$columns = 'f.rowid, f.ref, f.type, f.datef, f.date_valid, f.fk_statut, f.total_ttc, f.fk_soc, s.nom AS thirdparty_name,';
		$columns .= ' '.$receipts.' AS receipts, '.$refunds.' AS refunds, pay.last_payment, COALESCE(used.applied, 0) AS applied, COALESCE(credit.credited, 0) AS credited';
		foreach ($amountfields as $key => $expression) {
			$columns .= ', ('.$expression.') AS filter_'.$key;
		}
		$sqlfrom = ' FROM (SELECT '.$columns.$statuscolumn.$sqlfrom.') AS deposits WHERE 1 = 1'.$columnconditions;
		$resql = $this->db->query('SELECT COUNT(deposits.rowid) AS nb'.$sqlfrom);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$count = $this->db->fetch_object($resql);
		if (is_object($count)) {
			$this->num_total = (int) $count->nb;
		}
		$this->db->free($resql);
		$sql = 'SELECT deposits.rowid, deposits.ref, deposits.type, deposits.datef, deposits.date_valid, deposits.fk_statut,';
		$sql .= ' deposits.total_ttc, deposits.fk_soc, deposits.thirdparty_name, deposits.receipts, deposits.refunds, deposits.last_payment, deposits.applied, deposits.credited';
		$sql .= $sqlfrom;
		$sortcolumns = array('f.ref' => 'deposits.ref', 'f.datef' => 'deposits.datef', 's.nom' => 'deposits.thirdparty_name',
			'f.total_ttc' => 'deposits.total_ttc', 'pay.last_payment' => 'deposits.last_payment');
		$sql .= $this->db->order($sortcolumns[$sortfield] ?? 'deposits.datef', $sortorder === 'DESC' ? 'DESC' : 'ASC').', deposits.rowid ASC';
		$sql .= $this->db->plimit(max(1, $limit), max(0, $offset));
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		while (is_object($line = $this->db->fetch_object($resql))) {
			$line->datef = $this->db->jdate($line->datef);
			$line->last_payment = $line->last_payment === null ? '' : $this->db->jdate($line->last_payment);
			$line->calculation = self::calculate((float) $line->total_ttc, (float) $line->receipts, (float) $line->refunds, (float) $line->credited, (float) $line->applied);
			if ((int) $line->fk_statut > Facture::STATUS_CLOSED || empty($line->date_valid)) {
				$line->calculation['status'] = 'DepositControlInconsistent';
			}
			$line->applications = array();
			$line->orders = array();
			$this->totals['received'] += $line->calculation['received'];
			$this->totals['applied'] += (float) $line->applied;
			$this->totals['remaining'] += $line->calculation['remaining'];
			$this->lines[(int) $line->rowid] = $line;
		}
		$this->db->free($resql);
		if ($this->lines && $this->fetchEvidence($date_cutoff, isModEnabled('order') && $user->hasRight('commande', 'lire')) < 0) {
			// Incomplete evidence must never be presented as a complete control.
			$this->lines = array();
			$this->totals = array('received' => 0, 'applied' => 0, 'remaining' => 0);
			return -1;
		}
		foreach ($this->totals as $key => $amount) {
			$this->totals[$key] = (float) price2num($amount, 'MT');
		}
		return count($this->lines);
	}

	/**
	 * Batch-load applications, historical invoice links and directly linked orders.
	 * Current links are evidence, not an immutable history of deletions or status changes.
	 *
	 * @param int $date_cutoff Cutoff timestamp
	 * @param bool $withorders Whether the caller may read orders
	 * @return int 1 on success, -1 on error
	 */
	private function fetchEvidence($date_cutoff, $withorders)
	{
		$ids = implode(',', array_keys($this->lines));
		$sql = 'SELECT re.fk_facture_source, target.rowid AS rowid, target.ref, target.type, target.datef AS datef, target.date_valid, target.fk_statut, SUM(re.amount_ttc) AS amount, 0 AS historical';
		$sql .= ' FROM '.$this->db->prefix().'societe_remise_except AS re';
		$sql .= ' LEFT JOIN '.$this->db->prefix().'facturedet AS usedline ON usedline.rowid = re.fk_facture_line';
		$sql .= ' INNER JOIN '.$this->db->prefix().'facture AS target ON target.rowid = COALESCE(usedline.fk_facture, re.fk_facture)';
		$sql .= ' INNER JOIN '.$this->db->prefix().'facture AS source ON source.rowid = re.fk_facture_source';
		$sql .= ' WHERE re.fk_facture_source IN ('.$this->db->sanitize($ids).') AND re.discount_type = 0';
		$sql .= ' AND re.entity = source.entity AND target.entity = source.entity AND target.fk_soc = source.fk_soc';
		$sql .= ' GROUP BY re.fk_facture_source, target.rowid, target.ref, target.type, target.datef, target.date_valid, target.fk_statut';
		$sql .= ' UNION ALL SELECT DISTINCT ee.fk_target, target.rowid, target.ref, target.type, target.datef, target.date_valid, target.fk_statut, NULL, 1';
		$sql .= ' FROM '.$this->db->prefix().'element_element AS ee';
		$sql .= ' INNER JOIN '.$this->db->prefix().'facture AS source ON source.rowid = ee.fk_target';
		$sql .= self::historicalInvoiceJoin($this->db->prefix());
		$sql .= ' WHERE ee.fk_target IN ('.$this->db->sanitize($ids).')';
		$sql = 'SELECT evidence.* FROM ('.$sql.') AS evidence ORDER BY evidence.datef ASC, evidence.rowid ASC, evidence.historical ASC';
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$linkedapplications = array();
		while (is_object($application = $this->db->fetch_object($resql))) {
			$depositid = (int) $application->fk_facture_source;
			$invoiceid = (int) $application->rowid;
			if (isset($linkedapplications[$depositid][$invoiceid])) {
				continue;
			}
			$linkedapplications[$depositid][$invoiceid] = true;
			$application->datef = $this->db->jdate($application->datef);
			$validation = $this->db->jdate($application->date_valid);
			$application->at_cutoff = !(int) $application->historical && in_array((int) $application->fk_statut, array(Facture::STATUS_VALIDATED, Facture::STATUS_CLOSED), true)
				&& $application->datef && $application->datef <= dol_get_last_hour($date_cutoff)
				&& (!$validation || $validation <= dol_get_last_hour($date_cutoff));
			if (isset($this->lines[(int) $application->fk_facture_source])) {
				$this->lines[(int) $application->fk_facture_source]->applications[] = $application;
			}
		}
		$this->db->free($resql);
		if (!$withorders) {
			return 1;
		}
		$sql = 'SELECT DISTINCT ee.fk_target, c.rowid, c.ref, c.fk_statut';
		$sql .= ' FROM '.$this->db->prefix().'element_element AS ee';
		$sql .= ' INNER JOIN '.$this->db->prefix().'commande AS c ON c.rowid = ee.fk_source';
		$sql .= ' INNER JOIN '.$this->db->prefix().'facture AS f ON f.rowid = ee.fk_target';
		$sql .= " WHERE ee.sourcetype = 'commande' AND ee.targettype = 'facture' AND ee.fk_target IN (".$this->db->sanitize($ids).')';
		$sql .= ' AND c.entity IN ('.$this->db->sanitize(getEntity('commande')).') AND c.fk_soc = f.fk_soc';
		$sql .= " AND c.date_commande <= '".$this->db->escape($this->db->idate(dol_get_last_hour($date_cutoff)))."'";
		$sql .= $this->db->order('c.ref', 'ASC');
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		while (is_object($order = $this->db->fetch_object($resql))) {
			if (isset($this->lines[(int) $order->fk_target])) {
				$this->lines[(int) $order->fk_target]->orders[] = $order;
			}
		}
		$this->db->free($resql);
		return 1;
	}

	/**
	 * Native link with the consuming invoice as link origin and the deposit as link target.
	 *
	 * @param string $prefix Database prefix
	 * @return string SQL join using the existing ee and source aliases
	 */
	public static function historicalInvoiceJoin($prefix)
	{
		return ' INNER JOIN '.$prefix.'facture AS target ON target.rowid = ee.fk_source'
			." AND ee.sourcetype = 'facture' AND ee.targettype = 'facture'"
			.' AND target.entity = source.entity AND target.fk_soc = source.fk_soc'
			.' AND target.type IN ('.self::CONSUMING_INVOICE_TYPES.')';
	}
}
