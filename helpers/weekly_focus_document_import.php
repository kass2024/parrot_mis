<?php
declare(strict_types=1);

require_once __DIR__ . '/env_bootstrap.php';
require_once __DIR__ . '/weekly_focus_study_platforms.php';
if (is_file(__DIR__ . '/document_vision_gemini.php')) {
    require_once __DIR__ . '/document_vision_gemini.php';
}

function pcvc_wfsp_doc_import_max_bytes(): int
{
    return 20 * 1024 * 1024;
}

function pcvc_wfsp_doc_import_gemini_key(): string
{
    $privateKey = dirname(__DIR__, 2) . '/private/gemini_api_key';
    if (is_file($privateKey)) {
        $key = trim((string) @file_get_contents($privateKey));
        if ($key !== '') {
            return $key;
        }
    }
    foreach (['GEMINI_API_KEY', 'GOOGLE_AI_API_KEY'] as $name) {
        $key = trim(pcvc_env($name));
        if ($key !== '') {
            return $key;
        }
    }
    return '';
}

function pcvc_wfsp_doc_import_gemini_model(): string
{
    foreach (['GEMINI_MODEL', 'GOOGLE_AI_MODEL'] as $name) {
        $model = trim(pcvc_env($name));
        if ($model !== '') {
            return $model;
        }
    }
    return 'gemini-2.5-flash';
}

/** Read one file entry from a .docx (zip) archive without needing the PHP zip extension. */
function pcvc_wfsp_docx_read_entry(string $path, string $target = 'word/document.xml'): string
{
    $data = @file_get_contents($path);
    if (!is_string($data) || $data === '') {
        return '';
    }
    $eocdPos = strrpos($data, "PK\x05\x06");
    if ($eocdPos === false || strlen($data) < $eocdPos + 22) {
        return '';
    }
    $eocd = unpack('Vsig/vdisk/vcdDisk/vdiskEntries/ventries/Vsize/Voffset/vcommentLen', substr($data, $eocdPos, 22));
    if (!$eocd) {
        return '';
    }
    $offset = (int) ($eocd['offset'] ?? 0);
    $count = (int) ($eocd['entries'] ?? 0);
    $length = strlen($data);
    for ($i = 0; $i < $count; $i++) {
        if ($offset + 46 > $length || substr($data, $offset, 4) !== "PK\x01\x02") {
            break;
        }
        $entry = unpack(
            'Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/vdiskStart/vinternal/Vexternal/VlocalOffset',
            substr($data, $offset, 46)
        );
        if (!$entry) {
            break;
        }
        $nameLen = (int) $entry['nameLen'];
        $extraLen = (int) $entry['extraLen'];
        $commentLen = (int) $entry['commentLen'];
        $name = substr($data, $offset + 46, $nameLen);
        $offset += 46 + $nameLen + $extraLen + $commentLen;
        if ($name !== $target) {
            continue;
        }
        $localOffset = (int) $entry['localOffset'];
        if ($localOffset + 30 > $length || substr($data, $localOffset, 4) !== "PK\x03\x04") {
            return '';
        }
        $local = unpack(
            'Vsig/vversion/vflags/vmethod/vtime/vdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen',
            substr($data, $localOffset, 30)
        );
        if (!$local) {
            return '';
        }
        $dataStart = $localOffset + 30 + (int) $local['nameLen'] + (int) $local['extraLen'];
        $compressed = substr($data, $dataStart, (int) $entry['compSize']);
        $method = (int) $entry['method'];
        if ($method === 0) {
            return $compressed;
        }
        if ($method === 8) {
            $out = @gzinflate($compressed);
            return is_string($out) ? $out : '';
        }
        return '';
    }
    return '';
}

function pcvc_wfsp_docx_node_text(DOMNode $node): string
{
    $ns = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $parts = [];
    foreach ($node->getElementsByTagNameNS($ns, 't') as $textNode) {
        $parts[] = (string) $textNode->textContent;
    }
    return trim(preg_replace('/\s+/u', ' ', implode('', $parts)) ?? '');
}

