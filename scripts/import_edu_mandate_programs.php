<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/vendor/autoload.php';

$path = $argv[1] ?? '';
if (!is_file($path)) {
    fwrite(STDERR, "Usage: php scripts/import_edu_mandate_programs.php <country-workbook.xlsx>\n");
    exit(1);
}

try {
    $reader = new PhpOffice\PhpSpreadsheet\Reader\Xlsx();
    $reader->setReadDataOnly(true);
    $book = $reader->load($path);
    $index = $book->getSheetByName('Institution index');
    if (!$index || $index->getCell('B5')->getValue() !== 'Country' || $index->getCell('D5')->getValue() !== 'Listed entries') {
        throw new RuntimeException('The institution index could not be recognized.');
    }

    $schools = [];
    $sourceCounts = [];
    $countryNames = array_diff($book->getSheetNames(), ['Institution index']);
    foreach ($index->rangeToArray('B6:F' . $index->getHighestDataRow(), null, false, false) as [$country, $name, $count, $coverage, $source]) {
        if (!in_array($country, $countryNames, true) || $name === null) {
            continue;
        }
        $country = trim((string) $country);
        $name = trim((string) $name);
        $key = $country . "\n" . $name;
        if (isset($schools[$key]) || $name === '' || !is_numeric($count)) {
            throw new RuntimeException('Invalid or duplicate institution index row: ' . $name);
        }
        $schools[$key] = [$country, $name, trim((string) $source), (int) $count];
        $sourceCounts[$key] = 0;
    }

    $programs = [];
    $counts = [];
    foreach ($countryNames as $country) {
        $sheet = $book->getSheetByName($country);
        if ($sheet->getCell('B5')->getValue() !== 'University / institution' || $sheet->getCell('D5')->getValue() !== 'Program title') {
            throw new RuntimeException('Unrecognized program columns in ' . $country);
        }
        $counts[$country] = 0;
        foreach ($sheet->rangeToArray('B6:G' . $sheet->getHighestDataRow(), null, false, false) as $row) {
            [$name, $level, $title, $specializations, $campus, $source] = array_map(static fn($cell) => trim((string) $cell), $row);
            if ($name === '' && $title === '') {
                continue;
            }
            $schoolKey = $country . "\n" . $name;
            if (!isset($schools[$schoolKey]) || $level === '' || $title === '') {
                throw new RuntimeException('Missing institution, study level, or title in ' . $country . ': ' . $name);
            }
            $key = hash('sha256', json_encode([$country, $name, $level, $title, $campus], JSON_THROW_ON_ERROR));
            if (isset($programs[$key])) {
                throw new RuntimeException('Duplicate program in ' . $country . ': ' . $title);
            }
            $programs[$key] = [$schoolKey, $level, $title, $campus, $specializations, $source];
            $sourceCounts[$schoolKey]++;
            $counts[$country]++;
        }
    }
    foreach ($schools as $key => [$country, $name, , $expected]) {
        if ($sourceCounts[$key] !== $expected) {
            throw new RuntimeException('Program count differs from the index: ' . $country . ' / ' . $name);
        }
    }
    if ($programs === []) {
        throw new RuntimeException('No programs found in the workbook.');
    }

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    require dirname(__DIR__) . '/db.php';
    $conn->begin_transaction();
    try {
        $insertSchool = $conn->prepare(
            'INSERT INTO edu_mandate_institutions (country, name, name_only_source) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), name_only_source = VALUES(name_only_source)'
        );
        $schoolIds = [];
        foreach ($schools as $key => [$country, $name, $source]) {
            $insertSchool->execute([$country, $name, $source]);
            $schoolIds[$key] = $conn->insert_id;
        }
        $insertProgram = $conn->prepare(
            'INSERT INTO edu_mandate_programs (institution_id, source_key, study_level, title, campus, specializations, workbook_reference)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE specializations = VALUES(specializations), workbook_reference = VALUES(workbook_reference)'
        );
        foreach ($programs as $key => [$schoolKey, $level, $title, $campus, $specializations, $source]) {
            $insertProgram->execute([$schoolIds[$schoolKey], $key, $level, $title, $campus, $specializations, $source]);
        }
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
    echo json_encode(['institutions' => count($schools), 'programs' => array_sum($counts), 'by_country' => $counts], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
