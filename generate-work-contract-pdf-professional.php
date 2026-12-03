<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/english-work-contract-pdf.php';
require_once __DIR__ . '/french-work-contract-pdf.php';

function generateWorkContractPDF(int $contractId): ?string
{
    global $conn;

    $language = 'english';
    $stmt = $conn->prepare('SELECT language FROM work_contracts WHERE id = ? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $contractId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (is_array($row) && !empty($row['language'])) {
            $language = (string) $row['language'];
        }
    }

    if ($language === 'french') {
        return generateProfessionalFrenchWorkPDF($contractId);
    }

    return generateProfessionalEnglishWorkPDF($contractId);
}
