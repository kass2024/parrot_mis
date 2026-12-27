<?php
declare(strict_types=1);

function scholarship_program(string $country): array
{
    $fields = [
        'full_name' => ['Full name', 'text', 180, 'name'],
        'birth_date' => ['Date of birth', 'date', 10, 'bday'],
        'nationality' => ['Nationality', 'text', 100, 'country-name'],
        'email' => ['Email address', 'email', 254, 'email'],
        'phone' => ['Phone / WhatsApp', 'tel', 42, 'tel'],
        'qualification' => ['Highest qualification', 'text', 180, 'off'],
        'previous_field' => ['Previous field of study', 'text', 180, 'off'],
    ];
    $italy = [
        'name' => 'Italy Scholarship',
        'title' => 'ITALIAN FULL FUNDED SCHOLARSHIP 2027',
        'heading' => 'ITALY SCHOLARSHIP APPLICATION FORM',
        'year' => 'Academic Year 2027/2028',
        'instructions' => 'Complete this form and attach copies of the documents listed below.',
        'reference' => 'ITALY27-',
        'levels' => [
            'bachelor' => 'Bachelor’s degree related to my previous education',
            'master' => 'Master’s degree related to my previous education',
        ],
        'documents' => [
            'passport' => ['Valid passport (personal information page)', [], true],
            'photo' => ['Recent passport-size photograph', [], true],
            'high_school_diploma' => ['High school diploma (Bachelor’s applicants)', ['bachelor'], true],
            'bachelor_certificate' => ['Bachelor’s degree certificate (Master’s applicants)', ['master'], true],
            'transcripts' => ['Academic transcripts or school/university reports', [], true],
            'english_proof' => ['English language proficiency certificate or other accepted proof', [], true],
        ],
        'declaration' => ['I confirm that the information and documents provided are accurate and complete to the best of my knowledge.'],
        'fields' => $fields,
    ];
    $fields['full_name'][0] = 'Full name (as shown on passport)';
    $fields['qualification'][0] = 'Highest academic qualification';
    $china = [
        'name' => 'China Scholarship',
        'title' => 'CHINESE FULLY FUNDED SCHOLARSHIP 2027',
        'heading' => 'CHINESE UNIVERSITY ADMISSION & SCHOLARSHIP APPLICATION FORM',
        'year' => 'Academic Year 2027/2028 – Fully Funded Scholarship',
        'instructions' => 'Complete this form and attach clear scanned copies of the applicable documents listed below.',
        'reference' => 'CHINA27-',
        'levels' => [
            'bachelor' => 'Bachelor’s Degree (Undergraduate)',
            'master' => 'Master’s Degree (Postgraduate)',
            'doctoral' => 'Doctoral Degree (PhD)',
        ],
        'documents' => [
            'passport' => ['Valid passport (personal information page)', [], true],
            'photo' => ['Recent passport-size photograph', [], true],
            'high_school_diploma' => ['High school diploma (Bachelor’s applicants)', ['bachelor'], true],
            'bachelor_certificate' => ['Bachelor’s degree certificate (Master’s applicants)', ['master'], true],
            'master_certificate' => ['Master’s degree certificate (PhD applicants)', ['doctoral'], true],
            'transcripts' => ['Complete academic transcripts (high school/university, according to study level)', [], true],
            'cv' => ['Updated Curriculum Vitae (CV)', [], true],
            'study_plan' => ['Personal statement or study plan', [], true],
            'english_proof' => ['English language proficiency certificate or accepted proof of English-medium education', [], true],
            'hsk' => ['HSK certificate (for Chinese-taught programmes, where required)', [], false],
            'criminal_record' => ['Non Criminal Record', [], true],
            'medical_report' => ['Foreigner Physical Examination Form (medical examination report)', [], true],
            'csca' => ['CSCA examination score report (Bachelor’s applicants, where required)', ['bachelor'], false],
            'recommendation_one' => ['Academic recommendation letter 1 from a professor or associate professor', ['master', 'doctoral'], true],
            'recommendation_two' => ['Academic recommendation letter 2 from a professor or associate professor', ['master', 'doctoral'], true],
            'research_proposal' => ['Detailed research proposal or research plan (Master’s and PhD applicants, where required)', ['master', 'doctoral'], false],
            'thesis_abstract' => ['Master’s thesis abstract or research summary (PhD applicants, where required)', ['doctoral'], false],
            'publications' => ['Published academic research papers or journal publications (PhD applicants, if available or required)', ['doctoral'], false],
            'other_documents' => ['Academic awards, certificates and other supporting documents (if available)', [], false],
        ],
        'declaration' => [
            'I confirm that the information and documents provided are accurate, authentic, and complete to the best of my knowledge.',
            'I understand that individual Chinese universities and scholarship programmes may have additional admission requirements.',
        ],
        'fields' => $fields,
    ];
    $program = match ($country) {
        'italy' => $italy,
        'china' => $china,
        default => throw new InvalidArgumentException('Invalid scholarship country.'),
    };
    return $program + ['country' => $country, 'route' => $country . '-scholarship', 'tables' => $country . '_scholarship'];
}
