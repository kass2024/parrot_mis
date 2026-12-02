<?php
declare(strict_types=1);

session_name('DONGSEO_GRADUATE_APPLICATION');
session_start();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
require_once __DIR__ . '/helpers/dongseo_forms.php';

$dongseoProgram = 'graduate';
$sessionKey = 'dongseo_graduate_token';
$_SESSION[$sessionKey] ??= bin2hex(random_bytes(32));
$errors = [];
$values = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submitted = $_POST['fields'] ?? null;
    $token = $_POST['token'] ?? null;
    if (!is_string($token) || !hash_equals((string) $_SESSION[$sessionKey], $token) || !is_array($submitted)) {
        http_response_code(400);
        $errors[] = 'Reload the form and try again.';
    } else {
        $values = dongseo_collect_fields($dongseoProgram, $submitted, $errors);
        $photoFile = isset($_FILES['photo']) && is_array($_FILES['photo']) ? $_FILES['photo'] : ['error' => UPLOAD_ERR_NO_FILE];
        if ($errors === []) {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            try {
                require __DIR__ . '/db.php';
                dongseo_ensure_schema($conn, $dongseoProgram);
                $reference = 'KGP-' . strtoupper(bin2hex(random_bytes(7)));
                $photoPath = dongseo_store_photo($dongseoProgram, $reference, $photoFile, $errors);
                if ($errors === [] && $photoPath !== null) {
                    $values['photo_path'] = $photoPath;
                    $payload = json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    $table = dongseo_program($dongseoProgram)['table'];
                    $stmt = $conn->prepare(
                        "INSERT INTO `{$table}` (reference_id, given_name, surname, email, form_data) VALUES (?, ?, ?, ?, ?)"
                    );
                    $stmt->bind_param(
                        'sssss',
                        $reference,
                        $values['en_first'],
                        $values['en_last'],
                        $values['email'],
                        $payload
                    );
                    $stmt->execute();
                    $stmt->close();
                    $fullName = trim($values['en_first'] . ' ' . $values['en_last']);
                    try {
                        dongseo_send_submission_receipt($dongseoProgram, $values['email'], $fullName, $reference);
                    } catch (Throwable $mailError) {
                        error_log('Korea graduate receipt failed (' . $mailError->getMessage() . ')');
                    }
                    $_SESSION['dongseo_graduate_receipt'] = $reference;
                    $_SESSION['dongseo_graduate_receipt_email'] = $values['email'];
                    $_SESSION[$sessionKey] = bin2hex(random_bytes(32));
                    header('Location: korea-graduate-application.php?submitted=1', true, 303);
                    exit;
                }
                http_response_code(422);
            } catch (Throwable $error) {
                error_log('Korea graduate submit failed (' . $error->getMessage() . ')');
                $errors[] = 'The application could not be saved. Please try again.';
                http_response_code(503);
            }
        } else {
            http_response_code(422);
        }
    }
}

$receipt = isset($_GET['submitted']) && $_SERVER['REQUEST_METHOD'] === 'GET'
    ? (string) ($_SESSION['dongseo_graduate_receipt'] ?? '')
    : '';
$receiptEmail = $receipt !== '' ? (string) ($_SESSION['dongseo_graduate_receipt_email'] ?? '') : '';
require __DIR__ . '/includes/dongseo_application_form.php';
