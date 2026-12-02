<?php
declare(strict_types=1);

/**
 * Absolute field positions (PDF points, upper-left origin) for Dongseo form page images.
 * Matches assets/korea-language and assets/korea-graduate page-N.jpg backgrounds.
 */

const DONGSEO_PAGE_WIDTH = 595.2;
const DONGSEO_PAGE_HEIGHT = 841.8;

function dongseo_pct_x(float $x): string
{
    return number_format(($x / DONGSEO_PAGE_WIDTH) * 100, 4, '.', '') . '%';
}

function dongseo_pct_y(float $y): string
{
    return number_format(($y / DONGSEO_PAGE_HEIGHT) * 100, 4, '.', '') . '%';
}

function dongseo_pct_w(float $w): string
{
    return number_format(($w / DONGSEO_PAGE_WIDTH) * 100, 4, '.', '') . '%';
}

function dongseo_pct_h(float $h): string
{
    return number_format(($h / DONGSEO_PAGE_HEIGHT) * 100, 4, '.', '') . '%';
}

function dongseo_pct_field_h(): string
{
    return dongseo_pct_h(13.0);
}

function dongseo_pct_check(): string
{
    return dongseo_pct_w(11.0);
}

/**
 * @return array<int, array{text:array<string,array>,choices:array<string,array>,areas?:array<string,array>}>
 */
function dongseo_form_pages(string $programKey): array
{
    return $programKey === 'graduate'
        ? dongseo_graduate_pages()
        : dongseo_language_pages();
}

