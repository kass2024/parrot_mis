<?php
declare(strict_types=1);

$h = 'portugal_contract_h';
$fees = wc_invoice_country('portugal');
$fields = portugal_contract_fields();
$companySigned = (bool) $contract['include_company_signature'];
$company = 'PARROT CANADA VISA CONSULTANT CO.LTD';
$field = static function (string $key) use ($fields, $contract, $editable, $h): void {
    [$label, $type, $limit, $required] = $fields[$key];
    $value = (string) ($contract[$key] ?? '');
    if (!$editable) {
        echo '<span class="pt-value">', $h(($type === 'date' ? portugal_contract_date_label($value) : $value) ?: '__________________'), '</span>';
    } elseif ($type === 'textarea') {
        echo '<textarea id="', $key, '" name="', $key, '" rows="2" maxlength="', $limit, '" required>', $h($value), '</textarea>';
    } else {
        echo '<input id="', $key, '" name="', $key, '" type="', $type, '" value="', $h($value), '"',
            $type === 'date' ? ' max="' . $h(portugal_contract_today()) . '"' : ' maxlength="' . $limit . '"',
            $required ? ' required' : '', '>';
    }
};
$letterhead = $editable ? 'assets/work-contract/letterhead.png' : portugal_contract_asset('assets/work-contract/letterhead.png');
$footer = $editable ? 'assets/work-contract/letter-footer.png' : portugal_contract_asset('assets/work-contract/letter-footer.png');
?>
<article class="pt-agreement">
    <header class="pt-letterhead"><img src="<?= $h($letterhead) ?>" alt=""></header>
    <footer class="pt-footer"><img src="<?= $h($footer) ?>" alt=""></footer>
    <div class="pt-content">
        <p class="pt-company"><strong><?= $h($company) ?></strong></p>
        <h1><?= $h(PORTUGAL_CONTRACT_TITLE) ?></h1>
        <p>Agreement Date: <span class="pt-value"><?= $h(portugal_contract_date_label($contract['agreement_date'])) ?></span></p>
        <p>Agreement Reference: <span class="pt-value"><?= $h($contract['reference_number']) ?></span></p>
        <p>This Service Agreement ("Agreement") is entered into on the date indicated above between:</p>
        <p><strong><?= $h($company) ?></strong></p>
        <p>Represented by: <span class="pt-value"><?= $h($contract['representative_name']) ?></span></p>
        <p>(Hereinafter referred to as "the Company")</p>
        <p><strong>AND</strong></p>
        <h2>CLIENT INFORMATION</h2>
        <div class="pt-client">
            <?php foreach ($fields as $key => [$label, , , $required]): if ($key === 'signing_place') continue; ?>
                <div class="pt-client-field<?= $key === 'address' ? ' pt-wide' : '' ?>">
                    <?php if ($editable): ?><label for="<?= $key ?>"><?= $h($label) ?><?= $required ? '' : ' (optional)' ?></label><?php else: ?><?= $h($label) ?>: <?php endif; ?>
                    <?php $field($key); ?>
                </div>
            <?php endforeach; ?>
        </div>
        <p>(Hereinafter referred to as "the Client")</p>
        <p>The Company and the Client shall collectively be referred to as "the Parties."</p>

        <?php require __DIR__ . '/portugal-work-terms.php'; ?>

        <section class="pt-signatures">
            <h2>SIGNED FOR <?= $h($company) ?></h2>
            <p>Representative Name: <span class="pt-value"><?= $h($contract['representative_name']) ?></span></p>
            <p>Position/Title: <span class="pt-value"><?= $h($contract['representative_title']) ?></span></p>
            <p>Signature:
                <?php if ($companySigned): ?><img class="pt-signature" src="<?= $h(portugal_contract_asset('admin/signature-manager.png')) ?>" alt="Authorized company signature">
                <?php else: ?><span class="pt-value">__________________</span><?php endif; ?>
            </p>
            <p>Date: <span class="pt-value"><?= $companySigned ? $h(portugal_contract_date_label($contract['agreement_date'])) : '__________________' ?></span></p>
            <p>Company Stamp:
                <?php if ($companySigned): ?><img class="pt-stamp" src="<?= $h(portugal_contract_asset('admin/employer-signature.png')) ?>" alt="Company stamp">
                <?php else: ?><span class="pt-value">__________________</span><?php endif; ?>
            </p>
        </section>
        <section class="pt-signatures">
            <h2>SIGNED BY THE CLIENT</h2>
            <?php if ($editable): ?>
                <p>Draw your signature below. Your name and passport number will appear as entered above.</p>
                <canvas id="portugal-signature" class="pt-pad" width="850" height="220" aria-label="Draw your signature"></canvas>
                <button type="button" class="pt-button pt-secondary" id="portugal-clear">Clear signature</button>
                <input type="hidden" name="signature" id="portugal-signature-value">
                <p>Date: <span class="pt-value">Completed when you sign</span></p>
                <label for="signing_place">Place</label>
                <?php $field('signing_place'); ?>
            <?php else: ?>
                <p>Full Name: <span class="pt-value"><?= $h($contract['client_name']) ?></span></p>
                <p>Passport Number: <span class="pt-value"><?= $h($contract['passport_number']) ?></span></p>
                <p>Signature: <img class="pt-signature" src="<?= $h($contract['signature_image']) ?>" alt="Client signature"></p>
                <p>Date: <span class="pt-value"><?= $h(portugal_contract_date_label((string) ($contract['signing_date'] ?? ($contract['signed_at'] ?? '')))) ?></span></p>
                <p>Place: <?php $field('signing_place'); ?></p>
            <?php endif; ?>
        </section>
    </div>
</article>
