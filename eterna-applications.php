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
require_once __DIR__ . '/helpers/staff_level_clearance.php';
require_once __DIR__ . '/helpers/eterna_application.php';

$viewer = pcvc_application_report_viewer($conn);
if (!edu_mandate_can_review($viewer)) {
    http_response_code(403);
    exit('Admissions staff access required.');
}
$denied = pcvc_staff_level_clearance_denied($conn, $viewer['id']);
$menu = 'eterna_school_management';
if (in_array(pcvc_staff_level_clearance_menu_key($menu), $denied, true)
    || in_array(pcvc_staff_level_clearance_sub_key($menu, 'eterna-applications.php'), $denied, true)) {
    http_response_code(403);
    exit('This page is outside your Level Clearance.');
}

$_SESSION['eterna_review_token'] ??= bin2hex(random_bytes(32));
$token = $_SESSION['eterna_review_token'];
$id = filter_var($_POST['id'] ?? $_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$application = null;
if ($id) {
    $application = $conn->execute_query('SELECT * FROM eterna_applications WHERE id = ?', [$id])->fetch_assoc();
}
if (($id || isset($_GET['document'])) && !$application) {
    http_response_code(404);
    exit('Application not found.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['token'] ?? null;
    if (!is_string($postedToken) || !hash_equals($token, $postedToken)) {
        http_response_code(403);
        exit('Reload the page and try again.');
    }
    if (!$application || ($_POST['action'] ?? '') !== 'review') {
        http_response_code(400);
        exit('Choose an application to review.');
    }
    $conn->execute_query(
        "UPDATE eterna_applications SET status = 'reviewed', reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP
         WHERE id = ? AND status = 'pending'",
        [$viewer['id'], $id]
    );
    header('Location: eterna-applications.php?id=' . $id, true, 303);
    exit;
}
session_write_close();

$documents = $application ? json_decode($application['documents'], true, 512, JSON_THROW_ON_ERROR) : [];
if (isset($_GET['document'])) {
    $kind = $_GET['document'];
    $filename = is_string($kind) && in_array($kind, ETERNA_APPLICATION_DOCUMENTS, true) ? ($documents[$kind] ?? '') : '';
    $path = edu_mandate_document_path($filename, eterna_application_storage_dir());
    if ($path === null) {
        http_response_code(404);
        exit('Document not found.');
    }
    $extension = pathinfo($filename, PATHINFO_EXTENSION);
    header('Content-Type: ' . EDU_MANDATE_FILE_TYPES[$extension]);
    header('Content-Disposition: attachment; filename="' . $application['reference_id'] . '-' . $kind . '.' . $extension . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

$rows = [];
$statuses = ['all' => 'All', 'pending' => 'Pending', 'reviewed' => 'Reviewed'];
$selectedStatus = $_GET['status'] ?? null;
$status = is_string($selectedStatus) && isset($statuses[$selectedStatus]) ? $selectedStatus : 'all';
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]) ?: 1;
$hasNext = false;
if (!$application) {
    $offset = ($page - 1) * 50;
    $rows = $conn->execute_query(
        "SELECT id, reference_id, full_name, email, course, status, created_at FROM eterna_applications
         WHERE (? = 'all' OR status = ?) ORDER BY id DESC LIMIT 51 OFFSET $offset",
        [$status, $status]
    )->fetch_all(MYSQLI_ASSOC);
    $hasNext = count($rows) === 51;
    if ($hasNext) {
        array_pop($rows);
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Eterna Short Course Applications</title>
    <link rel="stylesheet" href="assets/edu-mandate/form.css?v=5">
    <link rel="stylesheet" href="assets/edu-mandate/review.css">
    <style>
        .review-status.reviewed { background: #dcefe2; color: #19492f; }
        dl.fields { margin: 14px 0 20px; }
        dt { font-weight: 650; }
        dd { margin: 0; overflow-wrap: anywhere; }
    </style>
</head>
<body>
<main class="mandate-shell review-shell">
    <header class="review-header">
        <h1>Eterna Short Course Applications</h1>
        <?php if ($application): ?>
            <a class="button secondary" href="eterna-applications.php">Back to applications</a>
        <?php else: ?>
            <a class="button secondary" href="eterna-application.php" target="_blank" rel="noopener">Open application form</a>
        <?php endif; ?>
    </header>
    <?php if ($application): ?>
        <?php $values = json_decode($application['form_data'], true, 512, JSON_THROW_ON_ERROR); ?>
        <section class="panel">
            <h2><?= edu_mandate_html($application['full_name']) ?></h2>
            <p><?= edu_mandate_html($application['reference_id']) ?> · <?= edu_mandate_html($application['created_at']) ?> · <span class="review-status <?= $application['status'] ?>"><?= $statuses[$application['status']] ?></span></p>
            <dl class="fields">
                <?php foreach (ETERNA_APPLICATION_FIELDS as $name => [$label]): ?>
                    <?php if (($values[$name] ?? '') === '') continue; ?>
                    <div<?= $name === 'notes' ? ' class="wide"' : '' ?>>
                        <dt><?= $label ?></dt>
                        <dd><?= nl2br(edu_mandate_html($values[$name])) ?></dd>
                    </div>
                <?php endforeach; ?>
            </dl>
            <h2>Supporting documents</h2>
            <?php if ($documents === []): ?><p>No documents uploaded.</p><?php endif; ?>
            <?php foreach (ETERNA_APPLICATION_DOCUMENTS as $kind): ?>
                <?php if (isset($documents[$kind])): ?>
                    <a class="document-link" href="?id=<?= (int) $id ?>&amp;document=<?= $kind ?>"><?= EDU_MANDATE_DOCUMENTS[$kind][0] ?></a>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if ($application['status'] === 'pending'): ?>
                <form method="post" class="submit-panel">
                    <input type="hidden" name="token" value="<?= edu_mandate_html($token) ?>">
                    <input type="hidden" name="id" value="<?= (int) $id ?>">
                    <button class="button" type="submit" name="action" value="review">Mark as reviewed</button>
                </form>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <div class="review-tools">
            <nav aria-label="Filter by status">
                <?php foreach ($statuses as $key => $label): ?>
                    <a class="filter<?= $key === $status ? ' active' : '' ?>" href="?status=<?= $key ?>"><?= $label ?></a>
                <?php endforeach; ?>
            </nav>
        </div>
        <?php if ($rows === []): ?>
            <p class="panel">No applications in this view.</p>
        <?php else: ?>
            <div class="review-table">
                <table>
                    <thead><tr><th scope="col">Applicant</th><th scope="col">Preferred course</th><th scope="col">Submitted</th><th scope="col">Status</th><th scope="col">Application</th></tr></thead>
                    <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td data-label="Applicant"><strong><?= edu_mandate_html($row['full_name']) ?></strong><br><?= edu_mandate_html($row['email']) ?><br><small><?= edu_mandate_html($row['reference_id']) ?></small></td>
                                <td data-label="Preferred course"><?= edu_mandate_html($row['course']) ?></td>
                                <td data-label="Submitted"><?= edu_mandate_html($row['created_at']) ?></td>
                                <td data-label="Status"><span class="review-status <?= $row['status'] ?>"><?= $statuses[$row['status']] ?></span></td>
                                <td data-label="Application"><a href="?id=<?= (int) $row['id'] ?>">View application</a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <nav class="paging" aria-label="Pages">
            <?php if ($page > 1): ?><a class="filter" href="?status=<?= $status ?>&amp;page=<?= $page - 1 ?>">Previous</a><?php endif; ?>
            <?php if ($hasNext): ?><a class="filter" href="?status=<?= $status ?>&amp;page=<?= $page + 1 ?>">Next</a><?php endif; ?>
        </nav>
    <?php endif; ?>
</main>
</body>
</html>