/** @return array<int, array{text:array,choices:array,areas?:array}> */
function dongseo_language_pages(): array
{
    $edu = [];
    $secYs = [198.0, 230.0, 262.0];
    foreach ($secYs as $i => $y) {
        $n = $i + 1;
        $edu["sec{$n}_name"] = ["Secondary school {$n} — institution", 48, $y, 100];
        $edu["sec{$n}_from"] = ["Secondary school {$n} — from", 152, $y, 55];
        $edu["sec{$n}_to"] = ["Secondary school {$n} — to", 152, $y + 14, 55];
        $edu["sec{$n}_address"] = ["Secondary school {$n} — address", 250, $y, 170];
        $edu["sec{$n}_degree"] = ["Secondary school {$n} — degree date", 430, $y, 55];
        $edu["sec{$n}_phone"] = ["Secondary school {$n} — telephone", 500, $y, 42, 'tel'];
        $edu["sec{$n}_fax"] = ["Secondary school {$n} — fax", 500, $y + 14, 42];
    }
    $psYs = [408.0, 440.0, 472.0];
    foreach ($psYs as $i => $y) {
        $n = $i + 1;
        $edu["ps{$n}_name"] = ["Post-secondary {$n} — institution", 48, $y, 100];
        $edu["ps{$n}_from"] = ["Post-secondary {$n} — from", 152, $y, 55];
        $edu["ps{$n}_to"] = ["Post-secondary {$n} — to", 152, $y + 14, 55];
        $edu["ps{$n}_address"] = ["Post-secondary {$n} — address", 250, $y, 170];
        $edu["ps{$n}_degree"] = ["Post-secondary {$n} — degree date", 430, $y, 55];
        $edu["ps{$n}_phone"] = ["Post-secondary {$n} — telephone", 500, $y, 42, 'tel'];
        $edu["ps{$n}_fax"] = ["Post-secondary {$n} — fax", 500, $y + 14, 42];
    }

    return [
        1 => [
            'text' => [
                'year_applying' => ['Year applying for', 442, 148, 110],
                'en_last' => ['English last / family name', 100, 220, 95],
                'en_first' => ['English first name', 230, 220, 95],
                'en_middle' => ['English middle name', 350, 220, 95],
                'native_last' => ['First-language last / family name', 100, 250, 95],
                'native_first' => ['First-language first name', 230, 250, 95],
                'native_middle' => ['First-language middle name', 350, 250, 95],
                'birth_date' => ['Date of birth', 132, 306, 160],
                'passport' => ['Passport number', 150, 324, 160],
                'nationality' => ['Nationality', 125, 342, 160],
                'mailing_address' => ['Mailing address', 148, 360, 320],
                'zip_code' => ['Zip / postal code', 210, 376, 80],
                'home_phone' => ['Area code & phone number', 455, 376, 100, 'tel'],
                'cellular' => ['Cellular phone', 140, 394, 200, 'tel'],
                'email' => ['E-mail address', 142, 412, 250, 'email'],
                'korea_phone' => ['Contact phone in Korea (if any)', 250, 430, 200, 'tel'],
                'korean_level' => ['Korean proficiency test level (if any)', 288, 446, 50],
                'first_language' => ['First language', 140, 464, 180],
                'guardian_other' => ['Guardian relationship (if Other)', 400, 498, 100],
                'guardian_name' => ['Guardian full name', 128, 518, 280],
                'guardian_nationality' => ['Guardian nationality', 128, 538, 140],
                'guardian_birth' => ['Guardian date of birth', 360, 538, 140],
                'guardian_address' => ['Guardian mailing address', 70, 556, 280],
                'guardian_phone' => ['Guardian phone number', 440, 574, 110, 'tel'],
                'study_from' => ['Period of study — from (DD/MM/YYYY)', 140, 712, 110],
                'study_to' => ['Period of study — to (DD/MM/YYYY)', 300, 712, 110],
            ],
            'choices' => [
                'semester' => [
                    'fall' => ['Fall Semester (September)', 439, 100],
                    'spring' => ['Spring Semester (March)', 439, 110],
                ],
                'sex' => [
                    'female' => ['Female', 88, 288],
                    'male' => ['Male', 152, 288],
                ],
                'guardian_rel' => [
                    'father' => ['Father', 254, 500],
                    'mother' => ['Mother', 302, 500],
                    'other' => ['Other', 355, 500],
                ],
                'program_category' => [
                    'korean_language' => ['Korean Language Program', 70, 668],
                ],
            ],
            'photo' => [465.0, 185.0, 90.0, 120.0],
        ],
        2 => [
            'text' => array_merge($edu, [
                'signature_name' => ['Applicant signature (full name)', 128, 746, 180],
                'signature_date' => ['Signature date', 355, 746, 140],
            ]),
            'choices' => [
                'dormitory' => [
                    'yes' => ['Yes — campus dormitory', 70, 600],
                    'no' => ['No — I will find my own accommodation', 203, 600],
                ],
            ],
        ],
        3 => [
            'text' => [
                'signature_name' => ['Applicant signature (full name)', 128, 700, 200],
                'signature_date' => ['Signature date', 375, 700, 130],
            ],
            'choices' => [],
            'areas' => [
                'personal_statement' => ['Personal statement (250–500 words)', 52, 150, 490, 430],
            ],
        ],
        4 => [
            'text' => [
                'fin_en_last' => ['Financial affidavit — applicant English last name', 100, 140, 95],
                'fin_en_first' => ['Financial affidavit — applicant English first name', 230, 140, 95],
                'fin_en_middle' => ['Financial affidavit — applicant English middle name', 350, 140, 95],
                'fin_native_last' => ['Financial affidavit — applicant native last name', 100, 172, 95],
                'fin_native_first' => ['Financial affidavit — applicant native first name', 230, 172, 95],
                'fin_birth' => ['Financial affidavit — applicant date of birth', 132, 226, 160],
                'fin_school' => ['School currently attending', 235, 244, 250],
                'fin_grad_date' => ['Date of graduation / expected', 160, 264, 180],
                'sponsor_en_last' => ['Sponsor English last name', 100, 374, 95],
                'sponsor_en_first' => ['Sponsor English first name', 230, 374, 95],
                'sponsor_en_middle' => ['Sponsor English middle name', 350, 374, 95],
                'sponsor_native_last' => ['Sponsor native last name', 100, 406, 95],
                'sponsor_native_first' => ['Sponsor native first name', 230, 406, 95],
                'sponsor_relation' => ['Sponsor relationship to applicant', 130, 452, 200],
                'sponsor_occupation' => ['Sponsor occupation', 125, 470, 220],
                'sponsor_address' => ['Sponsor mailing address', 148, 488, 250],
                'sponsor_zip' => ['Sponsor zip code', 465, 506, 80],
                'sponsor_phone' => ['Sponsor phone', 310, 526, 180, 'tel'],
                'sponsor_cellular' => ['Sponsor cellular', 140, 548, 200, 'tel'],
                'sponsor_signature' => ['Sponsor signature (full name)', 110, 662, 210],
                'sponsor_date' => ['Sponsor signature date', 370, 662, 140],
            ],
            'choices' => [
                'fin_sex' => [
                    'female' => ['Female', 88, 208],
                    'male' => ['Male', 157, 208],
                ],
                'sponsor_sex' => [
                    'female' => ['Female', 88, 436],
                    'male' => ['Male', 168, 436],
                ],
            ],
        ],
        5 => [
            'text' => [
                'med_name' => ['Medical form — name', 45, 96, 280],
                'med_birth' => ['Medical form — date of birth', 45, 114, 140],
                'med_nationality' => ['Medical form — nationality', 305, 114, 160],
                'med_notes' => ['Medical notes / suggestions', 49, 626, 220],
                'med_physician' => ['Physician signature / name', 48, 672, 180],
                'med_date' => ['Medical form date', 294, 672, 120],
            ],
            'choices' => [
                'med_sex' => [
                    'male' => ['Male', 155, 132],
                    'female' => ['Female', 283, 132],
                ],
                'tdp_history' => [
                    'yes' => ['Yes', 118, 230],
                    'no' => ['No', 118, 242],
                    'unknown' => ['Unknown', 118, 254],
                ],
                'mmr_history' => [
                    'yes' => ['Yes', 118, 278],
                    'no' => ['No', 118, 300],
                    'unknown' => ['Unknown', 118, 312],
                ],
            ],
        ],
    ];
}

