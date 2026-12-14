<?= $this->extend('Finance\Views\layouts/main') ?>

<?= $this->section('content') ?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div class="d-flex flex-wrap gap-2">
        <?php if (auth()->user()->can('donation.create')): ?>
            <a href="<?= base_url('donations/create') ?>" class="btn btn-primary">
                <i class="bi bi-plus-circle" aria-hidden="true"></i> <?= lang('Finance.recordDonation') ?>
            </a>
        <?php endif; ?>
    </div>
</div>

<?php $request = service('request'); ?>

<?php
$locale = $request->getLocale() ?: config('App')->defaultLocale;
$formatLocalizedDate = static function (?string $value, string $pattern, string $locale): string {
    if ($value === null || trim($value) === '') {
        return '-';
    }

    $timestamp = strtotime($value);
    if ($timestamp === false) {
        return (string) $value;
    }

    if (class_exists(\IntlDateFormatter::class)) {
        $formatter = new \IntlDateFormatter(
            $locale,
            \IntlDateFormatter::MEDIUM,
            \IntlDateFormatter::SHORT,
            date_default_timezone_get()
        );
        $formatter->setPattern($pattern);
        $formatted = $formatter->format($timestamp);
        if (is_string($formatted) && $formatted !== '') {
            return $formatted;
        }
    }

    return date('Y-m-d H:i', $timestamp);
};

$donationCategoryLabelMap = [
    'tithe' => lang('Finance.categoryTithe'),
    'offering' => lang('Finance.categoryOffering'),
    'building fund' => lang('Finance.categoryBuilding'),
    'mission' => lang('Finance.categoryMission'),
    'other' => lang('Finance.categoryOther'),
];

$donationMethodLabelMap = [
    'cash'          => lang('Finance.methodCash'),
    'check'         => lang('Finance.methodCheck'),
    'credit_card'   => lang('Finance.methodCreditCard'),
    'bank_transfer' => lang('Finance.methodBankTransfer'),
    'online'        => lang('Finance.methodOnline'),
];
?>

<!-- Summary Cards -->
<?php if (isset($summary)): ?>
    <div class="row mb-3">
        <div class="col-md-3">
            <div class="card text-center">
                <div class="card-body">
                    <h6 class="text-muted"><?= lang('Finance.donationsTitle') ?></h6>
                    <h3 class="mb-0">$<?= number_format($summary['total'] ?? 0, 2) ?></h3>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card text-center">
                <div class="card-body">
                    <h6 class="text-muted"><?= lang('Finance.categoryTithe') ?></h6>
                    <h4 class="mb-0">$<?= number_format($summary['tithe'] ?? 0, 2) ?></h4>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card text-center">
                <div class="card-body">
                    <h6 class="text-muted"><?= lang('Finance.categoryOffering') ?></h6>
                    <h4 class="mb-0">$<?= number_format($summary['offering'] ?? 0, 2) ?></h4>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card text-center">
                <div class="card-body">
                    <h6 class="text-muted"><?= lang('Finance.categoryOther') ?></h6>
                    <h4 class="mb-0">$<?= number_format($summary['other'] ?? 0, 2) ?></h4>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>

