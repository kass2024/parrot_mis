<?php
declare(strict_types=1);

require_once __DIR__ . '/edu_mandate.php';

const ETERNA_APPLICATION_TITLE = 'Eterna School of Management – Rome, Italy';
const ETERNA_APPLICATION_DOCUMENTS = ['identity_file', 'academic_file', 'cv_file'];
const ETERNA_APPLICATION_FIELDS = [
    'full_name' => ['Full name', 'text', 180, 'name', true],
    'email' => ['Email', 'email', 254, 'email', true],
    'phone' => ['Phone or WhatsApp', 'tel', 40, 'tel', true],
    'residence' => ['Country of residence', 'text', 100, 'country-name', true],
    'course' => ['Preferred short course', 'text', 180, 'off', true],
    'intake' => ['Preferred intake', 'month', 7, 'off', false],
    'qualification' => ['Highest qualification', 'text', 180, 'off', false],
    'notes' => ['Additional information', 'textarea', 1500, 'off', false],
];

function eterna_application_storage_dir(): string
{
    $private = PHP_OS_FAMILY === 'Windows' ? dirname(__DIR__, 3) . '/mis-private' : dirname(__DIR__, 2) . '/private';
    return getenv('ETERNA_APPLICATION_STORAGE_DIR') ?: $private . '/eterna';
}

function eterna_application_values(array $posted): array
{
    $values = [];
    foreach (ETERNA_APPLICATION_FIELDS as $key => $field) {
        $value = $posted[$key] ?? '';
        $values[$key] = is_string($value) ? trim(mb_scrub($value, 'UTF-8')) : '';
    }
    return $values;
}

function eterna_application_validate(array $values): void
{
    foreach (ETERNA_APPLICATION_FIELDS as $key => [$label, $type, $limit, $autocomplete, $required]) {
        $value = $values[$key];
        if ($required && $value === '') {
            throw new InvalidArgumentException('Enter your ' . mb_strtolower($label, 'UTF-8') . '.');
        }
        if (mb_strlen($value, 'UTF-8') > $limit) {
            throw new InvalidArgumentException($label . ' must be ' . $limit . ' characters or fewer.');
        }
    }
    if (!filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Enter a valid email address.');
    }
    if ($values['intake'] !== '' && !preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $values['intake'])) {
        throw new InvalidArgumentException('Choose a valid intake month.');
    }
}
