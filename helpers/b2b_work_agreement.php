<?php
declare(strict_types=1);

/**
 * Body of the Strategic B2B Work Partnership Agreement (sections 2–15).
 * Faithful to: Parrot Work Visa B2B Updated.docx
 * Section 1 (parties) and section 16 (signatures) stay in the signing/PDF pages.
 */
function pcvc_b2b_work_agreement_body(string $lang = 'en', ?array $partner = null, bool $live = false): string
{
    unset($lang, $partner, $live);
    return pcvc_b2b_work_agreement_english();
}

function pcvc_b2b_work_fee_table(): string
{
    $feeHead = ['Destination', 'Standard eligible fee', '10% discount', 'Partner pays'];
    $feeRows = [
        ['Canada', 'CAD 1,000', 'CAD 100', 'CAD 900'],
        ['Europe', 'EUR 2,000', 'EUR 200', 'EUR 1,800'],
        ['GCC', 'USD 1,000', 'USD 100', 'USD 900'],
    ];
    $table = '<table class="fee-table">'
        . '<tr>'
        . '<th>' . $feeHead[0] . '</th>'
        . '<th>' . $feeHead[1] . '</th>'
        . '<th>' . $feeHead[2] . '</th>'
        . '<th>' . $feeHead[3] . '</th>'
        . '</tr>';
    foreach ($feeRows as $row) {
        $table .= '<tr>'
            . '<td>' . $row[0] . '</td>'
            . '<td>' . $row[1] . '</td>'
            . '<td>' . $row[2] . '</td>'
            . '<td><strong>' . $row[3] . '</strong></td>'
            . '</tr>';
    }
    $table .= '</table>';
    return $table;
}