<!-- Filters -->
<div class="card mb-3">
    <div class="card-header d-flex align-items-center justify-content-end filter-panel-header">
        <button
            class="btn btn-outline-secondary btn-sm filter-toggle-btn"
            type="button"
            data-bs-toggle="collapse"
            data-bs-target="#donationsFilterPanel"
            aria-expanded="<?= ($request->getGet('start_date') !== null || $request->getGet('end_date') !== null) ? 'true' : 'false' ?>"
            aria-controls="donationsFilterPanel">
            <i class="bi bi-funnel" aria-hidden="true"></i> <?= lang('App.filter') ?>
        </button>
    </div>
    <div id="donationsFilterPanel" class="collapse <?= ($request->getGet('start_date') !== null || $request->getGet('end_date') !== null) ? 'show' : '' ?>">
        <div class="card-body border-top filter-panel-body">
            <form method="get" action="<?= base_url('donations') ?>">
                <div class="row g-2">
                    <div class="col-md-3">
                        <select class="form-select" name="fund_id">
                            <option value=""><?= lang('Finance.allFunds') ?></option>
                            <?php foreach (($funds ?? []) as $fund): ?>
                                <option value="<?= (int) $fund['id'] ?>" <?= (int) ($fund_id ?? 0) === (int) $fund['id'] ? 'selected' : '' ?>>
                                    <?= esc(fund_name_label((string) ($fund['name'] ?? ''))) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <select class="form-select" name="category">
                            <option value=""><?= lang('Finance.allCategories') ?></option>
                            <option value="tithe" <?= ($category ?? '') == 'tithe' ? 'selected' : '' ?>><?= lang('Finance.categoryTithe') ?></option>
                            <option value="offering" <?= ($category ?? '') == 'offering' ? 'selected' : '' ?>><?= lang('Finance.categoryOffering') ?></option>
                            <option value="building fund" <?= ($category ?? '') == 'building fund' ? 'selected' : '' ?>><?= lang('Finance.categoryBuilding') ?></option>
                            <option value="mission" <?= ($category ?? '') == 'mission' ? 'selected' : '' ?>><?= lang('Finance.categoryMission') ?></option>
                            <option value="other" <?= ($category ?? '') == 'other' ? 'selected' : '' ?>><?= lang('Finance.categoryOther') ?></option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <input type="date" class="form-control" name="start_date" value="<?= esc($start_date ?? '') ?>" placeholder="<?= lang('Finance.startDate') ?>">
                    </div>
                    <div class="col-md-2">
                        <input type="date" class="form-control" name="end_date" value="<?= esc($end_date ?? '') ?>" placeholder="<?= lang('Finance.endDate') ?>">
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn btn-primary w-100">
                            <i class="bi bi-filter" aria-hidden="true"></i> <?= lang('App.filter') ?>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Donations Table -->
