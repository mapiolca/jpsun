<?php
/* <one line to give the program's name and a brief idea of what it does.>
 * Copyright (C) <year>  <name of author>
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
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

/**
 * \file    htdocs/modulebuilder/template/class/actions_mymodule.class.php
 * \ingroup mymodule
 * \brief   Example hook overload.
 *
 * Put detailed description here.
 */

/**
 * Class ActionsMyModule
 */
require_once __DIR__ . '/../backport/v19/core/class/commonhookactions.class.php';
require_once dirname(__DIR__) . '/lib/jpsun_delivery.lib.php';
require_once dirname(__DIR__) . '/lib/jpsun_pdf_signature.lib.php';
require_once __DIR__.'/jpsuncustomerdepositcompatibility.class.php';
require_once __DIR__.'/jpsundocumentmodeltranslations.class.php';
require_once __DIR__.'/jpsunsituationprogress.class.php';
require_once __DIR__.'/jpsunprojectdelegation.class.php';
class ActionsJpsun extends jpsun\RetroCompatCommonHookActions
{
    /**
     * @var DoliDB Database handler.
     */
    public $db;
    /**
     * @var string Error
     */
    public $error = '';
    /**
     * @var array Errors
     */
    public $errors = array();


    /**
     * @var array Hook results. Propagated to $hookmanager->resArray for later reuse
     */
    public $results = array();

    /**
     * @var string String displayed by executeHook() immediately after return
     */
    public $resprints;

	/**
	 * @var array list of elements linked to a project
	 * used for projet/element.php customisation
	 */
	public $listofreferent;

	public $forecastProfitedPrinted = false;