/** @return array<int, array{text:array,choices:array,areas?:array}> */
function dongseo_graduate_pages(): array
{
    $edu = [];
    $secYs = [198.0, 230.0, 262.0];
    foreach ($secYs as $i => $y) {
        $n = $i + 1;
        $edu["sec{$n}_name"] = ["Secondary school {$n} — institution", 48, $y, 100];
        $edu["sec{$n}_from"] = ["Secondary school {$n} — from", 152, $y, 55];
        $edu["sec{$n}_to"] = ["Secondary school {$n} — to", 152, $y + 14, 55];
        $edu["sec{$n}_address"] = ["Secondary school {$n} — address", 250, $y, 150];
        $edu["sec{$n}_degree"] = ["Secondary school {$n} — degree date", 410, $y, 55];
        $edu["sec{$n}_phone"] = ["Secondary school {$n} — telephone", 480, $y, 50, 'tel'];
        $edu["sec{$n}_fax"] = ["Secondary school {$n} — fax", 480, $y + 14, 50];
    }
    $psYs = [360.0, 400.0, 440.0];
    foreach ($psYs as $i => $y) {
        $n = $i + 1;
        $edu["ps{$n}_name"] = ["Post-secondary {$n} — institution", 48, $y, 90];
        $edu["ps{$n}_from"] = ["Post-secondary {$n} — from", 145, $y, 50];
        $edu["ps{$n}_to"] = ["Post-secondary {$n} — to", 145, $y + 14, 50];
        $edu["ps{$n}_address"] = ["Post-secondary {$n} — address", 220, $y, 110];
        $edu["ps{$n}_gpa"] = ["Post-secondary {$n} — GPA (out of)", 340, $y, 55];
        $edu["ps{$n}_converted"] = ["Post-secondary {$n} — converted score /100", 400, $y, 40];
        $edu["ps{$n}_degree"] = ["Post-secondary {$n} — degree date", 450, $y, 55];
        $edu["ps{$n}_phone"] = ["Post-secondary {$n} — telephone", 520, $y, 40, 'tel'];
        $edu["ps{$n}_fax"] = ["Post-secondary {$n} — fax", 520, $y + 14, 40];
    }

    return [
        1 => [
            'text' => [
                'year_applying' => ['Year applying for', 442, 148, 110],
                'en_last' => ['English last / family name', 100, 212, 95],
                'en_first' => ['English first name', 230, 212, 95],
                'en_middle' => ['English middle name', 350, 212, 95],
                'native_last' => ['First-language last / family name', 100, 244, 95],
                'native_first' => ['First-language first name', 230, 244, 95],
                'native_middle' => ['First-language middle name', 350, 244, 95],
                'birth_date' => ['Date of birth', 132, 296, 160],
                'passport' => ['Passport number', 150, 334, 160],
                'nationality' => ['Nationality', 125, 352, 160],
                'mailing_address' => ['Mailing address', 148, 368, 320],
                'zip_code' => ['Zip / postal code', 210, 386, 80],
                'home_phone' => ['Area code & phone number', 455, 386, 100, 'tel'],
                'cellular' => ['Cellular phone', 140, 404, 200, 'tel'],
                'email' => ['E-mail address', 142, 422, 250, 'email'],
                'korea_phone' => ['Contact phone in Korea (if any)', 250, 438, 200, 'tel'],
                'korean_level' => ['Korean proficiency test level (if any)', 288, 456, 50],
                'first_language' => ['First language', 140, 474, 180],
                'guardian_other' => ['Guardian relationship (if Other)', 400, 508, 100],
                'guardian_name' => ['Guardian full name', 128, 528, 280],
                'guardian_nationality' => ['Guardian nationality', 128, 548, 140],
                'guardian_birth' => ['Guardian date of birth', 360, 548, 140],
                'guardian_address' => ['Guardian mailing address', 70, 564, 280],
                'guardian_phone' => ['Guardian phone number', 440, 582, 110, 'tel'],
                'degree_other' => ['Other degree (describe)', 370, 680, 160],
                'grad_school' => ['Graduate school name', 70, 710, 240],
                'grad_major' => ['Major', 330, 710, 180],
            ],
            'choices' => [
                'semester' => [
                    'fall' => ['Fall Semester (September)', 442, 100],
                    'spring' => ['Spring Semester (March)', 442, 110],
                ],
                'sex' => [
                    'female' => ['Female', 87, 280],
                    'male' => ['Male', 151, 280],
                ],
                'marital' => [
                    'single' => ['Single', 134, 316],
                    'married' => ['Married', 210, 316],
                ],
                'guardian_rel' => [
                    'father' => ['Father', 254, 510],
                    'mother' => ['Mother', 302, 510],
                    'other' => ['Other', 355, 510],
                ],
                'degree_type' => [
                    'ma' => ['MA', 70, 682],
                    'doctoral' => ['Doctoral', 185, 682],
                    'other' => ['Other', 327, 682],
                ],
            ],
            'photo' => [465.0, 175.0, 90.0, 120.0],
        ],
        2 => [
            'text' => array_merge($edu, [
                'signature_name' => ['Applicant signature (full name)', 128, 746, 180],
                'signature_date' => ['Signature date', 355, 746, 140],
            ]),
            'choices' => [
                'dormitory' => [
                    'yes' => ['Yes — campus dormitory', 70, 560],
                    'no' => ['No — I will find my own accommodation', 203, 560],
                ],
            ],
        ],
        3 => [
            'text' => [
                'signature_name' => ['Applicant signature (full name)', 128, 700, 200],
                'signature_date' => ['Signature date', 375, 700, 130],
            ],
            'choices' => [],
            'areas' => [
                'personal_statement' => ['Personal statement (250–500 words)', 52, 150, 490, 430],
            ],
        ],
        4 => [
            'text' => [
                'eval_student_birth' => ['Professor evaluation — student date of birth', 118, 132, 150],
                'eval_student_gender' => ['Professor evaluation — gender', 340, 132, 120],
                'eval_student_name' => ['Professor evaluation — student name', 128, 156, 380],
                'eval_student_address' => ['Professor evaluation — student address', 100, 192, 400],
                'eval_student_school' => ['Professor evaluation — school currently attended', 168, 228, 300],
                'prof_name' => ['Professor name', 90, 406, 150],
                'prof_school' => ['Professor school', 340, 406, 180],
                'prof_department' => ['Professor department', 112, 430, 170],
                'prof_major' => ['Professor major', 340, 430, 180],
                'prof_address' => ['Professor school address', 140, 454, 380],
                'prof_phone' => ['Professor phone', 95, 478, 100, 'tel'],
                'prof_fax' => ['Professor fax', 240, 478, 100],
                'prof_email' => ['Professor email', 390, 478, 140, 'email'],
            ],
            'choices' => [],
            'areas' => [
                'prof_known' => ['How long / in what context known', 300, 526, 240, 24],
                'prof_courses' => ['Courses taught to student', 52, 586, 490, 50],
            ],
        ],
        5 => [
            'text' => [
                'prof_signature' => ['Professor signature', 110, 720, 180],
                'prof_date' => ['Professor signature date', 360, 720, 140],
            ],
            'choices' => [],
            'areas' => [
                'prof_comments' => ['Professor evaluation comments', 52, 165, 490, 240],
            ],
        ],
        6 => [
            'text' => [
                'fin_en_last' => ['Financial affidavit — applicant English last name', 100, 140, 95],
                'fin_en_first' => ['Financial affidavit — applicant English first name', 230, 140, 95],
                'fin_en_middle' => ['Financial affidavit — applicant English middle name', 350, 140, 95],
                'fin_native_last' => ['Financial affidavit — applicant native last name', 100, 172, 95],
                'fin_native_first' => ['Financial affidavit — applicant native first name', 230, 172, 95],
                'fin_birth' => ['Financial affidavit — applicant date of birth', 132, 224, 160],
                'fin_school' => ['School currently attending', 270, 248, 220],
                'fin_grad_date' => ['Date of graduation / expected', 240, 268, 180],
                'sponsor_en_last' => ['Sponsor English last name', 100, 364, 95],
                'sponsor_en_first' => ['Sponsor English first name', 230, 364, 95],
                'sponsor_en_middle' => ['Sponsor English middle name', 350, 364, 95],
                'sponsor_native_last' => ['Sponsor native last name', 100, 396, 95],
                'sponsor_native_first' => ['Sponsor native first name', 230, 396, 95],
                'sponsor_relation' => ['Sponsor relationship to applicant', 168, 448, 200],
                'sponsor_occupation' => ['Sponsor occupation', 160, 474, 220],
                'sponsor_address' => ['Sponsor mailing address', 148, 500, 250],
                'sponsor_zip' => ['Sponsor zip code', 465, 524, 80],
                'sponsor_phone' => ['Sponsor phone', 340, 550, 160, 'tel'],
                'sponsor_cellular' => ['Sponsor cellular', 145, 576, 200, 'tel'],
                'sponsor_signature' => ['Sponsor signature (full name)', 110, 700, 210],
                'sponsor_date' => ['Sponsor signature date', 370, 700, 140],
            ],
            'choices' => [
                'fin_sex' => [
                    'female' => ['Female', 88, 204],
                    'male' => ['Male', 163, 204],
                ],
                'sponsor_sex' => [
                    'female' => ['Female', 88, 428],
                    'male' => ['Male', 163, 428],
                ],
            ],
        ],
        7 => [
            'text' => [],
            'choices' => [],
            'areas' => [
                'study_plan' => ['Study plan at DSU', 52, 120, 490, 580],
            ],
        ],
        8 => [
            'text' => [
                'med_name' => ['Medical form — name', 45, 96, 280],
                'med_birth' => ['Medical form — date of birth', 45, 114, 140],
                'med_nationality' => ['Medical form — nationality', 305, 114, 160],
                'med_notes' => ['Medical notes / suggestions', 49, 626, 220],
                'med_physician' => ['Physician signature / name', 48, 672, 180],
                'med_date' => ['Medical form date', 294, 672, 120],
            ],
            'choices' => [
                'med_sex' => [
                    'male' => ['Male', 155, 132],
                    'female' => ['Female', 283, 132],
                ],
                'tdp_history' => [
                    'yes' => ['Yes', 118, 230],
                    'no' => ['No', 118, 242],
                    'unknown' => ['Unknown', 118, 254],
                ],
                'mmr_history' => [
                    'yes' => ['Yes', 118, 278],
                    'no' => ['No', 118, 300],
                    'unknown' => ['Unknown', 118, 312],
                ],
            ],
        ],
    ];
}
