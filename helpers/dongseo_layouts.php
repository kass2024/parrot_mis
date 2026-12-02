<?php
declare(strict_types=1);

/**
 * Absolute field positions (PDF points, upper-left origin) for Dongseo form page images.
 * Measured from source PDF label geometry + SymbolMT checkbox bboxes.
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

function dongseo_language_pages(): array
{
    return [
        1 => [
            'text' => [
                'year_applying' => ["Year applying for", 439.39, 146.5, 110.0],
                'en_last' => ["English last", 168.0, 240.72, 90.0],
                'en_first' => ["English first", 259.08, 240.72, 90.0],
                'en_middle' => ["English middle", 369.85, 240.72, 90.0],
                'native_last' => ["native last", 168.0, 271.35, 90.0],
                'native_first' => ["native first", 259.08, 271.35, 90.0],
                'native_middle' => ["native middle", 369.85, 271.35, 90.0],
                'birth_date' => ["Date of Birth", 129.07, 320.68, 170.0],
                'passport' => ["Passport Number", 147.14, 339.64, 170.0],
                'nationality' => ["Nationality", 120.56, 357.16, 160.0],
                'mailing_address' => ["Mailing Address", 144.05, 374.68, 300.0],
                'zip_code' => ["Zip Code", 206.0, 392.08, 80.0],
                'home_phone' => ["home phone", 438.57, 393.19, 100.0, 'tel'],
                'cellular' => ["Cellular Phone", 136.75, 409.6, 200.0, 'tel'],
                'email' => ["E-mail Address", 139.13, 427.12, 240.0, 'email'],
                'korea_phone' => ["Contact Phone Number in Korea", 219.29, 444.52, 200.0, 'tel'],
                'korean_level' => ["Level", 282.98, 462.04, 50.0],
                'first_language' => ["first language", 144.37, 480.69, 180.0],
                'guardian_other' => ["guardian other", 400.0, 505.85, 100.0],
                'guardian_name' => ["Full Name", 124.87, 532.62, 280.0],
                'guardian_nationality' => ["gnat", 127.51, 554.01, 140.0],
                'guardian_birth' => ["gbirth", 356.5, 554.01, 140.0],
                'guardian_address' => ["gaddr", 145.0, 571.41, 280.0],
                'guardian_phone' => ["gphone", 388.89, 592.15, 110.0, 'tel'],
                'study_from' => ["from", 136.94, 729.0, 110.0],
                'study_to' => ["to", 294.69, 729.0, 110.0],
            ],
            'choices' => [
                'semester' => [
                    'fall' => ["Fall", 439.39, 102.92],
                    'spring' => ["Spring", 439.39, 112.88],
                ],
                'sex' => [
                    'female' => ["Female", 88.1, 292.31],
                    'male' => ["Male", 151.94, 292.31],
                ],
                'guardian_rel' => [
                    'father' => ["Father", 253.73, 504.85],
                    'mother' => ["Mother", 302.09, 504.85],
                    'other' => ["Other", 354.91, 504.85],
                ],
                'program_category' => [
                    'korean_language' => ["Korean Language Program", 69.98, 672.28],
                ],
            ],
            'photo' => [468.0, 188.0, 88.0, 115.0],
        ],
        2 => [
            'text' => [
                'sec1_name' => ["sec1", 48.0, 223.37, 95.0],
                'sec1_from' => ["sec1 from", 118.0, 223.37, 36.0],
                'sec1_to' => ["sec1 to", 178.0, 223.37, 42.0],
                'sec1_address' => ["sec1 addr", 250.0, 223.37, 165.0],
                'sec1_degree' => ["sec1 deg", 430.0, 223.37, 55.0],
                'sec1_phone' => ["sec1 phone", 500.0, 223.37, 55.0, 'tel'],
                'sec1_fax' => ["sec1 fax", 500.0, 234.37, 55.0],
                'sec2_name' => ["sec2", 48.0, 255.77, 95.0],
                'sec2_from' => ["sec2 from", 118.0, 255.77, 36.0],
                'sec2_to' => ["sec2 to", 178.0, 255.77, 42.0],
                'sec2_address' => ["sec2 addr", 250.0, 255.77, 165.0],
                'sec2_degree' => ["sec2 deg", 430.0, 255.77, 55.0],
                'sec2_phone' => ["sec2 phone", 500.0, 255.77, 55.0, 'tel'],
                'sec2_fax' => ["sec2 fax", 500.0, 266.77, 55.0],
                'sec3_name' => ["sec3", 48.0, 286.4, 95.0],
                'sec3_from' => ["sec3 from", 118.0, 286.4, 36.0],
                'sec3_to' => ["sec3 to", 178.0, 286.4, 42.0],
                'sec3_address' => ["sec3 addr", 250.0, 286.4, 165.0],
                'sec3_degree' => ["sec3 deg", 430.0, 286.4, 55.0],
                'sec3_phone' => ["sec3 phone", 500.0, 286.4, 55.0, 'tel'],
                'sec3_fax' => ["sec3 fax", 500.0, 297.4, 55.0],
                'ps1_name' => ["ps1", 48.0, 435.2, 95.0],
                'ps1_from' => ["ps1 from", 118.0, 435.2, 36.0],
                'ps1_to' => ["ps1 to", 178.0, 435.2, 42.0],
                'ps1_address' => ["ps1 addr", 250.0, 435.2, 165.0],
                'ps1_degree' => ["ps1 deg", 430.0, 435.2, 55.0],
                'ps1_phone' => ["ps1 phone", 500.0, 435.2, 55.0, 'tel'],
                'ps1_fax' => ["ps1 fax", 500.0, 446.2, 55.0],
                'ps2_name' => ["ps2", 48.0, 466.42, 95.0],
                'ps2_from' => ["ps2 from", 118.0, 466.42, 36.0],
                'ps2_to' => ["ps2 to", 178.0, 466.42, 42.0],
                'ps2_address' => ["ps2 addr", 250.0, 466.42, 165.0],
                'ps2_degree' => ["ps2 deg", 430.0, 466.42, 55.0],
                'ps2_phone' => ["ps2 phone", 500.0, 466.42, 55.0, 'tel'],
                'ps2_fax' => ["ps2 fax", 500.0, 477.42, 55.0],
                'ps3_name' => ["ps3", 48.0, 497.74, 95.0],
                'ps3_from' => ["ps3 from", 118.0, 497.74, 36.0],
                'ps3_to' => ["ps3 to", 178.0, 497.74, 42.0],
                'ps3_address' => ["ps3 addr", 250.0, 497.74, 165.0],
                'ps3_degree' => ["ps3 deg", 430.0, 497.74, 55.0],
                'ps3_phone' => ["ps3 phone", 500.0, 497.74, 55.0, 'tel'],
                'ps3_fax' => ["ps3 fax", 500.0, 508.74, 55.0],
                'signature_name' => ["sig", 126.61, 761.68, 180.0],
                'signature_date' => ["date", 354.06, 761.68, 140.0],
            ],
            'choices' => [
                'dormitory' => [
                    'yes' => ["Yes", 69.98, 604.69],
                    'no' => ["No", 203.21, 604.69],
                ],
            ],
        ],
        3 => [
            'text' => [
                'signature_name' => ["sig", 128.0, 706.0, 200.0],
                'signature_date' => ["date", 375.0, 706.0, 130.0],
            ],
            'choices' => [

            ],
            'areas' => [
                'personal_statement' => ["statement", 52.0, 148.0, 490.0, 430.0],
            ],
        ],
        4 => [
            'text' => [
                'fin_en_last' => ["", 168.0, 154.8, 90.0],
                'fin_en_first' => ["", 255.84, 154.8, 90.0],
                'fin_en_middle' => ["", 366.61, 154.8, 90.0],
                'fin_native_last' => ["", 168.0, 186.48, 90.0],
                'fin_native_first' => ["", 255.84, 186.48, 90.0],
                'fin_birth' => ["Date of Birth", 129.07, 240.37, 160.0],
                'fin_school' => ["Currently Attending", 235.6, 258.37, 220.0],
                'fin_grad_date' => ["Graduation", 158.06, 278.8, 160.0],
                'sponsor_en_last' => ["", 168.0, 389.19, 90.0],
                'sponsor_en_first' => ["", 255.84, 389.19, 90.0],
                'sponsor_en_middle' => ["", 366.61, 389.19, 90.0],
                'sponsor_native_last' => ["", 168.0, 419.19, 90.0],
                'sponsor_native_first' => ["", 255.84, 419.19, 90.0],
                'sponsor_relation' => ["Relationship", 126.68, 467.82, 200.0],
                'sponsor_occupation' => ["Occupation", 121.76, 485.82, 200.0],
                'sponsor_address' => ["Mailing Address", 144.05, 503.82, 250.0],
                'sponsor_zip' => ["Zip Code", 464.55, 521.82, 80.0],
                'sponsor_phone' => ["Phone Number", 137.33, 541.5, 160.0, 'tel'],
                'sponsor_cellular' => ["Cellular Phone", 136.72, 563.46, 180.0, 'tel'],
                'sponsor_signature' => ["", 110.0, 670.0, 210.0],
                'sponsor_date' => ["", 370.0, 670.0, 140.0],
            ],
            'choices' => [
                'fin_sex' => [
                    'female' => ["Female", 88.1, 211.4],
                    'male' => ["Male", 157.34, 211.4],
                ],
                'sponsor_sex' => [
                    'female' => ["Female", 88.1, 439.43],
                    'male' => ["Male", 168.26, 439.43],
                ],
            ],
        ],
        5 => [
            'text' => [
                'med_name' => ["", 45.0, 104.0, 280.0],
                'med_birth' => ["", 45.0, 122.0, 140.0],
                'med_nationality' => ["", 305.0, 122.0, 160.0],
                'med_notes' => ["", 49.0, 634.0, 220.0],
                'med_physician' => ["", 48.0, 680.0, 180.0],
                'med_date' => ["", 294.0, 680.0, 120.0],
            ],
            'choices' => [
                'med_sex' => [
                    'male' => ["Male", 154.82, 136.64],
                    'female' => ["Female", 283.13, 136.64],
                ],
                'tdp_history' => [
                    'yes' => ["Yes", 118.0, 230.0],
                    'no' => ["No", 118.0, 244.0],
                    'unknown' => ["Unknown", 118.0, 256.0],
                ],
                'mmr_history' => [
                    'yes' => ["Yes", 118.0, 281.0],
                    'no' => ["No", 118.0, 304.0],
                    'unknown' => ["Unknown", 118.0, 315.0],
                ],
            ],
        ],
    ];
}

function dongseo_graduate_pages(): array
{
    return [
        1 => [
            'text' => [
                'year_applying' => ["Year", 441.67, 146.5, 110.0],
                'en_last' => ["", 168.0, 231.96, 90.0],
                'en_first' => ["", 259.08, 231.96, 90.0],
                'en_middle' => ["", 369.85, 231.96, 90.0],
                'native_last' => ["", 168.0, 262.56, 90.0],
                'native_first' => ["", 259.08, 262.56, 90.0],
                'native_middle' => ["", 369.85, 262.56, 90.0],
                'birth_date' => ["Date of Birth", 129.31, 311.92, 160.0],
                'passport' => ["Passport Number", 147.38, 348.88, 160.0],
                'nationality' => ["Nationality", 120.8, 366.4, 160.0],
                'mailing_address' => ["Mailing Address", 144.29, 383.92, 300.0],
                'zip_code' => ["Zip Code", 206.0, 401.32, 80.0],
                'home_phone' => ["", 455.0, 394.0, 100.0, 'tel'],
                'cellular' => ["Cellular Phone", 136.99, 418.84, 200.0, 'tel'],
                'email' => ["E-mail Address", 139.37, 436.36, 240.0, 'email'],
                'korea_phone' => ["", 250.0, 446.0, 200.0, 'tel'],
                'korean_level' => ["Level", 282.43, 471.3, 50.0],
                'first_language' => ["", 140.0, 482.0, 180.0],
                'guardian_other' => ["", 400.0, 515.57, 100.0],
                'guardian_name' => ["Full Name", 124.87, 542.34, 280.0],
                'guardian_nationality' => ["", 127.51, 563.73, 140.0],
                'guardian_birth' => ["", 356.5, 563.73, 140.0],
                'guardian_address' => ["", 70.0, 572.0, 280.0],
                'guardian_phone' => ["", 440.0, 590.0, 110.0, 'tel'],
                'degree_other' => ["", 370.0, 692.0, 160.0],
                'grad_school' => ["", 70.0, 718.0, 240.0],
                'grad_major' => ["", 330.0, 718.0, 180.0],
            ],
            'choices' => [
                'semester' => [
                    'fall' => ["Fall", 441.67, 102.92],
                    'spring' => ["Spring", 441.67, 112.88],
                ],
                'sex' => [
                    'female' => ["Female", 87.14, 283.55],
                    'male' => ["Male", 150.98, 283.55],
                ],
                'marital' => [
                    'single' => ["Single", 133.94, 319.55],
                    'married' => ["Married", 209.93, 319.55],
                ],
                'guardian_rel' => [
                    'father' => ["Father", 253.73, 514.57],
                    'mother' => ["Mother", 302.09, 514.57],
                    'other' => ["Other", 354.91, 514.57],
                ],
                'degree_type' => [
                    'ma' => ["MA", 69.98, 685.6],
                    'doctoral' => ["Doctoral", 185.18, 685.6],
                    'other' => ["Other", 326.57, 685.6],
                ],
            ],
            'photo' => [468.0, 178.0, 88.0, 115.0],
        ],
        2 => [
            'text' => [
                'sec1_name' => ["", 48.0, 240.77, 100.0],
                'sec1_from' => ["", 116.2, 240.77, 36.0],
                'sec1_to' => ["", 176.2, 240.77, 42.0],
                'sec1_address' => ["", 250.0, 240.77, 150.0],
                'sec1_degree' => ["", 410.0, 240.77, 55.0],
                'sec1_phone' => ["", 480.0, 240.77, 55.0, 'tel'],
                'sec1_fax' => ["", 480.0, 251.77, 55.0],
                'sec2_name' => ["", 48.0, 273.2, 100.0],
                'sec2_from' => ["", 116.2, 273.2, 36.0],
                'sec2_to' => ["", 176.2, 273.2, 42.0],
                'sec2_address' => ["", 250.0, 273.2, 150.0],
                'sec2_degree' => ["", 410.0, 273.2, 55.0],
                'sec2_phone' => ["", 480.0, 273.2, 55.0, 'tel'],
                'sec2_fax' => ["", 480.0, 284.2, 55.0],
                'sec3_name' => ["", 48.0, 303.8, 100.0],
                'sec3_from' => ["", 116.2, 303.8, 36.0],
                'sec3_to' => ["", 176.2, 303.8, 42.0],
                'sec3_address' => ["", 250.0, 303.8, 150.0],
                'sec3_degree' => ["", 410.0, 303.8, 55.0],
                'sec3_phone' => ["", 480.0, 303.8, 55.0, 'tel'],
                'sec3_fax' => ["", 480.0, 314.8, 55.0],
                'ps1_name' => ["", 48.0, 449.6, 90.0],
                'ps1_from' => ["", 86.0, 449.6, 36.0],
                'ps1_to' => ["", 146.0, 449.6, 42.0],
                'ps1_address' => ["", 220.0, 449.6, 110.0],
                'ps1_gpa' => ["", 340.0, 449.6, 55.0],
                'ps1_converted' => ["", 400.0, 449.6, 40.0],
                'ps1_degree' => ["", 450.0, 449.6, 55.0],
                'ps1_phone' => ["", 510.0, 449.6, 50.0, 'tel'],
                'ps1_fax' => ["", 510.0, 460.6, 50.0],
                'ps2_name' => ["", 48.0, 480.82, 90.0],
                'ps2_from' => ["", 86.0, 480.82, 36.0],
                'ps2_to' => ["", 146.0, 480.82, 42.0],
                'ps2_address' => ["", 220.0, 480.82, 110.0],
                'ps2_gpa' => ["", 340.0, 480.82, 55.0],
                'ps2_converted' => ["", 400.0, 480.82, 40.0],
                'ps2_degree' => ["", 450.0, 480.82, 55.0],
                'ps2_phone' => ["", 510.0, 480.82, 50.0, 'tel'],
                'ps2_fax' => ["", 510.0, 491.82, 50.0],
                'ps3_name' => ["", 48.0, 512.02, 90.0],
                'ps3_from' => ["", 86.0, 512.02, 36.0],
                'ps3_to' => ["", 146.0, 512.02, 42.0],
                'ps3_address' => ["", 220.0, 512.02, 110.0],
                'ps3_gpa' => ["", 340.0, 512.02, 55.0],
                'ps3_converted' => ["", 400.0, 512.02, 40.0],
                'ps3_degree' => ["", 450.0, 512.02, 55.0],
                'ps3_phone' => ["", 510.0, 512.02, 50.0, 'tel'],
                'ps3_fax' => ["", 510.0, 523.02, 50.0],
                'signature_name' => ["", 126.61, 754.48, 180.0],
                'signature_date' => ["", 354.06, 754.48, 140.0],
            ],
            'choices' => [
                'dormitory' => [
                    'yes' => ["Yes", 69.98, 587.77],
                    'no' => ["No", 203.21, 587.77],
                ],
            ],
        ],
        3 => [
            'text' => [
                'signature_name' => ["", 128.0, 706.0, 200.0],
                'signature_date' => ["", 375.0, 706.0, 130.0],
            ],
            'choices' => [

            ],
            'areas' => [
                'personal_statement' => ["", 52.0, 148.0, 490.0, 430.0],
            ],
        ],
        4 => [
            'text' => [
                'eval_student_birth' => ["Date of Birth", 112.77, 145.7, 150.0],
                'eval_student_gender' => ["", 340.0, 140.0, 120.0],
                'eval_student_name' => ["", 128.0, 164.0, 380.0],
                'eval_student_address' => ["", 100.0, 200.0, 400.0],
                'eval_student_school' => ["", 168.0, 236.0, 300.0],
                'prof_name' => ["", 90.0, 414.0, 150.0],
                'prof_school' => ["", 340.0, 414.0, 180.0],
                'prof_department' => ["", 112.0, 438.0, 170.0],
                'prof_major' => ["", 340.0, 438.0, 180.0],
                'prof_address' => ["", 140.0, 462.0, 380.0],
                'prof_phone' => ["", 95.0, 486.0, 100.0, 'tel'],
                'prof_fax' => ["", 240.0, 486.0, 100.0],
                'prof_email' => ["", 390.0, 486.0, 140.0, 'email'],
            ],
            'choices' => [

            ],
            'areas' => [
                'prof_known' => ["", 300.0, 534.0, 240.0, 24.0],
                'prof_courses' => ["", 52.0, 594.0, 490.0, 50.0],
            ],
        ],
        5 => [
            'text' => [
                'prof_signature' => ["", 110.0, 728.0, 180.0],
                'prof_date' => ["", 360.0, 728.0, 140.0],
            ],
            'choices' => [

            ],
            'areas' => [
                'prof_comments' => ["", 52.0, 168.0, 490.0, 240.0],
            ],
        ],
        6 => [
            'text' => [
                'fin_en_last' => ["", 168.0, 154.8, 90.0],
                'fin_en_first' => ["", 253.21, 154.8, 90.0],
                'fin_en_middle' => ["", 371.96, 154.8, 90.0],
                'fin_native_last' => ["", 168.0, 186.48, 90.0],
                'fin_native_first' => ["", 253.09, 186.48, 90.0],
                'fin_birth' => ["Date of Birth", 129.31, 240.01, 160.0],
                'fin_school' => ["", 269.4, 262.33, 220.0],
                'fin_grad_date' => ["", 239.16, 283.36, 180.0],
                'sponsor_en_last' => ["", 168.0, 378.51, 90.0],
                'sponsor_en_first' => ["", 250.33, 378.51, 90.0],
                'sponsor_en_middle' => ["", 366.45, 378.51, 90.0],
                'sponsor_native_last' => ["", 168.0, 410.19, 90.0],
                'sponsor_native_first' => ["", 255.84, 410.19, 90.0],
                'sponsor_relation' => ["", 168.0, 456.0, 200.0],
                'sponsor_occupation' => ["", 160.0, 482.0, 220.0],
                'sponsor_address' => ["", 148.0, 508.0, 250.0],
                'sponsor_zip' => ["", 465.0, 532.0, 80.0],
                'sponsor_phone' => ["", 340.0, 558.0, 160.0, 'tel'],
                'sponsor_cellular' => ["", 145.0, 584.0, 200.0, 'tel'],
                'sponsor_signature' => ["", 110.0, 708.0, 210.0],
                'sponsor_date' => ["", 370.0, 708.0, 140.0],
            ],
            'choices' => [
                'fin_sex' => [
                    'female' => ["Female", 88.34, 208.64],
                    'male' => ["Male", 163.1, 208.64],
                ],
                'sponsor_sex' => [
                    'female' => ["Female", 88.34, 431.15],
                    'male' => ["Male", 163.1, 431.15],
                ],
            ],
        ],
        7 => [
            'text' => [

            ],
            'choices' => [

            ],
            'areas' => [
                'study_plan' => ["", 52.0, 120.0, 490.0, 580.0],
            ],
        ],
        8 => [
            'text' => [
                'med_name' => ["", 45.0, 104.0, 280.0],
                'med_birth' => ["", 45.0, 122.0, 140.0],
                'med_nationality' => ["", 305.0, 122.0, 160.0],
                'med_notes' => ["", 49.0, 634.0, 220.0],
                'med_physician' => ["", 48.0, 680.0, 180.0],
                'med_date' => ["", 294.0, 680.0, 120.0],
            ],
            'choices' => [
                'med_sex' => [
                    'male' => ["Male", 154.82, 136.64],
                    'female' => ["Female", 283.13, 136.64],
                ],
                'tdp_history' => [
                    'yes' => ["Yes", 118.0, 230.0],
                    'no' => ["No", 118.0, 244.0],
                    'unknown' => ["Unknown", 118.0, 256.0],
                ],
                'mmr_history' => [
                    'yes' => ["Yes", 118.0, 281.0],
                    'no' => ["No", 118.0, 304.0],
                    'unknown' => ["Unknown", 118.0, 315.0],
                ],
            ],
        ],
    ];
}
