<?php
declare(strict_types=1);

session_start();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
if (empty($_SESSION['id']) && empty($_SESSION['admin_id'])) {
    header('Location: admin-login.php');
    exit;
}
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers/edu_mandate.php';
if (!edu_mandate_can_review($conn)) {
    http_response_code(403);
    exit('Admissions staff access required.');
}
session_write_close();

if (isset($_GET['document'])) {
    $id = filter_var($_GET['document'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $kind = $_GET['kind'] ?? '';
    $filename = '';
    if ($id && is_string($kind) && isset(EDU_MANDATE_DOCUMENTS[$kind])) {
        $stmt = $conn->prepare('SELECT identity_file, academic_file FROM edu_mandate_applications WHERE id = ?');
        $stmt->execute([$id]);
        $filename = $stmt->get_result()->fetch_assoc()[$kind] ?? '';
    }
    $path = edu_mandate_storage_dir() . '/' . $filename;
    if (!preg_match('/^[a-f0-9]{32}\.(pdf|png|jpg)$/D', $filename) || !is_readable($path) || !is_file($path)) {
        http_response_code(404);
        exit('Document not found.');
    }
    $extension = pathinfo($filename, PATHINFO_EXTENSION);
    $types = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg'];
    $downloadName = $kind === 'identity_file' ? 'passport-or-id' : 'transcript-or-certificate';
    header('Content-Type: ' . $types[$extension]);
    header('Content-Disposition: attachment; filename="' . $downloadName . '.' . $extension . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

$search = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 180) : '';
$like = '%' . $search . '%';
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]) ?: 1;
$offset = ($page - 1) * 50;
$stmt = $conn->prepare(
    "SELECT a.*, p.title, p.study_level, p.campus, i.name AS institution, i.country
     FROM edu_mandate_applications a
     INNER JOIN edu_mandate_programs p ON p.id = a.program_id
     INNER JOIN edu_mandate_institutions i ON i.id = p.institution_id
     WHERE a.full_name LIKE ? OR a.email LIKE ? OR a.reference_id LIKE ?
     ORDER BY a.id DESC LIMIT 51 OFFSET {$offset}"
);
$stmt->execute([$like, $like, $like]);
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$hasNext = count($rows) > 50;
if ($hasNext) {
    array_pop($rows);
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>EDU Mandate Applications</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container-fluid py-4 px-md-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h1 class="h4 mb-0">EDU Mandate Applications</h1>
        <a href="edu-mandate.php" target="_blank" rel="noopener" class="btn btn-success">Open student form</a>
    </div>
    <form method="get" class="d-flex gap-2 mb-3" role="search">
        <input class="form-control" style="max-width: 320px" aria-label="Search applications" name="q"
            placeholder="Student name, email, or reference" value="<?= edu_mandate_html($search) ?>">
        <button class="btn btn-outline-dark">Search</button>
    </form>
    <div class="table-responsive">
    <table class="table table-striped align-middle">
        <thead><tr><th>Student</th><th>Study choice</th><th>Attachments</th><th>Submitted</th></tr></thead>
        <tbody>
        <?php if ($rows === []): ?><tr><td colspan="4">No applications found.</td></tr><?php endif; ?>
        <?php foreach ($rows as $row): ?>
            <tr>
                <td><strong><?= edu_mandate_html($row['full_name']) ?></strong><br>
                    <?= edu_mandate_html($row['email']) ?><br><?= edu_mandate_html($row['phone']) ?><br>
                    <?php if ($row['residence'] !== ''): ?>Residence: <?= edu_mandate_html($row['residence']) ?><br><?php endif; ?>
                    <?php if ($row['highest_qualification'] !== ''): ?>Qualification: <?= edu_mandate_html($row['highest_qualification']) ?><br><?php endif; ?>
                    <small><?= edu_mandate_html($row['reference_id']) ?></small></td>
                <td><strong><?= edu_mandate_html($row['title']) ?></strong><br>
                    <?= edu_mandate_html(implode(' · ', array_filter([$row['institution'], $row['country'], $row['study_level'], $row['campus']]))) ?>
                    <?php if ($row['specialization'] !== ''): ?><br><?= edu_mandate_html($row['specialization']) ?><?php endif; ?>
                </td>
                <td>
                    <?php foreach (EDU_MANDATE_DOCUMENTS as $kind => $label): ?>
                        <?php if ($row[$kind] !== ''): ?><a class="d-block" href="?document=<?= (int) $row['id'] ?>&amp;kind=<?= $kind ?>"><?= edu_mandate_html($label) ?></a><?php endif; ?>
                    <?php endforeach; ?>
                    <?php if ($row['identity_file'] === '' && $row['academic_file'] === ''): ?>None<?php endif; ?>
                </td>
                <td><?= edu_mandate_html($row['created_at']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php if ($page > 1): ?><a class="btn btn-outline-dark" href="?q=<?= rawurlencode($search) ?>&amp;page=<?= $page - 1 ?>">Previous page</a><?php endif; ?>
    <?php if ($hasNext): ?><a class="btn btn-outline-dark" href="?q=<?= rawurlencode($search) ?>&amp;page=<?= $page + 1 ?>">Next page</a><?php endif; ?>
</main>
</body>
</html>
