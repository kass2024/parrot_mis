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
                'year_applying' => ["Year applying for", 520.0, 156.5, 40.0],
                'en_last' => ["English last", 168.0, 232.22, 90.0],
                'en_first' => ["English first", 259.08, 232.22, 90.0],
                'en_middle' => ["English middle", 369.85, 232.22, 90.0],
                'native_last' => ["native last", 168.0, 267.85, 90.0],
                'native_first' => ["native first", 259.08, 267.85, 90.0],
                'native_middle' => ["native middle", 369.85, 267.85, 90.0],
                'birth_date' => ["Date of Birth", 134.9, 322.85, 170.0],
                'passport' => ["Passport Number", 152.91, 341.81, 170.0],
                'nationality' => ["Nationality", 126.39, 359.33, 160.0],
                'mailing_address' => ["Mailing Address", 175.0, 376.85, 300.0],
                'zip_code' => ["Zip Code", 211.82, 394.25, 80.0],
                'home_phone' => ["home phone", 477.95, 394.25, 90.0, 'tel'],
                'cellular' => ["Cellular Phone", 142.47, 411.77, 200.0, 'tel'],
                'email' => ["E-mail Address", 144.96, 429.29, 240.0, 'email'],
                'korea_phone' => ["Contact Phone Number in Korea", 219.29, 446.69, 200.0, 'tel'],
                'korean_level' => ["Level", 284.98, 464.15, 50.0],
                'first_language' => ["first language", 144.37, 481.75, 180.0],
                'guardian_other' => ["guardian other", 400.0, 505.85, 100.0],
                'guardian_name' => ["Full Name", 130.6, 534.79, 280.0],
                'guardian_nationality' => ["gnat", 127.51, 555.07, 140.0],
                'guardian_birth' => ["gbirth", 356.5, 555.07, 140.0],
                'guardian_address' => ["gaddr", 175.0, 572.47, 280.0],
                'guardian_phone' => ["gphone", 437.85, 586.26, 110.0, 'tel'],
                'study_from' => ["dmy", 140.92, 724.89, 20.0, 'dmy', 174.27, 210.27],
                'study_to' => ["dmy", 298.59, 724.89, 20.0, 'dmy', 329.18, 359.77],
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
            'photo' => [478.0, 180.0, 85.0, 113.0],
        ],
        2 => [
            'text' => [
                'sec1_name' => ["sec1", 42.0, 237.04, 100.0],
                'sec1_from' => ["sec1 from", 174.14, 222.95, 18.0, 'att', 191.14, 224.46],
                'sec1_to' => ["sec1 to", 174.14, 236.03, 18.0, 'att', 191.14, 224.46],
                'sec1_address' => ["sec1 addr", 265.0, 237.04, 160.0],
                'sec1_degree' => ["sec1 deg", 445.0, 237.04, 55.0],
                'sec1_phone' => ["sec1 phone", 516.0, 237.04, 42.0, 'tel'],
                'sec1_fax' => ["sec1 fax", 516.0, 248.04, 42.0],
                'sec2_name' => ["sec2", 42.0, 267.52, 100.0],
                'sec2_from' => ["sec2 from", 174.02, 253.43, 18.0, 'att', 191.02, 224.34],
                'sec2_to' => ["sec2 to", 174.02, 268.43, 18.0, 'att', 191.02, 224.34],
                'sec2_address' => ["sec2 addr", 265.0, 267.52, 160.0],
                'sec2_degree' => ["sec2 deg", 445.0, 267.52, 55.0],
                'sec2_phone' => ["sec2 phone", 516.0, 267.52, 42.0, 'tel'],
                'sec2_fax' => ["sec2 fax", 516.0, 278.52, 42.0],
                'sec3_name' => ["sec3", 42.0, 298.15, 100.0],
                'sec3_from' => ["sec3 from", 174.02, 284.06, 18.0, 'att', 191.02, 224.34],
                'sec3_to' => ["sec3 to", 174.02, 299.06, 18.0, 'att', 191.02, 224.34],
                'sec3_address' => ["sec3 addr", 265.0, 298.15, 160.0],
                'sec3_degree' => ["sec3 deg", 445.0, 298.15, 55.0],
                'sec3_phone' => ["sec3 phone", 516.0, 298.15, 42.0, 'tel'],
                'sec3_fax' => ["sec3 fax", 516.0, 309.15, 42.0],
                'ps1_name' => ["ps1", 42.0, 444.67, 100.0],
                'ps1_from' => ["ps1 from", 174.02, 429.86, 18.0, 'att', 191.02, 224.34],
                'ps1_to' => ["ps1 to", 174.02, 444.86, 18.0, 'att', 191.02, 224.34],
                'ps1_address' => ["ps1 addr", 265.0, 444.67, 160.0],
                'ps1_degree' => ["ps1 deg", 445.0, 444.67, 55.0],
                'ps1_phone' => ["ps1 phone", 516.0, 444.67, 42.0, 'tel'],
                'ps1_fax' => ["ps1 fax", 516.0, 455.67, 42.0],
                'ps2_name' => ["ps2", 42.0, 476.01, 100.0],
                'ps2_from' => ["ps2 from", 174.02, 461.06, 18.0, 'att', 191.02, 224.34],
                'ps2_to' => ["ps2 to", 174.02, 476.08, 18.0, 'att', 191.02, 224.34],
                'ps2_address' => ["ps2 addr", 265.0, 476.01, 160.0],
                'ps2_degree' => ["ps2 deg", 445.0, 476.01, 55.0],
                'ps2_phone' => ["ps2 phone", 516.0, 476.01, 42.0, 'tel'],
                'ps2_fax' => ["ps2 fax", 516.0, 487.01, 42.0],
                'ps3_name' => ["ps3", 42.0, 507.21, 100.0],
                'ps3_from' => ["ps3 from", 174.02, 492.4, 18.0, 'att', 191.02, 224.34],
                'ps3_to' => ["ps3 to", 174.02, 507.4, 18.0, 'att', 191.02, 224.34],
                'ps3_address' => ["ps3 addr", 265.0, 507.21, 160.0],
                'ps3_degree' => ["ps3 deg", 445.0, 507.21, 55.0],
                'ps3_phone' => ["ps3 phone", 516.0, 507.21, 42.0, 'tel'],
                'ps3_fax' => ["ps3 fax", 516.0, 518.21, 42.0],
                'signature_name' => ["sig", 126.61, 757.64, 180.0],
                'signature_date' => ["dmy", 350.53, 757.64, 20.0, 'dmy', 418.9, 474.44],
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
                'signature_date' => ["dmy", 369.58, 711.45, 20.0, 'dmy', 424.95, 474.11],
            ],
            'choices' => [

            ],
            'areas' => [
                'personal_statement' => ["statement", 52.0, 151.5, 490.0, 430.0],
            ],
        ],
        4 => [
            'text' => [
                'fin_en_last' => ["", 168.0, 146.3, 90.0],
                'fin_en_first' => ["", 255.84, 146.3, 90.0],
                'fin_en_middle' => ["", 366.61, 146.3, 90.0],
                'fin_native_last' => ["", 168.0, 182.98, 90.0],
                'fin_native_first' => ["", 255.84, 182.98, 90.0],
                'fin_birth' => ["Date of Birth", 134.9, 242.54, 160.0],
                'fin_school' => ["Currently Attending", 239.43, 260.54, 220.0],
                'fin_grad_date' => ["Graduation", 161.89, 280.97, 160.0],
                'sponsor_en_last' => ["", 168.0, 380.69, 90.0],
                'sponsor_en_first' => ["", 255.84, 380.69, 90.0],
                'sponsor_en_middle' => ["", 366.61, 380.69, 90.0],
                'sponsor_native_last' => ["", 168.0, 415.69, 90.0],
                'sponsor_native_first' => ["", 255.84, 415.69, 90.0],
                'sponsor_relation' => ["Relationship", 132.38, 469.99, 200.0],
                'sponsor_occupation' => ["Occupation", 127.59, 487.99, 200.0],
                'sponsor_address' => ["Mailing Address", 149.88, 505.99, 250.0],
                'sponsor_zip' => ["Zip Code", 470.26, 523.99, 80.0],
                'sponsor_phone' => ["Phone Number", 311.7, 543.67, 160.0, 'tel'],
                'sponsor_cellular' => ["Cellular Phone", 142.55, 565.63, 180.0, 'tel'],
                'sponsor_signature' => ["", 110.0, 670.0, 210.0],
                'sponsor_date' => ["dmy", 364.27, 674.25, 20.0, 'dmy', 419.76, 475.14],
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
                'med_date' => ["", 294.0, 680.0, 20.0, 'dmy', 330.0, 370.0],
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
                'year_applying' => ["Year", 520.0, 156.5, 40.0],
                'en_last' => ["", 168.0, 223.46, 90.0],
                'en_first' => ["", 259.08, 223.46, 90.0],
                'en_middle' => ["", 369.85, 223.46, 90.0],
                'native_last' => ["", 168.0, 259.06, 90.0],
                'native_first' => ["", 259.08, 259.06, 90.0],
                'native_middle' => ["", 369.85, 259.06, 90.0],
                'birth_date' => ["Date of Birth", 135.14, 314.09, 160.0],
                'passport' => ["Passport Number", 153.15, 351.05, 160.0],
                'nationality' => ["Nationality", 126.63, 368.57, 160.0],
                'mailing_address' => ["Mailing Address", 175.0, 386.09, 300.0],
                'zip_code' => ["Zip Code", 211.82, 403.49, 80.0],
                'home_phone' => ["", 478.0, 403.25, 90.0, 'tel'],
                'cellular' => ["Cellular Phone", 142.71, 421.01, 200.0, 'tel'],
                'email' => ["E-mail Address", 145.2, 438.53, 240.0, 'email'],
                'korea_phone' => ["", 260.0, 455.69, 200.0, 'tel'],
                'korean_level' => ["Level", 284.43, 473.41, 50.0],
                'first_language' => ["", 140.0, 490.75, 180.0],
                'guardian_other' => ["", 400.0, 515.57, 100.0],
                'guardian_name' => ["Full Name", 130.6, 544.51, 280.0],
                'guardian_nationality' => ["", 127.51, 564.79, 140.0],
                'guardian_birth' => ["", 356.5, 564.79, 140.0],
                'guardian_address' => ["", 175.0, 582.19, 280.0],
                'guardian_phone' => ["", 435.69, 594.54, 110.0, 'tel'],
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
            'photo' => [478.0, 170.0, 85.0, 113.0],
        ],
        2 => [
            'text' => [
                'sec1_name' => ["", 42.0, 254.44, 100.0],
                'sec1_from' => ["", 172.34, 240.35, 18.0, 'att', 189.34, 222.66],
                'sec1_to' => ["", 172.34, 253.43, 18.0, 'att', 189.34, 222.66],
                'sec1_address' => ["", 262.0, 254.44, 155.0],
                'sec1_degree' => ["", 440.0, 254.44, 52.0],
                'sec1_phone' => ["", 512.0, 254.44, 45.0, 'tel'],
                'sec1_fax' => ["", 512.0, 265.44, 45.0],
                'sec2_name' => ["", 42.0, 284.95, 100.0],
                'sec2_from' => ["", 172.22, 270.83, 18.0, 'att', 189.22, 222.54],
                'sec2_to' => ["", 172.22, 285.86, 18.0, 'att', 189.22, 222.54],
                'sec2_address' => ["", 262.0, 284.95, 155.0],
                'sec2_degree' => ["", 440.0, 284.95, 52.0],
                'sec2_phone' => ["", 512.0, 284.95, 45.0, 'tel'],
                'sec2_fax' => ["", 512.0, 295.95, 45.0],
                'sec3_name' => ["", 42.0, 315.55, 100.0],
                'sec3_from' => ["", 172.22, 301.46, 18.0, 'att', 189.22, 222.54],
                'sec3_to' => ["", 172.22, 316.46, 18.0, 'att', 189.22, 222.54],
                'sec3_address' => ["", 262.0, 315.55, 155.0],
                'sec3_degree' => ["", 440.0, 315.55, 52.0],
                'sec3_phone' => ["", 512.0, 315.55, 45.0, 'tel'],
                'sec3_fax' => ["", 512.0, 326.55, 45.0],
                'ps1_name' => ["", 40.0, 459.07, 72.0],
                'ps1_from' => ["", 141.98, 444.26, 18.0, 'att', 158.98, 192.3],
                'ps1_to' => ["", 141.98, 459.26, 18.0, 'att', 158.98, 192.3],
                'ps1_address' => ["", 225.0, 459.07, 100.0],
                'ps1_gpa' => ["", 350.0, 459.07, 60.0],
                'ps1_converted' => ["", 440.0, 459.07, 42.0],
                'ps1_degree' => ["", 510.0, 459.07, 48.0],
                'ps2_name' => ["", 40.0, 490.29, 72.0],
                'ps2_from' => ["", 141.98, 475.48, 18.0, 'att', 158.98, 192.3],
                'ps2_to' => ["", 141.98, 490.48, 18.0, 'att', 158.98, 192.3],
                'ps2_address' => ["", 225.0, 490.29, 100.0],
                'ps2_gpa' => ["", 350.0, 490.29, 60.0],
                'ps2_converted' => ["", 440.0, 490.29, 42.0],
                'ps2_degree' => ["", 510.0, 490.29, 48.0],
                'ps3_name' => ["", 40.0, 521.61, 72.0],
                'ps3_from' => ["", 141.98, 506.68, 18.0, 'att', 158.98, 192.3],
                'ps3_to' => ["", 141.98, 521.68, 18.0, 'att', 158.98, 192.3],
                'ps3_address' => ["", 225.0, 521.61, 100.0],
                'ps3_gpa' => ["", 350.0, 521.61, 60.0],
                'ps3_converted' => ["", 440.0, 521.61, 42.0],
                'ps3_degree' => ["", 510.0, 521.61, 48.0],
                'signature_name' => ["", 126.61, 750.44, 180.0],
                'signature_date' => ["dmy", 350.53, 750.44, 20.0, 'dmy', 405.9, 461.41],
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
                'signature_date' => ["dmy", 382.29, 708.93, 20.0, 'dmy', 437.78, 486.81],
            ],
            'choices' => [

            ],
            'areas' => [
                'personal_statement' => ["", 52.0, 157.0, 490.0, 420.0],
            ],
        ],
        4 => [
            'text' => [
                'eval_student_birth' => ["Date of Birth", 118.09, 142.7, 150.0],
                'eval_student_gender' => ["", 334.1, 142.7, 100.0],
                'eval_student_name' => ["", 126.97, 166.7, 380.0],
                'eval_student_address' => ["", 96.09, 202.7, 400.0],
                'eval_student_school' => ["", 166.23, 238.7, 300.0],
                'prof_name' => ["", 87.23, 417.65, 150.0],
                'prof_school' => ["", 337.62, 417.65, 180.0],
                'prof_department' => ["", 110.59, 441.65, 160.0],
                'prof_major' => ["", 340.08, 441.65, 160.0],
                'prof_address' => ["", 137.28, 465.67, 380.0],
                'prof_phone' => ["", 88.41, 489.67, 100.0, 'tel'],
                'prof_fax' => ["", 235.93, 489.67, 90.0],
                'prof_email' => ["", 387.06, 489.67, 140.0, 'email'],
            ],
            'choices' => [

            ],
            'areas' => [
                'prof_known' => ["", 300.0, 540.0, 240.0, 24.0],
                'prof_courses' => ["", 52.0, 600.0, 490.0, 50.0],
            ],
        ],
        5 => [
            'text' => [
                'prof_signature' => ["", 110.0, 728.0, 180.0],
                'prof_date' => ["dmy", 375.95, 755.84, 20.0, 'dmy', 437.79, 486.82],
            ],
            'choices' => [

            ],
            'areas' => [
                'prof_comments' => ["", 52.0, 177.5, 490.0, 240.0],
            ],
        ],
        6 => [
            'text' => [
                'fin_en_last' => ["", 168.0, 146.3, 90.0],
                'fin_en_first' => ["", 253.21, 146.3, 90.0],
                'fin_en_middle' => ["", 371.96, 146.3, 90.0],
                'fin_native_last' => ["", 168.0, 182.98, 90.0],
                'fin_native_first' => ["", 253.09, 182.98, 90.0],
                'fin_birth' => ["Date of Birth", 135.14, 242.18, 160.0],
                'fin_school' => ["", 269.4, 259.33, 220.0],
                'fin_grad_date' => ["", 239.16, 280.36, 180.0],
                'sponsor_en_last' => ["", 168.0, 370.01, 90.0],
                'sponsor_en_first' => ["", 250.33, 370.01, 90.0],
                'sponsor_en_middle' => ["", 366.45, 370.01, 90.0],
                'sponsor_native_last' => ["", 168.0, 406.69, 90.0],
                'sponsor_native_first' => ["", 255.84, 406.69, 90.0],
                'sponsor_relation' => ["", 168.0, 456.0, 200.0],
                'sponsor_occupation' => ["", 160.0, 482.0, 220.0],
                'sponsor_address' => ["", 148.0, 508.0, 250.0],
                'sponsor_zip' => ["", 465.0, 532.0, 80.0],
                'sponsor_phone' => ["", 340.0, 558.0, 160.0, 'tel'],
                'sponsor_cellular' => ["", 145.0, 584.0, 200.0, 'tel'],
                'sponsor_signature' => ["", 110.0, 708.0, 210.0],
                'sponsor_date' => ["dmy", 382.31, 731.49, 20.0, 'dmy', 431.32, 474.12],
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
                'med_date' => ["", 294.0, 680.0, 20.0, 'dmy', 330.0, 370.0],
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
