<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/english-work-contract-pdf.php';

function generateWorkContractPDF(int $contractId): ?string
{
    global $conn;
    return generateProfessionalEnglishWorkPDF($contractId);
}