function pcvc_b2b_work_agreement_english(): string
{
    $table = pcvc_b2b_work_fee_table();

    return <<<HTML
<h2>2. Purpose and geographical coverage</h2>
<p>The parties establish a non-exclusive business-to-business relationship for lawful overseas employment, work visa and work permit support, and referrals for Canadian permanent residence pathways. Coverage includes Canada, Europe and all six GCC member states, subject to verified vacancies, local authorizations and applicable law.</p>
<p><strong>GCC:</strong> United Arab Emirates (including Dubai, Abu Dhabi, Sharjah, Ajman, Ras Al Khaimah, Fujairah and Umm Al Quwain), Qatar, Saudi Arabia, Kuwait, Bahrain and Oman.</p>
<p><strong>Europe:</strong> all European markets where lawful services and verified opportunities are available, including Germany, France, Belgium, Netherlands, Luxembourg, Austria, Switzerland, Italy, Spain, Portugal, Malta, Poland, Czechia, Slovakia, Hungary, Romania, Bulgaria, Croatia, Slovenia, Greece, Cyprus, Ireland, United Kingdom, Denmark, Sweden, Finland, Norway, Iceland, Estonia, Latvia, Lithuania and other European destinations. Listing a country does not establish current vacancies or recruitment authorization.</p>

<h2>3. Scope of services</h2>
<p><strong>3.1 Candidate preparation:</strong> preliminary eligibility screening, review of qualifications and employment history, CV preparation, interview coaching, language proficiency preparation and collection of authentic supporting documents.</p>
<p><strong>3.2 Canada:</strong> Parrot is a registered education consultancy (ICEF Agency Status #6971), not a licensed immigration practitioner. For Canadian work permits, Francophone Mobility, LMIA-supported or exempt pathways, permanent residence and Express Entry, Parrot refers clients to independent authorized Canadian immigration professionals and service providers, including BorderPass and One Visa, subject to their acceptance and verification of the assigned professional’s authorization. Express Entry and permanent residence do not automatically confer a work permit; any related work permit requires separate eligibility and approval.</p>
<p><strong>3.3 Overseas employment:</strong> candidate screening, CV and interview preparation, introductions to verified employers or authorized recruitment providers, coordination of employment documentation and referrals for work authorization. Sectors may include hospitality, food service, logistics, construction, automotive, manufacturing, healthcare and other lawful occupations, subject to qualifications and availability.</p>
<p><strong>3.4 Travel and settlement:</strong> pre-departure orientation, flight guidance, accommodation assistance, airport reception and initial settlement support only where expressly included in a confirmed package.</p>

<h2>4. Partnership principles and benefits</h2>
<p>Registered partners receive access to the Parrot Agent Portal, MIS application tracking, staff onboarding, approved vacancy information and the 10% employment-support discount described in Section 6. Independent immigration professionals retain responsibility for their advice, representation, engagement terms and fees.</p>
<p>Both parties shall provide accurate information, protect candidates, disclose fees and avoid guarantees of employment, work visas or work permits. Decisions remain with employers and competent authorities.</p>

<h2>5. Roles and responsibilities</h2>
<p><strong>5.1 Partner:</strong> recruit eligible candidates, verify qualifications and document authenticity, obtain informed consent, submit complete files via MIS, explain approved terms, monitor deadlines, provide payment records and promptly communicate changes. The Partner shall not submit forged documents, advertise unverified vacancies, collect unauthorized payments or provide regulated advice without authorization.</p>
<p><strong>5.2 Parrot:</strong> assess referred files, coordinate agreed services, provide current opportunity information, verify recruitment counterparties and their authority before referral, communicate progress, maintain records, apply agreed discounts and refunds, and refer regulated matters to authorized professionals.</p>

<h2>6. Financial arrangements and partner discount</h2>
<p><strong>6.1 Employment support discount:</strong> Every active registered Partner is entitled to a 10% discount on Parrot’s standard lawful, separately itemized employment-support service fee for each available job opportunity referred through the Partner, across Canada, Europe and all GCC countries. The discount is applied to the eligible fee quoted in writing before service begins, not to the job offer itself, wages, government fees or employer recruitment costs.</p>
<p>Illustrative partner discount examples (not confirmed package prices):</p>
{$table}
<p>Partner payable fee = standard eligible fee × 90%. No cash discount or commission is implied. Where no lawful fee applies, no charge or discount is due. Independent professional and third-party fees are excluded unless expressly agreed and legally permitted.</p>
<p><strong>6.2 Worker protection:</strong> Neither party nor its subcontractors may sell job offers, charge workers prohibited recruitment or placement fees, recover employer-paid recruitment costs from workers, or disguise such fees as administrative or immigration charges. Employer-funded recruitment is required wherever applicable law requires it. Any permitted optional service must be genuinely separate from obtaining employment, transparently priced and voluntarily accepted. The discount does not override these protections.</p>
<p><strong>6.3 Work visa service quotations:</strong> The total fee for each opportunity shall be stated in a written quotation, with the standard eligible fee, 10% partner discount, final payable amount, currency and any lawful separate charges clearly identified.</p>
<p>No fixed universal package price is established by this agreement. Existing accepted quotations and payment milestones remain unchanged unless both parties agree otherwise in writing. Refunds are governed by the applicable written work-service schedule and mandatory law.</p>
<p><strong>6.4</strong> Each party may charge only lawful, disclosed fees accepted in writing. No party may collect on behalf of the other without written authority. Receipts and application references are mandatory. Commissions, if lawful, require a separate written agreement specifying amount, trigger and timing. No undisclosed charges are permitted.</p>
<p><strong>6.5</strong> Each employment or work visa service requires a written schedule stating scope, fee, discount, currency, payment milestones, payer, third-party charges and cancellation/refund terms. Price changes do not affect previously accepted quotations. Refunds follow the confirmed schedule and mandatory law.</p>

<h2>7. Employment application management and candidate protection</h2>
<p>Before any recruitment campaign, Parrot and the Partner shall confirm the employer identity, recruitment authorization, vacancy, destination, duties, wages, hours, contract duration, benefits, accommodation, transport, insurance, work authorization pathway and all costs. No vacancy may be promoted as guaranteed. Candidates shall receive understandable written terms before accepting employment.</p>
<p>The parties shall prohibit forced labour, passport retention, unlawful deductions, discriminatory recruitment and deceptive contract substitution. Candidates shall retain access to their documents and be free to decline an opportunity. Complaints shall be recorded and referred promptly to the responsible provider or competent authority. Suspected exploitation or fraud requires suspension of the affected referral.</p>
<p>Applications, consent, status updates, payment proofs and approved changes shall be recorded in Parrot MIS. Each party shall designate a focal person and promptly communicate deadlines and material changes.</p>
<p>Partner registration: https://mis.visaconsultantcanada.com/register.php?type=company</p>

<h2>8. Confidentiality and client information</h2>
<p>The parties shall protect personal, business and financial information, use it only for authorized purposes and share it only with consent or another lawful basis, relevant employers, authorized providers or authorities as required by law. Access shall be restricted, credentials protected, and records retained or deleted in accordance with applicable law. Material data incidents shall be reported promptly. Confidentiality survives termination.</p>

<h2>9. Compliance, document authenticity and ethics</h2>
<p>Each party shall maintain the registrations, licences and permissions required for its activities in the source and destination jurisdictions, and verify the authority of subcontractors. Neither party shall misrepresent its credentials or authority to recruit or provide immigration services. Fraud, bribery, forged documents and misleading representations are prohibited. Parrot may suspend questionable files pending clarification. Mandatory local law prevails over inconsistent contract terms.</p>

<h2>10. Independent status and authority</h2>
<p>The parties are independent businesses. Neither may bind the other, make guarantees, incur obligations or use the other’s branding without written authorization. This agreement grants no immigration or recruitment licence, exclusive territory, employment relationship or authority to issue job offers. Only the actual employer or its duly authorized representative may issue employment offers.</p>

<h2>11. Duration and termination</h2>
<p>This agreement takes effect on the date of the last signature and remains valid for one year unless renewed in writing or terminated earlier. Either party may terminate on 30 days’ written notice. Immediate suspension or termination is permitted for fraud, unlawful fees, serious compliance breaches or loss of required authorization. Ongoing files shall be completed or transferred lawfully with client notice. Accrued payments, eligible refunds, agreed commissions and confidentiality survive termination.</p>

<h2>12. Dispute resolution</h2>
<p>The parties shall first seek an amicable resolution through written communication and direct negotiation. If unresolved, they may agree in writing to mediation or arbitration. Governing law and dispute forum shall be agreed before signature, without limiting mandatory worker or consumer protections.</p>

<h2>13. Force majeure</h2>
<p>Neither party is liable for delays caused by circumstances beyond its reasonable control, provided it promptly notifies the other party and takes reasonable mitigation steps. Cancellation and refund obligations remain subject to agreed terms and mandatory law.</p>

<h2>14. Entire agreement and amendments</h2>
<p>This agreement and expressly accepted written service schedules constitute the entire understanding for this partnership. Amendments require written approval by authorized representatives of both parties. No existing signed agreement is replaced unless expressly agreed in writing.</p>

<h2>15. Notices and official contacts</h2>
<p>Parrot: infos@visaconsultantcanada.com | infos@visaconsultantcanada.ca Finance: finance@visaconsultantcanada.com Website: https://www.visaconsultantcanada.com Partner notices: email and address entered in Section 1. Each party shall notify the other of changes in writing.</p>
HTML;
}
