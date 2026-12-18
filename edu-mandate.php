<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers/edu_mandate.php';
session_name('EDU_MANDATE_FORM');
session_start();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__ . '/db.php';

if (isset($_GET['programs']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    $institutionId = filter_var($_GET['programs'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    echo json_encode($institutionId ? edu_mandate_programs($conn, $institutionId) : [], JSON_THROW_ON_ERROR);
    exit;
}

header('Cache-Control: private, no-store');
$_SESSION['edu_mandate_token'] ??= bin2hex(random_bytes(32));
$token = $_SESSION['edu_mandate_token'];
$values = [];
$error = '';
$fields = [
    'full_name' => ['Full name', 'text', 180, 'name', true],
    'email' => ['Email', 'email', 254, 'email', true],
    'phone' => ['Phone or WhatsApp', 'tel', 50, 'tel', true],
    'residence' => ['Country of residence', 'text', 100, 'country-name', false],
    'highest_qualification' => ['Highest qualification', 'text', 180, 'off', false],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $documents = [];
    try {
        $postedToken = $_POST['token'] ?? null;
        if (!is_string($postedToken) || !hash_equals($token, $postedToken)) {
            throw new InvalidArgumentException('Reload the form and try again. Attached documents must be 5 MB or less each.');
        }
        foreach (array_merge(array_keys($fields), ['country', 'institution', 'program', 'specialization']) as $name) {
            $value = $_POST[$name] ?? '';
            $values[$name] = is_string($value) ? trim($value) : '';
        }
        foreach ($fields as $name => [$label, , $limit, , $required]) {
            $value = $values[$name];
            if (($required && $value === '') || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit) {
                throw new InvalidArgumentException('Enter a valid value for ' . $label . '.');
            }
        }
        if (!filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Enter a valid email address.');
        }
        $programId = filter_var($values['program'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $institutionId = filter_var($values['institution'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $program = $programId && $institutionId && mb_strlen($values['country'], 'UTF-8') <= 100
            ? edu_mandate_selected_program($conn, $programId, $institutionId, $values['country']) : null;
        if ($program === null) {
            throw new InvalidArgumentException('Choose a country, institution, and program from the list.');
        }
        $specialization = $values['specialization'];
        if ($specialization !== '' && !in_array($specialization, edu_mandate_specializations($program['specializations']), true)) {
            throw new InvalidArgumentException('Choose a specialization listed for your program.');
        }
        foreach (EDU_MANDATE_DOCUMENTS as $field => $label) {
            $documents[$field] = edu_mandate_store_document($field);
        }
        $reference = 'EDU-' . strtoupper(bin2hex(random_bytes(6)));
        $stmt = $conn->prepare(
            'INSERT INTO edu_mandate_applications
                (reference_id, full_name, email, phone, residence, highest_qualification, program_id, specialization, identity_file, academic_file)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $reference, $values['full_name'], $values['email'], $values['phone'], $values['residence'],
            $values['highest_qualification'], $programId, $specialization, $documents['identity_file'], $documents['academic_file'],
        ]);
        $_SESSION['edu_mandate_receipt'] = $reference;
        $_SESSION['edu_mandate_token'] = bin2hex(random_bytes(32));
        header('Location: edu-mandate.php?submitted=1', true, 303);
        exit;
    } catch (Throwable $failure) {
        foreach (array_filter($documents) as $filename) {
            unlink(edu_mandate_storage_dir() . '/' . $filename);
        }
        if ($failure instanceof InvalidArgumentException) {
            http_response_code(422);
            $error = $failure->getMessage();
        } else {
            http_response_code(503);
            error_log('EDU Mandate submission failed (' . $failure->getCode() . ')');
            $error = 'The application could not be saved. Please try again.';
        }
    }
}

$receipt = isset($_GET['submitted']) ? ($_SESSION['edu_mandate_receipt'] ?? '') : '';
$institutions = edu_mandate_institutions($conn);
$countries = array_unique(array_column($institutions, 'country'));
$jsonFlags = JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= edu_mandate_html(EDU_MANDATE_TITLE) ?></title>
<style>
* { box-sizing: border-box; }
body { margin: 0; background: #f1f5ef; color: #18271c; font: 16px/1.5 system-ui, sans-serif; }
main { max-width: 850px; margin: 28px auto; padding: 0 16px 28px; }
header { padding: 26px 28px; background: #264b2d; color: #fff; border-radius: 14px 14px 0 0; }
h1 { font-size: clamp(1.35rem, 3.5vw, 1.95rem); line-height: 1.2; margin: 0; }
h2 { font-size: 1.15rem; margin: 0 0 12px; }
form, .receipt { padding: 24px 28px; background: #fff; border: 1px solid #d9e4d8; border-radius: 0 0 14px 14px; }
section + section { margin-top: 24px; padding-top: 20px; border-top: 1px solid #d9e4d8; }
.fields { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px 16px; }
.fields [hidden] { display: none; }
.wide { grid-column: 1 / -1; }
label { display: block; font-weight: 600; }
input, select { display: block; width: 100%; min-height: 42px; margin-top: 4px; padding: 8px; border: 1px solid #9aaa9e; border-radius: 5px; background: white; color: inherit; font: inherit; }
input[type="file"] { font-size: .92rem; }
:focus-visible { outline: 2px solid #24614c; outline-offset: 2px; }
.hint { margin: 0 0 12px; color: #4d5c50; font-size: .92rem; }
.error { margin: 0 0 18px; padding: 10px 12px; border: 1px solid #af443f; border-radius: 5px; color: #8a241f; }
button { padding: 11px 20px; background: #264b2d; color: #fff; border: 0; border-radius: 6px; font: inherit; font-weight: 700; cursor: pointer; }
button:disabled { opacity: .65; cursor: default; }
.submit { margin-top: 24px; }
@media (max-width: 580px) {
    main { margin-top: 12px; }
    header, form, .receipt { padding: 20px 16px; }
    .fields { grid-template-columns: 1fr; }
}
</style>
</head>
<body>
<main>
    <header><h1><?= edu_mandate_html(EDU_MANDATE_TITLE) ?></h1></header>
    <?php if ($receipt !== ''): ?>
    <div class="receipt">
        <h2>Application received</h2>
        <p>Keep your reference number <strong><?= edu_mandate_html($receipt) ?></strong>.</p>
        <a href="edu-mandate.php">Start another application</a>
    </div>
    <?php else: ?>
    <form id="mandate-form" method="post" action="edu-mandate.php" enctype="multipart/form-data">
        <input type="hidden" name="token" value="<?= edu_mandate_html($token) ?>">
        <?php if ($error !== ''): ?><p class="error" role="alert"><?= edu_mandate_html($error) ?></p><?php endif; ?>
        <section>
            <h2>Student information</h2>
            <div class="fields">
                <?php foreach ($fields as $name => [$label, $type, $limit, $autocomplete, $required]): ?>
                <label><?= edu_mandate_html($label) ?><?= $required ? '' : ' (optional)' ?>
                    <input type="<?= $type ?>" name="<?= $name ?>" autocomplete="<?= $autocomplete ?>" maxlength="<?= $limit ?>"
                        value="<?= edu_mandate_html($values[$name] ?? '') ?>" <?= $required ? 'required' : '' ?>>
                </label>
                <?php endforeach; ?>
            </div>
        </section>
        <section>
            <h2>Study choice</h2>
            <div class="fields">
                <label>Study destination
                    <select id="country" name="country" required>
                        <option value="">Choose a country</option>
                        <?php foreach ($countries as $country): ?>
                            <option value="<?= edu_mandate_html($country) ?>" <?= ($values['country'] ?? '') === $country ? 'selected' : '' ?>><?= edu_mandate_html($country) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>University or institution
                    <select id="institution" name="institution" required disabled><option value="">Choose an institution</option></select>
                </label>
                <label class="wide">Program
                    <select id="program" name="program" required disabled><option value="">Choose a program</option></select>
                </label>
                <label class="wide" id="specialization-label" hidden>Specialization (optional)
                    <select id="specialization" name="specialization" disabled><option value="">Choose a specialization</option></select>
                </label>
            </div>
            <p id="catalog-status" class="hint" role="status"></p>
            <noscript><p class="error">Enable JavaScript to select a program and submit this form.</p></noscript>
        </section>
        <section>
            <h2>Attachments</h2>
            <p class="hint">Optional. PDF, JPG, or PNG, up to 5 MB per file.</p>
            <div class="fields">
                <?php foreach (EDU_MANDATE_DOCUMENTS as $field => $label): ?>
                <label><?= edu_mandate_html($label) ?>
                    <input type="file" name="<?= $field ?>" accept="application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png">
                </label>
                <?php endforeach; ?>
            </div>
        </section>
        <button type="submit" id="submit-mandate" class="submit" disabled>Submit application</button>
    </form>
    <script type="application/json" id="mandate-catalog"><?= json_encode([
        'institutions' => $institutions,
        'institution' => $values['institution'] ?? '',
        'program' => $values['program'] ?? '',
        'specialization' => $values['specialization'] ?? '',
    ], $jsonFlags) ?></script>
    <script>
    const initial = JSON.parse(document.getElementById('mandate-catalog').textContent);
    const country = document.getElementById('country');
    const institution = document.getElementById('institution');
    const program = document.getElementById('program');
    const specialization = document.getElementById('specialization');
    const specializationLabel = document.getElementById('specialization-label');
    const status = document.getElementById('catalog-status');
    const submit = document.getElementById('submit-mandate');
    let requestNumber = 0;
    let programs = [];

    function setOptions(select, prompt, options, selected = '') {
        select.replaceChildren(new Option(prompt, ''), ...options.map(([id, text]) => new Option(text, id)));
        select.value = options.some(([id]) => String(id) === String(selected)) ? selected : '';
        select.disabled = options.length === 0;
    }

    function updateSpecializations(selected = '') {
        const choice = programs.find(item => String(item.id) === program.value);
        const options = choice?.specializations.split(/\s*;\s*/).filter(Boolean) ?? [];
        setOptions(specialization, 'Choose a specialization', options.map(value => [value, value]), selected);
        specializationLabel.hidden = options.length === 0;
        submit.disabled = !choice;
    }

    async function loadPrograms(selectedProgram = '', selectedSpecialization = '') {
        const activeRequest = ++requestNumber;
        const schoolId = institution.value;
        programs = [];
        status.textContent = '';
        setOptions(program, 'Choose a program', []);
        updateSpecializations();
        if (!schoolId) return;
        status.textContent = 'Loading programs…';
        try {
            const response = await fetch('edu-mandate.php?programs=' + encodeURIComponent(schoolId));
            if (!response.ok) throw new Error();
            const result = await response.json();
            if (requestNumber !== activeRequest) return;
            programs = result;
            setOptions(program, 'Choose a program', programs.map(item => {
                const level = item.study_level === 'Not specified' ? '' : item.study_level;
                return [item.id, [item.title, level, item.campus].filter(Boolean).join(' · ')];
            }), selectedProgram);
            status.textContent = programs.length ? '' : 'No programs listed for this institution.';
            updateSpecializations(selectedSpecialization);
        } catch {
            if (requestNumber !== activeRequest) return;
            institution.value = '';
            status.textContent = 'Could not load programs. Choose the institution again to retry.';
        }
    }

    function updateInstitutions(selected = '') {
        setOptions(institution, 'Choose an institution', initial.institutions
            .filter(item => item.country === country.value)
            .map(item => [item.id, item.name]), selected);
    }
    country.addEventListener('change', () => { updateInstitutions(); loadPrograms(); });
    institution.addEventListener('change', () => loadPrograms());
    program.addEventListener('change', () => updateSpecializations());
    updateInstitutions(initial.institution);
    loadPrograms(initial.program, initial.specialization);
    </script>
    <?php endif; ?>
</main>
</body>
</html>
