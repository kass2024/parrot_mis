<?php
declare(strict_types=1);

require_once __DIR__ . '/contract_signature_image.php';
require_once __DIR__ . '/work_contract_invoice.php';

const PORTUGAL_CONTRACT_TITLE = 'PORTUGAL WAREHOUSE WORKER RECRUITMENT SERVICE AGREEMENT';
const PORTUGAL_CONTRACT_REPRESENTATIVE = 'Dr. Jean Pierre Twajamahoro';
const PORTUGAL_CONTRACT_REPRESENTATIVE_TITLE = 'Owner & Managing Director';

function portugal_contract_ensure_schema(mysqli $conn): void
{
    $conn->query(
        "CREATE TABLE IF NOT EXISTS portugal_work_contracts (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            contract_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            reference_number VARCHAR(28) NOT NULL,
            agreement_date DATE NOT NULL,
            representative_name VARCHAR(180) NOT NULL,
            representative_title VARCHAR(120) NOT NULL,
            include_company_signature TINYINT(1) NOT NULL DEFAULT 0,
            client_name VARCHAR(180) DEFAULT NULL,
            passport_number VARCHAR(64) DEFAULT NULL,
            nationality VARCHAR(100) DEFAULT NULL,
            date_of_birth DATE DEFAULT NULL,
            address VARCHAR(400) DEFAULT NULL,
            phone VARCHAR(64) DEFAULT NULL,
            email VARCHAR(254) DEFAULT NULL,
            application_reference VARCHAR(100) DEFAULT NULL,
            signing_place VARCHAR(100) DEFAULT NULL,
            signature_image MEDIUMTEXT DEFAULT NULL,
            signed_pdf MEDIUMBLOB DEFAULT NULL,
            status ENUM('pending', 'signed') NOT NULL DEFAULT 'pending',
            created_by INT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            signed_at DATETIME DEFAULT NULL,
            sent_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY portugal_contract_token (contract_token),
            UNIQUE KEY portugal_contract_reference (reference_number),
            KEY portugal_signed_contracts (status, signed_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

function portugal_contract_h(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function portugal_contract_staff(mysqli $conn): array
{
    require_once __DIR__ . '/role.php';
    $viewer = pcvc_application_report_viewer($conn);
    if ($viewer['id'] < 1 || $viewer['account_type'] !== 'personal'
        || !(pcvc_is_staff_role($viewer['role']) || pcvc_is_superadmin_role($viewer['role'])
            || pcvc_is_admission_manager_role($viewer['role']))) {
        http_response_code(403);
        exit('Staff access required.');
    }
    return $viewer;
}

function portugal_contract_today(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d');
}

function portugal_contract_date_label(string $date): string
{
    return $date !== '' ? substr($date, 8, 2) . '/' . substr($date, 5, 2) . '/' . substr($date, 0, 4) : '';
}

function portugal_contract_fields(): array
{
    return [
        'client_name' => ['Full Name', 'text', 180, true],
        'passport_number' => ['Passport Number', 'text', 64, true],
        'nationality' => ['Nationality', 'text', 100, true],
        'date_of_birth' => ['Date of Birth', 'date', 10, true],
        'address' => ['Address', 'textarea', 400, true],
        'phone' => ['Telephone', 'tel', 64, true],
        'email' => ['Email', 'email', 254, true],
        'application_reference' => ['Application Ref', 'text', 100, false],
        'signing_place' => ['Place', 'text', 100, true],
    ];
}

function portugal_contract_collect(array $input): array
{
    $values = [];
    foreach (portugal_contract_fields() as $key => [$label, $type, $limit, $required]) {
        $value = is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        if (($required && $value === '') || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $limit) {
            throw new InvalidArgumentException('Enter a valid value for ' . $label . '.');
        }
        $values[$key] = $value;
    }
    if (!filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Enter a valid email address.');
    }
    $dob = DateTimeImmutable::createFromFormat('!Y-m-d', $values['date_of_birth']);
    if (!$dob || $dob->format('Y-m-d') !== $values['date_of_birth'] || $values['date_of_birth'] >= portugal_contract_today()) {
        throw new InvalidArgumentException('Enter a valid date of birth.');
    }
    if (($input['confirm_signing'] ?? '') !== '1') {
        throw new InvalidArgumentException('Confirm that you have read the agreement before signing.');
    }
    $signature = $input['signature'] ?? '';
    $raw = is_string($signature) && strlen($signature) <= 450000 && str_starts_with($signature, 'data:image/png;base64,')
        ? contract_signature_raw_bytes($signature) : null;
    $size = $raw !== null ? @getimagesizefromstring($raw) : false;
    if (!$size || $size[2] !== IMAGETYPE_PNG || $size[0] > 900 || $size[1] > 300) {
        throw new InvalidArgumentException('Draw your signature before submitting.');
    }
    if (function_exists('imagecreatefromstring')) {
        $image = @imagecreatefromstring($raw);
        if (!$image) {
            throw new InvalidArgumentException('Draw your signature again before submitting.');
        }
        imagepalettetotruecolor($image);
        $hasInk = false;
        for ($y = 0; $y < $size[1] && !$hasInk; $y++) {
            for ($x = 0; $x < $size[0]; $x++) {
                $rgba = imagecolorat($image, $x, $y);
                if (($rgba >> 24 & 127) < 100 && ($rgba & 0xffffff) < 0xf0f0f0) {
                    $hasInk = true;
                    break;
                }
            }
        }
        if (!$hasInk) {
            throw new InvalidArgumentException('Draw your signature before submitting.');
        }
    }
    $values['signature_image'] = $signature;
    return $values;
}

function portugal_contract_asset(string $path): string
{
    $bytes = file_get_contents(dirname(__DIR__) . '/' . $path);
    if ($bytes === false) {
        throw new RuntimeException('A contract image could not be loaded.');
    }
    return 'data:image/png;base64,' . base64_encode($bytes);
}

function portugal_contract_pdf(array $contract): string
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $editable = false;
    $pdf = new Dompdf\Dompdf(new Dompdf\Options(['isRemoteEnabled' => false]));
    ob_start();
    try {
        require dirname(__DIR__) . '/templates/portugal-work-document.php';
        $content = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    $css = file_get_contents(dirname(__DIR__) . '/assets/work-contract/portugal.css');
    $pdf->loadHtml('<!doctype html><html><head><meta charset="utf-8"><style>' . $css
        . '</style></head><body class="pt-pdf">' . $content . '</body></html>', 'UTF-8');
    $pdf->setPaper('A4');
    $pdf->render();
    return $pdf->output();
}

function portugal_contract_send_copy(array $contract): bool
{
    require_once __DIR__ . '/mail_smtp.php';
    $temp = tempnam(sys_get_temp_dir(), 'portugal-contract-');
    if ($temp === false) {
        return false;
    }
    $path = $temp . '.pdf';
    if (!rename($temp, $path)) {
        unlink($temp);
        return false;
    }
    try {
        if (file_put_contents($path, $contract['signed_pdf']) !== strlen($contract['signed_pdf'])) {
            return false;
        }
        return sendSMTPMail(
            $contract['email'],
            'Your signed Portugal recruitment service agreement · ' . $contract['reference_number'],
            '<p>Dear ' . portugal_contract_h($contract['client_name']) . ',</p>'
                . '<p>Your signed Portugal Warehouse Worker Recruitment Service Agreement is attached.</p>'
                . '<p>Parrot Canada Visa Consultant Co. Ltd</p>',
            [['path' => $path, 'name' => $contract['reference_number'] . '.pdf']]
        );
    } finally {
        unlink($path);
    }
}

function portugal_contract_download(string $reference, string $bytes): never
{
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $reference . '.pdf"');
    header('X-Content-Type-Options: nosniff');
    echo $bytes;
    exit;
}
