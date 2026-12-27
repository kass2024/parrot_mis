<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/role.php';
require_once __DIR__ . '/helpers/weekly_focus_study_platforms.php';
if (is_file(__DIR__ . '/helpers/canada_visa_consultant_notice.php')) {
    require_once __DIR__ . '/helpers/canada_visa_consultant_notice.php';
}
require_once __DIR__ . '/vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

$adminId = (int) ($_SESSION['id'] ?? $_SESSION['admin_id'] ?? 0);
if ($adminId < 1) {
    header('Location: admin-login.php');
    exit;
}
if (!pcvc_wfsp_can_view($conn, $adminId)) {
    http_response_code(403);
    echo 'You do not have access to this export.';
    exit;
}

$currentWeek = pcvc_wfsp_week_start();
$selectedWeek = $currentWeek;
$rows = pcvc_wfsp_sort_rows(pcvc_wfsp_load_rows($conn, $selectedWeek));
$weekLabel = pcvc_wfsp_week_label($selectedWeek);
$weekSaved = pcvc_wfsp_week_is_saved($conn, $selectedWeek);
$last = pcvc_wfsp_last_update($conn, $selectedWeek);
$weekState = 'Current week';

$yesCount = 0;
$noCount = 0;
$unsetCount = 0;
foreach ($rows as $row) {
    $rank = pcvc_wfsp_focus_rank((string) ($row['focused_this_week'] ?? ''));
    if ($rank === 0) {
        $yesCount++;
    } elseif ($rank === 1) {
        $noCount++;
    } else {
        $unsetCount++;
    }
}

$esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$brandName = 'Parrot Canada Visa Consultant';
$brandLegal = 'Parrot Canada Visa Consultant Company Ltd.';
$brandHost = 'www.visaconsultantcanada.com';
$brandEmail = 'admission@visaconsultantcanada.com';

$tz = new DateTimeZone('Africa/Kigali');
$generatedAt = (new DateTimeImmutable('now', $tz))->format('d M Y, H:i') . ' (Kigali)';
$reference = 'WFSP-' . str_replace('-', '', $selectedWeek);

$imageDataUri = static function (string $which, string $fallbackFile): string {
    if (function_exists('pcvc_student_contract_letterhead_data_uri')) {
        $uri = pcvc_student_contract_letterhead_data_uri($which);
        if ($uri !== '') {
            return $uri;
        }
    }
    $path = __DIR__ . '/' . ltrim($fallbackFile, '/');
    if (!is_file($path)) {
        return '';
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return '';
    }
    return 'data:image/png;base64,' . base64_encode($raw);
};
$letterheadUri = $imageDataUri('letterhead', 'assets/qatar-contract/letterhead.png');
$footerUri = $imageDataUri('footer', 'assets/qatar-contract/letter-footer.png');

$rowHtml = '';
if ($rows === []) {
    $rowHtml = '<tr><td colspan="5" class="empty">No platforms have been recorded for this weekly plan.</td></tr>';
} else {
    $displayNo = 0;
    foreach (pcvc_wfsp_group_rows_by_status_person($rows) as $section) {
        $sectionClass = $section['rank'] === 0 ? 'sec-yes' : ($section['rank'] === 1 ? 'sec-no' : 'sec-unset');
        $sectionLabel = strtoupper($section['status']);
        if ($section['rank'] === 0) {
            $sectionLabel .= ' — FOCUSED THIS WEEK';
        } elseif ($section['rank'] === 1) {
            $sectionLabel .= ' — NOT FOCUSED THIS WEEK';
        }
        $rowHtml .= '<tr class="section-row ' . $sectionClass . '"><td colspan="5">'
            . '<span class="section-name">' . $esc($sectionLabel) . '</span>'
            . '<span class="section-count">' . (int) $section['platforms'] . ' platform' . ((int) $section['platforms'] === 1 ? '' : 's')
            . ' · ' . count($section['groups']) . ' staff</span>'
            . '</td></tr>';
        foreach ($section['groups'] as $group) {
            $groupMeta = count($group['rows']) . ' platform' . (count($group['rows']) === 1 ? '' : 's');
            $rowHtml .= '<tr class="group-row"><td colspan="5">'
                . '<span class="group-name">' . $esc($group['person']) . '</span>'
                . '<span class="group-meta">' . $esc($groupMeta) . '</span>'
                . '</td></tr>';
            foreach ($group['rows'] as $row) {
                $displayNo++;
                $focus = trim((string) ($row['focused_this_week'] ?? ''));
                $rank = pcvc_wfsp_focus_rank($focus);
                $rowClass = $rank === 0 ? 'row-yes' : ($rank === 1 ? 'row-no' : 'row-unset');
                if ($rank === 0) {
                    $statusText = 'Yes';
                    $statusClass = 'status-yes';
                } elseif ($rank === 1) {
                    $statusText = 'No';
                    $statusClass = 'status-no';
                } else {
                    $statusText = 'Not set';
                    $statusClass = 'status-unset';
                }
                $detail = '';
                if ($focus !== '') {
                    $detail = preg_replace('/^\s*(yes|no)\s*/i', '', $focus);
                    $detail = trim((string) $detail);
                    $detail = trim($detail, "() \t\n\r");
                }
                $rowHtml .= '<tr class="' . $rowClass . '">'
                    . '<td class="c-no">' . $displayNo . '</td>'
                    . '<td class="c-portal">' . $esc((string) ($row['portal_channel'] ?? '')) . '</td>'
                    . '<td class="c-inst">' . nl2br($esc((string) ($row['institutions'] ?? ''))) . '</td>'
                    . '<td class="c-person">' . nl2br($esc((string) ($row['person_in_charge'] ?? ''))) . '</td>'
                    . '<td class="c-focus"><span class="status ' . $statusClass . '">' . $statusText . '</span>'
                    . ($detail !== '' ? '<div class="focus-note">' . nl2br($esc($detail)) . '</div>' : '')
                    . '</td>'
                    . '</tr>';
            }
        }
    }
}

