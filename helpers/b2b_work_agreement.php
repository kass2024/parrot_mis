<?php
declare(strict_types=1);

/**
 * Body of the Strategic B2B Work Partnership Agreement (sections 2–15).
 * Faithful to: Parrot Work Visa B2B Updated.docx
 * Section 1 (parties) and section 16 (signatures) stay in the signing/PDF pages.
 */
function pcvc_b2b_work_agreement_body(string $lang = 'en', ?array $partner = null, bool $live = false): string
{
    unset($partner, $live);
    if ($lang === 'fr' || $lang === 'french') {
        return pcvc_b2b_work_agreement_french();
    }
    return pcvc_b2b_work_agreement_english();
}

function pcvc_b2b_work_fee_table(string $lang = 'en'): string
{
    $feeHead = ($lang === 'fr' || $lang === 'french')
        ? ['Destination', 'Frais standard admissible', 'Remise de 10 %', 'Le partenaire paie']
        : ['Destination', 'Standard eligible fee', '10% discount', 'Partner pays'];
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
    $table = pcvc_b2b_work_fee_table('en');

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

function pcvc_b2b_work_agreement_french(): string
{
    $table = pcvc_b2b_work_fee_table('fr');

    return <<<HTML
<h2>2. Objet et couverture géographique</h2>
<p>Les parties établissent une relation commerciale non exclusive de type B2B pour l’emploi à l’étranger légal, le soutien aux visas et permis de travail, ainsi que les orientations vers des voies de résidence permanente au Canada. La couverture comprend le Canada, l’Europe et les six États membres du CCG, sous réserve de postes vérifiés, d’autorisations locales et du droit applicable.</p>
<p><strong>CCG :</strong> Émirats arabes unis (y compris Dubaï, Abou Dabi, Charjah, Ajman, Ras el Khaïmah, Fujaïrah et Oumm al Qaïwaïn), Qatar, Arabie saoudite, Koweït, Bahreïn et Oman.</p>
<p><strong>Europe :</strong> tous les marchés européens où des services légaux et des opportunités vérifiées sont disponibles, notamment l’Allemagne, la France, la Belgique, les Pays-Bas, le Luxembourg, l’Autriche, la Suisse, l’Italie, l’Espagne, le Portugal, Malte, la Pologne, la Tchéquie, la Slovaquie, la Hongrie, la Roumanie, la Bulgarie, la Croatie, la Slovénie, la Grèce, Chypre, l’Irlande, le Royaume-Uni, le Danemark, la Suède, la Finlande, la Norvège, l’Islande, l’Estonie, la Lettonie, la Lituanie et d’autres destinations européennes. La mention d’un pays n’établit pas de postes ni d’autorisation de recrutement actuels.</p>

<h2>3. Portée des services</h2>
<p><strong>3.1 Préparation des candidats :</strong> présélection d’admissibilité, examen des qualifications et de l’expérience, préparation de CV, coaching d’entrevue, préparation linguistique et collecte de documents authentiques.</p>
<p><strong>3.2 Canada :</strong> Parrot est un cabinet de conseil en éducation enregistré (statut ICEF Agency #6971), et non un praticien de l’immigration agréé. Pour les permis de travail canadiens, la Mobilité francophone, les voies liées ou exemptées de LMIA, la résidence permanente et Entrée express, Parrot oriente les clients vers des professionnels canadiens de l’immigration indépendants et autorisés, y compris BorderPass et One Visa, sous réserve de leur acceptation et de la vérification de l’autorisation du professionnel assigné. Entrée express et la résidence permanente ne confèrent pas automatiquement un permis de travail ; tout permis connexe exige une admissibilité et une approbation distinctes.</p>
<p><strong>3.3 Emploi à l’étranger :</strong> présélection, préparation de CV et d’entrevues, mises en relation avec des employeurs vérifiés ou des recruteurs autorisés, coordination de la documentation d’emploi et orientations pour l’autorisation de travail. Les secteurs peuvent inclure l’hôtellerie, la restauration, la logistique, la construction, l’automobile, la fabrication, la santé et d’autres occupations légales, selon les qualifications et la disponibilité.</p>
<p><strong>3.4 Voyage et installation :</strong> orientation avant le départ, conseils de vol, aide au logement, accueil à l’aéroport et soutien initial à l’installation uniquement lorsqu’ils sont expressément inclus dans un forfait confirmé.</p>

<h2>4. Principes et avantages du partenariat</h2>
<p>Les partenaires enregistrés reçoivent l’accès au portail Agent Parrot, au suivi MIS, à l’intégration du personnel, aux informations sur les postes approuvés et à la remise de 10 % sur le soutien à l’emploi décrite à l’article 6. Les professionnels de l’immigration indépendants demeurent responsables de leurs conseils, de leur représentation, de leurs conditions d’engagement et de leurs honoraires.</p>
<p>Les deux parties fournissent des informations exactes, protègent les candidats, divulguent les frais et évitent toute garantie d’emploi, de visa ou de permis de travail. Les décisions appartiennent aux employeurs et aux autorités compétentes.</p>

<h2>5. Rôles et responsabilités</h2>
<p><strong>5.1 Partenaire :</strong> recruter des candidats admissibles, vérifier les qualifications et l’authenticité des documents, obtenir un consentement éclairé, soumettre des dossiers complets via le MIS, expliquer les conditions approuvées, surveiller les délais, fournir les preuves de paiement et communiquer rapidement les changements. Le Partenaire ne doit pas soumettre de documents falsifiés, annoncer des postes non vérifiés, percevoir des paiements non autorisés ni fournir de conseils réglementés sans autorisation.</p>
<p><strong>5.2 Parrot :</strong> évaluer les dossiers référés, coordonner les services convenus, fournir des informations actualisées sur les opportunités, vérifier les contreparties de recrutement et leur autorité avant orientation, communiquer l’avancement, tenir les dossiers, appliquer les remises et remboursements convenus, et orienter les questions réglementées vers des professionnels autorisés.</p>

<h2>6. Dispositions financières et remise partenaire</h2>
<p><strong>6.1 Remise sur le soutien à l’emploi :</strong> Tout Partenaire enregistré actif a droit à une remise de 10 % sur les frais de service de soutien à l’emploi standard, licites et distinctement ventilés de Parrot, pour chaque opportunité d’emploi référée par le Partenaire, au Canada, en Europe et dans tous les pays du CCG. La remise s’applique au frais admissible cité par écrit avant le début du service, et non à l’offre d’emploi, aux salaires, aux frais gouvernementaux ou aux coûts de recrutement de l’employeur.</p>
<p>Exemples illustratifs de remise partenaire (non confirmés comme prix de forfait) :</p>
{$table}
<p>Frais payables par le partenaire = frais standard admissible × 90 %. Aucune remise en espèces ni commission n’est sous-entendue. Lorsqu’aucun frais licite ne s’applique, aucun montant ni remise n’est dû. Les honoraires de professionnels indépendants et de tiers sont exclus sauf accord exprès et légalement permis.</p>
<p><strong>6.2 Protection des travailleurs :</strong> Aucune partie ni ses sous-traitants ne peut vendre d’offres d’emploi, facturer aux travailleurs des frais de recrutement ou de placement interdits, récupérer auprès des travailleurs des coûts de recrutement payés par l’employeur, ni déguiser de tels frais en charges administratives ou d’immigration. Le recrutement financé par l’employeur est requis partout où le droit applicable l’exige. Tout service optionnel permis doit être véritablement distinct de l’obtention de l’emploi, tarifé de façon transparente et accepté volontairement. La remise ne prime pas sur ces protections.</p>
<p><strong>6.3 Devis de services de visa de travail :</strong> Le total pour chaque opportunité est indiqué dans un devis écrit, avec le frais standard admissible, la remise partenaire de 10 %, le montant final payable, la devise et toute charge licite distincte clairement identifiés.</p>
<p>Aucun prix de forfait universel n’est fixé par le présent accord. Les devis déjà acceptés et les échéanciers de paiement demeurent inchangés sauf accord écrit contraire. Les remboursements sont régis par le calendrier de service de travail écrit applicable et le droit impératif.</p>
<p><strong>6.4</strong> Chaque partie ne peut facturer que des frais licites, divulgués et acceptés par écrit. Aucune partie ne peut encaisser pour le compte de l’autre sans autorisation écrite. Les reçus et références de demande sont obligatoires. Les commissions, si licites, exigent un accord écrit distinct précisant le montant, le déclencheur et le calendrier. Aucune charge non divulguée n’est permise.</p>
<p><strong>6.5</strong> Chaque service d’emploi ou de visa de travail exige un calendrier écrit indiquant la portée, les frais, la remise, la devise, les jalons de paiement, le payeur, les frais de tiers et les conditions d’annulation/remboursement. Les changements de prix n’affectent pas les devis déjà acceptés. Les remboursements suivent le calendrier confirmé et le droit impératif.</p>

<h2>7. Gestion des demandes d’emploi et protection des candidats</h2>
<p>Avant toute campagne de recrutement, Parrot et le Partenaire confirment l’identité de l’employeur, l’autorisation de recrutement, le poste, la destination, les tâches, les salaires, les heures, la durée du contrat, les avantages, le logement, le transport, l’assurance, la voie d’autorisation de travail et tous les coûts. Aucun poste ne peut être présenté comme garanti. Les candidats reçoivent des conditions écrites compréhensibles avant d’accepter un emploi.</p>
<p>Les parties interdisent le travail forcé, la rétention de passeport, les retenues illégales, le recrutement discriminatoire et la substitution trompeuse de contrat. Les candidats conservent l’accès à leurs documents et peuvent refuser une opportunité. Les plaintes sont consignées et transmises rapidement au fournisseur responsable ou à l’autorité compétente. Toute suspicion d’exploitation ou de fraude exige la suspension de l’orientation concernée.</p>
<p>Les demandes, consentements, mises à jour de statut, preuves de paiement et changements approuvés sont consignés dans le MIS Parrot. Chaque partie désigne un point de contact et communique rapidement les délais et changements importants.</p>
<p>Inscription partenaire : https://mis.visaconsultantcanada.com/register.php?type=company</p>

<h2>8. Confidentialité et renseignements clients</h2>
<p>Les parties protègent les renseignements personnels, commerciaux et financiers, les utilisent uniquement à des fins autorisées et ne les communiquent qu’avec consentement ou autre fondement licite, aux employeurs concernés, aux fournisseurs autorisés ou aux autorités selon la loi. L’accès est restreint, les identifiants protégés, et les dossiers conservés ou détruits conformément au droit applicable. Les incidents de données importants sont signalés rapidement. La confidentialité survit à la résiliation.</p>

<h2>9. Conformité, authenticité des documents et éthique</h2>
<p>Chaque partie maintient les enregistrements, licences et permissions requis pour ses activités dans les juridictions d’origine et de destination, et vérifie l’autorité des sous-traitants. Aucune partie ne doit dénaturer ses titres ni son autorité de recruter ou de fournir des services d’immigration. La fraude, la corruption, les documents falsifiés et les représentations trompeuses sont interdits. Parrot peut suspendre des dossiers douteux en attendant clarification. Le droit local impératif prime sur les clauses incompatibles.</p>

<h2>10. Statut indépendant et autorité</h2>
<p>Les parties sont des entreprises indépendantes. Aucune ne peut lier l’autre, garantir, contracter d’obligations ou utiliser la marque de l’autre sans autorisation écrite. Le présent accord n’accorde aucune licence d’immigration ou de recrutement, aucun territoire exclusif, aucune relation d’emploi ni aucun pouvoir d’émettre des offres d’emploi. Seul l’employeur réel ou son représentant dûment autorisé peut émettre des offres d’emploi.</p>

<h2>11. Durée et résiliation</h2>
<p>Le présent accord prend effet à la date de la dernière signature et demeure valable un an, sauf renouvellement écrit ou résiliation anticipée. Chaque partie peut résilier moyennant un préavis écrit de 30 jours. La suspension ou la résiliation immédiate est permise en cas de fraude, de frais illicites, de manquements graves à la conformité ou de perte d’autorisation requise. Les dossiers en cours sont complétés ou transférés légalement avec avis au client. Les paiements dus, remboursements admissibles, commissions convenues et la confidentialité survivent à la résiliation.</p>

<h2>12. Règlement des différends</h2>
<p>Les parties cherchent d’abord une résolution amiable par communication écrite et négociation directe. À défaut, elles peuvent convenir par écrit d’une médiation ou d’un arbitrage. La loi applicable et le for des litiges sont convenus avant signature, sans limiter les protections obligatoires des travailleurs ou des consommateurs.</p>

<h2>13. Force majeure</h2>
<p>Aucune partie n’est responsable des retards causés par des circonstances hors de son contrôle raisonnable, pourvu qu’elle en avise promptement l’autre et prenne des mesures raisonnables d’atténuation. Les obligations d’annulation et de remboursement demeurent soumises aux conditions convenues et au droit impératif.</p>

<h2>14. Intégralité de l’accord et modifications</h2>
<p>Le présent accord et les calendriers de service écrits expressément acceptés constituent l’entente complète pour ce partenariat. Les modifications exigent l’approbation écrite des représentants autorisés des deux parties. Aucun accord déjà signé n’est remplacé sauf accord exprès écrit.</p>

<h2>15. Avis et contacts officiels</h2>
<p>Parrot : infos@visaconsultantcanada.com | infos@visaconsultantcanada.ca Finance : finance@visaconsultantcanada.com Site : https://www.visaconsultantcanada.com Avis au partenaire : courriel et adresse saisis à l’article 1. Chaque partie avise l’autre des changements par écrit.</p>
HTML;
}
