<?php
/* Variables provided by the including page (auvorechnungsimport_card.php); declared here for static analysis. */
/** @var DoliDB $db */
/** @var User $user */
/** @var Translate $langs */
/** @var Form $form */
/** @var array<string,mixed> $extracted */
/** @var string $reportPart top (kind, header of a new trip) or bottom (the report choice and the script) */
// Expense report of an expense receipt (#29), rows of the receipt block (tpl/receipt.fields.php, action attachreport):
// first the kind, at the bottom an open draft of that kind whose period holds the receipt date, or a new one. A business
// trip needs a title and a business partner or project; a reimbursement nothing. Rendering only;
// AuvoRechnungsimportExpenseReportService checks everything again.
if ($reportPart === 'top') {

$reportDrafts = AuvoRechnungsimportExpenseReportService::ownDrafts($db, (int) $user->id, $langs);
// Without EXPENSEREPORT_ALLOW_OVERLAPPING_PERIODS an open reimbursement takes the receipt; no second one is offered.
$reportAllowOverlapping = (bool) getDolGlobalString('EXPENSEREPORT_ALLOW_OVERLAPPING_PERIODS');
// Reimbursements past draft: a validated one (waiting for approval) holding the date must be set back to draft; an
// approved or paid one makes the receipt late, into the current open reimbursement or a new one for the current month.
$reportSettled = array();
foreach (AuvoRechnungsimportExpenseReportService::ownSettled($db, (int) $user->id) as $settled) $reportSettled[] = $settled;
// The choice saved with the receipt (AuvoRechnungsimportExpenseReceiptService::apply()).
$reportChoice = is_array($extracted['expense_report_choice'] ?? null) ? $extracted['expense_report_choice'] : array();
$reportId = (int) ($reportChoice['report_id'] ?? 0);
if ($reportId > 0 && !isset($reportDrafts[$reportId])) $reportId = 0; // no longer an open draft
$reportKind = (string) ($reportChoice['kind'] ?? '');
if ($reportId > 0 && $reportDrafts[$reportId]['kind'] !== '') $reportKind = $reportDrafts[$reportId]['kind'];
$reportTitle = (string) ($reportChoice['title'] ?? '');

// First the kind, then the report: open drafts of that kind (and drafts made in Dolibarr without kind), or a new one.
print '<tr><td class="titlefield fieldrequired">'.$langs->trans('AuvoRechnungsimportEfReportKind').'</td><td><select name="report_kind" id="auvorechnungsimport-report-kind">';
print '<option value=""></option>';
foreach (array(AuvoRechnungsimportExpenseReportService::KIND_TRIP => 'AuvoRechnungsimportReportKindTrip', AuvoRechnungsimportExpenseReportService::KIND_REIMBURSEMENT => 'AuvoRechnungsimportReportKindReimbursement') as $kind => $kindLabel) {
	print '<option value="'.$kind.'"'.($reportKind === $kind ? ' selected' : '').'>'.$langs->trans($kindLabel).'</option>';
}
print '</select></td></tr>';
// Header of a new business trip.
print '<tr class="auvorechnungsimport-report-trip"><td class="fieldrequired">'.$langs->trans('AuvoRechnungsimportEfReportTitle').'</td><td>';
print '<input type="text" name="report_title" class="minwidth300 quatrevingtpercent" maxlength="'.AuvoRechnungsimportExpenseReportService::TITLE_MAX_LENGTH.'" value="'.dol_escape_htmltag($reportTitle).'"></td></tr>';
print '<tr class="auvorechnungsimport-report-trip"><td>'.$langs->trans('AuvoRechnungsimportEfReportSoc').'</td><td>';
print $form->select_company((int) ($reportChoice['soc_id'] ?? 0), 'report_socid', '', 1, 0, 0, array(), 0, 'minwidth300');
print '</td></tr>';
if (isModEnabled('project')) {
	require_once DOL_DOCUMENT_ROOT.'/core/class/html.formprojet.class.php';
	$reportFormProject = new FormProjets($db);
	print '<tr class="auvorechnungsimport-report-trip"><td>'.$langs->trans('AuvoRechnungsimportEfReportProject').'</td><td>';
	print $reportFormProject->select_projects(-1, (int) ($reportChoice['project_id'] ?? 0), 'report_projectid', 0, 0, 1, 1, 0, 0, 0, '', 1, 0, 'minwidth300');
	print '</td></tr>';
}
print '<tr class="auvorechnungsimport-report-trip"><td></td><td class="opacitymedium small">'.$langs->trans('AuvoRechnungsimportReportTripHint').'</td></tr>';
} else {
print '<tr class="auvorechnungsimport-report-kinded"><td>'.$langs->trans('AuvoRechnungsimportReportChoice').'</td><td><select name="report_id" id="auvorechnungsimport-report-id" class="minwidth300" data-overlapping="'.($reportAllowOverlapping ? '1' : '0').'" data-settled="'.dol_escape_htmltag(json_encode($reportSettled)).'" data-today="'.dol_print_date(dol_now(), '%Y-%m-%d').'">';
print '<option value="0" data-kind="new"'.($reportId === 0 ? ' selected' : '').'>'.$langs->trans('AuvoRechnungsimportReportNew').'</option>';
foreach ($reportDrafts as $draftId => $draft) {
	print '<option value="'.((int) $draftId).'" data-kind="'.dol_escape_htmltag($draft['kind']).'" data-start="'.dol_escape_htmltag($draft['start']).'" data-end="'.dol_escape_htmltag($draft['end']).'"'.($reportId === (int) $draftId ? ' selected' : '').'>'.dol_escape_htmltag($draft['label']).'</option>';
}
print '</select></td></tr>';
print '<tr id="auvorechnungsimport-report-late" hidden><td></td><td class="warning small" data-late="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportReportLateHint', '__REF__')).'" data-pending="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportReportPendingHint', '__REF__')).'"></td></tr>';
// The report choice offers drafts of the kind (or without kind) whose period holds the receipt date, and a new one;
// no new reimbursement while an open one (or one without kind) holds the date, unless overlapping periods are allowed (the server checks
// the same). A reimbursement of an approved or paid period is submitted late: only an open reimbursement holding today,
// or a new one for the current month; a validated one holding the date has to be set back to draft. A hint names it. Trip fields only for a new trip. The purpose of the receipt follows kind, title, partner and project
// while it is empty or still the text set here. jQuery: select2 fires its change events there.
print '<script>jQuery(function ($) {'
	.' var id = $("#auvorechnungsimport-report-id"), kind = $("#auvorechnungsimport-report-kind"), purpose = $("input[name=purpose]"), date = $("input[name=invoice_date]");'
	.' var text = function (sel) { var o = $(sel).find("option:selected"); return o.length && o.val() > 0 ? $.trim(o.text()) : ""; };'
	.' var compose = function () { if (id.val() !== "0") return ""; var parts = [kind.val() ? $.trim(kind.find("option:selected").text()) : ""];'
	.' if (kind.val() === "trip") parts.push($.trim($("input[name=report_title]").val()), text("[name=report_socid]"), text("[name=report_projectid]"));'
	.' return parts.filter(function (p) { return p !== ""; }).join(" – "); };'
	.' var auto = compose();'
	.' var settled = JSON.parse(id.attr("data-settled") || "[]"), late = $("#auvorechnungsimport-report-late");'
	.' var filter = function () { var k = kind.val(), d = date.val() || "", openReimbursement = false;'
	.' var at = function (x, pending) { return k === "reimbursement" && x !== "" ? settled.filter(function (s) { return (s.status === 2) === pending && s.start <= x && x <= s.end; })[0] : null; };'
	.' var lateTo = at(d, false), pending = at(d, true);'
	.' var day = lateTo ? id.attr("data-today") : d;'
	.' var within = function (o, x) { return x === "" || (o.getAttribute("data-start") <= x && x <= o.getAttribute("data-end")); };'
	.' var holds = function (o) { return lateTo ? o.getAttribute("data-kind") !== "trip" && within(o, day) : within(o, d); };'
	.' var hint = late.find("td").last(), shown = pending || lateTo; late[0].hidden = !shown;'
	.' if (shown) hint.text(hint.attr(pending ? "data-pending" : "data-late").replace("__REF__", shown.ref));'
	.' id.find("option").each(function () { var dk = this.getAttribute("data-kind");'
	.' if ((dk === "reimbursement" || dk === "") && within(this, day)) openReimbursement = true;'
	.' if (pending || (lateTo && settled.some(function (s) { return s.start <= day && day <= s.end; }))) openReimbursement = true;'
	.' this.hidden = this.disabled = !(k !== "" && dk !== "new" && (dk === "" || dk === k) && holds(this)); });'
	.' var newOption = id.find("option[data-kind=new]")[0];'
	.' newOption.hidden = newOption.disabled = k === "" || (k === "reimbursement" && openReimbursement && id.attr("data-overlapping") !== "1");'
	.' if (id.find("option:selected").prop("disabled")) id.val(id.find("option:not(:disabled)").first().val() || "0"); };'
	.' var update = function () { var isNew = id.val() === "0", trip = kind.val() === "trip";'
	.' $("#auvorechnungsimport-report .auvorechnungsimport-report-kinded").each(function () { this.hidden = kind.val() === ""; });'
	.' $("#auvorechnungsimport-report .auvorechnungsimport-report-trip").each(function () { this.hidden = !isNew || !trip; });'
	.' if (!isNew || !purpose.length || (purpose.val() !== "" && purpose.val() !== auto)) return;'
	.' auto = compose(); purpose.val(auto); };'
	.' kind.add(date).on("change", function () { filter(); update(); }); id.add("[name=report_socid], [name=report_projectid]").on("change", update); $("input[name=report_title]").on("input", update);'
	.' filter(); update();'
	.' });</script>';
}