$lastLine = '';
if ($last && $weekSaved) {
    $by = trim((string) ($last['updated_by_name'] ?? ''));
    $at = trim((string) ($last['created_at'] ?? ''));
    if ($by !== '' || $at !== '') {
        $lastLine = ($by !== '' ? 'Last updated by ' . $by : 'Last updated')
            . ($at !== '' ? ' on ' . $at : '');
    }
}

$html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><style>
@page { margin: 1.2cm 1.4cm 1.75cm 1.4cm; }
* { box-sizing: border-box; }
body { font-family: "DejaVu Sans", Arial, sans-serif; font-size: 10pt; line-height: 1.45; color: #000000; margin: 0; }
.letterhead { display: block; width: 100%; height: auto; margin: 0 0 14pt 0; }
.letter-footer { display: block; width: 100%; height: auto; margin: 18pt 0 4pt 0; }
.doc-head { text-align: center; margin: 2pt 0 12pt 0; }
.doc-head .org { font-size: 9pt; letter-spacing: 1.4pt; text-transform: uppercase; color: #14532d; margin-bottom: 5pt; }
.doc-head h1 { font-size: 18pt; line-height: 1.28; margin: 0 0 5pt 0; text-transform: uppercase; letter-spacing: .3pt; color: #000000; }
.doc-head .subtitle { font-size: 11pt; color: #1f2937; margin: 0; }
.rule { border-top: 2pt solid #14532d; border-bottom: .7pt solid #14532d; height: 4pt; margin: 9pt 0 13pt 0; }
.meta { width: 100%; border-collapse: collapse; margin: 0 0 14pt 0; font-size: 9.5pt; }
.meta td { padding: 3pt 0; vertical-align: top; border: 0; }
.meta .label { width: 23%; color: #374151; text-transform: uppercase; letter-spacing: .4pt; font-size: 8.2pt; }
.meta .value { width: 27%; font-weight: bold; color: #000000; }
.section-title { font-size: 11.5pt; font-weight: bold; text-transform: uppercase; letter-spacing: .4pt; color: #14532d; margin: 15pt 0 7pt 0; padding-bottom: 4pt; border-bottom: 1.2pt solid #14532d; }
.section-title .num { display: inline-block; min-width: 17pt; }
.summary { width: 100%; border-collapse: collapse; margin: 0 0 12pt 0; }
.summary td { width: 25%; border: 1pt solid #6b7280; border-top: 3pt solid #14532d; padding: 8pt 9pt; text-align: center; vertical-align: middle; background: #ffffff; }
.summary .s-num { font-family: "DejaVu Sans", sans-serif; font-size: 18pt; font-weight: bold; line-height: 1.1; color: #000000; }
.summary .s-lbl { font-size: 8.5pt; text-transform: uppercase; letter-spacing: .4pt; color: #1f2937; margin-top: 2pt; }
.summary .yes .s-num { color: #0b5d1e; }
.summary .no .s-num { color: #8a3b00; }
.summary .unset .s-num { color: #1f2937; }
.intro { text-align: justify; margin: 0 0 10pt 0; font-size: 10pt; color: #000000; line-height: 1.5; }
.grid { width: 100%; border-collapse: collapse; }
.grid tr.head-row th { background: #e5e7eb; color: #000000; font-family: "DejaVu Sans", sans-serif; font-size: 8.5pt; font-weight: bold; text-transform: uppercase; letter-spacing: .3pt; text-align: left; padding: 7pt 6pt; border: .9pt solid #4b5563; }
.grid tr.head-row { page-break-after: avoid; }
.grid tbody td { border: .8pt solid #9ca3af; padding: 7pt 6pt; vertical-align: top; font-size: 9.6pt; line-height: 1.42; background: #ffffff; color: #000000; }
.grid td.c-no { width: 5%; text-align: center; font-weight: bold; color: #000000; }
.grid td.c-portal { width: 19%; font-weight: bold; color: #000000; }
.grid td.c-inst { width: 26%; }
.grid td.c-person { width: 15%; }
.grid td.c-focus { width: 35%; }
.grid tr { page-break-inside: avoid; }
.grid tr.head-row { page-break-after: avoid; }
.grid tr.section-row { page-break-after: avoid; }
.grid tr.group-row { page-break-after: avoid; }
.grid tr.section-row td { border: .9pt solid #4b5563; padding: 7pt 6pt; background: #eef2ef; }
.grid tr.section-row.sec-yes td { background: #e6f4ea; border-left: 4pt solid #14532d; }
.grid tr.section-row.sec-no td { background: #fdf1e7; border-left: 4pt solid #9a3412; }
.grid tr.section-row.sec-unset td { background: #eef1f4; border-left: 4pt solid #475569; }
.grid .section-name { font-size: 9.6pt; font-weight: bold; letter-spacing: .3pt; color: #000000; }
.grid .section-count { margin-left: 8pt; font-size: 8.8pt; color: #1f2937; }
.grid tr.group-row td { background: #e7ece9; border: .9pt solid #4b5563; padding: 7pt 6pt; }
.grid .group-name { font-size: 10pt; font-weight: bold; text-transform: uppercase; letter-spacing: .3pt; color: #000000; }
.grid .group-meta { margin-left: 8pt; font-size: 8.8pt; color: #1f2937; }
.status { display: inline-block; font-family: "DejaVu Sans", sans-serif; font-size: 9pt; font-weight: bold; text-transform: uppercase; letter-spacing: .4pt; padding: 0; }
.status-yes { color: #0b5d1e; }
.status-no { color: #8a3b00; }
.status-unset { color: #374151; }
.focus-note { margin-top: 3pt; color: #000000; font-size: 9pt; }
.empty { text-align: center; color: #374151; padding: 20pt !important; }
.note { font-size: 8.8pt; color: #1f2937; margin: 8pt 0 0 0; }
.signoff { width: 100%; border-collapse: collapse; margin-top: 18pt; page-break-inside: avoid; }
.signoff td { width: 50%; vertical-align: top; padding: 0 16pt 0 0; border: 0; }
.signoff .sig-label { font-size: 8.2pt; text-transform: uppercase; letter-spacing: .4pt; color: #374151; margin-bottom: 24pt; }
.signoff .sig-line { border-top: 1pt solid #000000; padding-top: 4pt; font-size: 9.5pt; color: #000000; }
.doc-footer-text { margin-top: 9pt; padding-top: 6pt; border-top: .7pt solid #9ca3af; font-size: 8.5pt; color: #1f2937; text-align: center; line-height: 1.5; }
</style></head><body>';

if ($letterheadUri !== '') {
    $html .= '<img class="letterhead" src="' . $letterheadUri . '" alt="' . $esc($brandName) . '">';
}

$html .= '<div class="doc-head">'
    . '<div class="org">' . $esc($brandName) . ' · Study Abroad Department</div>'
    . '<h1>Weekly Focus<br>Study Application Platforms</h1>'
    . '<p class="subtitle">Official Weekly Work Plan · ' . $esc($weekLabel) . ' · ' . $esc($weekState) . '</p>'
    . '</div>'
    . '<div class="rule"></div>';

$html .= '<table class="meta">'
    . '<tr>'
    . '<td class="label">Week</td><td class="value">' . $esc($weekLabel) . '</td>'
    . '<td class="label">Document reference</td><td class="value">' . $esc($reference) . '</td>'
    . '</tr>'
    . '<tr>'
    . '<td class="label">Generated</td><td class="value">' . $esc($generatedAt) . '</td>'
    . '<td class="label">Status</td><td class="value">' . $esc($weekState) . '</td>'
    . '</tr>'
    . ($lastLine !== '' ? '<tr><td class="label">Last update</td><td class="value" colspan="3">' . $esc($lastLine) . '</td></tr>' : '')
    . '</table>';

$html .= '<div class="section-title"><span class="num">1.</span>Executive Summary</div>'
    . '<p class="intro">This document sets out the weekly focus for study application platforms and channels. '
    . 'All platforms marked <strong>Yes</strong> are listed first, followed by all platforms marked <strong>No</strong> '
    . 'and then those without a focus set. Within each status section, platforms are grouped by '
    . '<strong>Person In Charge</strong> so each staff member can find their platforms easily.</p>'
    . '<table class="summary"><tr>'
    . '<td><div class="s-num">' . count($rows) . '</div><div class="s-lbl">Platforms</div></td>'
    . '<td class="yes"><div class="s-num">' . $yesCount . '</div><div class="s-lbl">Focused: Yes</div></td>'
    . '<td class="no"><div class="s-num">' . $noCount . '</div><div class="s-lbl">Focused: No</div></td>'
    . '<td class="unset"><div class="s-num">' . $unsetCount . '</div><div class="s-lbl">Not set</div></td>'
    . '</tr></table>';

$html .= '<div class="section-title"><span class="num">2.</span>Weekly Focus List</div>'
    . '<table class="grid"><tbody>'
    . '<tr class="head-row">'
    . '<th style="width:5%">No.</th>'
    . '<th style="width:19%">Application Portal / Channel</th>'
    . '<th style="width:27%">Institution(s)</th>'
    . '<th style="width:15%">Person In Charge</th>'
    . '<th style="width:34%">Focused This Week (Yes/No)</th>'
    . '</tr>' . $rowHtml . '</tbody></table>'
    . '<p class="note">Note: All Yes platforms come first, then all No, then Not set. Within each section, platforms are grouped by Person In Charge.</p>';

$html .= '<table class="signoff"><tr>'
    . '<td><div class="sig-label">Prepared by</div><div class="sig-line">' . $esc($lastLine !== '' ? str_replace('Last updated by ', '', preg_replace('/ on .*$/', '', $lastLine)) : 'Superadmin') . '</div></td>'
    . '<td><div class="sig-label">Approved by</div><div class="sig-line">Managing Director · ' . $esc($brandLegal) . '</div></td>'
    . '</tr></table>';

if ($footerUri !== '') {
    $html .= '<img class="letter-footer" src="' . $footerUri . '" alt="' . $esc($brandName) . '">';
}
$html .= '<div class="doc-footer-text">' . $esc($brandLegal) . ' · ' . $esc($brandHost) . ' · ' . $esc($brandEmail)
    . '<br>Generated from the MIS · ' . $esc($reference) . '</div>';
$html .= '</body></html>';

$options = new Options();
$options->set('isRemoteEnabled', false);
$options->set('isPhpEnabled', false);
$options->set('defaultFont', 'DejaVu Serif');
$options->set('chroot', __DIR__);

$dompdf = new Dompdf($options);
$dompdf->loadHtml($html, 'UTF-8');
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

$canvas = $dompdf->getCanvas();
$pageCount = max(1, (int) $canvas->get_page_count());
$width = (float) $canvas->get_width();
$height = (float) $canvas->get_height();
$font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
for ($page = 1; $page <= $pageCount; $page++) {
    $canvas->page_text(
        40,
        $height - 20,
        'Weekly Focus Study Application Platforms · ' . $weekLabel . ' · ' . $reference,
        $font,
        8,
        [0.12, 0.16, 0.22]
    );
    $canvas->page_text(
        $width - 115,
        $height - 20,
        'Page ' . $page . ' of ' . $pageCount,
        $font,
        8,
        [0.12, 0.16, 0.22]
    );
}

$filename = 'Weekly-Focus-Study-Application-Platforms-' . $selectedWeek . '.pdf';
$dompdf->stream($filename, ['Attachment' => false]);
exit;
