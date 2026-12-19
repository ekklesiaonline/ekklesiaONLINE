<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>

<?php
$selectedScope = (string) ($selected_scope ?? 'parish');
$perPage = (int) ($per_page ?? 10);
$parishFilterId = isset($parish_filter_id) && $parish_filter_id !== null ? (int) $parish_filter_id : null;
$filtersActive = (bool) ($filters_active ?? false);
$isDioceseAdminView = !empty($is_diocese_admin);
$selectedParishId = (int) ($selected_parish_id ?? 0);
$buildPageUrl = static function (int $targetPage, int $targetPerPage) use ($selectedScope, $isDioceseAdminView, $selectedParishId): string {
    $query = [
        'page' => $targetPage,
        'per_page' => $targetPerPage,
    ];
    // Pin the resolved parish for diocesan admins so paginated URLs stay
    // stable and shareable; parish operators always follow their own
    // operational parish instead.
    $pinParishId = $isDioceseAdminView && $selectedScope === 'parish' ? $selectedParishId : 0;
    if ($pinParishId > 0) {
        $query['parish_id'] = $pinParishId;
    }
    $query['scope'] = $selectedScope;

    return base_url('leadership') . '?' . http_build_query($query);
};
$clearUrl = base_url('leadership') . ($perPage !== 10 ? '?per_page=' . $perPage : '');
?>