<div class="card">
    <div class="card-body">
        <?php
        $activeFilters = [];
        $selectedFundId = (int) ($fund_id ?? 0);
        $selectedCategory = (string) ($category ?? '');
        $selectedStart = (string) ($start_date ?? '');
        $selectedEnd = (string) ($end_date ?? '');

        $fundNameById = [];
        foreach (($funds ?? []) as $fund) {
            $fundNameById[(int) $fund['id']] = fund_name_label((string) ($fund['name'] ?? ''));
        }

        if ($selectedFundId > 0) {
            $activeFilters['fund_id'] = [
                'label' => lang('Treasurer.fundLabel') . ': ' . ($fundNameById[$selectedFundId] ?? ('#' . $selectedFundId)),
            ];
        }

        if ($selectedCategory !== '') {
            $activeFilters['category'] = [
                'label' => lang('Treasurer.categoryLabel') . ': ' . ($donationCategoryLabelMap[$selectedCategory] ?? ucfirst($selectedCategory)),
            ];
        }

        if ($selectedStart !== '') {
            $activeFilters['start_date'] = [
                'label' => lang('Treasurer.fromLabel') . ': ' . $formatLocalizedDate($selectedStart, 'MMM d, y', $locale),
            ];
        }

        if ($selectedEnd !== '') {
            $activeFilters['end_date'] = [
                'label' => lang('Treasurer.toLabel') . ': ' . $formatLocalizedDate($selectedEnd, 'MMM d, y', $locale),
            ];
        }

        $baseFilterParams = [
            'fund_id' => $selectedFundId > 0 ? $selectedFundId : null,
            'category' => $selectedCategory !== '' ? $selectedCategory : null,
            'start_date' => $selectedStart !== '' ? $selectedStart : null,
            'end_date' => $selectedEnd !== '' ? $selectedEnd : null,
        ];
        $exportFilterParams = array_filter($baseFilterParams, static fn($v) => $v !== null && $v !== '');
        ?>

        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
            <div class="d-flex flex-wrap gap-2">
                <a href="<?= base_url('donations/export' . (!empty($exportFilterParams) ? '?' . http_build_query($exportFilterParams) : '')) ?>" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-download" aria-hidden="true"></i> <?= lang('Finance.exportCsv') ?>
                </a>
                <a href="<?= base_url('donations/export-pdf' . (!empty($exportFilterParams) ? '?' . http_build_query($exportFilterParams) : '')) ?>" class="btn btn-outline-secondary btn-sm" target="_blank" rel="noopener noreferrer">
                    <i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> <?= lang('Finance.exportPdf') ?>
                </a>
                <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#bulkStatementsModal">
                    <i class="bi bi-collection" aria-hidden="true"></i> <?= lang('Finance.batchStatements') ?>
                </button>
            </div>
            <span class="text-muted small"><?= lang('Treasurer.donationExportsRespectFilters') ?></span>
        </div>

        <?php if (!empty($activeFilters)): ?>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                <span class="text-muted small"><?= lang('Treasurer.activeFilters') ?></span>
                <?php foreach ($activeFilters as $filterKey => $filterMeta): ?>
                    <?php
                    $chipParams = $baseFilterParams;
                    $chipParams[$filterKey] = null;
                    $chipParams = array_filter($chipParams, static fn($v) => $v !== null && $v !== '');
                    ?>
                    <a href="<?= base_url('donations' . (!empty($chipParams) ? '?' . http_build_query($chipParams) : '')) ?>"
                        class="badge rounded-pill border border-secondary text-secondary text-decoration-none">
                        <?= esc($filterMeta['label']) ?>
                        <span class="ms-1">&times;</span>
                    </a>
                <?php endforeach; ?>
                <a href="<?= base_url('donations') ?>" class="btn btn-sm btn-outline-secondary"><?= lang('Finance.clearAll') ?></a>
            </div>
        <?php endif; ?>

        <div class="card border mb-3">
            <div class="card-header border-bottom bg-transparent pb-0">
                <ul class="nav nav-tabs card-header-tabs" id="statementTabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" id="single-statement-tab" data-bs-toggle="tab" data-bs-target="#singleStatementPane" type="button" role="tab" aria-controls="singleStatementPane" aria-selected="true">
                            <i class="bi bi-person-badge" aria-hidden="true"></i> <?= lang('Finance.individualStatement') ?>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="bulk-statement-tab" data-bs-toggle="tab" data-bs-target="#bulkStatementPane" type="button" role="tab" aria-controls="bulkStatementPane" aria-selected="false">
                            <i class="bi bi-collection" aria-hidden="true"></i> <?= lang('Finance.bulkAnnualStatements') ?>
                        </button>
                    </li>
                </ul>
            </div>
            <div class="card-body">
                <div class="tab-content" id="statementTabContent">
                    <!-- Single Member Tab -->
                    <div class="tab-pane fade show active" id="singleStatementPane" role="tabpanel" aria-labelledby="single-statement-tab">
                        <form method="get" action="<?= base_url('donations/statement') ?>" class="row g-2 align-items-end">
                            <div class="col-md-4">
                                <label for="statement_member_id" class="form-label"><?= lang('Finance.memberLabel') ?></label>
                                <?= view('partials/_member_select_ajax', [
                                    'select_id'   => 'statement_member_id',
                                    'name'        => 'statement_member_id',
                                    'required'    => true,
                                    'placeholder' => lang('Finance.selectMember'),
                                    'selected'    => $statement_member_option ?? [],
                                ]) ?>
                            </div>
                            <div class="col-md-3">
                                <label for="statement_start_date" class="form-label"><?= lang('Finance.startDate') ?></label>
                                <input type="date" name="start_date" id="statement_start_date" class="form-control" value="<?= esc($start_date ?: date('Y-01-01')) ?>">
                            </div>
                            <div class="col-md-3">
                                <label for="statement_end_date" class="form-label"><?= lang('Finance.endDate') ?></label>
                                <input type="date" name="end_date" id="statement_end_date" class="form-control" value="<?= esc($end_date ?: date('Y-m-d')) ?>">
                            </div>
                            <div class="col-md-2">
                                <button type="submit" class="btn btn-outline-primary w-100">
                                    <i class="bi bi-receipt" aria-hidden="true"></i> <?= lang('Finance.generatePdf') ?>
                                </button>
                            </div>
                        </form>
                    </div>

                    <!-- Bulk Statements Tab -->
                    <div class="tab-pane fade" id="bulkStatementPane" role="tabpanel" aria-labelledby="bulk-statement-tab">
                        <form method="get" action="<?= base_url('donations/batch-statements') ?>" class="row g-2 align-items-end">
                            <div class="col-md-3">
                                <label for="bulk_year" class="form-label"><?= lang('Finance.fiscalYear') ?></label>
                                <select name="year" id="bulk_year" class="form-select">
                                    <?php foreach (($available_years ?? [(int) date('Y')]) as $yr): ?>
                                        <option value="<?= (int) $yr ?>" <?= (int) ($selected_year ?? date('Y')) === (int) $yr ? 'selected' : '' ?>>
                                            <?= (int) $yr ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label for="bulk_format" class="form-label"><?= lang('Finance.exportFormat') ?></label>
                                <select name="format" id="bulk_format" class="form-select">
                                    <option value="pdf"><?= lang('Finance.formatCombinedPdf') ?></option>
                                    <option value="zip"><?= lang('Finance.formatZipArchive') ?></option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label for="bulk_min_amount" class="form-label"><?= lang('Finance.minAmount') ?></label>
                                <div class="input-group">
                                    <span class="input-group-text">$</span>
                                    <input type="number" step="0.01" min="0" name="min_amount" id="bulk_min_amount" class="form-control" value="0.01" placeholder="0.01">
                                </div>
                            </div>
                            <div class="col-md-3">
                                <button type="submit" class="btn btn-primary w-100">
                                    <i class="bi bi-file-earmark-arrow-down" aria-hidden="true"></i> <?= lang('Finance.generateBulkStatements') ?>
                                </button>
                            </div>
                        </form>
                        <div class="form-text mt-2 text-muted small">
                            <i class="bi bi-info-circle me-1"></i> <?= lang('Finance.bulkStatementsModalHelp') ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th scope="col"><?= lang('App.colDate') ?></th>
                        <th scope="col"><?= lang('Finance.colDonor') ?></th>
                        <th scope="col"><?= lang('Finance.colFund') ?></th>
                        <th scope="col"><?= lang('Finance.colFundType') ?></th>
                        <th scope="col"><?= lang('Finance.colCategory') ?></th>
                        <th scope="col"><?= lang('Finance.colAmount') ?></th>
                        <th scope="col"><?= lang('Finance.colPaymentMethod') ?></th>
                        <th scope="col"><?= lang('Finance.colReceiptNumber') ?? 'Receipt' ?></th>
                        <th scope="col"><?= lang('App.colActions') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($donations)): ?>
                        <?php foreach ($donations as $donation): ?>
                            <tr>
                                <td><?= esc($formatLocalizedDate((string) ($donation['date'] ?? ''), 'MMM d, y', $locale)) ?></td>
                                <td><?= !empty($donation['user_id']) ? lang('Finance.memberPrefix') . esc((string) $donation['user_id']) : '<em>' . lang('Finance.anonymous') . '</em>' ?></td>
                                <td><?= esc(fund_name_label((string) ($donation['fund_name'] ?? lang('Finance.unassigned')))) ?></td>
                                <td>
                                    <?php $fundType = (string) ($donation['fund_type'] ?? 'unrestricted'); ?>
                                    <?php $fundTypeLabelMap = ['restricted' => lang('Treasurer.fundTypeRestricted'), 'permanent' => lang('Treasurer.fundTypePermanent'), 'unrestricted' => lang('Treasurer.fundTypeUnrestricted')]; ?>
                                    <?php $fundBadgeColor = $fundType === 'restricted' ? 'warning' : ($fundType === 'permanent' ? 'secondary' : 'success'); ?>
                                    <span class="badge border border-<?= $fundBadgeColor ?> text-<?= $fundBadgeColor ?> fw-normal">
                                        <?= esc($fundTypeLabelMap[$fundType] ?? ucfirst($fundType)) ?>
                                    </span>
                                </td>
                                <?php $rowCategory = (string) ($donation['category'] ?? 'other'); ?>
                                <?php $fallbackCategoryLabel = $donationCategoryLabelMap[$rowCategory] ?? ucfirst(str_replace('_', ' ', $rowCategory)); ?>
                                <td><span class="badge border border-primary text-primary fw-normal"><?= esc(coa_category_label($rowCategory, $fallbackCategoryLabel)) ?></span></td>
                                <td><strong>$<?= number_format($donation['amount'], 2) ?></strong></td>
                                <?php $rowMethod = (string) ($donation['payment_method'] ?? ''); ?>
                                <td><?= esc($rowMethod !== '' ? ($donationMethodLabelMap[$rowMethod] ?? $rowMethod) : '-') ?></td>
                                <td>
                                    <?php if (!empty($donation['receipt_number'])): ?>
                                        <a href="<?= base_url('donations/receipt/' . (int) $donation['id']) ?>" class="badge border border-success text-success text-decoration-none">
                                            <?= esc($donation['receipt_number']) ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="d-inline-flex flex-nowrap gap-1 align-items-center">
                                        <?php if (auth()->user()->can('donation.edit')): ?>
                                            <a href="<?= base_url('donations/edit/' . (int) $donation['id']) ?>" class="btn btn-sm btn-outline-secondary" aria-label="<?= esc(lang('App.edit')) ?>">
                                                <i class="bi bi-pencil" aria-hidden="true"></i>
                                            </a>
                                        <?php endif; ?>
                                        <?php if (auth()->user()->can('donation.delete')): ?>
                                            <button type="button" class="btn btn-sm btn-outline-danger" data-delete-donation-id="<?= (int) $donation['id'] ?>" aria-label="<?= esc(lang('App.delete')) ?>">
                                                <i class="bi bi-trash" aria-hidden="true"></i>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="9" class="text-center text-muted py-4"><?= lang('Finance.notFound') ?></td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if (isset($pager)): ?>
            <div class="mt-3"><?= $pager->links() ?></div>
        <?php endif; ?>
    </div>