	/**
	 * Enhance only the situation history already authorized and loaded by the card.
	 * @param array<string,mixed> $parameters Hook metadata
	 * @param CommonObject $object Current invoice
	 * @param string $action Current action
	 * @param HookManager $hookmanager Native manager
	 * @return int Neutral: never replace the native action buttons
	 */
	public function addMoreActionsButtons($parameters, &$object, &$action, $hookmanager)
	{
		global $user, $langs, $db;
		if (!in_array('invoicecard', explode(':', $parameters['context'] ?? ''), true)
			|| !($object instanceof Facture) || (int) $object->id <= 0
			|| !JpsunSituationProgress::isGlobalAvailable() || !$user->hasRight('facture', 'lire')
			|| !getDolGlobalInt('INVOICE_USE_SITUATION') || !$object->situation_cycle_ref) {
			return 0;
		}
		// The native card has checked restrictedArea(), including commercial access.
		// Do not extend its scope: only the same customer, owner and cycle are accepted.
		$entities = explode(',', getEntity('invoice'));
		if (!in_array((string) (int) $object->entity, $entities, true)
			|| ($user->socid > 0 && (int) $user->socid !== (int) $object->socid)) {
			return 0;
		}
		$invoices = array_merge($object->tab_previous_situation_invoice, array($object), $object->tab_next_situation_invoice);
		$values = array();
		$langs->loadLangs(array('main', 'bills', 'jpsun@jpsun'));
		foreach ($invoices as $invoice) {
			if ((int) $invoice->id <= 0
				|| (int) $invoice->entity !== (int) $object->entity
				|| (int) $invoice->socid !== (int) $object->socid
				|| (int) $invoice->situation_cycle_ref !== (int) $object->situation_cycle_ref) {
				return 0;
			}
			$progress = JpsunSituationProgress::calculate($invoice);
			$values[(string) (int) $invoice->id] = $progress === null ? '–'
				: html_entity_decode(price($progress, 0, $langs, 1, getDolGlobalInt('MAIN_MAX_DECIMALS_TOT'), 'MT'), ENT_QUOTES, 'UTF-8').' %';
		}
		$totals = array();
		foreach (array(
			'current' => array_merge($object->tab_previous_situation_invoice, array($object)),
			'all' => $invoices,
		) as $scope => $scopeInvoices) {
			$progress = JpsunSituationProgress::calculateGlobal($scopeInvoices);
			$totals[$scope] = $progress === null ? '–'
				: html_entity_decode(price($progress, 0, $langs, 1, getDolGlobalInt('MAIN_MAX_DECIMALS_TOT'), 'MT'), ENT_QUOTES, 'UTF-8').' %';
		}
		$form = new Form($db);
		$config = array(
			'values' => (object) $values,
			'totals' => $totals,
			'nativeProgress' => method_exists('Facture', 'getSituationProgress'),
			'progressTitle' => $langs->transnoentities('Progress'),
			'path' => DOL_URL_ROOT.'/compta/facture/card.php',
			'situation' => $langs->transnoentities('Situation'),
			'amountHT' => $langs->transnoentities('AmountHT'),
			'amountTTC' => $langs->transnoentities('AmountTTC'),
			'header' => $form->textwithpicto($langs->trans('Progress'), $langs->trans('JpsunSituationWeightedProgressHelp')),
		);
		$json = json_encode($config, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
		if ($json === false) {
			return 0;
		}
		// Invoice cards do not print resPrint for addMoreActionsButtons.
		print '<script nonce="'.getNonce().'" src="'.dol_buildpath('/jpsun/js/situation_progress.js', 1).'"></script>'
			.'<script nonce="'.getNonce().'">if (typeof window.jpsunSituationProgress === "function") window.jpsunSituationProgress('.$json.');</script>';
		return 0;
	}


    /**
     * Constructor
     *
     *  @param		DoliDB		$db      Database handler
     */
    public function __construct($db)
    {
        $this->db = $db;
    }

	/** Translate existing native selector entries without changing model identifiers or activation.
	 * @param array{type?:string,list?:array<string|int,string>} $parameters Native model list (passed by reference inside the array)
	 * @param object|null $object Unused
	 * @param string $action Unused
	 * @param HookManager $hookmanager Native manager
	 * @return int
	 */
	public function getListOfModels($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;
		if (!JpsunDocumentModelTranslations::isDynamicSelectionAvailable()
			|| !isset($parameters['type'], $parameters['list'])) {
			return 0;
		}
		$names = JpsunDocumentModelTranslations::getNameKeys();
		if (!isset($names[$parameters['type']])) {
			return 0;
		}
		$langs->load('jpsun@jpsun');
		foreach ($names[$parameters['type']] as $identifier => $key) {
			if (array_key_exists($identifier, $parameters['list'])) {
				$parameters['list'][$identifier] = $langs->trans($key);
			}
		}
		return 0;
	}

	/** Add the illustration editor to the native document block.
	 * @param array<string,mixed> $parameters Hook metadata
	 * @param Propal $object Proposal
	 * @param string $action Current action
	 * @param HookManager $hookmanager Native manager
	 * @return int
	 */
	public function formBuilddocOptions($parameters, &$object, &$action, $hookmanager)
	{
		global $user, $langs, $conf;
		if (($parameters['modulepart'] ?? '') !== 'propal' || !is_object($object) || empty($object->id)
			|| !isModEnabled('jpsun') || !$user->hasRight('propal', 'creer') || !empty($user->socid)) {
			return 0;
		}
		if ((int) $object->entity !== (int) $conf->entity && isModEnabled('multicompany') && !$user->hasRight('multicompany', 'propal', 'write')) {
			return 0;
		}
		require_once __DIR__.'/jpsunproposalcover.class.php';
		$cover = new JpsunProposalCover($this->db);
		if (!$cover->isEnabled((int) $conf->entity)) {
			return 0;
		}
		$langs->load('jpsun@jpsun');
		$url = dol_buildpath('/jpsun/proposal_cover.php', 1).'?id='.(int) $object->id;
		$this->resprints = '<tr><td colspan="'.max(1, (int) ($parameters['colspan'] ?? 1)).'"><a class="button jpsun-cover-open" href="'.$url.'">'.$langs->trans('JpsunCoverAttach').'</a></td></tr>';
		$title = json_encode($langs->transnoentities('JpsunCoverIllustration'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
		$this->resprints .= '<script nonce="'.getNonce().'">
		jQuery(function ($) {
			$(document).off("click.jpsunCover", ".jpsun-cover-open").on("click.jpsunCover", ".jpsun-cover-open", function (event) {
				if (!$.fn.dialog) return;
				event.preventDefault();
				const link = this;
				if ($(link).data("loading")) return;
				$(link).data("loading", true);
				$.get(link.href).done(function (html) {
					const content = $("<div>").append($.parseHTML(html)).find("#jpsun-cover-editor");
					if (!content.length) { window.location.href = link.href; return; }
					content.appendTo(document.body).dialog({modal:true, title:'.$title.', width:Math.min(760, window.innerWidth - 32), maxHeight:window.innerHeight - 48, close:function () { $(this).dialog("destroy").remove(); }});
				}).fail(function () { window.location.href = link.href; }).always(function () { $(link).removeData("loading"); });
			});
		});</script>';
		return 0;
	}

	/**
	 * Insert the pre-v26 deposit control under the active native Reports branch.
	 *
	 * @param array{mainmenu?:string,currentcontext?:string} $parameters Hook metadata
	 * @param array<array<string,mixed>> $object Existing menu entries, including other modules
	 * @param string $action Current action
	 * @param HookManager $hookmanager Native manager
	 * @return int 1 to return the augmented menu, 0 when unchanged
	 */
	public function menuLeftMenuItems($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;

		$this->results = array();
		if (($parameters['mainmenu'] ?? '') !== 'accountancy'
			|| !JpsunCustomerDepositCompatibility::isAvailable() || $user->socid > 0) {
			return 0;
		}
		$doubleaccounting = isModEnabled('accounting') && $user->hasRight('accounting', 'comptarapport', 'lire');
		$simpleaccounting = !$doubleaccounting && isModEnabled('comptabilite') && $user->hasRight('compta', 'resultat', 'lire');
		if (!($doubleaccounting || $simpleaccounting)) {
			return 0;
		}
		$leftmenu = $simpleaccounting ? 'accountancy_report_customerdeposits' : 'accountancy_accountancy_report_customerdeposits';
		$activeleftmenu = GETPOST('leftmenu', 'aZ09');
		if ($activeleftmenu === '') {
			$activeleftmenu = (string) ($_SESSION['leftmenu'] ?? '');
		}
		$reportmenus = $simpleaccounting ? array('report', 'accountancy_report') : array('accountancy_report', 'accountancy_accountancy_report');
		if (!in_array($activeleftmenu, $reportmenus, true) && $activeleftmenu !== $leftmenu
			&& substr((string) ($_SERVER['PHP_SELF'] ?? ''), -strlen('/jpsun/customerdeposits.php')) !== '/jpsun/customerdeposits.php') {
			return 0;
		}

		$parent = null;
		$parentlevel = $simpleaccounting ? 0 : 1;
		foreach ($object as $index => $item) {
			$itemurl = (string) ($item['url'] ?? '');
			if (strpos($itemurl, '/customerdeposits.php') !== false) {
				// Keep native or previously inserted entries on patched pre-v26 instances.
				return 0;
			}
			if ((int) ($item['level'] ?? -1) === $parentlevel && !empty($item['enabled'])
				&& ($simpleaccounting ? strpos($itemurl, '/compta/resultat/index.php') === 0
					: preg_match('~^/accountancy/index\.php\?.*\bleftmenu=accountancy_(?:accountancy_)?report(?:&|$)~', $itemurl))) {
				$parent = $index;
			}
		}
		if ($parent === null) {
			return 0;
		}
		$langs->load('jpsun@jpsun');
		require_once DOL_DOCUMENT_ROOT.'/core/class/menu.class.php';
		$menu = new Menu();
		$url = '/jpsun/customerdeposits.php?mainmenu=accountancy&leftmenu='.$leftmenu;
		$menu->add($url, $langs->trans('CustomerDepositControl'), $parentlevel + 1, 1, '', 'accountancy', $leftmenu);
		$position = $parent + 1;
		while (isset($object[$position]) && (int) ($object[$position]['level'] ?? 0) > $parentlevel) {
			$position++;
		}
		$this->results = array_merge(array_slice($object, 0, $position), $menu->liste, array_slice($object, $position));
		return 1;
	}

	/**
	 * Add a bulk download control to native Dolibarr document pages.
	 *
	 * The core hook is executed before FormFile::list_of_documents() prints the
	 * native table, so this method prints an idempotent script and lets Dolibarr
	 * keep rendering the standard file list and document.php links.
	 *
	 * @param	array<string,mixed>	$parameters		Hook metadata
	 * @param	CommonObject		$object			Current object
	 * @param	string				$action			Current action
	 * @param	HookManager			$hookmanager	Hook manager
	 * @return	int									0 to keep standard rendering
	 */
	public function showFilesList($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;

		static $scriptPrinted = false;

		if ($scriptPrinted) {
			return 0;
		}

		if (basename((string) ($_SERVER['PHP_SELF'] ?? '')) !== 'document.php') {
			return 0;
		}

		$filearray = (isset($parameters['filearray']) && is_array($parameters['filearray'])) ? $parameters['filearray'] : array();
		if (empty($filearray)) {
			return 0;
		}

		$modulepart = isset($parameters['modulepart']) ? trim((string) $parameters['modulepart']) : '';
		if ($modulepart === '') {
			return 0;
		}

		$hasFiles = false;
		foreach ($filearray as $file) {
			if (is_array($file) && !empty($file['name']) && $file['name'] !== '.' && $file['name'] !== '..' && !preg_match('/\.meta$/i', (string) $file['name'])) {
				$hasFiles = true;
				break;
			}
		}
		if (!$hasFiles) {
			return 0;
		}

		$langs->load('jpsun@jpsun');

		$downloadEndpoint = dol_buildpath('/jpsun/document_download.php', 1);
		$downloadToken = newToken();
		$bulkDownloadButtonHtml = dolGetButtonTitle(
			$langs->transnoentities('JpsunDownloadSelectedDocuments'),
			'',
			'fa fa-download',
			'#',
			'',
			1,
			array(
				'attr' => array(
					'class' => 'jpsun-document-bulk-download-button',
					'data-jpsun-document-bulk-download-button' => '1',
				),
			)
		);

		$scriptPrinted = true;
		print '<script nonce="'.getNonce().'">
(function() {
	"use strict";

	var downloadEndpoint = "'.dol_escape_js($downloadEndpoint).'";
	var downloadToken = "'.dol_escape_js($downloadToken).'";
	var buttonLabel = "'.dol_escape_js($langs->transnoentities('JpsunDownloadSelectedDocuments')).'";
	var selectOneLabel = "'.dol_escape_js($langs->transnoentities('JpsunSelectDocumentForDownload')).'";
	var selectAllLabel = "'.dol_escape_js($langs->transnoentities('JpsunSelectAllDocumentsForDownload')).'";
	var downloadLabel = "'.dol_escape_js($langs->transnoentities('Download')).'";
	var bulkDownloadButtonHtml = "'.dol_escape_js($bulkDownloadButtonHtml).'";
	var lineDownloadIcon = "'.dol_escape_js(img_picto($langs->trans('Download'), 'download', 'class="paddingrightonly"')).'";

	function findNativeDownloadLink(row) {
		var links = row.querySelectorAll("a[href]");
		for (var i = 0; i < links.length; i++) {
			var href = links[i].getAttribute("href") || "";
			if (href.indexOf("document.php") === -1) {
				continue;
			}

			try {
				var url = new URL(href, window.location.href);
				var pathname = url.pathname.replace(/\\\\/g, "/");
				if (!/\\/document\\.php$/.test(pathname)) {
					continue;
				}
				if (!url.searchParams.has("modulepart") || !url.searchParams.has("file")) {
					continue;
				}
				return links[i];
			} catch (e) {
				continue;
			}
		}

		return null;
	}

	function findDocumentTitleRightCell(wrapper) {
		var node = wrapper;
		for (var i = 0; i < 8 && node; i++) {
			node = node.previousElementSibling;
			if (!node) {
				break;
			}
			if (!node.classList || !node.classList.contains("table-fiche-title") || !node.classList.contains("table-list-of-attached-files")) {
				continue;
			}

			var cell = node.querySelector("td.titre_right");
			if (cell) {
				return cell;
			}

			var row = node.querySelector("tr.toptitle");
			if (!row) {
				return null;
			}
			cell = document.createElement("td");
			cell.className = "nobordernopadding titre_right wordbreakimp right valignmiddle col-right";
			row.appendChild(cell);
			return cell;
		}

		return null;
	}

	function addHeaderCell(row, withSelectAll) {
		var cell = document.createElement(row.querySelector("th") ? "th" : "td");
		cell.className = "center nowraponall";
		if (withSelectAll) {
			var checkbox = document.createElement("input");
			checkbox.type = "checkbox";
			checkbox.className = "flat jpsun-document-download-select-all";
			checkbox.title = selectAllLabel;
			checkbox.setAttribute("aria-label", selectAllLabel);
			cell.appendChild(checkbox);
		}
		row.insertBefore(cell, row.firstChild);
		return cell;
	}

	function addFileCell(row) {
		var cell = document.createElement("td");
		cell.className = "center nowraponall jpsun-document-download-select-cell";

		var checkbox = document.createElement("input");
		checkbox.type = "checkbox";
		checkbox.className = "flat jpsun-document-download-checkbox";
		checkbox.title = selectOneLabel;
		checkbox.setAttribute("aria-label", selectOneLabel);

		cell.appendChild(checkbox);
		row.insertBefore(cell, row.firstChild);
		return checkbox;
	}

	function addEmptyCell(row) {
		var cell = document.createElement("td");
		cell.className = "center nowraponall";
		row.insertBefore(cell, row.firstChild);
	}

	function buildForcedDownloadUrl(link) {
		var nativeUrl = new URL(link.href, window.location.href);
		var url = new URL(downloadEndpoint, window.location.href);
		url.searchParams.set("mode", "file");
		url.searchParams.set("modulepart", nativeUrl.searchParams.get("modulepart") || "");
		url.searchParams.set("file", nativeUrl.searchParams.get("file") || "");
		if (nativeUrl.searchParams.has("entity")) {
			url.searchParams.set("entity", nativeUrl.searchParams.get("entity") || "");
		}
		return url.toString();
	}

	function addLineDownloadButton(row, link) {
		var actionCell = row.querySelector("td.actionbuttons") || row.lastElementChild;
		if (!actionCell || actionCell.querySelector(".jpsun-document-line-download")) {
			return;
		}

		var downloadLink = document.createElement("a");
		downloadLink.className = "reposition paddingright marginleftonly jpsun-document-line-download";
		downloadLink.href = buildForcedDownloadUrl(link);
		downloadLink.title = downloadLabel;
		downloadLink.setAttribute("aria-label", downloadLabel);
		downloadLink.innerHTML = lineDownloadIcon;

		var editLink = actionCell.querySelector("a.editfilelink");
		var deleteLink = actionCell.querySelector("a.deletefilelink");
		if (editLink && editLink.nextSibling) {
			actionCell.insertBefore(downloadLink, editLink.nextSibling);
		} else if (editLink) {
			actionCell.appendChild(downloadLink);
		} else if (deleteLink) {
			actionCell.insertBefore(downloadLink, deleteLink);
		} else {
			actionCell.appendChild(downloadLink);
		}
	}

	function base64UrlEncode(value) {
		return btoa(unescape(encodeURIComponent(value))).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/g, "");
	}

	function encodeDownloadItem(link) {
		var url = new URL(link.href, window.location.href);
		return base64UrlEncode(JSON.stringify({
			modulepart: url.searchParams.get("modulepart") || "",
			file: url.searchParams.get("file") || "",
			entity: url.searchParams.get("entity") || ""
		}));
	}

	function submitZipDownload(links) {
		var frameName = "jpsun-document-download-frame";
		var frame = document.querySelector("iframe[name=\"" + frameName + "\"]");
		if (!frame) {
			frame = document.createElement("iframe");
			frame.name = frameName;
			frame.style.display = "none";
			document.body.appendChild(frame);
		}

		var form = document.createElement("form");
		form.method = "post";
		form.action = downloadEndpoint + "?mode=zip";
		form.target = frameName;
		form.style.display = "none";

		var tokenInput = document.createElement("input");
		tokenInput.type = "hidden";
		tokenInput.name = "token";
		tokenInput.value = downloadToken;
		form.appendChild(tokenInput);

		links.forEach(function(link) {
			var itemInput = document.createElement("input");
			itemInput.type = "hidden";
			itemInput.name = "items[]";
			itemInput.value = encodeDownloadItem(link);
			form.appendChild(itemInput);
		});

		document.body.appendChild(form);
		form.submit();
		document.body.removeChild(form);
	}

	function createBulkDownloadButton() {
		var container = document.createElement("span");
		container.innerHTML = bulkDownloadButtonHtml;
		var button = container.firstElementChild;
		if (!button) {
			button = document.createElement("a");
			button.href = "#";
			button.className = "btnTitle jpsun-document-bulk-download-button";
			button.innerHTML = lineDownloadIcon;
		}
		button.setAttribute("aria-label", buttonLabel);
		return button;
	}

	function initTable(table) {
		if (table.getAttribute("data-jpsun-document-bulk-download") === "1") {
			return;
		}

		var rows = Array.prototype.slice.call(table.querySelectorAll("tr"));
		var fileRows = [];
		rows.forEach(function(row) {
			var link = findNativeDownloadLink(row);
			if (link) {
				fileRows.push(row);
			}
		});
		if (!fileRows.length) {
			return;
		}

		table.setAttribute("data-jpsun-document-bulk-download", "1");

		var headerRows = rows.filter(function(row) {
			return row.classList && row.classList.contains("liste_titre");
		});
		var mainHeaderRow = headerRows.length ? headerRows[headerRows.length - 1] : null;
		var selectAllCheckbox = null;

		rows.forEach(function(row) {
			var link = findNativeDownloadLink(row);
			if (link) {
				addFileCell(row);
				addLineDownloadButton(row, link);
			} else if (row.classList && row.classList.contains("liste_titre")) {
				var headerCell = addHeaderCell(row, row === mainHeaderRow);
				selectAllCheckbox = headerCell.querySelector(".jpsun-document-download-select-all") || selectAllCheckbox;
			} else {
				addEmptyCell(row);
			}
		});

		var wrapper = table.closest(".div-table-responsive-no-min") || table;
		var button = createBulkDownloadButton();

		var titleRightCell = findDocumentTitleRightCell(wrapper);
		if (titleRightCell) {
			titleRightCell.appendChild(button);
		} else if (wrapper.parentNode) {
			var toolbar = document.createElement("div");
			toolbar.className = "tabsAction jpsun-document-bulk-download-actions";
			toolbar.appendChild(button);
			wrapper.parentNode.insertBefore(toolbar, wrapper);
		}

		function getCheckboxes() {
			return Array.prototype.slice.call(table.querySelectorAll(".jpsun-document-download-checkbox"));
		}

		function getSelectedCheckboxes() {
			return getCheckboxes().filter(function(checkbox) {
				return checkbox.checked;
			});
		}

		function updateState() {
			var checkboxes = getCheckboxes();
			var selected = getSelectedCheckboxes();
			var label = selected.length > 0 ? buttonLabel + " (" + selected.length + ")" : buttonLabel;

			button.title = label;
			button.setAttribute("aria-label", label);
			button.setAttribute("aria-disabled", selected.length === 0 ? "true" : "false");
			button.classList.toggle("refused", selected.length === 0);

			if (selectAllCheckbox) {
				selectAllCheckbox.checked = checkboxes.length > 0 && selected.length === checkboxes.length;
				selectAllCheckbox.indeterminate = selected.length > 0 && selected.length < checkboxes.length;
			}
		}

		table.addEventListener("change", function(event) {
			if (event.target && event.target.classList.contains("jpsun-document-download-checkbox")) {
				updateState();
			}
		});

		if (selectAllCheckbox) {
			selectAllCheckbox.addEventListener("change", function() {
				getCheckboxes().forEach(function(checkbox) {
					checkbox.checked = selectAllCheckbox.checked;
				});
				updateState();
			});
		}

		button.addEventListener("click", function(event) {
			event.preventDefault();
			var links = [];
			getSelectedCheckboxes().forEach(function(checkbox) {
				var row = checkbox.closest("tr");
				var link = row ? findNativeDownloadLink(row) : null;
				if (link) {
					links.push(link);
				}
			});
			if (links.length > 0) {
				submitZipDownload(links);
			}
		});

		updateState();
	}

	function initBulkDownload() {
		Array.prototype.forEach.call(document.querySelectorAll("table#tablelines"), initTable);
	}

	if (document.readyState === "loading") {
		document.addEventListener("DOMContentLoaded", initBulkDownload);
	} else {
		initBulkDownload();
	}
})();
</script>';

		return 0;
	}

    /**
     * Overloading the doActions function : replacing the parent's function with the one below
     *
     * @param   array()         $parameters     Hook metadatas (context, etc...)
     * @param   CommonObject    $object         The object to process (an invoice if you are in invoice module, a propale in propale's module, etc...)
     * @param   string          $action         Current action (if set). Generally create or edit or null
     * @param   HookManager     $hookmanager    Hook manager propagated to allow calling another hook
     * @return  int                             < 0 on error, 0 on success, 1 to replace standard code
     */
    public function menuDropdownQuickaddItems($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user, $langs;

        $error = 0;

        //print_r($parameters);
        //echo "action: " . $action;
        //print_r($object);

        
        $this->results = array();
        $this->results[0] = array(
            "url"        => "/comm/action/card.php?action=create&mainmenu=agenda&leftmenu=agenda",
            "title"      => "AddEvent@agenda",               // ⚠️ format MODULE@FICHIER_LANG
            "name"       => "Event@agenda",               // idem
            "picto"      => "object_agenda",              // icône CSS
            "activation" => isModEnabled('agenda'),       // booléen pour affichage
            "position"   => 100                           // ordre
        );


        return 0;

    }


    public function formObjectOptions($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user, $langs;

        $error = 0; // Error counter

        $contexts = explode(':',$parameters['context']);

        if (in_array('invoicecard',$contexts)) { // do something only for the context 'somecontext1' or 'somecontext2'
            
/**         if( $object->type == Facture::TYPE_SITUATION && (float) DOL_VERSION < 8.0){
            // pour les factures de situations on selectionne le modèle crabe_btp par défaut
            ?>
            <script type="text/javascript">
            $(document).ready(function(){
                if($('#model option[val=crabe_btp]').length > 0)
                {
                    $('#model option').each(function(){
                        if($(this).val() == 'crabe_btp') {
                            $(this).attr('selected',true);
                        } else {
                            $(this).attr('selected',false);
                        }
                    });
                }
            });
            </script>
<?php
            }
**/
        }

    }

	/**
	 * Hook called before standard object actions.
	 *
	 * Used on proposal signature to require a delivery date or delay and optionally
	 * attach the proposal to an existing project before Dolibarr closes/signs
	 * it, so the auto-project trigger does not create a duplicate.
	 *
	 * @param	array		$parameters		Hook metadata
	 * @param	CommonObject	$object		Current object
	 * @param	string		$action		Current action
	 * @param	HookManager	$hookmanager	Hook manager
	 * @return	int					<0 on error, 0 on success
	 */
	public function doActions($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;

		$contexts = explode(':', $parameters['context']);
		if (!in_array('propalcard', $contexts, true)) {
			return 0;
		}
		if (!isModEnabled('project') || JpsunProjectDelegation::active() || !getDolGlobalInt('JPSUN_AUTOPROJECT_ON_PROPAL_SIGNED')) {
			return 0;
		}
		if (empty($object) || empty($object->id)) {
			return 0;
		}
		if ($action !== 'confirm_closeas') {
			return 0;
		}
		if (GETPOSTINT('statut') !== (int) $object::STATUS_SIGNED) {
			return 0;
		}
		if (GETPOST('cancel', 'alpha')) {
			return 0;
		}

		$langs->load('jpsun@jpsun');

		$propalAlreadyLinkedToProject = $this->propalAlreadyLinkedToProject($object);
		$availabilityId = jpsunGetPropalAvailabilityId($object);
		$deliveryDate = jpsunGetPropalDeliveryDate($object);

		if (GETPOSTINT('jpsun_autoproject_guard_confirmed')) {
			if ($deliveryDate <= 0) {
				if ($availabilityId <= 0) {
					$availabilityId = GETPOSTINT('jpsun_autoproject_availability_id');
					$result = $this->setPropalAvailabilityFromSignatureGuard($object, $availabilityId, $user, $langs);
					if ($result < 0) {
						return -1;
					}
				} elseif ($this->validatePropalAvailabilityDuration($availabilityId, $langs) < 0) {
					return -1;
				}
			}

			if ($propalAlreadyLinkedToProject || empty($object->socid)) {
				return 0;
			}

			$projects = $this->getCustomerProjectsForAutoProjectGuard((int) $object->socid, $user);
			if (empty($projects)) {
				return 0;
			}

			$choice = GETPOST('jpsun_autoproject_guard_choice', 'aZ09');
			if ($choice === 'new') {
				return 0;
			}
			if ($choice !== 'existing') {
				$this->error = $langs->trans('JpsunAutoProjectGuardInvalidChoice');
				$this->errors[] = $this->error;
				setEventMessages($this->error, null, 'errors');
				return -1;
			}

			$projectId = GETPOSTINT('jpsun_autoproject_existing_project_id');
			$project = $this->fetchAutoProjectGuardProject($projectId, (int) $object->socid, $user);
			if (!is_object($project) || empty($project->id)) {
				$this->error = $langs->trans('JpsunAutoProjectGuardInvalidProject');
				$this->errors[] = $this->error;
				setEventMessages($this->error, null, 'errors');
				return -1;
			}

			$result = $this->linkPropalToExistingProject($object, $project, $user, $langs);
			if ($result < 0) {
				setEventMessages($this->error, $this->errors, 'errors');
				return -1;
			}

			setEventMessages($langs->trans('JpsunAutoProjectGuardProjectLinked', $object->ref, $project->ref), null, 'mesgs');
			return 0;
		}

		if (GETPOST('confirm', 'alpha') !== 'yes') {
			return 0;
		}

		if ($deliveryDate <= 0 && $availabilityId > 0 && $this->validatePropalAvailabilityDuration($availabilityId, $langs) < 0) {
			return -1;
		}

		$needsAvailability = ($deliveryDate <= 0 && $availabilityId <= 0);
		$projects = (!$propalAlreadyLinkedToProject && !empty($object->socid) ? $this->getCustomerProjectsForAutoProjectGuard((int) $object->socid, $user) : array());
		if (!$needsAvailability && empty($projects)) {
			return 0;
		}

		$action = 'jpsun_autoproject_guard';
		return 1;
	}

	/**
	 * Hook called after Dolibarr built a confirmation modal.
	 *
	 * @param	array		$parameters		Hook metadata
	 * @param	CommonObject	$object		Current object
	 * @param	string		$action		Current action
	 * @param	HookManager	$hookmanager	Hook manager
	 * @return	int					0 to append, 1 to replace
	 */
	public function formConfirm($parameters, &$object, &$action, $hookmanager)
	{
		global $db, $form, $langs, $user;

		$contexts = explode(':', $parameters['context']);
		if (!in_array('propalcard', $contexts, true)) {
			return 0;
		}
		if (!isModEnabled('project') || JpsunProjectDelegation::active() || !getDolGlobalInt('JPSUN_AUTOPROJECT_ON_PROPAL_SIGNED')) {
			return 0;
		}
		if ($action !== 'jpsun_autoproject_guard') {
			return 0;
		}
		if (empty($object) || empty($object->id)) {
			return 0;
		}

		$needsAvailability = (jpsunGetPropalDeliveryDate($object) <= 0 && jpsunGetPropalAvailabilityId($object) <= 0);
		$projects = (!$this->propalAlreadyLinkedToProject($object) && !empty($object->socid) ? $this->getCustomerProjectsForAutoProjectGuard((int) $object->socid, $user) : array());
		if (!$needsAvailability && empty($projects)) {
			return 0;
		}
		if (!is_object($form)) {
			require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
			$form = new Form($db);
		}

		$langs->loadLangs(array('jpsun@jpsun', 'propal'));

		$formquestion = array();
		$this->addAutoProjectGuardHiddenFields($formquestion);
		if ($needsAvailability) {
			$formquestion[] = $this->buildAutoProjectDeliveryDelayQuestion();
		}
		if (!empty($projects)) {
			$formquestion[] = $this->buildAutoProjectGuardQuestion($projects);
			$formquestion[] = array('type' => 'onecolumn', 'value' => $this->buildAutoProjectGuardScript());
		}

		$this->resprints = $form->formconfirm(
			$_SERVER['PHP_SELF'].'?id='.$object->id,
			$langs->trans('JpsunAutoProjectSignatureGuardTitle'),
			$langs->trans('JpsunAutoProjectSignatureGuardConfirmText'),
			'confirm_closeas',
			$formquestion,
			'',
			1,
			($needsAvailability && !empty($projects) ? 430 : 340),
			700,
			0,
			$langs->trans('Yes'),
			$langs->trans('JpsunAutoProjectGuardCancelSignature')
		);
		return 1;
	}

	/**
	 * Build the required delivery delay row added to the signature guard modal.
	 *
	 * @return	array	Form question row
	 */
	private function buildAutoProjectDeliveryDelayQuestion()
	{
		global $form, $langs;

		ob_start();
		$form->selectAvailabilityDelay('', 'jpsun_autoproject_availability_id', '', 1, 'minwidth300 maxwidth500');
		$availabilitySelect = ob_get_clean();

		return array(
			'type' => 'other',
			'name' => 'jpsun_autoproject_availability_id',
			'label' => $langs->trans('JpsunAutoProjectDeliveryDelayLabel'),
			'value' => $availabilitySelect
		);
	}

	/**
	 * Save the delivery delay selected in the signature guard.
	 *
	 * @param	CommonObject	$object			Proposal object
	 * @param	int				$availabilityId	Availability id
	 * @param	User			$user			Current user
	 * @param	Translate		$langs			Language object
	 * @return	int								1 if OK, <0 if KO
	 */
	private function setPropalAvailabilityFromSignatureGuard(&$object, $availabilityId, $user, $langs)
	{
		$availabilityId = (int) $availabilityId;
		if ($this->validatePropalAvailabilityDuration($availabilityId, $langs) < 0) {
			return -1;
		}

		if (!method_exists($object, 'set_availability')) {
			$this->error = $langs->trans('JpsunAutoProjectDeliveryDelaySaveError');
			$this->errors[] = $this->error;
			setEventMessages($this->error, null, 'errors');
			return -1;
		}

		$result = $object->set_availability($user, $availabilityId);
		if ($result < 0) {
			$this->error = !empty($object->error) ? $object->error : $langs->trans('JpsunAutoProjectDeliveryDelaySaveError');
			$this->errors[] = $this->error;
			setEventMessages($this->error, $object->errors, 'errors');
			return -1;
		}

		$object->availability_id = $availabilityId;
		$object->fk_availability = $availabilityId;

		return 1;
	}

	/**
	 * Ensure the selected delivery delay can be used for project date calculation.
	 *
	 * @param	int			$availabilityId	Availability id
	 * @param	Translate	$langs			Language object
	 * @return	int							1 if OK, <0 if KO
	 */
	private function validatePropalAvailabilityDuration($availabilityId, $langs)
	{
		$availabilityId = (int) $availabilityId;
		if ($availabilityId <= 0) {
			$this->error = $langs->trans('JpsunAutoProjectDeliveryDelayRequired');
			$this->errors[] = $this->error;
			setEventMessages($this->error, null, 'errors');
			return -1;
		}

		$duration = jpsunGetAvailabilityDurationSpec($this->db, $availabilityId, $langs);
		if ($duration['result'] <= 0) {
			$label = trim(($duration['label'] ?? '').' '.($duration['code'] ?? ''));
			if ($label === '') {
				$label = (string) $availabilityId;
			}
			$this->error = $langs->trans('JpsunAutoProjectDeliveryDelayInvalid', $label);
			$this->errors[] = $this->error;
			setEventMessages($this->error, null, 'errors');
			return -1;
		}

		return 1;
	}

	/**
	 * Add the native close/signature values as hidden fields for the guard modal.
	 *
	 * @param	array		$formquestion	Form question array
	 * @return	void
	 */
	private function addAutoProjectGuardHiddenFields(&$formquestion)
	{
		$formquestion[] = array('type' => 'hidden', 'name' => 'statut', 'value' => (string) GETPOSTINT('statut'));
		$formquestion[] = array('type' => 'hidden', 'name' => 'note_private', 'value' => GETPOST('note_private', 'restricthtml'));
		$formquestion[] = array('type' => 'hidden', 'name' => 'jpsun_autoproject_guard_confirmed', 'value' => '1');

		foreach (array('generate_deposit', 'validate_generated_deposit') as $field) {
			if (isset($_POST[$field]) || isset($_GET[$field])) {
				$formquestion[] = array('type' => 'hidden', 'name' => $field, 'value' => '1');
			}
		}

		foreach (array('cond_reglement_id') as $field) {
			if (isset($_POST[$field]) || isset($_GET[$field])) {
				$formquestion[] = array('type' => 'hidden', 'name' => $field, 'value' => (string) GETPOSTINT($field));
			}
		}

		foreach (array(
			'datef',
			'datefday',
			'datefmonth',
			'datefyear',
			'datefhour',
			'datefmin',
			'date_pointoftax',
			'date_pointoftaxday',
			'date_pointoftaxmonth',
			'date_pointoftaxyear',
			'date_pointoftaxhour',
			'date_pointoftaxmin',
			'backtopage',
			'backtopageforcancel',
			'contextpage',
			'optioncss'
		) as $field) {
			if (isset($_POST[$field]) || isset($_GET[$field])) {
				$formquestion[] = array('type' => 'hidden', 'name' => $field, 'value' => GETPOST($field, 'alphanohtml'));
			}
		}
	}

	/**
	 * Build the auto-project guard row added to the second signature modal.
	 *
	 * @param	array	$projects	Eligible projects
	 * @return	array				Form question row
	 */
	private function buildAutoProjectGuardQuestion($projects)
	{
		global $form, $langs;

		$projectOptions = array();
		foreach ($projects as $project) {
			$projectOptions[(int) $project['id']] = $project['label'];
		}

		if (is_object($form) && method_exists($form, 'selectarray')) {
			$projectSelect = $form->selectarray(
				'jpsun_autoproject_existing_project_id',
				$projectOptions,
				'',
				0,
				0,
				0,
				'',
				0,
				0,
				0,
				'',
				'flat minwidth300 maxwidth500',
				1
			);
		} else {
			$projectSelect = '<select class="flat minwidth300 maxwidth500" name="jpsun_autoproject_existing_project_id" id="jpsun_autoproject_existing_project_id">';
			foreach ($projectOptions as $projectId => $projectLabel) {
				$projectSelect .= '<option value="'.((int) $projectId).'">'.dol_escape_htmltag($projectLabel).'</option>';
			}
			$projectSelect .= '</select>';
		}

		$html = '<div id="jpsun-autoproject-guard" class="jpsun-autoproject-guard">';
		$html .= '<div class="opacitymedium marginbottomonly">'.$langs->trans('JpsunAutoProjectGuardIntro').'</div>';
		$html .= '<div class="marginbottomonly"><label><input type="radio" name="jpsun_autoproject_guard_choice" value="existing" checked="checked"> '.$langs->trans('JpsunAutoProjectGuardUseExisting').'</label></div>';
		$html .= '<div class="marginleftonly marginbottomonly">'.$projectSelect.'</div>';
		$html .= '<div><label><input type="radio" name="jpsun_autoproject_guard_choice" value="new"> '.$langs->trans('JpsunAutoProjectGuardCreateNew').'</label></div>';
		$html .= '</div>';

		return array(
			'type' => 'other',
			'name' => 'jpsun_autoproject_guard_choice,jpsun_autoproject_existing_project_id',
			'label' => $langs->trans('JpsunAutoProjectGuardLabel'),
			'value' => $html
		);
	}

	/**
	 * Build Javascript for the guard confirmation modal.
	 *
	 * @return	string	HTML script
	 */
	private function buildAutoProjectGuardScript()
	{
		return '<script nonce="'.getNonce().'">
			(function() {
				function updateGuard() {
					var guard = document.getElementById("jpsun-autoproject-guard");
					if (!guard) return;
					var selectedChoice = guard.querySelector("input[name=jpsun_autoproject_guard_choice]:checked");
					var projectSelect = guard.querySelector("select[name=jpsun_autoproject_existing_project_id]");
					if (projectSelect) {
						projectSelect.disabled = !(selectedChoice && selectedChoice.value === "existing");
						if (typeof jQuery !== "undefined") {
							jQuery(projectSelect).trigger("change.select2");
						}
					}
				}
				function initGuard() {
					document.querySelectorAll("input[name=jpsun_autoproject_guard_choice]").forEach(function(input) {
						input.addEventListener("change", updateGuard);
					});
					updateGuard();
				}
				if (document.readyState === "loading") {
					document.addEventListener("DOMContentLoaded", initGuard);
				} else {
					initGuard();
				}
			})();
		</script>';
	}

	/**
	 * Check whether a proposal already has a project link.
	 *
	 * @param	CommonObject	$object	Proposal object
	 * @return	bool
	 */
	private function propalAlreadyLinkedToProject($object)
	{
		if (!empty($object->fk_projet) || !empty($object->fk_project)) {
			return true;
		}

		if (!method_exists($object, 'fetchObjectLinked')) {
			return false;
		}

		$element = !empty($object->element) ? $object->element : 'propal';
		$object->fetchObjectLinked((int) $object->id, $element, null, 'project', 'OR', 0, 'sourcetype', 0);
		return (!empty($object->linkedObjectsIds['project']) || !empty($object->linkedObjectsIds['projet']));
	}

	/**
	 * Fetch existing projects eligible for a proposal customer.
	 *
	 * @param	int		$socid	Thirdparty id
	 * @param	User	$user	Current user
	 * @return	array			Array of projects with id and label
	 */
	private function getCustomerProjectsForAutoProjectGuard($socid, $user)
	{
		global $db;

		$socid = (int) $socid;
		if ($socid <= 0) {
			return array();
		}

		dol_include_once('/projet/class/project.class.php');
		$projectStatic = new Project($db);
		$projectListFilter = '';
		if (!$user->hasRight('projet', 'all', 'lire')) {
			$projectsListId = $projectStatic->getProjectsAuthorizedForUser($user, 0, 1, 0);
			if (empty($projectsListId)) {
				return array();
			}
			$projectListFilter = " AND p.rowid IN (".$db->sanitize($projectsListId).")";
		}
		$allowProjectsWithoutThirdparty = getDolGlobalInt('JPSUN_AUTOPROJECT_GUARD_ALLOW_PROJECTS_WITHOUT_THIRDPARTY');

		$sql = "SELECT p.rowid, p.ref, p.title";
		$sql .= " FROM ".MAIN_DB_PREFIX."projet AS p";
		$sql .= " WHERE 1 = 1";
		if ($allowProjectsWithoutThirdparty) {
			$sql .= " AND (p.fk_soc = ".$socid." OR p.fk_soc IS NULL OR p.fk_soc = 0)";
		} else {
			$sql .= " AND p.fk_soc = ".$socid;
		}
		$sql .= " AND p.entity IN (".getEntity('project').")";
		$sql .= $projectListFilter;
		$sql .= " ORDER BY p.rowid DESC";

		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error: '.$db->lasterror(), LOG_ERR);
			return array();
		}

		$projects = array();
		while ($obj = $db->fetch_object($resql)) {
			$label = $obj->ref;
			if (!empty($obj->title)) {
				$label .= ' - '.$obj->title;
			}
			$projects[] = array(
				'id' => (int) $obj->rowid,
				'label' => $label
			);
		}

		return $projects;
	}

	/**
	 * Fetch and validate a project selected in the guard modal.
	 *
	 * @param	int		$projectId	Project id
	 * @param	int		$socid		Proposal thirdparty id
	 * @param	User	$user		Current user
	 * @return	Project|null
	 */
	private function fetchAutoProjectGuardProject($projectId, $socid, $user)
	{
		global $db;

		$projectId = (int) $projectId;
		if ($projectId <= 0) {
			return null;
		}

		$authorizedProjects = $this->getCustomerProjectsForAutoProjectGuard($socid, $user);
		$isAuthorized = false;
		foreach ($authorizedProjects as $projectData) {
			if ((int) $projectData['id'] === $projectId) {
				$isAuthorized = true;
				break;
			}
		}
		if (!$isAuthorized) {
			return null;
		}

		dol_include_once('/projet/class/project.class.php');
		$project = new Project($db);
		if ($project->fetch($projectId) <= 0) {
			return null;
		}

		return $project;
	}

	/**
	 * Link a proposal to an existing project.
	 *
	 * @param	CommonObject	$object		Proposal object
	 * @param	Project		$project	Project object
	 * @param	User		$user		Current user
	 * @param	Translate	$langs		Language object
	 * @return	int					1 if OK, <0 on error
	 */
	private function linkPropalToExistingProject(&$object, $project, $user, $langs)
	{
		$propalId = (int) $object->id;
		if ($propalId <= 0 || empty($project->id)) {
			$this->error = $langs->trans('JpsunAutoProjectGuardInvalidProject');
			$this->errors[] = $this->error;
			return -1;
		}

		$result = $project->update_element('propal', $propalId);
		if ($result < 0) {
			$this->error = $langs->trans('JpsunPropalSignedProjectLinkError', $object->ref, $propalId, $project->id);
			$this->errors[] = $this->error;
			dol_syslog(__METHOD__.' failed to set fk_projet on propal id='.$propalId.' project id='.$project->id.' : '.$project->error, LOG_ERR);
			return -1;
		}

		$object->fk_projet = $project->id;
		$object->fk_project = $project->id;

		$linkResult = $project->add_object_linked('propal', $propalId, $user);
		if ($linkResult < 0) {
			dol_syslog(__METHOD__.' add_object_linked warning for propal id='.$propalId.' project id='.$project->id.' : '.$project->error, LOG_WARNING);
		}

		return 1;
	}

    /**
     * Overloading the doActions function : replacing the parent's function with the one below
     *
     * @param   array()         $parameters     Hook metadatas (context, etc...)
     * @param   CommonObject    $object         The object to process (an invoice if you are in invoice module, a propale in propale's module, etc...)
     * @param   string          $action         Current action (if set). Generally create or edit or null
     * @param   HookManager     $hookmanager    Hook manager propagated to allow calling another hook
     * @return  int                             < 0 on error, 0 on success, 1 to replace standard code
     */
    public function doMassActions($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user, $langs, $db;

		$error = 0;
		$done = 0;
		$contexts = explode(':', $parameters['context']);
		$isCompatibleVersion = (int) DOL_VERSION < 25 && !JpsunProjectDelegation::active();
		$requestedAction = GETPOST('action', 'aZ09');
		$massactionFromHook = (isset($parameters['massaction']) && $parameters['massaction'] !== '' ? $parameters['massaction'] : '');
		$massactionFromRequest = GETPOST('massaction', 'aZ09');
		$toselect = GETPOST('toselect', 'array:int');
		if (empty($toselect)) {
			$toselectCsv = GETPOST('toselect', 'alphanohtml');
			if ($toselectCsv !== '') {
				$toselect = array_map('intval', explode(',', $toselectCsv));
			}
		}
		$allowedMassActions = array(
			'jpsun_cloturer_taches_projet',
			'jpsun_modifier_avancement_taches_projet',
			'jpsun_modifier_date_debut_taches_projet',
			'jpsun_modifier_echeance_taches_projet',
			'jpsun_modifier_charge_travail_prevue_taches_projet'
		);
		$massaction = '';
		if (in_array($requestedAction, $allowedMassActions, true)) {
			$massaction = $requestedAction;
		} elseif (in_array($massactionFromHook, $allowedMassActions, true)) {
			$massaction = $massactionFromHook;
		} elseif (in_array($massactionFromRequest, $allowedMassActions, true)) {
			$massaction = $massactionFromRequest;
		}

		if (!$isCompatibleVersion || (!in_array('tasklist', $contexts) && !in_array('projecttasklist', $contexts) && !in_array('projecttaskscard', $contexts))) {
			return 0;
		}

		if (!in_array($massaction, $allowedMassActions, true)) {
			return 0;
		}
		$langs->load('jpsun@jpsun');

		if (!$user->hasRight('projet', 'creer')) {
			setEventMessages($langs->trans('ErrorNotEnoughPermissions'), null, 'errors');
			return 0;
		}

		$toselect = array_unique(array_filter(array_map('intval', (array) $toselect)));
		if (empty($toselect)) {
			setEventMessages($langs->trans('NoRecordSelected'), null, 'warnings');
			return 0;
		}

		$tasksById = $this->getAuthorizedProjectTasks($toselect, $user, true);
		if (empty($tasksById)) {
			setEventMessages($langs->trans('NoRecordSelected'), null, 'warnings');
			return 0;
		}

		if ($massaction === 'jpsun_cloturer_taches_projet') {
			$sql = "UPDATE ".MAIN_DB_PREFIX."projet_task AS t";
			$sql .= " INNER JOIN ".MAIN_DB_PREFIX."projet AS p ON p.rowid = t.fk_projet";
			$sql .= " SET t.progress = 100, t.fk_statut = 3";
			$sql .= " WHERE t.rowid IN (".implode(',', array_keys($tasksById)).")";
			$sql .= " AND p.entity IN (".getEntity('project').")";

			$resql = $db->query($sql);
			if (!$resql) {
				setEventMessages($db->lasterror(), null, 'errors');
				return 0;
			}

			$done = (int) $db->affected_rows($resql);
			setEventMessages($langs->trans('JpsunMassActionProjectTasksClosed', $done), null, 'mesgs');
			$action = 'list';
			return $error < 0 ? -1 : 0;
		}

		if ($massaction === 'jpsun_modifier_avancement_taches_projet') {
			$this->errors = array();
			foreach ($tasksById as $taskId => $taskObject) {
				$progressRaw = GETPOST('jpsun_task_progress_'.$taskId, 'alphanohtml');
				if ($progressRaw === '' || !is_numeric($progressRaw)) {
					$error++;
					$this->errors[] = $langs->trans('JpsunMassActionInvalidProgressValue', $taskId);
					continue;
				}
				$progress = max(0, min(100, (int) $progressRaw));
				$taskStatus = ($progress >= 100 ? 3 : 1);
				$updateSql = "UPDATE ".MAIN_DB_PREFIX."projet_task";
				$updateSql .= " SET progress = ".((int) $progress).", fk_statut = ".((int) $taskStatus);
				$updateSql .= " WHERE rowid = ".((int) $taskId);
				$updateRes = $db->query($updateSql);
				if (!$updateRes) {
					$error++;
					$this->errors[] = $db->lasterror();
				} else {
					$done++;
				}
			}

			if ($error) {
				setEventMessages('', $this->errors, 'errors');
			}
			if ($done > 0) {
				setEventMessages($langs->trans('JpsunMassActionProjectTasksProgressUpdated', $done), null, 'mesgs');
			} elseif (!$error) {
				setEventMessages($langs->trans('NoRecordSelected'), null, 'warnings');
			}
			$action = 'list';
			return $error < 0 ? -1 : 0;
		}

		if ($massaction === 'jpsun_modifier_charge_travail_prevue_taches_projet') {
			$this->errors = array();
			foreach ($tasksById as $taskId => $taskObject) {
				$workloadRaw = GETPOST('jpsun_task_planned_workload_'.$taskId, 'alphanohtml');
				$workloadSeconds = $this->parsePlannedWorkloadToSeconds($workloadRaw);
				if ($workloadSeconds === null) {
					$error++;
					$this->errors[] = $langs->trans('JpsunMassActionInvalidPlannedWorkloadValue', $taskId);
					continue;
				}
				$updateSql = "UPDATE ".MAIN_DB_PREFIX."projet_task";
				$updateSql .= " SET planned_workload = ".((int) $workloadSeconds);
				$updateSql .= " WHERE rowid = ".((int) $taskId);
				$updateRes = $db->query($updateSql);
				if (!$updateRes) {
					$error++;
					$this->errors[] = $db->lasterror();
				} else {
					$done++;
				}
			}

			if ($error) {
				setEventMessages('', $this->errors, 'errors');
			}
			if ($done > 0) {
				setEventMessages($langs->trans('JpsunMassActionProjectTasksPlannedWorkloadUpdated', $done), null, 'mesgs');
			} elseif (!$error) {
				setEventMessages($langs->trans('NoRecordSelected'), null, 'warnings');
			}
			$action = 'list';
			return $error < 0 ? -1 : 0;
		}

		$globalTimestamp = 0;
		$globalDateDay = GETPOSTINT('jpsun_global_dateday');
		$globalDateMonth = GETPOSTINT('jpsun_global_datemonth');
		$globalDateYear = GETPOSTINT('jpsun_global_dateyear');
		if ($globalDateDay > 0 && $globalDateMonth > 0 && $globalDateYear > 0) {
			$globalTimestamp = dol_mktime(0, 0, 0, $globalDateMonth, $globalDateDay, $globalDateYear);
		}

		foreach ($tasksById as $taskId => $taskObject) {
			$setValues = array();
			$keepDuration = (GETPOSTINT('jpsun_keep_duration_'.$taskId) ? true : false);
			$taskTimestamp = 0;
			$taskDatetimeRaw = GETPOST('jpsun_task_datetime_'.$taskId, 'alphanohtml');
			if (!empty($taskDatetimeRaw)) {
				$taskTimestamp = (int) strtotime(str_replace('T', ' ', $taskDatetimeRaw));
			}
			if ($taskTimestamp <= 0 && $globalTimestamp > 0) {
				$taskTimestamp = $globalTimestamp;
			}
			if ($taskTimestamp <= 0) {
				$error++;
				$this->errors[] = $langs->trans('JpsunMassActionInvalidDateValue', $taskId);
				continue;
			}
			$oldStartTimestamp = !empty($taskObject->dateo) ? (int) $db->jdate($taskObject->dateo) : 0;
			$oldEndTimestamp = !empty($taskObject->datee) ? (int) $db->jdate($taskObject->datee) : 0;
			$durationSeconds = ($oldStartTimestamp > 0 && $oldEndTimestamp > 0 ? ($oldEndTimestamp - $oldStartTimestamp) : null);

			if ($massaction === 'jpsun_modifier_date_debut_taches_projet') {
				$setValues[] = "dateo = '".$db->idate($taskTimestamp)."'";
				if ($keepDuration && $durationSeconds !== null) {
					$setValues[] = "datee = '".$db->idate($taskTimestamp + $durationSeconds)."'";
				}
			} elseif ($massaction === 'jpsun_modifier_echeance_taches_projet') {
				$setValues[] = "datee = '".$db->idate($taskTimestamp)."'";
				if ($keepDuration && $durationSeconds !== null) {
					$setValues[] = "dateo = '".$db->idate($taskTimestamp - $durationSeconds)."'";
				}
			}

			if (empty($setValues)) {
				continue;
			}

			$updateSql = "UPDATE ".MAIN_DB_PREFIX."projet_task";
			$updateSql .= " SET ".implode(', ', $setValues);
			$updateSql .= " WHERE rowid = ".((int) $taskId);
			$updateRes = $db->query($updateSql);
			if (!$updateRes) {
				$error++;
				$this->errors[] = $db->lasterror();
			} else {
				$done++;
			}
		}

		if ($error) {
			setEventMessages($langs->trans('Error'), $this->errors, 'errors');
		}
		if ($done > 0) {
			if ($massaction === 'jpsun_modifier_date_debut_taches_projet') {
				setEventMessages($langs->trans('JpsunMassActionProjectTasksStartDateUpdated', $done), null, 'mesgs');
			} else {
				setEventMessages($langs->trans('JpsunMassActionProjectTasksDeadlineUpdated', $done), null, 'mesgs');
			}
		} elseif (!$error) {
			setEventMessages($langs->trans('NoRecordSelected'), null, 'warnings');
		}
		$action = 'list';

		return $error < 0 ? -1 : 0;
    }

	/**
	 * Overloading the doPreMassActions function: generate native Dolibarr pre-massaction popup.
	 *
	 * @param	array		$parameters		Hook metadata
	 * @param	CommonObject	$object		Current object
	 * @param	string		$action		Current action
	 * @param	HookManager	$hookmanager	Hook manager
	 * @return	int					0 on success, 1 if replacing standard code
	 */
	public function doPreMassActions($parameters, &$object, &$action, $hookmanager)
	{
		global $db, $form, $langs, $user;

		$contexts = explode(':', $parameters['context']);
		$isCompatibleVersion = (int) DOL_VERSION < 25 && !JpsunProjectDelegation::active();
		$massaction = (!empty($parameters['massaction']) ? $parameters['massaction'] : GETPOST('massaction', 'aZ09'));
		$toselect = GETPOST('toselect', 'array:int');
		if (empty($toselect) && !empty($parameters['toselect']) && is_array($parameters['toselect'])) {
			$toselect = array_map('intval', $parameters['toselect']);
		}
		$allowedPreMassActions = array(
			'prejpsun_modifier_avancement_taches_projet' => 'jpsun_modifier_avancement_taches_projet',
			'prejpsun_modifier_date_debut_taches_projet' => 'jpsun_modifier_date_debut_taches_projet',
			'prejpsun_modifier_echeance_taches_projet' => 'jpsun_modifier_echeance_taches_projet',
			'prejpsun_modifier_charge_travail_prevue_taches_projet' => 'jpsun_modifier_charge_travail_prevue_taches_projet'
		);

		if (!$isCompatibleVersion || (!in_array('tasklist', $contexts) && !in_array('projecttasklist', $contexts) && !in_array('projecttaskscard', $contexts))) {
			return 0;
		}
		if (!isset($allowedPreMassActions[$massaction])) {
			return 0;
		}
		if (!is_object($form)) {
			require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
			$form = new Form($db);
		}

		$langs->load('jpsun@jpsun');
		if (!$user->hasRight('projet', 'creer')) {
			setEventMessages($langs->trans('ErrorNotEnoughPermissions'), null, 'errors');
			return 0;
		}

		$toselect = array_unique(array_filter(array_map('intval', (array) $toselect)));
		$tasksById = $this->getAuthorizedProjectTasks($toselect, $user, true);
		if (empty($tasksById)) {
			setEventMessages($langs->trans('NoRecordSelected'), null, 'warnings');
			return 0;
		}

		$formquestion = array();
		$finalAction = $allowedPreMassActions[$massaction];
		$modalheight = 300;
		$modalwidth = 700;
		$modalWrapperId = '';
		$extraBodyHeight = 35;
		$contextpage = GETPOST('contextpage', 'aZ09');
		$formquestion[] = array('type' => 'hidden', 'name' => 'massaction', 'value' => $finalAction);
		if (!empty($contextpage)) {
			$formquestion[] = array('type' => 'hidden', 'name' => 'contextpage', 'value' => $contextpage);
		}
		$formquestion[] = array('type' => 'hidden', 'name' => 'toselect', 'value' => implode(',', array_keys($tasksById)));

		if ($finalAction === 'jpsun_modifier_avancement_taches_projet') {
			$progressInputNames = array();
			$progressRowCount = count($tasksById) + 2;
			$progressBodyHeight = min(600, max(220, 48 + ($progressRowCount * 32) + $extraBodyHeight));
			$modalheight = min(760, $progressBodyHeight + 170);
			$modalWrapperId = 'jpsun_massaction_progress_wrapper';
			$tableHtml = '<div id="'.$modalWrapperId.'" data-row-count="'.$progressRowCount.'" data-body-height="'.$progressBodyHeight.'"><table class="noborder centpercent">';
			$tableHtml .= '<tr class="liste_titre"><th>'.$langs->trans('Task').'</th><th class="right">'.$langs->trans('Progress').'</th></tr>';
			foreach ($tasksById as $taskId => $taskObject) {
				$inputName = 'jpsun_task_progress_'.$taskId;
				$progressInputNames[] = $inputName;
				$tableHtml .= '<tr><td>'.dol_escape_htmltag($taskObject->label ? $taskObject->label : $langs->trans('Task').' #'.$taskId).'</td>';
				$tableHtml .= '<td class="right"><input type="text" class="flat right width75" maxlength="6" id="'.dol_escape_htmltag($inputName).'" name="'.dol_escape_htmltag($inputName).'" value="'.((string) min(100, max(0, (int) $taskObject->progress))).'"> %</td></tr>';
			}
			$tableHtml .= '</table></div>';
			$formquestion[] = array(
				'type' => 'other',
				'name' => implode(',', $progressInputNames),
				'label' => '',
				'value' => $tableHtml
			);
			$title = $langs->trans('JpsunMassActionModifierAvancementTachesProjet');
		} elseif ($finalAction === 'jpsun_modifier_charge_travail_prevue_taches_projet') {
			$workloadInputNames = array();
			$workloadRowCount = count($tasksById) + 2;
			$workloadBodyHeight = min(600, max(220, 48 + ($workloadRowCount * 32) + $extraBodyHeight));
			$modalheight = min(760, $workloadBodyHeight + 170);
			$modalWrapperId = 'jpsun_massaction_workload_wrapper';
			$tableHtml = '<div id="'.$modalWrapperId.'" data-row-count="'.$workloadRowCount.'" data-body-height="'.$workloadBodyHeight.'"><table class="noborder centpercent">';
			$tableHtml .= '<tr class="liste_titre"><th>'.$langs->trans('Task').'</th><th class="right">'.$langs->trans('PlannedWorkload').'</th></tr>';
			foreach ($tasksById as $taskId => $taskObject) {
				$inputName = 'jpsun_task_planned_workload_'.$taskId;
				$workloadInputNames[] = $inputName;
				$currentWorkload = $this->formatPlannedWorkloadToHourMinute((int) $taskObject->planned_workload);
				$tableHtml .= '<tr><td>'.dol_escape_htmltag($taskObject->label ? $taskObject->label : $langs->trans('Task').' #'.$taskId).'</td>';
				$tableHtml .= '<td class="right"><input type="text" class="flat right width75" maxlength="6" placeholder="00:00" id="'.dol_escape_htmltag($inputName).'" name="'.dol_escape_htmltag($inputName).'" value="'.dol_escape_htmltag($currentWorkload).'"></td></tr>';
			}
			$tableHtml .= '</table></div>';
			$formquestion[] = array(
				'type' => 'other',
				'name' => implode(',', $workloadInputNames),
				'label' => '',
				'value' => $tableHtml
			);
			$title = $langs->trans('JpsunMassActionModifierChargeTravailPrevueTachesProjet');
		} else {
			$dateInputNames = array();
			$keepDurationNames = array();
			$dateRowCount = count($tasksById) + 2;
			$dateBodyHeight = min(600, max(220, 48 + ($dateRowCount * 32) + $extraBodyHeight));
			$modalheight = min(760, $dateBodyHeight + 170);
			$modalWrapperId = 'jpsun_massaction_date_wrapper';
			$dateTableHtml = '<div id="'.$modalWrapperId.'" data-row-count="'.$dateRowCount.'" data-body-height="'.$dateBodyHeight.'"><table class="noborder centpercent">';
			$dateTableHtml .= '<tr class="liste_titre"><th>'.$langs->trans('Task').'</th><th class="center">'.$langs->trans('DateHour').'</th><th class="center">'.$langs->trans('JpsunMassActionKeepDuration').'</th></tr>';
			foreach ($tasksById as $taskId => $taskObject) {
				$datetimeName = 'jpsun_task_datetime_'.$taskId;
				$keepDurationName = 'jpsun_keep_duration_'.$taskId;
				$dateInputNames[] = $datetimeName;
				$keepDurationNames[] = $keepDurationName;
				$currentTimestamp = 0;
				if ($finalAction === 'jpsun_modifier_date_debut_taches_projet') {
					$currentTimestamp = (!empty($taskObject->dateo) ? (int) $db->jdate($taskObject->dateo) : 0);
				} else {
					$currentTimestamp = (!empty($taskObject->datee) ? (int) $db->jdate($taskObject->datee) : 0);
				}
				if ($currentTimestamp <= 0) {
					$currentTimestamp = dol_now();
				}
				$datetimeValue = dol_print_date($currentTimestamp, '%Y-%m-%dT%H:%M');
				$dateTableHtml .= '<tr><td>'.dol_escape_htmltag($taskObject->label ? $taskObject->label : $langs->trans('Task').' #'.$taskId).'</td>';
				$dateTableHtml .= '<td class="center"><input type="datetime-local" class="flat" id="'.dol_escape_htmltag($datetimeName).'" name="'.dol_escape_htmltag($datetimeName).'" value="'.dol_escape_htmltag($datetimeValue).'"></td>';
				$dateTableHtml .= '<td class="center"><input type="checkbox" class="flat" id="'.dol_escape_htmltag($keepDurationName).'" name="'.dol_escape_htmltag($keepDurationName).'" value="1"></td></tr>';
			}
			$dateTableHtml .= '</table></div>';
			$formquestion[] = array(
				'type' => 'other',
				'name' => implode(',', array_merge($dateInputNames, $keepDurationNames)),
				'label' => '',
				'value' => $dateTableHtml
			);
			$title = ($finalAction === 'jpsun_modifier_date_debut_taches_projet' ? $langs->trans('JpsunMassActionModifierDateDebutTachesProjet') : $langs->trans('JpsunMassActionModifierEcheanceTachesProjet'));
		}

		$pageUrl = $_SERVER['PHP_SELF'];
		$projectId = GETPOSTINT('id');
		if ($projectId > 0) {
			$pageUrl .= (strpos($pageUrl, '?') === false ? '?' : '&').'id='.$projectId;
		}
		$this->resprints = $form->formconfirm($pageUrl, $title, $langs->trans('JpsunMassActionPopupDescription'), $finalAction, $formquestion, '', 1, $modalheight, $modalwidth, 0, 'Validate', 'Cancel');
		if (!empty($modalWrapperId)) {
			$this->resprints .= '<script nonce="'.getNonce().'">
				(function() {
					var wrapperId = "'.dol_escape_js($modalWrapperId).'";
					function jpsunAdjustProgressDialogSize() {
						var wrapper = document.getElementById(wrapperId);
						if (!wrapper) return;
						var content = wrapper.closest(".ui-dialog-content");
						if (!content) return;
						var dialog = content.closest(".ui-dialog");
						if (!dialog) return;
							var rowCount = parseInt(wrapper.getAttribute("data-row-count"), 10) || 1;
							var expectedBodyHeight = parseInt(wrapper.getAttribute("data-body-height"), 10) || Math.max(220, 48 + (rowCount * 32) + 35);
						content.style.height = "auto";
						dialog.style.height = "auto";
						var nonContentHeight = Math.max(120, dialog.offsetHeight - content.offsetHeight);
						var requestedModalHeight = expectedBodyHeight + nonContentHeight;
						var maxModalHeight = Math.max(240, window.innerHeight - 100);
						var finalModalHeight = Math.min(requestedModalHeight, maxModalHeight);
						var finalBodyHeight = Math.max(140, finalModalHeight - nonContentHeight);
						content.style.height = finalBodyHeight + "px";
						content.style.maxHeight = finalBodyHeight + "px";
						content.style.overflowY = "auto";
						dialog.style.height = finalModalHeight + "px";
						dialog.style.maxHeight = finalModalHeight + "px";
						var viewportTop = window.pageYOffset || document.documentElement.scrollTop || 0;
						dialog.style.top = (viewportTop + Math.max(50, Math.floor((window.innerHeight - finalModalHeight) / 2))) + "px";
						if (window.jQuery) {
							var jqContent = window.jQuery(content);
							if (jqContent && jqContent.dialog) {
								jqContent.dialog("option", "position", { my: "center", at: "center", of: window });
							}
						}
					}
					jpsunAdjustProgressDialogSize();
					window.addEventListener("resize", jpsunAdjustProgressDialogSize);
					setTimeout(jpsunAdjustProgressDialogSize, 0);
				})();
			</script>';
		}
		return 1;
	}


    /**
     * Overloading the addMoreMassActions function : replacing the parent's function with the one below
     *
     * @param   array()         $parameters     Hook metadatas (context, etc...)
     * @param   CommonObject    $object         The object to process (an invoice if you are in invoice module, a propale in propale's module, etc...)
     * @param   string          $action         Current action (if set). Generally create or edit or null
     * @param   HookManager     $hookmanager    Hook manager propagated to allow calling another hook
     * @return  int                             < 0 on error, 0 on success, 1 to replace standard code
     */
    public function addMoreMassActions($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user, $langs;

		$error = 0;
		$contexts = explode(':', $parameters['context']);
		$isCompatibleVersion = (int) DOL_VERSION < 25 && !JpsunProjectDelegation::active();
		$canCloseTasks = $user->hasRight('projet', 'creer');
		$langs->load('jpsun@jpsun');

		if ($isCompatibleVersion && (in_array('tasklist', $contexts) || in_array('projecttasklist', $contexts) || in_array('projecttaskscard', $contexts))) {
			$label = $langs->trans('JpsunMassActionCloturerTachesProjet');
			$html = img_picto('', 'tick', '', false, 0, 0, '', 'pictofixedwidth').' '.$label;
			$this->resprints .= '<option value="jpsun_cloturer_taches_projet"'.($canCloseTasks ? '' : ' disabled="disabled"').' data-html="'.dol_escape_htmltag($html).'">'.$html.'</option>';
			$progressLabel = $langs->trans('JpsunMassActionModifierAvancementTachesProjet');
			$progressHtml = img_picto('', 'projecttask', '', false, 0, 0, '', 'pictofixedwidth').' '.$progressLabel;
			$this->resprints .= '<option value="prejpsun_modifier_avancement_taches_projet"'.($canCloseTasks ? '' : ' disabled="disabled"').' data-html="'.dol_escape_htmltag($progressHtml).'">'.$progressHtml.'</option>';
			$plannedWorkloadLabel = $langs->trans('JpsunMassActionModifierChargeTravailPrevueTachesProjet');
			$plannedWorkloadHtml = img_picto('', 'cron', '', false, 0, 0, '', 'pictofixedwidth').' '.$plannedWorkloadLabel;
			$this->resprints .= '<option value="prejpsun_modifier_charge_travail_prevue_taches_projet"'.($canCloseTasks ? '' : ' disabled="disabled"').' data-html="'.dol_escape_htmltag($plannedWorkloadHtml).'">'.$plannedWorkloadHtml.'</option>';
			$startDateLabel = $langs->trans('JpsunMassActionModifierDateDebutTachesProjet');
			$startDateHtml = img_picto('', 'calendar', '', false, 0, 0, '', 'pictofixedwidth').' '.$startDateLabel;
			$this->resprints .= '<option value="prejpsun_modifier_date_debut_taches_projet"'.($canCloseTasks ? '' : ' disabled="disabled"').' data-html="'.dol_escape_htmltag($startDateHtml).'">'.$startDateHtml.'</option>';
			$deadlineLabel = $langs->trans('JpsunMassActionModifierEcheanceTachesProjet');
			$deadlineHtml = img_picto('', 'calendar', '', false, 0, 0, '', 'pictofixedwidth').' '.$deadlineLabel;
			$this->resprints .= '<option value="prejpsun_modifier_echeance_taches_projet"'.($canCloseTasks ? '' : ' disabled="disabled"').' data-html="'.dol_escape_htmltag($deadlineHtml).'">'.$deadlineHtml.'</option>';
		}

		return $error < 0 ? -1 : 0;
    }

	/**
	 * Fetch authorized tasks for selected ids with project entity/user permission filters.
	 *
	 * @param	array	$toselect	List of selected task ids
	 * @param	User	$user		Current user
	 * @param	bool	$loadProgress	Load progress field when true
	 * @return	array				Array indexed by task id
	 */
	private function getAuthorizedProjectTasks($toselect, $user, $loadProgress = false)
	{
		global $db;

		$toselect = array_unique(array_filter(array_map('intval', (array) $toselect)));
		if (empty($toselect)) {
			return array();
		}

		dol_include_once('/projet/class/project.class.php');
		$projectStatic = new Project($db);
		$projectListFilter = '';
		if (!$user->hasRight('projet', 'all', 'lire')) {
			$projectsListId = $projectStatic->getProjectsAuthorizedForUser($user, 0, 1, 0);
			$projectListFilter = " AND p.rowid IN (".$db->sanitize($projectsListId ? $projectsListId : '0').")";
		}

		$sql = "SELECT t.rowid, t.label, t.dateo, t.datee, t.planned_workload";
		if ($loadProgress) {
			$sql .= ", t.progress";
		}
		$sql .= " FROM ".MAIN_DB_PREFIX."projet_task AS t";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."projet AS p ON p.rowid = t.fk_projet";
		$sql .= " WHERE t.rowid IN (".implode(',', $toselect).")";
		$sql .= " AND p.entity IN (".getEntity('project').")";
		$sql .= $projectListFilter;

		$resql = $db->query($sql);
		if (!$resql) {
			return array();
		}

		$tasksById = array();
		while ($obj = $db->fetch_object($resql)) {
			$tasksById[(int) $obj->rowid] = $obj;
		}

		return $tasksById;
	}

	/**
	 * Convert planned workload input (hh:mm) to seconds.
	 *
	 * @param	string	$value	Raw input value
	 * @return	int|null	Seconds or null if value is invalid
	 */
	private function parsePlannedWorkloadToSeconds($value)
	{
		$value = trim((string) $value);
		if ($value === '') {
			return null;
		}
		if (!preg_match('/^([0-9]{1,4}):([0-5][0-9])$/', $value, $matches)) {
			return null;
		}

		$hours = (int) $matches[1];
		$minutes = (int) $matches[2];

		return ($hours * 3600) + ($minutes * 60);
	}

	/**
	 * Convert planned workload in seconds to hh:mm string.
	 *
	 * @param	int	$seconds	Planned workload in seconds
	 * @return	string			Formatted string
	 */
	private function formatPlannedWorkloadToHourMinute($seconds)
	{
		$seconds = max(0, (int) $seconds);
		$hours = (int) floor($seconds / 3600);
		$minutes = (int) floor(($seconds % 3600) / 60);

		return sprintf('%02d:%02d', $hours, $minutes);
	}

	public function completeListOfReferent($parameters, &$object, &$action, $hookmanager)
	{
		global $conf;

		if (getDolGlobalInt('JPSUN_PROJECT_SHOW_FORECAST_PROFIT_BOARD')) $this->listofreferent = $parameters['listofreferent'];
	}

	public function printOverviewProfit($parameters, &$object, &$action, $hookmanager)
	{
		global $conf, $user, $langs;

//		print 'lol';
		dol_include_once('../custom/jpsun/lib/jpsun.lib.php');

		if (getDolGlobalInt('JPSUN_PROJECT_SHOW_FORECAST_PROFIT_BOARD') && ! $this->forecastProfitedPrinted)
		{
			$this->listofreferent['propal']['margin'] = 'add';
			//$this->listofreferent['propal']['name'] = 'jpsun_Proposals';
            $this->listofreferent['propal']['tooltip'] = 'jpsun_ProposalsExcludingRefusedTooltip';
			$this->listofreferent['order']['margin'] = 'add';
            //$this->listofreferent['proposal_supplier']['name'] = 'SupplierProposalsExcludingRefused';
            $this->listofreferent['proposal_supplier']['tooltip'] = 'jpsun_SupplierProposalsExcludingRefusedTooltip';
            $this->listofreferent['proposal_supplier']['margin'] = 'minus';
			$this->listofreferent['order_supplier']['margin'] = 'minus';
			unset($this->listofreferent['invoice']['margin'], $this->listofreferent['invoice_supplier']['margin']);

			printForecastProfitBoard($object, $this->listofreferent, $parameters['dates'], $parameters['datee']);
			$this->forecastProfitedPrinted = true;
		}

		return 0;
	}

	/**
	 * Hook called by core/ajax/onlineSign.php
	 */
	public function AddSignature($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;
	
		$mode = GETPOST('mode', 'aZ09');
		if ($mode !== 'contract') return 0;
	
		$sourcefile     = $parameters['sourcefile'] ?? '';
		$newpdffilename = $parameters['newpdffilename'] ?? '';
		if (empty($sourcefile) || empty($newpdffilename)) return 0;
	
		if (!preg_match('/_signed-(\d{14})\.pdf$/', $newpdffilename, $m)) return 0;
		$date = $m[1];
	
		$upload_dir = dirname($sourcefile).'/';
		$sigpath = $upload_dir.'signatures/'.$date.'_signature.png';
	
		if (!dol_is_file($sourcefile) || !dol_is_file($sigpath)) return 0;

		$online_sign_name = GETPOST('onlinesignname', 'alphanohtml');

		$dedicatedSignatureModel = $this->getJpsunDedicatedClientSignatureModel($object, $sourcefile);
		if ($dedicatedSignatureModel !== '') {
			return $this->addJpsunClientOnlineSignature($sourcefile, $newpdffilename, $sigpath, $online_sign_name, $langs, $object, $dedicatedSignatureModel);
		}

		$pdf = pdf_getInstance();
		if (class_exists('TCPDF')) {
			$pdf->setPrintHeader(false);
			$pdf->setPrintFooter(false);
		}
		$pdf->SetFont(pdf_getPDFFont($langs));
		if (getDolGlobalString('MAIN_DISABLE_PDF_COMPRESSION')) $pdf->SetCompression(false);
	
		$pagecount = $pdf->setSourceFile($sourcefile);
	
		$targetPage = 8;
	
		// Coordonnées de ta box (tabSignature)
		$x = 66;
		$y = 150;
		$w = 70;
		$h = $w / 4;
	
		for ($i = 1; $i <= $pagecount; $i++) {
			$tpl = $pdf->importPage($i);
			$s = $pdf->getTemplatesize($tpl);
	
			// IMPORTANT: on force le format exact de la page importée
			$pdf->AddPage(($s['h'] > $s['w'] ? 'P' : 'L'), array($s['w'], $s['h']));
			$pdf->useTemplate($tpl);
	
			if ($i == $targetPage) {
				$pdf->Image($sigpath, $x, $y + 2, $w, $h);
	
				$pdf->SetFont(pdf_getPDFFont($langs), '', pdf_getPDFFontSize($langs) - 1);
				$pdf->SetTextColor(80, 80, 80);
				$pdf->SetXY($x, $y + 2 + $h + 1);
				$pdf->MultiCell($w, 4, $langs->trans("Signature").' : '.dol_print_date(dol_now(), "day", false, $langs, true).' - '.$online_sign_name, 0, 'L');
			}
		}
	
		$pdf->Output($newpdffilename, 'F');
	
		$object->indexFile($newpdffilename, 1);
	
		// CRUCIAL: si tu ne renvoies pas 1, Dolibarr refait son fallback page 15
		return 1;
	}

	/**
	 * Return the JPSUN model using a dedicated customer signature box.
	 *
	 * @param CommonObject $object Contract object
	 * @param string $sourcefile Source PDF path
	 * @return string Model key, or empty string when unsupported
	 */
	private function getJpsunDedicatedClientSignatureModel($object, $sourcefile)
	{
		if (is_object($object) && !empty($object->model_pdf)) {
			$model = strtolower((string) $object->model_pdf);
			if (in_array($model, array('jpsunpro', 'soleilaquitain'), true)) {
				return $model;
			}
		}

		if (!preg_match('/\.pdf$/i', (string) $sourcefile)) {
			return '';
		}

		$annexfile = preg_replace('/\.pdf$/i', '_annexes.pdf', (string) $sourcefile);
		return ($annexfile !== null && dol_is_file($annexfile)) ? 'jpsunpro' : '';
	}

	/**
	 * Add the online customer signature in a dedicated JPSUN customer signature box.
	 *
	 * @param string $sourcefile Source PDF path
	 * @param string $newpdffilename Signed PDF path
	 * @param string $sigpath Signature image path
	 * @param string $onlineSignName Online signatory name
	 * @param Translate $langs Language handler
	 * @param CommonObject $object Contract object
	 * @param string $signatureModel JPSUN PDF model key
	 * @return int 1 if handled, <0 if KO
	 */
	private function addJpsunClientOnlineSignature($sourcefile, $newpdffilename, $sigpath, $onlineSignName, $langs, &$object, $signatureModel)
	{
		try {
			$pdf = pdf_getInstance();
			if (class_exists('TCPDF')) {
				$pdf->setPrintHeader(false);
				$pdf->setPrintFooter(false);
			}
			$pdf->SetAutoPageBreak(false, 0);
			$pdf->SetFont(pdf_getPDFFont($langs));
			if (getDolGlobalString('MAIN_DISABLE_PDF_COMPRESSION')) {
				$pdf->SetCompression(false);
			}

			$pagecount = $pdf->setSourceFile($sourcefile);
			for ($i = 1; $i <= $pagecount; $i++) {
				$tpl = $pdf->importPage($i);
				$s = $pdf->getTemplatesize($tpl);

				$pdf->AddPage(($s['h'] > $s['w'] ? 'P' : 'L'), array($s['w'], $s['h']));
				$pdf->useTemplate($tpl);

				if ($i === (int) $pagecount) {
					$layout = ($signatureModel === 'soleilaquitain')
						? jpsunPdfSoleilAquitainSignatureLayout((float) $s['w'], (float) $s['h'])
						: jpsunPdfJpsunProSignatureLayout((float) $s['w'], (float) $s['h']);
					$pdf->Image($sigpath, $layout['client_signature_x'], $layout['client_signature_y'], $layout['client_signature_w'], $layout['client_signature_h']);

					$label = $langs->trans('Signature').' : '.dol_print_date(dol_now(), 'day', false, $langs, true);
					if (trim((string) $onlineSignName) !== '') {
						$label .= ' - '.$onlineSignName;
					}

					$pdf->SetFont(pdf_getPDFFont($langs), '', pdf_getPDFFontSize($langs) - 1);
					$pdf->SetTextColor(80, 80, 80);
					$pdf->SetXY($layout['client_signature_label_x'], $layout['client_signature_label_y']);
					$pdf->MultiCell($layout['client_signature_label_w'], 4, $label, 0, 'L');
				}
			}

			$pdf->Output($newpdffilename, 'F');
			$object->indexFile($newpdffilename, 1);
		} catch (Throwable $e) {
			dol_syslog('JPSUN online signature failed: '.$e->getMessage(), LOG_ERR);
			$this->error = $e->getMessage();
			return -1;
		}

		return 1;
	}

}






