<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    ajax/customerdeposits.php
 * \ingroup jpsun
 * \brief   Read-only customer deposit tooltips
 */

define('NOTOKENRENEWAL', 1);
define('NOREQUIREMENU', 1);
define('NOREQUIREHTML', 1);
define('NOHEADERNOFOOTER', 1);

$res = 0;
if (is_file(__DIR__.'/../../main.inc.php')) {
	$res = include __DIR__.'/../../main.inc.php';
}
if (!$res && is_file(__DIR__.'/../../../main.inc.php')) {
	$res = include __DIR__.'/../../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}
require_once __DIR__.'/../class/jpsuncustomerdepositreport.class.php';

/** @var DoliDB $db */
/** @var Translate $langs */
/** @var User $user */
$langs->loadLangs(array('bills', 'jpsun@jpsun'));

$doubleaccounting = isModEnabled('accounting') && $user->hasRight('accounting', 'comptarapport', 'lire');
$simpleaccounting = !$doubleaccounting && isModEnabled('comptabilite') && $user->hasRight('compta', 'resultat', 'lire');
if (!JpsunCustomerDepositCompatibility::isAvailable() || $user->socid > 0 || !($doubleaccounting || $simpleaccounting)) {
	accessforbidden();
}

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: private, no-store');
$tooltip = GETPOST('deposit_tooltip', 'aZ');
if ($tooltip === 'status') {
	foreach (JpsunCustomerDepositReport::CONTROL_STATUSES as $status) {
		print '<div><strong>'.$langs->trans($status).'</strong> — '.$langs->trans($status.'Help').'</div>';
	}
	return;
}
if ($tooltip === 'application') {
	$depositid = GETPOSTINT('deposit_id');
	$invoiceid = GETPOSTINT('invoice_id');
	$tooltipcutoff = GETPOSTINT('cutoff');
	if ($depositid > 0 && $invoiceid > 0 && $tooltipcutoff > 0) {
		$report = new JpsunCustomerDepositReport($db);
		if ($report->fetchAll($user, $tooltipcutoff, array('deposit_id' => $depositid), 1) > 0) {
			foreach ($report->lines[$depositid]->applications as $application) {
				if ((int) $application->rowid === $invoiceid) {
					print '<div>'.$langs->trans('DateInvoice').' '.dol_print_date($application->datef, 'day', 'tzserver').'</div>';
					if ((int) $application->historical) {
						print '<div>'.$langs->trans('DepositControlHistoricalHelp').'</div>';
					} else {
						print '<div>'.$langs->trans('DepositControlApplicationAmount').' '.price($application->amount).'</div>';
						print '<div>'.$langs->trans($application->at_cutoff ? 'DepositControlAppliedAtCutoff' : 'DepositControlNotAppliedAtCutoff').'</div>';
					}
					return;
				}
			}
		}
	}
	http_response_code(404);
	return;
}

http_response_code(404);