</div>

<!-- Bulk Statements Modal -->
<div class="modal fade" id="bulkStatementsModal" tabindex="-1" aria-labelledby="bulkStatementsModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form method="get" action="<?= base_url('donations/batch-statements') ?>" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="bulkStatementsModalLabel">
                    <i class="bi bi-collection me-2"></i><?= lang('Finance.bulkStatementsModalTitle') ?>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= lang('App.close') ?>"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small mb-3">
                    <?= lang('Finance.bulkStatementsModalHelp') ?>
                </p>
                <div class="mb-3">
                    <label for="modal_bulk_year" class="form-label"><?= lang('Finance.fiscalYear') ?></label>
                    <select name="year" id="modal_bulk_year" class="form-select">
                        <?php foreach (($available_years ?? [(int) date('Y')]) as $yr): ?>
                            <option value="<?= (int) $yr ?>" <?= (int) ($selected_year ?? date('Y')) === (int) $yr ? 'selected' : '' ?>>
                                <?= (int) $yr ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label for="modal_bulk_format" class="form-label"><?= lang('Finance.exportFormat') ?></label>
                    <select name="format" id="modal_bulk_format" class="form-select">
                        <option value="pdf"><?= lang('Finance.formatCombinedPdf') ?></option>
                        <option value="zip"><?= lang('Finance.formatZipArchive') ?></option>
                    </select>
                </div>
                <div class="mb-3">
                    <label for="modal_bulk_min_amount" class="form-label"><?= lang('Finance.minAmount') ?></label>
                    <div class="input-group">
                        <span class="input-group-text">$</span>
                        <input type="number" step="0.01" min="0" name="min_amount" id="modal_bulk_min_amount" class="form-control" value="0.01" placeholder="0.01">
                    </div>
                    <div class="form-text"><?= lang('Finance.allContributingDonors') ?> (&ge; $0.01)</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= lang('App.cancel') ?></button>
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-file-earmark-arrow-down me-1"></i><?= lang('Finance.generateBulkStatements') ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script {csp-script-nonce}>
    function deleteDonation(id) {
        showAppConfirm(
            '<?= esc(lang('App.confirm'), 'js') ?>',
            '<?= esc(lang('Finance.deleteConfirm'), 'js') ?>',
            function() {
                const csrfMeta = document.querySelector('meta[name="csrf-token"]');
                const csrfHeader = document.querySelector('meta[name="csrf-header"]')?.content ?? 'X-CSRF-TOKEN';
                const headers = { 'X-Requested-With': 'XMLHttpRequest' };
                if (csrfMeta) {
                    headers[csrfHeader] = csrfMeta.content;
                }
                fetch('<?= base_url('donations/delete/') ?>' + id, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: headers
                    })
                    .then(response => {
                        const newToken = response.headers.get(csrfHeader);
                        if (newToken && csrfMeta) {
                            csrfMeta.content = newToken;
                        }
                        return response.json();
                    })
                    .then(data => {
                        location.reload();
                    });
            }
        );
    }

    document.addEventListener('click', function(e) {
        const btn = e.target && e.target.closest ? e.target.closest('[data-delete-donation-id]') : null;
        if (!btn) {
            return;
        }
        deleteDonation(Number(btn.dataset.deleteDonationId || 0));
    });
</script>

<?= $this->endSection() ?>