<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    customerdeposits.php
 * \ingroup jpsun
 * \brief   Read-only customer deposit control at a cutoff date
 */

$res = 0;
if (is_file(__DIR__.'/../main.inc.php')) {
	$res = include __DIR__.'/../main.inc.php';
}
if (!$res && is_file(__DIR__.'/../../main.inc.php')) {
	$res = include __DIR__.'/../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}
require_once __DIR__.'/class/jpsuncustomerdepositreport.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/ajax.lib.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 * @var HookManager $hookmanager
 */

$langs->loadLangs(array('accountancy', 'bills', 'companies', 'orders', 'sendings', 'jpsun@jpsun'));

$doubleaccounting = isModEnabled('accounting') && $user->hasRight('accounting', 'comptarapport', 'lire');
$simpleaccounting = !$doubleaccounting && isModEnabled('comptabilite') && $user->hasRight('compta', 'resultat', 'lire');
if (!JpsunCustomerDepositCompatibility::isAvailable() || $user->socid > 0 || !($doubleaccounting || $simpleaccounting)) {
	accessforbidden();
}

$controlstatuses = JpsunCustomerDepositReport::CONTROL_STATUSES;
$date_cutoff = GETPOSTDATE('date_cutoff', 'getpost', 'tzserver');
$search_ref = GETPOST('search_ref', 'alphanohtml');
$search_thirdparty = GETPOST('search_thirdparty', 'alphanohtml');
$search_status = GETPOST('search_status', 'aZ');
if (!in_array($search_status, array('outstanding', 'cleared', 'all'))) {
	$search_status = 'all';
}
$search_amounts = array();
foreach (array('invoiced', 'received', 'refunds', 'credited', 'applied', 'remaining') as $key) {
	$search_amounts[$key] = GETPOST('search_'.$key, 'alphanohtml');
}
$search_dates = array(
	'invoice_start' => (int) GETPOSTDATE('search_invoice_start', 'getpost', 'tzserver'),
	'invoice_end' => (int) GETPOSTDATE('search_invoice_end', 'getpost', 'tzserver'),
	'payment_start' => (int) GETPOSTDATE('search_payment_start', 'getpost', 'tzserver'),
	'payment_end' => (int) GETPOSTDATE('search_payment_end', 'getpost', 'tzserver'),
);
$search_applications = GETPOST('search_applications', 'alphanohtml');
$search_orders = GETPOST('search_orders', 'alphanohtml');
$search_control_status = GETPOST('search_control_status', 'aZ');
if (!in_array($search_control_status, $controlstatuses, true)) {
	$search_control_status = '';
}
$limit = GETPOSTINT('limit') > 0 ? GETPOSTINT('limit') : $conf->liste_limit;
$page = max(0, GETPOSTISSET('pageplusone') ? GETPOSTINT('pageplusone') - 1 : GETPOSTINT('page'));
$sortfield = GETPOST('sortfield', 'aZ09comma');
$sortorder = dol_strtoupper(GETPOST('sortorder', 'aZ09comma')) === 'DESC' ? 'DESC' : 'ASC';
$contextpage = 'jpsuncustomerdepositcontrollist';
$action = GETPOST('action', 'aZ09');
$canassociate = $user->hasRight('facture', 'lire') && $user->hasRight('facture', 'creer');
$canassociateorder = $canassociate && isModEnabled('order') && $user->hasRight('commande', 'lire') && $user->hasRight('commande', 'creer');
$massaction = GETPOST('massaction', 'aZ09');
$associationtypes = array('associate_invoice' => 'facture', 'associate_order' => 'commande');
$preparingassociation = isset($associationtypes[$massaction]) && GETPOSTISSET('confirmmassaction');
$confirmingassociation = $action === 'confirm_deposit_association';
$associationtype = $preparingassociation ? $associationtypes[$massaction] : GETPOST('association_type', 'aZ');
if (($preparingassociation || $confirmingassociation)
	&& (!$canassociate || ($associationtype === 'commande' && !$canassociateorder)
		|| ($preparingassociation && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST')
		|| ($confirmingassociation && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && GETPOST('confirm', 'aZ') !== 'yes'))) {
	accessforbidden();
}
$hookmanager->initHooks(array('jpsuncustomerdepositlist'));
$arrayfields = array(
	'f.ref' => array('label' => 'Invoice', 'checked' => '1', 'position' => 10),
	'f.datef' => array('label' => 'DateInvoice', 'checked' => '1', 'position' => 20),
	's.nom' => array('label' => 'ThirdParty', 'checked' => '1', 'position' => 30),
	'f.total_ttc' => array('label' => 'DepositControlInvoiced', 'checked' => '1', 'position' => 40),
	'received' => array('label' => 'DepositControlReceived', 'checked' => '1', 'position' => 50),
	'refunds' => array('label' => 'DepositControlRefunded', 'checked' => '0', 'position' => 60),
	'credited' => array('label' => 'DepositControlCredited', 'checked' => '0', 'position' => 70),
	'pay.last_payment' => array('label' => 'DepositControlLastPayment', 'checked' => '0', 'position' => 80),
	'applied' => array('label' => 'DepositControlApplied', 'checked' => '1', 'position' => 90),
	'remaining' => array('label' => 'DepositControlRemaining', 'checked' => '1', 'position' => 100),
	'applications' => array('label' => 'DepositControlApplications', 'checked' => '1', 'position' => 110),
	'orders' => array('label' => 'DepositControlOrders', 'checked' => '1', 'position' => 120),
	'status' => array('label' => 'Status', 'checked' => '1', 'position' => 130),
);
if (!isModEnabled('order') || !$user->hasRight('commande', 'lire')) {
	unset($arrayfields['orders']);
}
if (!isset($arrayfields[$sortfield])) {
	$sortfield = 'f.datef';
}

/*
 * Actions
 */

include DOL_DOCUMENT_ROOT.'/core/actions_changeselectedfields.inc.php';

$report = new JpsunCustomerDepositReport($db);
$object = $report;
$reshook = $hookmanager->executeHooks('doActions', array(), $object, $action);
if ($reshook < 0) {
	setEventMessages($hookmanager->error, $hookmanager->errors, 'errors');
}

$clearfilters = GETPOSTISSET('button_removefilter_x') || GETPOSTISSET('button_removefilter.x') || GETPOSTISSET('button_removefilter');
if (GETPOSTISSET('button_search_x') || GETPOSTISSET('button_search.x') || GETPOSTISSET('button_search') || $clearfilters) {
	$page = 0;
}
if ($clearfilters) {
	$search_ref = '';
	$search_thirdparty = '';
	$search_status = 'all';
	$search_amounts = array_fill_keys(array_keys($search_amounts), '');
	$search_dates = array_fill_keys(array_keys($search_dates), 0);
	$search_applications = '';
	$search_orders = '';
	$search_control_status = '';
}

if (empty($date_cutoff)) {
	$now = dol_now();
	if ($doubleaccounting) {
		$sql = 'SELECT date_end FROM '.$db->prefix().'accounting_fiscalyear';
		$sql .= ' WHERE entity IN ('.$db->sanitize(getEntity('accounting_fiscalyear')).')';
		$sql .= " AND date_start <= '".$db->idate($now)."' AND date_end >= '".$db->idate($now)."'";
		$sql .= $db->order('date_end', 'ASC').$db->plimit(1);
		$resql = $db->query($sql);
		if ($resql) {
			$fiscalyear = $db->fetch_object($resql);
			if ($fiscalyear) {
				$date_cutoff = $db->jdate($fiscalyear->date_end);
			}
			$db->free($resql);
		}
	}
	if (empty($date_cutoff)) {
		$date_cutoff = $now;
	}
}

$dateparts = dol_getdate($date_cutoff);
$leftmenu = $simpleaccounting ? 'accountancy_report_customerdeposits' : 'accountancy_accountancy_report_customerdeposits';
$param = '&mainmenu=accountancy&leftmenu='.$leftmenu;
$param .= '&date_cutoffday='.$dateparts['mday'].'&date_cutoffmonth='.$dateparts['mon'].'&date_cutoffyear='.$dateparts['year'];
$param .= '&search_ref='.urlencode($search_ref).'&search_thirdparty='.urlencode($search_thirdparty).'&search_status='.urlencode($search_status);
foreach (array_merge($search_amounts, array('applications' => $search_applications, 'orders' => $search_orders, 'control_status' => $search_control_status)) as $key => $value) {
	$param .= '&search_'.$key.'='.urlencode($value);
}
foreach ($search_dates as $key => $value) {
	if ($value) {
		$parts = dol_getdate($value);
		$param .= '&search_'.$key.'day='.$parts['mday'].'&search_'.$key.'month='.$parts['mon'].'&search_'.$key.'year='.$parts['year'];
	}
}
if ($limit != $conf->liste_limit) {
	$param .= '&limit='.$limit;
}

$confirmurl = dol_buildpath('/jpsun/customerdeposits.php', 1).'?'.ltrim($param, '&').'&page='.$page.'&sortfield='.urlencode($sortfield).'&sortorder='.urlencode($sortorder);

$associationselection = array('lines' => array(), 'targets' => array(), 'error' => '');
$selecteddeposits = array();
$associationtarget = GETPOST('association_target', 'aZ09');
$associationline = GETPOSTINT('association_line');
$choosingline = GETPOSTINT('association_pick_line') === 1;
$historicalLines = array();
$blockedHistoricalLines = array();
$historical = $associationtype === 'facture' && strpos($associationtarget, 'facturehistory_') === 0;
if ($preparingassociation || ($confirmingassociation && GETPOST('confirm', 'aZ') === 'yes')) {
	if ($reshook < 0) {
		accessforbidden();
	}
	require_once __DIR__.'/class/jpsuncustomerdepositassociation.class.php';
	$association = new JpsunCustomerDepositAssociation($db);
	$submitteddeposits = GETPOST('association_deposits', 'intcomma');
	$deposits = $preparingassociation ? GETPOST('toselect', 'array:int') : explode(',', $submitteddeposits);
	$selecteddeposits = array_values(array_unique(array_map('intval', $deposits)));
	$error = '';
	$maxformassaction = getDolGlobalInt('MAIN_LIMIT_FOR_MASS_ACTIONS', 1000);
	if (count($selecteddeposits) > $maxformassaction) {
		setEventMessages($langs->trans('TooManyRecordForMassAction', $maxformassaction), null, 'errors');
		$selecteddeposits = array();
	} elseif (!$selecteddeposits || min($selecteddeposits) <= 0) {
		$error = 'DepositControlSelectDeposits';
	} elseif ($confirmingassociation && strpos($associationtarget, $associationtype.'_') !== 0 && !$historical) {
		$error = 'DepositControlInvalidAssociation';
	} elseif ($confirmingassociation && (!$historical || $choosingline)) {
		$error = $association->associate($user, $selecteddeposits, $associationtarget, $date_cutoff, $associationline);
		if ($error === '') {
			setEventMessages($langs->trans('DepositControlAssociationSaved'), null, 'mesgs');
			header('Location: '.$confirmurl, true, 303);
			exit;
		}
	}
	if ($selecteddeposits && min($selecteddeposits) > 0) {
		$associationselection = $association->getSelection($user, $selecteddeposits, $associationtype, $date_cutoff);
	}
	if ($confirmingassociation && $historical && in_array($error, array('', 'DepositControlHistoryLineMismatch', 'DepositControlSelectHistoryLine',
		'DepositControlHistoryLineOtherCredit', 'DepositControlHistoryLineUsedCredit'), true)) {
		if (!isset($associationselection['targets'][$associationtarget])) {
			$error = $associationselection['error'] ?: 'DepositControlInvalidAssociation';
		} else {
			$lineSelection = $association->getHistoricalLines((int) substr($associationtarget, strlen('facturehistory_')), $selecteddeposits[0]);
			if ($lineSelection === null) {
				$error = 'Error';
			} else {
				$historicalLines = $lineSelection['options'];
				$blockedHistoricalLines = $lineSelection['blocked'];
				if (!$historicalLines) {
					$error = $blockedHistoricalLines ? 'DepositControlHistoryBlockedLines' : 'DepositControlHistoryNoLine';
				}
			}
		}
	}
	$error = $error ?: $associationselection['error'];
	if ($error !== '') {
		setEventMessages($langs->trans($error), null, 'errors');
	}
}

$filter = array_merge(array('ref' => $search_ref, 'thirdparty' => $search_thirdparty, 'status' => $search_status,
	'applications' => $search_applications, 'orders' => $search_orders, 'control_status' => $search_control_status), $search_amounts, $search_dates);
$result = $reshook < 0 ? -1 : $report->fetchAll($user, $date_cutoff, $filter, $limit, $page * $limit, $sortfield, $sortorder);
if ($result < 0) {
	setEventMessages($report->error, null, 'errors');
}

/*
 * Views
 */

$form = new Form($db);
$invoice = new Facture($db);
$thirdparty = new Societe($db);
$orderobject = new Commande($db);
$title = $langs->trans('CustomerDepositControl');
$tooltipurl = dol_escape_htmltag(dol_buildpath('/jpsun/ajax/customerdeposits.php', 1)).'?deposit_tooltip=';
llxHeader('', $title, '', '', 0, 0, '', '', '', 'mod-accountancy page-customerdeposits');

if ($associationselection['targets']) {
	$targetlabel = $langs->trans($associationtype === 'commande' ? 'Order' : 'DepositControlConsumingInvoice');
	$modaltitle = $langs->transnoentities($associationtype === 'commande' ? 'DepositControlAssociateOrder' : 'DepositControlAssociateInvoice');
	$targetoptions = $associationselection['targets'];
	$selectiontext = dol_escape_htmltag(implode(', ', array_column($associationselection['lines'], 'ref')));
	if ($associationtype === 'facture') {
		foreach ($targetoptions as $key => $ref) {
			$label = strpos($key, 'facturehistory_') === 0 ? 'DepositControlHistoricalMatch' : 'DepositControlApplyCredit';
			$targetoptions[$key] = $ref.' — '.$langs->transnoentities($label);
		}
	}
	if ($historicalLines) {
		$modaltitle = $langs->transnoentities('DepositControlHistoricalMatch');
		$selectiontext .= ' — '.dol_escape_htmltag($associationselection['targets'][$associationtarget]);
		$selectiontext .= '<div class="opacitymedium">'.$langs->trans('DepositControlHistorySelectHelp').'</div>';
	}
	if ($blockedHistoricalLines) {
		$selectiontext .= '<div class="opacitymedium">'.implode('<br>', array_map('dol_escape_htmltag', $blockedHistoricalLines)).'</div>';
	}
	$formquestion = array(
		'text' => $selectiontext,
		array('type' => 'hidden', 'name' => 'association_deposits', 'value' => implode(',', $selecteddeposits)),
		array('type' => 'hidden', 'name' => 'association_type', 'value' => $associationtype),
	);
	if ($historicalLines) {
		$formquestion[] = array('type' => 'hidden', 'name' => 'association_target', 'value' => $associationtarget);
		$formquestion[] = array('type' => 'hidden', 'name' => 'association_pick_line', 'value' => 1);
		$formquestion[] = array('type' => 'select', 'name' => 'association_line', 'label' => $langs->trans('Line'),
			'values' => $historicalLines, 'default' => -1, 'morecss' => 'minwidth200 maxwidth300');
	} else {
		$formquestion[] = array('type' => 'select', 'name' => 'association_target', 'label' => $targetlabel, 'values' => $targetoptions,
			'default' => $associationtarget, 'morecss' => 'minwidth200 maxwidth300');
	}
	print $form->formconfirm($confirmurl, $modaltitle, '', 'confirm_deposit_association', $formquestion, 'yes', 1, 0, 500, 0, 'Confirm', 'Cancel');
}

$massactions = array();
if ($canassociate && $report->lines) {
	$massactions['associate_invoice'] = img_picto('', 'bill', 'class="pictofixedwidth"').$langs->trans('DepositControlAssociateInvoice');
	if ($canassociateorder) {
		$massactions['associate_order'] = img_picto('', 'order', 'class="pictofixedwidth"').$langs->trans('DepositControlAssociateOrder');
	}
}
$massactionbutton = $massactions ? $form->selectMassAction('', $massactions) : '';

print '<form method="POST" id="searchFormList" name="searchFormList" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'">';
print '<input type="hidden" name="mainmenu" value="accountancy">';
print '<input type="hidden" name="leftmenu" value="'.$leftmenu.'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="formfilteraction" id="formfilteraction" value="list">';
print '<input type="hidden" name="sortfield" value="'.dolPrintHTMLForAttribute($sortfield).'">';
print '<input type="hidden" name="sortorder" value="'.dolPrintHTMLForAttribute($sortorder).'">';
// Retain active filters when their columns are hidden through native preferences.
$columnsearches = array(
	'f.ref' => array('search_ref' => $search_ref),
	's.nom' => array('search_thirdparty' => $search_thirdparty),
	'applications' => array('search_applications' => $search_applications),
	'orders' => array('search_orders' => $search_orders),
	'status' => array('search_control_status' => $search_control_status),
);
foreach ($search_amounts as $key => $value) {
	$columnsearches[$key === 'invoiced' ? 'f.total_ttc' : $key] = array('search_'.$key => $value);
}
foreach ($search_dates as $key => $value) {
	if ($value) {
		$column = strpos($key, 'invoice_') === 0 ? 'f.datef' : 'pay.last_payment';
		$parts = dol_getdate($value);
		$columnsearches[$column]['search_'.$key.'day'] = (string) $parts['mday'];
		$columnsearches[$column]['search_'.$key.'month'] = (string) $parts['mon'];
		$columnsearches[$column]['search_'.$key.'year'] = (string) $parts['year'];
	}
}
foreach ($columnsearches as $column => $values) {
	if (empty($arrayfields[$column]['checked'])) {
		foreach ($values as $name => $value) {
			print '<input type="hidden" name="'.$name.'" value="'.dolPrintHTMLForAttribute($value).'">';
		}
	}
}
// The native pager expects the equivalent of an extra fetched row when a next page exists.
$numnavigation = $result >= 0 && $report->num_total > ($page + 1) * $limit ? $limit + 1 : $result;
print_barre_liste($title, $page, $_SERVER['PHP_SELF'], $param, $sortfield, $sortorder, $massactionbutton, $numnavigation, $report->num_total, 'accountancy', 0, '', '', $limit, 0, 0, 1);
print '<div class="opacitymedium marginbottomonly">'.$langs->trans('DepositControlDescription').'</div>';
print '<div class="warning">'.$langs->trans('DepositControlHistoryWarning').'</div>';
print '<div class="liste_titre liste_titre_bydiv centpercent">';
print '<div class="divsearchfield">'.$langs->trans('DepositControlCutoffDate').': ';
print $form->selectDate($date_cutoff, 'date_cutoff', 0, 0, 0, '', 1, 0, 0, '', '', '', '', 1, '', '', 'tzserver');
print '</div>';
print '<div class="divsearchfield"><label for="search_status">'.$langs->trans('DepositControlRemaining').'</label> ';
print $form->selectarray('search_status', array('all' => $langs->trans('All'), 'outstanding' => $langs->trans('DepositControlOutstanding'), 'cleared' => $langs->trans('DepositControlCleared')), $search_status, 0, 0, 0, '', 0, 0, 0, '', 'maxwidth200');
print ajax_combobox('search_status');
print '</div>';
print '</div>';

$selectedfields = $form->multiSelectArrayWithCheckbox('selectedfields', $arrayfields, $contextpage, $conf->main_checkbox_left_column);
if ($massactionbutton) {
	$selectedfields .= $form->showCheckAddButtons('checkforselect', 1);
}
$colspan = 1;
foreach ($arrayfields as $field) {
	if (!empty($field['checked'])) {
		$colspan++;
	}
}
print '<div class="div-table-responsive">';
print '<table class="liste listwithfilterbefore centpercent">';
print '<tr class="liste_titre_filter">';
if ($conf->main_checkbox_left_column) {
	print '<td class="liste_titre maxwidthsearch">'.$form->showFilterButtons('left').'</td>';
}
foreach ($arrayfields as $key => $field) {
	if (empty($field['checked'])) {
		continue;
	}
	print '<td class="liste_titre">';
	if ($key === 'f.ref') {
		print '<input class="flat maxwidth100" aria-label="'.dolPrintHTMLForAttribute($langs->transnoentities('Ref')).'" name="search_ref" value="'.dolPrintHTMLForAttribute($search_ref).'">';
	} elseif ($key === 's.nom') {
		print '<input class="flat maxwidth100" aria-label="'.dolPrintHTMLForAttribute($langs->transnoentities('ThirdParty')).'" name="search_thirdparty" value="'.dolPrintHTMLForAttribute($search_thirdparty).'">';
	} elseif (in_array($key, array('f.datef', 'pay.last_payment'), true)) {
		$prefix = $key === 'f.datef' ? 'invoice' : 'payment';
		foreach (array('start' => 'From', 'end' => 'To') as $bound => $label) {
			$datekey = $prefix.'_'.$bound;
			print '<div class="nowraponall">'.$langs->trans($label).' ';
			print $form->selectDate($search_dates[$datekey] ?: -1, 'search_'.$datekey, 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', '', 'tzserver');
			print '</div>';
		}
	} elseif (in_array($key, array('f.total_ttc', 'received', 'refunds', 'credited', 'applied', 'remaining'), true)) {
		$amountkey = $key === 'f.total_ttc' ? 'invoiced' : $key;
		print '<input class="flat maxwidth75 right" name="search_'.$amountkey.'" value="'.dolPrintHTMLForAttribute($search_amounts[$amountkey]).'"';
		print ' aria-label="'.dolPrintHTMLForAttribute($langs->transnoentities($field['label'])).'" title="'.dolPrintHTMLForAttribute($langs->transnoentities('DepositControlAmountFilterHelp')).'">';
	} elseif (in_array($key, array('applications', 'orders'), true)) {
		$value = $key === 'applications' ? $search_applications : $search_orders;
		print '<input class="flat maxwidth100" name="search_'.$key.'" value="'.dolPrintHTMLForAttribute($value).'"';
		print ' aria-label="'.dolPrintHTMLForAttribute($langs->transnoentities($field['label'])).'" placeholder="'.dolPrintHTMLForAttribute($langs->transnoentities('Ref')).'">';
	} elseif ($key === 'status') {
		$statusoptions = array('' => $langs->trans('All'));
		foreach ($controlstatuses as $status) {
			$statusoptions[$status] = $langs->trans($status);
		}
		print $form->selectarray('search_control_status', $statusoptions, $search_control_status, 0, 0, 0, '', 0, 0, 0, '', 'maxwidth200');
		print ajax_combobox('search_control_status');
	}
	print '</td>';
}
if (!$conf->main_checkbox_left_column) {
	print '<td class="liste_titre maxwidthsearch">'.$form->showFilterButtons().'</td>';
}
print '</tr>';
print '<tr class="liste_titre">';
if ($conf->main_checkbox_left_column) {
	print getTitleFieldOfList($selectedfields, 0, $_SERVER['PHP_SELF'], '', '', '', '', $sortfield, $sortorder, 'center maxwidthsearch');
}
foreach ($arrayfields as $key => $field) {
	if (!empty($field['checked'])) {
		if ($key === 'status') {
			$statuslabel = $langs->trans('Status');
			print '<th class="liste_titre">'.$statuslabel.' <a class="jpsun-deposit-status-help" href="'.$tooltipurl.'status" title="'.$statuslabel.'">'.img_help(1, 0).'</a></th>';
			continue;
		}
		$sortkey = strpos($key, '.') !== false ? $key : '';
		print_liste_field_titre($field['label'], $_SERVER['PHP_SELF'], $sortkey, '', $param, '', $sortfield, $sortorder, in_array($key, array('f.total_ttc', 'received', 'refunds', 'credited', 'applied', 'remaining')) ? 'right' : '');
	}
}
if (!$conf->main_checkbox_left_column) {
	print getTitleFieldOfList($selectedfields, 0, $_SERVER['PHP_SELF'], '', '', '', '', $sortfield, $sortorder, 'center maxwidthsearch');
}
print '</tr>';

foreach ($report->lines as $line) {
	$invoice->id = (int) $line->rowid;
	$invoice->ref = $line->ref;
	$invoice->type = (int) $line->type;
	$thirdparty->id = (int) $line->fk_soc;
	$thirdparty->name = $line->thirdparty_name;
	print '<tr class="oddeven">';
	$selection = $massactionbutton ? '<input type="checkbox" class="flat checkforselect" id="cb'.(int) $line->rowid.'" name="toselect[]" value="'.(int) $line->rowid
		.'" aria-label="'.dolPrintHTMLForAttribute($langs->transnoentities('DepositControlSelectDeposit', $line->ref)).'"'
		.(in_array((int) $line->rowid, $selecteddeposits, true) ? ' checked' : '').'>' : '';
	if ($conf->main_checkbox_left_column) {
		print '<td class="center">'.$selection.'</td>';
	}
	foreach ($arrayfields as $key => $field) {
		if (empty($field['checked'])) {
			continue;
		}
		print '<td'.(in_array($key, array('f.total_ttc', 'received', 'refunds', 'credited', 'applied', 'remaining')) ? ' class="right nowraponall"' : '').'>';
		switch ($key) {
			case 'f.ref':
				print $user->hasRight('facture', 'lire') ? $invoice->getNomUrl(1, '', 0, 0, '', 1) : dolPrintLabel($line->ref);
				break;
			case 'f.datef':
				print dol_print_date($line->datef, 'day', 'tzserver');
				break;
			case 's.nom':
				print $user->hasRight('societe', 'lire') ? $thirdparty->getNomUrl(1, '', 0, 1, -1, 1) : dolPrintLabel($line->thirdparty_name);
				break;
			case 'f.total_ttc':
				print price($line->total_ttc);
				break;
			case 'received':
				print price($line->calculation['received']);
				break;
			case 'refunds':
			case 'credited':
			case 'applied':
				print price($line->{$key});
				break;
			case 'pay.last_payment':
				print dol_print_date($line->last_payment, 'day', 'tzserver');
				break;
			case 'remaining':
				print price($line->calculation['remaining']);
				break;
			case 'applications':
				foreach ($line->applications as $application) {
					$invoice->id = (int) $application->rowid;
					$invoice->ref = $application->ref;
					$invoice->type = (int) $application->type;
					print '<div class="nowraponall jpsun-deposit-application" data-tooltip-url="'.$tooltipurl.'application&amp;deposit_id='.(int) $line->rowid
						.'&amp;invoice_id='.$invoice->id.'&amp;cutoff='.(int) $date_cutoff.'">';
					print $user->hasRight('facture', 'lire') ? $invoice->getNomUrl(1, '', 0, 0, '', 1) : '<span tabindex="0">'.img_object('', $invoice->picto, 'class="paddingright"').dolPrintLabel($application->ref).'</span>';
					print '</div>';
				}
				if (!$line->applications) {
					print '<span class="opacitymedium">'.$langs->trans('NoneF').'</span>';
				}
				break;
			case 'orders':
				foreach ($line->orders as $order) {
					$orderobject->id = (int) $order->rowid;
					$orderobject->ref = $order->ref;
					$orderobject->status = (int) $order->fk_statut;
					$orderobject->statut = (int) $order->fk_statut;
					print '<div class="nowraponall">'.$orderobject->getNomUrl(1).'</div>';
				}
				if (!$line->orders) {
					print '<span class="opacitymedium">'.$langs->trans('NoneF').'</span>';
				}
				break;
			case 'status':
				print dolGetBadge($langs->trans($line->calculation['status']), '', $line->calculation['status'] === 'DepositControlCleared' ? 'secondary' : 'warning');
				break;
		}
		print '</td>';
	}
	if (!$conf->main_checkbox_left_column) {
		print '<td class="center">'.$selection.'</td>';
	}
	print '</tr>';
}
if (!$report->lines) {
	print '<tr class="oddeven"><td colspan="'.$colspan.'" class="opacitymedium">'.$langs->trans('NoRecordFound').'</td></tr>';
} else {
	print '<tr class="liste_total"><td colspan="'.$colspan.'" class="right">'.$langs->trans('DepositControlPageTotal', price($report->totals['received']), price($report->totals['applied']), price($report->totals['remaining'])).'</td></tr>';
}
print '</table></div></form>';

if (!empty($conf->use_javascript_ajax)) {
	print '<script nonce="'.getNonce().'" src="'.dol_buildpath('/jpsun/js/customerdeposits.js', 1).'"></script>';
}

llxFooter();
$db->close();