/** Convert a .docx document body into plain text lines, keeping table rows as pipe-separated lines. */
function pcvc_wfsp_docx_to_text(string $path): string
{
    $xml = pcvc_wfsp_docx_read_entry($path, 'word/document.xml');
    if ($xml === '' || !class_exists('DOMDocument')) {
        return '';
    }
    $ns = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $prevErrors = libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
    libxml_clear_errors();
    libxml_use_internal_errors($prevErrors);
    if (!$loaded) {
        return '';
    }
    $body = $dom->getElementsByTagNameNS($ns, 'body')->item(0);
    if (!$body) {
        return '';
    }
    $lines = [];
    foreach ($body->childNodes as $child) {
        if (!$child instanceof DOMElement) {
            continue;
        }
        if ($child->localName === 'p') {
            $text = pcvc_wfsp_docx_node_text($child);
            if ($text !== '') {
                $lines[] = $text;
            }
            continue;
        }
        if ($child->localName === 'tbl') {
            foreach ($child->getElementsByTagNameNS($ns, 'tr') as $tr) {
                $cells = [];
                foreach ($tr->childNodes as $cell) {
                    if (!$cell instanceof DOMElement || $cell->localName !== 'tc') {
                        continue;
                    }
                    $paragraphs = [];
                    foreach ($cell->getElementsByTagNameNS($ns, 'p') as $paragraph) {
                        $text = pcvc_wfsp_docx_node_text($paragraph);
                        if ($text !== '') {
                            $paragraphs[] = $text;
                        }
                    }
                    $cells[] = implode(' / ', $paragraphs);
                }
                if ($cells !== []) {
                    $lines[] = implode(' | ', $cells);
                }
            }
        }
    }
    return trim(implode("\n", $lines));
}

function pcvc_wfsp_doc_import_prompt(): string
{
    return 'You are reading the attached Weekly Focus Study Application Platforms document for Parrot Canada Visa Consultant. '
        . 'Extract the main platform table and return ONLY valid JSON, with no markdown fences or commentary, in this exact shape: '
        . '{"rows":[{"portal_channel":"","institutions":"","person_in_charge":"","focused_this_week":""}]}. '
        . 'Rules: '
        . '1) Include every data row of the main table, in the same order as the document. Do not include the header row. '
        . '2) portal_channel is the "Application Portal / Channel" column. '
        . '3) institutions is the "Institution(s)" column; join multiple institutions with " / ". '
        . '4) person_in_charge is the "Person In Charge" column; join multiple names with " / ". '
        . '5) focused_this_week is the "Focused this week (Yes/No)" column. If the value is repeated identical entries such as '
        . '"Yes / Yes / Yes / Yes / Yes", return just "Yes"; if repeated "No", return just "No". Keep short explanations such as '
        . '"No (reason)" and do not invent anything. '
        . '6) Ignore the Username, Password, Link and Status columns completely; never output credentials or links. '
        . '7) Do not omit rows and do not add rows that are not in the table. '
        . '8) Keep original spelling of names and institutions. Output JSON only.';
}

/**
 * POST JSON to Gemini using cURL when available, otherwise PHP HTTP streams.
 *
 * @return array{response:string,http:int,error:string}
 */
function pcvc_wfsp_doc_import_http_post(string $url, array $payload, int $timeout = 180): array
{
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => $timeout,
        ]);
        $response = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        return [
            'response' => is_string($response) ? $response : '',
            'http' => $http,
            'error' => (string) $error,
        ];
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nAccept: application/json\r\nContent-Length: " . strlen($body) . "\r\n",
            'content' => $body,
            'timeout' => $timeout,
            'ignore_errors' => true,
            'protocol_version' => 1.1,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);
    $response = @file_get_contents($url, false, $context);
    $http = 0;
    if (isset($http_response_header) && is_array($http_response_header)) {
        foreach ($http_response_header as $headerLine) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $headerLine, $m)) {
                $http = (int) $m[1];
            }
        }
    }
    $error = '';
    if (!is_string($response) || $response === '') {
        $lastError = error_get_last();
        $error = is_array($lastError) ? (string) ($lastError['message'] ?? '') : '';
    }
    return [
        'response' => is_string($response) ? $response : '',
        'http' => $http,
        'error' => $error,
    ];
}

/**
 * @return array{ok:bool,rows:list<array<string,string>>,error:string,chars:int,source:string}
 */
