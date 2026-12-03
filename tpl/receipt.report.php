<?php
/* Variables provided by the including page (auvorechnungsimport_card.php); declared here for static analysis. */
/** @var DoliDB $db */
/** @var User $user */
/** @var Translate $langs */
/** @var Form $form */
/** @var array<string,mixed> $extracted */
// Expense report of an expense receipt (#29), on top of the review form (action attachreport): an open draft of the
// employee or a new one. A business trip needs a title and a business partner or project; a reimbursement nothing.
// Rendering only; AuvoRechnungsimportExpenseReportService checks everything again.

$reportDrafts = AuvoRechnungsimportExpenseReportService::ownDrafts($db, (int) $user->id, $langs);
// The choice saved with the receipt (AuvoRechnungsimportExpenseReceiptService::apply()).
$reportChoice = is_array($extracted['expense_report_choice'] ?? null) ? $extracted['expense_report_choice'] : array();
$reportId = (int) ($reportChoice['report_id'] ?? 0);
if ($reportId > 0 && !isset($reportDrafts[$reportId])) $reportId = 0; // no longer an open draft
$reportKind = (string) ($reportChoice['kind'] ?? '');
$reportTitle = (string) ($reportChoice['title'] ?? '');

print load_fiche_titre($langs->trans('AuvoRechnungsimportReportSection'), '', 'trip');
print '<div class="div-table-responsive-no-min"><table class="border centpercent tableforfield" id="auvorechnungsimport-report">';
print '<tr><td class="titlefield">'.$langs->trans('AuvoRechnungsimportReportChoice').'</td><td><select name="report_id" id="auvorechnungsimport-report-id" class="minwidth300">';
print '<option value="0"'.($reportId === 0 ? ' selected' : '').'>'.$langs->trans('AuvoRechnungsimportReportNew').'</option>';
foreach ($reportDrafts as $draftId => $draftLabel) {
	print '<option value="'.((int) $draftId).'"'.($reportId === (int) $draftId ? ' selected' : '').'>'.dol_escape_htmltag($draftLabel).'</option>';
}
print '</select></td></tr>';
// Header of a new report.
print '<tr class="auvorechnungsimport-report-new"><td class="fieldrequired">'.$langs->trans('AuvoRechnungsimportEfReportKind').'</td><td><select name="report_kind" id="auvorechnungsimport-report-kind">';
print '<option value=""></option>';
foreach (array(AuvoRechnungsimportExpenseReportService::KIND_TRIP => 'AuvoRechnungsimportReportKindTrip', AuvoRechnungsimportExpenseReportService::KIND_REIMBURSEMENT => 'AuvoRechnungsimportReportKindReimbursement') as $kind => $kindLabel) {
	print '<option value="'.$kind.'"'.($reportKind === $kind ? ' selected' : '').'>'.$langs->trans($kindLabel).'</option>';
}
print '</select></td></tr>';
print '<tr class="auvorechnungsimport-report-new auvorechnungsimport-report-trip"><td class="fieldrequired">'.$langs->trans('AuvoRechnungsimportEfReportTitle').'</td><td>';
print '<input type="text" name="report_title" class="minwidth300 quatrevingtpercent" maxlength="'.AuvoRechnungsimportExpenseReportService::TITLE_MAX_LENGTH.'" value="'.dol_escape_htmltag($reportTitle).'"></td></tr>';
print '<tr class="auvorechnungsimport-report-new auvorechnungsimport-report-trip"><td>'.$langs->trans('AuvoRechnungsimportEfReportSoc').'</td><td>';
print $form->select_company((int) ($reportChoice['soc_id'] ?? 0), 'report_socid', '', 1, 0, 0, array(), 0, 'minwidth300');
print '</td></tr>';
if (isModEnabled('project')) {
	require_once DOL_DOCUMENT_ROOT.'/core/class/html.formprojet.class.php';
	$reportFormProject = new FormProjets($db);
	print '<tr class="auvorechnungsimport-report-new auvorechnungsimport-report-trip"><td>'.$langs->trans('AuvoRechnungsimportEfReportProject').'</td><td>';
	print $reportFormProject->select_projects(-1, (int) ($reportChoice['project_id'] ?? 0), 'report_projectid', 0, 0, 1, 1, 0, 0, 0, '', 1, 0, 'minwidth300');
	print '</td></tr>';
}
print '<tr class="auvorechnungsimport-report-new auvorechnungsimport-report-trip"><td></td><td class="opacitymedium small">'.$langs->trans('AuvoRechnungsimportReportTripHint').'</td></tr>';
print '</table></div>';
// Header rows only for a new report, title/partner/project only for a business trip. The purpose of the receipt
// follows kind, title, partner and project while it is empty or still the text set here (jQuery: select2 fires its
// change events there).
print '<script>jQuery(function ($) {'
	.' var id = $("#auvorechnungsimport-report-id"), kind = $("#auvorechnungsimport-report-kind"), purpose = $("input[name=purpose]");'
	.' var text = function (sel) { var o = $(sel).find("option:selected"); return o.length && o.val() > 0 ? $.trim(o.text()) : ""; };'
	.' var compose = function () { if (id.val() !== "0") return ""; var parts = [kind.val() ? $.trim(kind.find("option:selected").text()) : ""];'
	.' if (kind.val() === "trip") parts.push($.trim($("input[name=report_title]").val()), text("[name=report_socid]"), text("[name=report_projectid]"));'
	.' return parts.filter(function (p) { return p !== ""; }).join(" – "); };'
	.' var auto = compose();'
	.' var update = function () { var isNew = id.val() === "0", trip = kind.val() === "trip";'
	.' $("#auvorechnungsimport-report .auvorechnungsimport-report-new").each(function () { this.hidden = !isNew || ($(this).hasClass("auvorechnungsimport-report-trip") && !trip); });'
	.' if (!isNew || !purpose.length || (purpose.val() !== "" && purpose.val() !== auto)) return;'
	.' auto = compose(); purpose.val(auto); };'
	.' id.add(kind).add("[name=report_socid], [name=report_projectid]").on("change", update); $("input[name=report_title]").on("input", update);'
	.' update();'
	.' });</script>';
