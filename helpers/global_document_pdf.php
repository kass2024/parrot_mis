<?php
declare(strict_types=1);

use setasign\Fpdi\Fpdi;

/** Run the installed PDF utility with only server-controlled filenames and no shell. */
function pcvc_global_pdf_normalize(string $source, string $destination): void
{
    if (PHP_OS_FAMILY === 'Windows') {
        $command = [getenv('PCVC_PDF_PYTHON') ?: 'python', dirname(__DIR__) . '/scripts/normalize_global_document_pdf.py', $source, $destination];
        $null = 'NUL';
    } else {
        $command = [getenv('PCVC_GHOSTSCRIPT') ?: '/usr/bin/gs', '-dSAFER', '-dBATCH', '-dNOPAUSE', '-dQUIET',
            '-sDEVICE=pdfwrite', '-dCompatibilityLevel=1.4', '-dLastPage=101', '-sOutputFile=' . $destination, '-f', $source];
        $null = '/dev/null';
    }
    $process = function_exists('proc_open') ? @proc_open($command, [
        0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w'],
    ], $pipes, dirname($destination), null, ['bypass_shell' => true]) : false;
    if (!is_resource($process)) {
        throw new RuntimeException('PDF normalization tools are unavailable');
    }
    $deadline = microtime(true) + 25;
    try {
        while (($status = proc_get_status($process))['running']) {
            if (microtime(true) >= $deadline) {
                proc_terminate($process, 9);
                throw new RuntimeException('PDF normalization timed out');
            }
            usleep(20000);
        }
        if ($status['exitcode'] !== 0 || !is_file($destination) || filesize($destination) === 0) {
            throw new RuntimeException('PDF normalization failed');
        }
    } finally {
        proc_close($process);
    }
}

/** Return strictly contiguous ranges that account for every physical page. */
function pcvc_global_pdf_plan(array $result, int $pageCount): array
{
    $sections = $result['documents'] ?? null;
    if (!is_array($sections) || !array_is_list($sections) || $sections === [] || count($sections) > $pageCount) {
        throw new DomainException('Gemini could not identify the document boundaries');
    }
    $nextPage = 1;
    $plan = [];
    foreach ($sections as $section) {
        $start = $section['start_page'] ?? null;
        $end = $section['end_page'] ?? null;
        if (!is_array($section) || !is_int($start) || !is_int($end) || $start !== $nextPage || $end < $start || $end > $pageCount) {
            throw new DomainException('Gemini returned incomplete or overlapping page ranges');
        }
        $plan[] = ['start' => $start, 'end' => $end, 'analysis' => pcvc_global_normalize_analysis($section)];
        $nextPage = $end + 1;
    }
    if ($nextPage !== $pageCount + 1) {
        throw new DomainException('Gemini did not account for every page');
    }
    return $plan;
}

/** @return array{0:string,1:int} */
function pcvc_global_pdf_source(string $path, string $normalized): array
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    try {
        return [$path, (new Fpdi())->setSourceFile($path)];
    } catch (setasign\Fpdi\PdfParser\CrossReference\CrossReferenceException) {
        pcvc_global_pdf_normalize($path, $normalized);
        return [$normalized, (new Fpdi())->setSourceFile($normalized)];
    }
}

function pcvc_global_pdf_write_range(string $source, int $start, int $end, string $destination): void
{
    $pdf = new Fpdi();
    $count = $pdf->setSourceFile($source);
    if ($start < 1 || $end > $count || $end < $start) {
        throw new DomainException('PDF page range is invalid');
    }
    for ($page = $start; $page <= $end; ++$page) {
        $template = $pdf->importPage($page);
        $size = $pdf->getTemplateSize($template);
        $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
        $pdf->useTemplate($template);
    }
    $pdf->Output('F', $destination);
}
