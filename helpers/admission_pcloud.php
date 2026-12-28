<?php
declare(strict_types=1);

require_once __DIR__ . '/env_load.php';
require_once __DIR__ . '/fm_pcloud.php';

const PCVC_ADMISSION_ARCHIVE_HEADER = "MIS admission archive v1\n";

function pcvc_admission_pcloud_request(string $method, array $parameters, ?CURLFile $file = null): array
{
    xander_load_env_file();
    $token = xander_env_get('ADMISSION_PCLOUD_TOKEN') ?: fm_pcloud_token();
    $host = xander_env_get('ADMISSION_PCLOUD_REGION') === 'eu' ? 'eapi.pcloud.com' : 'api.pcloud.com';
    $parameters['access_token'] = $token;
    $url = 'https://' . $host . '/' . $method;
    if ($file === null) {
        $url .= '?' . http_build_query($parameters);
    }

    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    if ($file !== null) {
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, $parameters + ['file' => $file]);
    }
    $raw = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    $result = is_string($raw) ? json_decode($raw, true) : null;
    if ($status !== 200 || !is_array($result) || ($result['result'] ?? null) !== 0) {
        throw new RuntimeException('pCloud archive request failed.', (int)($result['result'] ?? $status));
    }
    return $result;
}

function pcvc_admission_pcloud_key(bool $create): string
{
    $path = getenv('MIS_ADMISSION_PCLOUD_KEY_FILE') ?: dirname(pcvc_admission_letter_directory()) . '/admission-pcloud.key';
    if (is_link($path)) {
        throw new RuntimeException('The archive key must be a private file.');
    }
    $file = @fopen($path, $create ? 'c+b' : 'rb');
    if (!$file) {
        throw new RuntimeException('The admission archive key is unavailable.');
    }
    try {
        if (!flock($file, $create ? LOCK_EX : LOCK_SH)) {
            throw new RuntimeException('Could not lock the admission archive key.');
        }
        $key = stream_get_contents($file);
        if ($key === '' && $create) {
            if (PHP_OS_FAMILY !== 'Windows' && !chmod($path, 0600)) {
                throw new RuntimeException('Could not protect the admission archive key.');
            }
            $key = sodium_crypto_secretbox_keygen();
            if (fwrite($file, $key) !== strlen($key) || !fflush($file)) {
                throw new RuntimeException('Could not save the admission archive key.');
            }
        }
        if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('The admission archive key is invalid.');
        }
        return $key;
    } finally {
        fclose($file);
    }
}

/** Store an encrypted copy. The cloud object name contains no applicant information. */
function pcvc_admission_pcloud_upload(string $path, string $storageName): string
{
    static $folderId = null;
    if ($folderId === null) {
        xander_load_env_file();
        $folderId = xander_env_get('ADMISSION_PCLOUD_FOLDER_ID');
        if ($folderId === '') {
            $folder = pcvc_admission_pcloud_request('createfolderifnotexists', ['folderid' => 0, 'name' => 'MIS Admission Letters']);
            $folderId = (string)($folder['metadata']['folderid'] ?? '');
        }
        if (!ctype_digit($folderId) || $folderId === '0') {
            throw new RuntimeException('The pCloud admission folder is unavailable.');
        }
    }

    $pdf = file_get_contents($path);
    if ($pdf === false) {
        throw new RuntimeException('Could not read the admission PDF for pCloud.');
    }

    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $encrypted = PCVC_ADMISSION_ARCHIVE_HEADER . $nonce . sodium_crypto_secretbox($pdf, $nonce, pcvc_admission_pcloud_key(true));
    unset($pdf);
    $temporary = tempnam(dirname($path), 'pcloud-');
    if ($temporary === false) {
        throw new RuntimeException('Could not stage the encrypted admission PDF.');
    }
    try {
        if (file_put_contents($temporary, $encrypted) !== strlen($encrypted)) {
            throw new RuntimeException('Could not write the encrypted admission PDF.');
        }
        $result = pcvc_admission_pcloud_request(
            'uploadfile',
            ['folderid' => $folderId, 'nopartial' => 1, 'renameifexists' => 1],
            new CURLFile($temporary, 'application/octet-stream', $storageName . '.enc')
        );
        $id = (string)($result['fileids'][0] ?? '');
        if (!ctype_digit($id) || $id === '0') {
            throw new RuntimeException('pCloud did not confirm the admission PDF upload.');
        }
        return $id;
    } finally {
        unlink($temporary);
    }
}

function pcvc_admission_pcloud_read(string $id, string $expectedHash): string
{
    $result = pcvc_admission_pcloud_request('getfilelink', ['fileid' => $id, 'forcedownload' => 1]);
    $host = $result['hosts'][0] ?? '';
    $path = $result['path'] ?? '';
    if (!is_string($host) || !preg_match('/^(?:[a-z0-9-]+\.)+pcloud\.com$/D', $host)
        || !is_string($path) || !str_starts_with($path, '/')) {
        throw new RuntimeException('Invalid pCloud download link.');
    }
    $curl = curl_init('https://' . $host . $path);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    $encrypted = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($status !== 200 || !is_string($encrypted) || !str_starts_with($encrypted, PCVC_ADMISSION_ARCHIVE_HEADER)) {
        throw new RuntimeException('The archived admission PDF is unavailable.');
    }
    $offset = strlen(PCVC_ADMISSION_ARCHIVE_HEADER);
    $nonce = substr($encrypted, $offset, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $pdf = sodium_crypto_secretbox_open(
        substr($encrypted, $offset + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, pcvc_admission_pcloud_key(false)
    );
    if ($pdf === false || ($expectedHash !== '' && !hash_equals($expectedHash, hash('sha256', $pdf)))) {
        throw new RuntimeException('The archived admission PDF could not be verified.');
    }
    return $pdf;
}