<div class="card mb-3">
    <div class="card-header d-flex align-items-center justify-content-end filter-panel-header">
        <button class="btn btn-outline-secondary btn-sm" type="button"
            data-bs-toggle="collapse"
            data-bs-target="#leadershipFilterPanel"
            aria-expanded="<?= $filtersActive ? 'true' : 'false' ?>">
            <i class="bi bi-funnel" aria-hidden="true"></i> <?= lang('App.filter') ?>
        </button>
    </div>
    <div id="leadershipFilterPanel" class="collapse <?= $filtersActive ? 'show' : '' ?>">
        <div class="card-body border-top">
            <form method="get" action="<?= base_url('leadership') ?>" class="row g-2 align-items-end">
                <div class="col-md-3">
                    <label for="leadershipFilterScope" class="form-label form-label-sm"><?= lang('Leadership.scope') ?></label>
                    <select class="form-select form-select-sm" id="leadershipFilterScope" name="scope">
                        <option value="parish" <?= $selectedScope === 'parish' ? 'selected' : '' ?>><?= lang('App.scopeParish') ?></option>
                        <?php if ($isDioceseAdminView): ?>
                            <option value="deanery" <?= $selectedScope === 'deanery' ? 'selected' : '' ?>><?= lang('Leadership.scopeDeanery') ?></option>
                            <option value="diocese" <?= $selectedScope === 'diocese' ? 'selected' : '' ?>><?= lang('App.scopeDiocese') ?></option>
                        <?php endif; ?>
                    </select>
                </div>
                <?php if ($isDioceseAdminView && !empty($parishes)): ?>
                    <div class="col-md-4" id="leadershipFilterParishGroup">
                        <label for="leadershipFilterParish" class="form-label form-label-sm"><?= lang('App.scopeParish') ?></label>
                        <select class="form-select form-select-sm" id="leadershipFilterParish" name="parish_id" <?= $selectedScope !== 'parish' ? 'disabled' : '' ?>>
                            <option value=""><?= lang('Leadership.parishContextAuto') ?><?= $parishFilterId === null && !empty($selected_parish_name) ? ' — ' . esc($selected_parish_name) : '' ?></option>
                            <?php foreach ($parishes as $parish): ?>
                                <option value="<?= (int) $parish['id'] ?>" <?= $parishFilterId === (int) $parish['id'] ? 'selected' : '' ?>><?= esc($parish['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <input type="hidden" name="per_page" value="<?= $perPage ?>">
                <div class="col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-sm btn-primary flex-fill"><i class="bi bi-funnel" aria-hidden="true"></i> <?= lang('Services.apply') ?></button>
                    <a href="<?= $clearUrl ?>" class="btn btn-sm btn-outline-secondary flex-fill"><?= lang('App.clear') ?></a>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0"><i class="bi bi-person-badge" aria-hidden="true"></i> <?= lang('Leadership.addLeadershipPosition') ?></h5>
        <button class="btn btn-outline-secondary btn-sm" type="button" data-bs-toggle="collapse" data-bs-target="#addLeadershipPositionPanel" aria-expanded="false" aria-controls="addLeadershipPositionPanel">
            <i class="bi bi-plus-lg" aria-hidden="true"></i> <?= lang('App.add') ?>
        </button>
    </div>
    <div id="addLeadershipPositionPanel" class="collapse">
    <div class="card-body">
        <form method="post" action="<?= base_url('leadership/store') ?>" class="row g-3">
            <?= csrf_field() ?>
            <div class="col-md-4">
                <label class="form-label"><?= lang('Leadership.member') ?></label>
                <?= view('partials/_member_select_ajax', [
                    'select_id'       => 'leadershipMemberSelect',
                    'name'            => 'user_id',
                    'required'        => true,
                    'mark_no_portal'  => true,
                    'placeholder'     => lang('Leadership.selectMember'),
                    'scope_select_id'  => !empty($is_diocese_admin) ? 'leadershipScopeType' : '',
                    'default_scope'    => (string) ($selected_scope ?? 'parish'),
                    'parish_select_id' => !empty($is_diocese_admin) ? 'leadershipParish' : '',
                ]) ?>
            </div>
            <div class="col-md-2">
                <label class="form-label"><?= lang('Leadership.scope') ?></label>
                <select name="scope_type" id="leadershipScopeType" class="form-select" required>
                    <option value="parish" <?= ($selected_scope ?? 'parish') === 'parish' ? 'selected' : '' ?>><?= lang('App.scopeParish') ?></option>
                    <?php if (!empty($is_diocese_admin)): ?>
                        <option value="deanery" <?= ($selected_scope ?? '') === 'deanery' ? 'selected' : '' ?>><?= lang('Leadership.scopeDeanery') ?></option>
                        <option value="diocese" <?= ($selected_scope ?? '') === 'diocese' ? 'selected' : '' ?>><?= lang('App.scopeDiocese') ?></option>
                    <?php endif; ?>
                </select>
            </div>
            <?php if (!empty($is_diocese_admin) && !empty($parishes)): ?>
                <div class="col-md-3" id="leadershipParishGroup">
                    <label for="leadershipParish" class="form-label"><?= lang('App.scopeParish') ?></label>
                    <select id="leadershipParish" name="parish_id" class="form-select">
                        <option value=""><?= lang('Leadership.selectParish') ?></option>
                        <?php foreach ($parishes as $parish): ?>
                            <option value="<?= (int) $parish['id'] ?>" <?= (int) ($selected_parish_id ?? $operational_parish_id ?? 0) === (int) $parish['id'] ? 'selected' : '' ?>><?= esc($parish['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <?php if (!empty($is_diocese_admin) && !empty($deaneries)): ?>
                <div class="col-md-3" id="leadershipDeaneryGroup">
                    <label for="leadershipDeanery" class="form-label"><?= lang('Leadership.deaneryRequired') ?></label>
                    <select id="leadershipDeanery" name="deanery_id" class="form-select">
                        <option value=""><?= lang('Leadership.selectDeanery') ?></option>
                        <?php foreach ($deaneries as $deanery): ?>
                            <option value="<?= (int) $deanery['id'] ?>"><?= esc($deanery['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="col-md-3">
                <label class="form-label"><?= lang('Leadership.title') ?></label>
                <input type="text" name="title" class="form-control" required placeholder="<?= lang('Leadership.titlePlaceholder') ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label"><?= lang('Leadership.roleCode') ?></label>
                <input type="text" name="role_code" class="form-control" list="leadershipRoleCodes" placeholder="<?= lang('Leadership.roleCodePlaceholder') ?>">
                <datalist id="leadershipRoleCodes">
                    <?php foreach (['diocesan_bishop', 'coadjutor_bishop', 'suffragan_bishop', 'assisting_bishop', 'canon_to_ordinary', 'diocesan_secretary', 'rector', 'priest_in_charge', 'interim_rector', 'vicar', 'cathedral_dean', 'curate', 'associate_priest', 'parish_deacon', 'regional_dean', 'deanery_dean', 'archdeacon', 'vestry_secretary', 'vestry_clerk', 'warden', 'mission_governance_signer', 'mission_approver'] as $roleCode): ?>
                        <option value="<?= esc($roleCode) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <div class="col-md-3">
                <label class="form-label"><?= lang('Leadership.roleCategory') ?></label>
                <select name="role_category" class="form-select">
                    <option value=""><?= lang('Leadership.roleCategorySelectPrompt') ?></option>
                    <option value="clergy"><?= lang('Leadership.roleCategoryClergy') ?></option>
                    <option value="lay_staff"><?= lang('Leadership.roleCategoryLayStaff') ?></option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label"><?= lang('Leadership.clergyOrder') ?></label>
                <select name="clergy_order" class="form-select">
                    <option value=""><?= lang('Leadership.clergyOrderSelectPrompt') ?></option>
                    <option value="bishop"><?= lang('Leadership.clergyOrderBishop') ?></option>
                    <option value="priest"><?= lang('Leadership.clergyOrderPriest') ?></option>
                    <option value="deacon"><?= lang('Leadership.clergyOrderDeacon') ?></option>
                </select>
                <div class="form-text"><?= lang('Leadership.orderEvidenceNote') ?></div>
            </div>
            <div class="col-md-3 d-flex align-items-center">
                <div class="form-check">
                    <input id="cathedralChargeNew" type="checkbox" name="pastoral_in_charge" value="1" class="form-check-input">
                    <label for="cathedralChargeNew" class="form-check-label"><?= lang('Leadership.cathedralCharge') ?></label>
                </div>
            </div>
            <div class="col-md-3">
                <label class="form-label"><?= lang('Leadership.employmentType') ?></label>
                <select name="employment_type" class="form-select">
                    <option value=""><?= lang('Leadership.employmentSelectPrompt') ?></option>
                    <option value="full_time"><?= lang('Leadership.employmentFullTime') ?></option>
                    <option value="part_time"><?= lang('Leadership.employmentPartTime') ?></option>
                    <option value="non_stipendiary"><?= lang('Leadership.employmentNonStipendiary') ?></option>
                    <option value="unpaid"><?= lang('Leadership.employmentUnpaid') ?></option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label"><?= lang('Leadership.startDate') ?></label>
                <input type="date" name="started_at" class="form-control">
            </div>
            <div class="col-md-2">
                <label class="form-label"><?= lang('Leadership.endDate') ?></label>
                <input type="date" name="ended_at" class="form-control">
            </div>
            <div class="col-md-6">
                <label class="form-label"><?= lang('Leadership.notes') ?></label>
                <input type="text" name="notes" class="form-control" placeholder="<?= lang('Leadership.notesPlaceholder') ?>">
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" value="1" name="active" id="leadershipActive" checked>
                    <label class="form-check-label" for="leadershipActive"><?= lang('App.statusActive') ?></label>
                </div>
            </div>
            <div class="col-md-2 d-grid">
                <label class="form-label d-none d-md-block">&nbsp;</label>
                <button type="submit" class="btn btn-primary"><?= lang('Leadership.savePosition') ?></button>
            </div>
        </form>
    </div>
    </div>
</div>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <div>
            <h5 class="mb-0"><i class="bi bi-list-ul" aria-hidden="true"></i> <?= lang('Leadership.positionsTitle') ?></h5>
            <?php if ($selectedScope === 'parish' && !empty($selected_parish_name)): ?>
                <small class="text-muted"><?= lang('App.scopeParish') ?>: <?= esc($selected_parish_name) ?></small>
            <?php endif; ?>
        </div>
        <span class="badge border border-secondary text-secondary fw-normal"><?= (int) ($total_rows ?? count($positions ?? [])) ?> <?= lang('Leadership.records') ?></span>
    </div>
    <div class="card-body p-0">
        <?php if (empty($positions)): ?>
            <p class="text-muted text-center py-4 mb-0">
                <?= $selectedScope === 'parish' && !empty($selected_parish_name)
                    ? lang('Leadership.noPositionsForParish', [esc($selected_parish_name)])
                    : lang('Leadership.noPositionsForScope') ?>
            </p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0 align-middle">
                    <thead>
                        <tr>
                            <th scope="col"><?= lang('Leadership.member') ?></th>
                            <th scope="col"><?= lang('Leadership.title') ?></th>
                            <th scope="col"><?= lang('Leadership.scope') ?></th>
                            <th scope="col"><?= lang('Leadership.period') ?></th>
                            <th scope="col"><?= lang('App.colStatus') ?></th>
                            <th scope="col"><?= lang('App.colActions') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($positions as $position): ?>
                            <tr>
                                <td>
                                    <div class="fw-semibold"><?= esc(trim(($position['first_name'] ?? '') . ' ' . ($position['last_name'] ?? ''))) ?></div>
                                    <small class="text-muted"><?= esc($position['email'] ?? '-') ?></small>
                                </td>
                                <td>
                                    <div><?= esc($position['title'] ?? '-') ?></div>
                                    <small class="text-muted"><?= esc($position['role_code'] ?? '') ?></small>
                                </td>
                                <td>
                                    <?php
                                    $scopeType = (string) ($position['scope_type'] ?? 'parish');
                                    $scopeLabel = $scopeType === 'province'
                                        ? lang('App.scopeProvince')
                                        : ($scopeType === 'deanery' ? lang('Leadership.scopeDeanery') : ($scopeType === 'diocese' ? lang('App.scopeDiocese') : lang('App.scopeParish')));
                                    ?>
                                    <span class="badge border border-info text-info fw-normal"><?= esc($scopeLabel) ?></span>
                                    <?php if ($scopeType === 'deanery'): ?>
                                        <small class="d-block text-muted"><?= esc($position['deanery_name'] ?? '-') ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?= !empty($position['started_at']) ? esc($position['started_at']) : '-' ?>
                                    <?= lang('Leadership.to') ?>
                                    <?= !empty($position['ended_at']) ? esc($position['ended_at']) : lang('Leadership.present') ?>
                                </td>
                                <td>
                                    <span class="badge border border-<?= !empty($position['active']) ? 'success' : 'secondary' ?> text-<?= !empty($position['active']) ? 'success' : 'secondary' ?> fw-normal">
                                        <?= !empty($position['active']) ? lang('App.statusActive') : lang('App.statusInactive') ?>
                                    </span>
                                    <?php
                                    $titleOnlyOffice = ($position['role_category'] ?? '') === 'clergy'
                                        && ! isset(\App\Services\ClergyReviewService::OFFICE_PERMISSIONS[(string) ($position['role_code'] ?? '')]);
                                    ?>
                                    <?php if ($titleOnlyOffice): ?>
                                        <span class="badge border border-info text-info fw-normal"><?= lang('Leadership.titleOnly') ?></span>
                                    <?php elseif (empty($position['approved_at']) && in_array($position['role_category'] ?? '', ['clergy', 'lay_staff'], true)): ?>
                                        <span class="badge border border-warning text-warning fw-normal"><?= lang('Leadership.awaitingReview') ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <details>
                                        <summary class="btn btn-sm btn-outline-primary"><?= lang('App.edit') ?></summary>
                                        <div class="mt-2">
                                            <form method="post" action="<?= base_url('leadership/update/' . (int) $position['id']) ?>" class="row g-2">
                                                <?= csrf_field() ?>
                                                <div class="col-12">
                                                    <input type="text" name="title" class="form-control form-control-sm" value="<?= esc((string) ($position['title'] ?? '')) ?>" required>
                                                </div>
                                                <div class="col-12">
                                                    <input type="text" name="role_code" class="form-control form-control-sm" value="<?= esc((string) ($position['role_code'] ?? '')) ?>" placeholder="<?= lang('Leadership.roleCode') ?>">
                                                </div>
                                                <div class="col-12">
                                                    <select name="role_category" class="form-select form-select-sm">
                                                        <option value=""><?= lang('Leadership.roleCategorySelectPrompt') ?></option>
                                                        <option value="clergy" <?= ($position['role_category'] ?? '') === 'clergy' ? 'selected' : '' ?>><?= lang('Leadership.roleCategoryClergy') ?></option>
                                                        <option value="lay_staff" <?= ($position['role_category'] ?? '') === 'lay_staff' ? 'selected' : '' ?>><?= lang('Leadership.roleCategoryLayStaff') ?></option>
                                                    </select>
                                                </div>
                                                <div class="col-12">
                                                    <select name="clergy_order" class="form-select form-select-sm">
                                                        <option value=""><?= lang('Leadership.clergyOrderSelectPrompt') ?></option>
                                                        <option value="bishop" <?= ($position['clergy_order'] ?? '') === 'bishop' ? 'selected' : '' ?>><?= lang('Leadership.clergyOrderBishop') ?></option>
                                                        <option value="priest" <?= ($position['clergy_order'] ?? '') === 'priest' ? 'selected' : '' ?>><?= lang('Leadership.clergyOrderPriest') ?></option>
                                                        <option value="deacon" <?= ($position['clergy_order'] ?? '') === 'deacon' ? 'selected' : '' ?>><?= lang('Leadership.clergyOrderDeacon') ?></option>
                                                    </select>
                                                </div>
                                                <div class="col-12 form-check ms-1">
                                                    <input id="cathedralCharge<?= (int) $position['id'] ?>" type="checkbox" name="pastoral_in_charge" value="1" class="form-check-input" <?= !empty($position['pastoral_in_charge']) ? 'checked' : '' ?>>
                                                    <label for="cathedralCharge<?= (int) $position['id'] ?>" class="form-check-label"><?= lang('Leadership.cathedralCharge') ?></label>
                                                </div>
                                                <div class="col-12">
                                                    <select name="employment_type" class="form-select form-select-sm">
                                                        <option value=""><?= lang('Leadership.employmentSelectPrompt') ?></option>
                                                        <option value="full_time" <?= ($position['employment_type'] ?? '') === 'full_time' ? 'selected' : '' ?>><?= lang('Leadership.employmentFullTime') ?></option>
                                                        <option value="part_time" <?= ($position['employment_type'] ?? '') === 'part_time' ? 'selected' : '' ?>><?= lang('Leadership.employmentPartTime') ?></option>
                                                        <option value="non_stipendiary" <?= ($position['employment_type'] ?? '') === 'non_stipendiary' ? 'selected' : '' ?>><?= lang('Leadership.employmentNonStipendiary') ?></option>
                                                        <option value="unpaid" <?= ($position['employment_type'] ?? '') === 'unpaid' ? 'selected' : '' ?>><?= lang('Leadership.employmentUnpaid') ?></option>
                                                    </select>
                                                </div>
                                                <div class="col-6">
                                                    <input type="date" name="started_at" class="form-control form-control-sm" value="<?= esc((string) ($position['started_at'] ?? '')) ?>">
                                                </div>
                                                <div class="col-6">
                                                    <input type="date" name="ended_at" class="form-control form-control-sm" value="<?= esc((string) ($position['ended_at'] ?? '')) ?>">
                                                </div>
                                                <div class="col-12">
                                                    <input type="text" name="notes" class="form-control form-control-sm" value="<?= esc((string) ($position['notes'] ?? '')) ?>" placeholder="<?= lang('Leadership.notes') ?>">
                                                </div>
                                                <div class="col-12 form-check ms-1">
                                                    <input class="form-check-input" type="checkbox" name="active" value="1" id="active<?= (int) $position['id'] ?>" <?= !empty($position['active']) ? 'checked' : '' ?>>
                                                    <label class="form-check-label" for="active<?= (int) $position['id'] ?>"><?= lang('App.statusActive') ?></label>
                                                </div>
                                                <?php if (! empty($position['approved_at'])): ?>
                                                    <div class="col-12">
                                                        <small class="text-warning"><?= lang('Leadership.materialEditRevokesApproval') ?></small>
                                                    </div>
                                                <?php endif; ?>
                                                <div class="col-12 d-flex gap-2">
                                                    <button type="submit" class="btn btn-sm btn-primary"><?= lang('App.save') ?></button>
                                                </div>
                                            </form>
                                            <form method="post" action="<?= base_url('leadership/delete/' . (int) $position['id']) ?>"
                                                data-confirm-title="<?= esc(lang('App.confirm'), 'attr') ?>"
                                                data-confirm-body="<?= esc(lang('Leadership.deleteConfirm'), 'attr') ?>">
                                                <?= csrf_field() ?>
                                                <button type="submit" class="btn btn-sm btn-outline-danger"><?= lang('App.delete') ?></button>
                                            </form>
                                        </div>
                                    </details>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <?php if ((int) ($total_pages ?? 1) > 1): ?>
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 p-3 border-top">
            <div class="btn-group btn-group-sm" role="group" aria-label="<?= esc(lang('Dashboard.recentActivityPerPageAria')) ?>">
                <?php foreach ([10, 25, 50, 100] as $size): ?>
                    <a href="<?= $buildPageUrl(1, $size) ?>" class="btn <?= $perPage === $size ? 'btn-primary' : 'btn-outline-primary' ?>"><?= $size ?></a>
                <?php endforeach; ?>
            </div>
            <div class="btn-group btn-group-sm" role="group" aria-label="<?= esc(lang('App.pagination')) ?>">
                <a href="<?= $buildPageUrl(max(1, (int) ($page ?? 1) - 1), $perPage) ?>" class="btn btn-outline-secondary <?= (int) ($page ?? 1) <= 1 ? 'disabled' : '' ?>">&laquo; <?= lang('Dashboard.recentActivityPrev') ?></a>
                <span class="btn btn-light disabled"><?= lang('Dashboard.recentActivityPageLabel') ?> <?= number_format((int) ($page ?? 1)) ?> / <?= number_format((int) ($total_pages ?? 1)) ?></span>
                <a href="<?= $buildPageUrl(min((int) ($total_pages ?? 1), (int) ($page ?? 1) + 1), $perPage) ?>" class="btn btn-outline-secondary <?= (int) ($page ?? 1) >= (int) ($total_pages ?? 1) ? 'disabled' : '' ?>"><?= lang('Dashboard.recentActivityNext') ?> &raquo;</a>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php if (!empty($is_diocese_admin)): ?>
<script {csp-script-nonce}>
(function () {
    const scopeEl = document.getElementById('leadershipScopeType');
    const parishGroup = document.getElementById('leadershipParishGroup');
    const deaneryGroup = document.getElementById('leadershipDeaneryGroup');
    function syncScopeFields() {
        if (!scopeEl) return;
        const val = scopeEl.value;
        if (parishGroup) parishGroup.classList.toggle('d-none', val !== 'parish');
        if (deaneryGroup) deaneryGroup.classList.toggle('d-none', val !== 'deanery');
    }
    if (scopeEl) {
        scopeEl.addEventListener('change', syncScopeFields);
        syncScopeFields();
    }

    const filterScopeEl = document.getElementById('leadershipFilterScope');
    const filterParishGroup = document.getElementById('leadershipFilterParishGroup');
    const filterParishEl = document.getElementById('leadershipFilterParish');
    function syncFilterScopeFields() {
        if (!filterScopeEl) return;
        const isParish = filterScopeEl.value === 'parish';
        if (filterParishGroup) filterParishGroup.classList.toggle('d-none', !isParish);
        if (filterParishEl) filterParishEl.disabled = !isParish;
    }
    if (filterScopeEl) {
        filterScopeEl.addEventListener('change', syncFilterScopeFields);
        syncFilterScopeFields();
    }
})();
</script>
<?php endif; ?>

<?= $this->endSection() ?>