function pcvc_wfsp_analyze_document_file(string $path, string $originalName): array
{
    $out = ['ok' => false, 'rows' => [], 'error' => '', 'chars' => 0, 'source' => ''];
    if (!is_file($path)) {
        $out['error'] = 'The uploaded file could not be read.';
        return $out;
    }
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $size = (int) @filesize($path);
    if ($size <= 0) {
        $out['error'] = 'The uploaded file is empty.';
        return $out;
    }
    if ($size > pcvc_wfsp_doc_import_max_bytes()) {
        $out['error'] = 'The file is larger than 20 MB.';
        return $out;
    }
    $key = pcvc_wfsp_doc_import_gemini_key();
    if ($key === '') {
        $out['error'] = 'Gemini is not configured on the server.';
        return $out;
    }

    $parts = [['text' => pcvc_wfsp_doc_import_prompt()]];
    if ($ext === 'docx') {
        $text = pcvc_wfsp_docx_to_text($path);
        if (trim($text) === '') {
            $out['error'] = 'Could not read text from the Word document.';
            return $out;
        }
        $out['chars'] = strlen($text);
        $out['source'] = 'docx-text';
        $parts[] = ['text' => "Document text:\n" . $text];
    } elseif ($ext === 'pdf') {
        $text = function_exists('pcvc_docvision_pdf_extract_text') ? trim((string) pcvc_docvision_pdf_extract_text($path)) : '';
        if ($size <= 15 * 1024 * 1024) {
            $raw = @file_get_contents($path);
            if (!is_string($raw) || $raw === '') {
                $out['error'] = 'The uploaded PDF could not be read.';
                return $out;
            }
            $out['chars'] = strlen($text);
            $out['source'] = 'pdf-inline';
            $parts[] = ['inline_data' => ['mime_type' => 'application/pdf', 'data' => base64_encode($raw)]];
        } else {
            if ($text === '') {
                $out['error'] = 'Could not extract text from this PDF. Try a smaller PDF.';
                return $out;
            }
            $out['chars'] = strlen($text);
            $out['source'] = 'pdf-text';
            $parts[] = ['text' => "Document text:\n" . $text];
        }
    } else {
        $out['error'] = 'Upload a .docx or .pdf document.';
        return $out;
    }

    $model = pcvc_wfsp_doc_import_gemini_model();
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model)
        . ':generateContent?key=' . rawurlencode($key);
    $payload = [
        'contents' => [['role' => 'user', 'parts' => $parts]],
        'generationConfig' => [
            'temperature' => 0,
            'maxOutputTokens' => 24000,
            'responseMimeType' => 'application/json',
        ],
    ];
    $transport = pcvc_wfsp_doc_import_http_post($url, $payload, 180);
    $response = $transport['response'];
    $http = $transport['http'];
    $curlError = $transport['error'];
    if ($response === '') {
        error_log('[weekly_focus] doc import Gemini request failed: ' . $curlError . ' HTTP ' . $http);
        $out['error'] = 'Gemini could not be reached. Try again.';
        return $out;
    }
    $json = json_decode($response, true);
    if (!is_array($json)) {
        error_log('[weekly_focus] doc import invalid Gemini JSON: HTTP ' . $http);
        $out['error'] = 'Gemini returned an invalid response.';
        return $out;
    }
    if ($http < 200 || $http >= 300 || isset($json['error'])) {
        $msg = (string) ($json['error']['message'] ?? ('HTTP ' . $http));
        error_log('[weekly_focus] doc import Gemini error: ' . mb_substr($msg, 0, 300));
        $out['error'] = 'Gemini could not analyze the document: ' . mb_substr($msg, 0, 180);
        return $out;
    }
    $text = (string) ($json['candidates'][0]['content']['parts'][0]['text'] ?? '');
    if (trim($text) === '') {
        $reason = (string) ($json['candidates'][0]['finishReason'] ?? '');
        $out['error'] = 'Gemini returned no data' . ($reason !== '' ? ' (' . $reason . ')' : '') . '.';
        return $out;
    }
    $text = trim($text);
    if (str_starts_with($text, '```')) {
        $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $text) ?? $text;
    }
    $decoded = json_decode($text, true);
    if (!is_array($decoded)) {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $decoded = json_decode(substr($text, $start, $end - $start + 1), true);
        }
    }
    if (!is_array($decoded)) {
        $out['error'] = 'Gemini did not return a readable table. Please try again.';
        return $out;
    }
    $rawRows = $decoded['rows'] ?? $decoded;
    if (!is_array($rawRows)) {
        $out['error'] = 'Gemini did not return any rows.';
        return $out;
    }
    $rows = [];
    foreach ($rawRows as $raw) {
        if (!is_array($raw)) {
            continue;
        }
        $portal = trim((string) ($raw['portal_channel'] ?? ''));
        $institutions = trim((string) ($raw['institutions'] ?? ''));
        $person = trim((string) ($raw['person_in_charge'] ?? ''));
        $focus = pcvc_wfsp_normalize_focus(trim((string) ($raw['focused_this_week'] ?? '')));
        if ($portal === '' && $institutions === '' && $person === '' && $focus === '') {
            continue;
        }
        $rows[] = [
            'portal_channel' => mb_substr($portal, 0, 255),
            'institutions' => mb_substr($institutions, 0, 4000),
            'person_in_charge' => mb_substr($person, 0, 4000),
            'focused_this_week' => mb_substr($focus, 0, 4000),
        ];
    }
    if ($rows === []) {
        $out['error'] = 'No platform rows were found in the document.';
        return $out;
    }
    $out['ok'] = true;
    $out['rows'] = pcvc_wfsp_sort_rows($rows);
    return $out;
}
