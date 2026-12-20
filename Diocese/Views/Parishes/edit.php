<?= $this->extend('Diocese\Views\layouts/main') ?>

<?= $this->section('content') ?>

<?php $canEditOfficial = (bool) ($canEditOfficial ?? auth()->user()->can('parishes.manage.official')); ?>
<?php $canEditIdentity = (bool) ($canEditIdentity ?? false); ?>
<?php $canEditTaxId = (bool) ($canEditTaxId ?? false); ?>
<?php $parishData = $parish ?? []; ?>
<?php $parish = is_array($parishData) ? $parishData : []; ?>
<?php $validationErrors = is_array(session('errors')) ? session('errors') : []; ?>
<?php $backUrl = $canEditOfficial ? base_url('parish_list') : base_url('dashboard'); ?>

<div class="d-flex gap-2 justify-content-start align-items-center mb-3">
    <a href="<?= base_url('parish_list/' . $parish['id'] . '/staff') ?>" class="btn btn-outline-info"><?= lang('Parishes.btn_manageStaff') ?></a>
    <a href="<?= $backUrl ?>" class="btn btn-outline-secondary"><?= lang('Parishes.btn_back') ?></a>
</div>

<div class="card">
    <div class="card-body">
        <form method="post" action="<?= base_url('parish_list/update/' . $parish['id']) ?>" enctype="multipart/form-data">
            <?= csrf_field() ?>

            <!-- Logo — editable for all -->
            <h5 class="mb-3"><?= lang('Parishes.sectionParishLogo') ?></h5>
            <?php
            $hasParishLogo = trim((string) ($parish['logo'] ?? '')) !== '';
            $currentLogoUrl = $hasParishLogo ? base_url('media/parish-logo/' . (int) ($parish['id'] ?? 0)) : '';
            ?>
            <div class="row g-3 mb-4">
                <div class="col-md-3 text-center" id="parishLogoDisplay">
                    <img <?php if ($hasParishLogo): ?>src="<?= esc($currentLogoUrl, 'attr') ?>" <?php endif; ?>alt="<?= esc(lang('App.parishLogo'), 'attr') ?>"
                        class="img-thumbnail mb-2 ui-thumb-150-contain<?= $hasParishLogo ? '' : ' d-none' ?>"
                        id="currentParishLogo"
                        data-original-src="<?= esc($currentLogoUrl, 'attr') ?>"<?= $hasParishLogo ? ' data-img-fallback="next"' : '' ?>>
                    <div class="border bg-body-secondary rounded d-flex align-items-center justify-content-center mb-2 mx-auto ui-avatar-150<?= $hasParishLogo ? ' d-none' : '' ?>"
                        id="parishLogoPlaceholder">
                        <i class="bi bi-building text-body-tertiary ui-icon-3r" aria-hidden="true"></i>
                    </div>
                    <small class="text-muted d-block mt-1 d-none" id="parishLogoPreviewBadge"><?= esc(lang('App.preview')) ?></small>
                </div>
                <div class="col-md-9">
                    <label for="logo_upload" class="form-label"><?= lang('Parishes.labelUploadLogo') ?></label>
                    <input type="file"
                        class="form-control<?= !empty($validationErrors['logo']) ? ' is-invalid' : '' ?>"
                        id="logo_upload"
                        name="logo"
                        accept="image/jpeg,image/jpg,image/png,image/gif">
                    <?php if (!empty($validationErrors['logo'])): ?>
                        <div class="invalid-feedback d-block"><?= esc($validationErrors['logo']) ?></div>
                    <?php endif; ?>
                    <small class="text-muted d-block mt-2">
                        <?= lang('Parishes.logoHelpText') ?>
                    </small>
                </div>
            </div>

            <h5 class="mb-3"><?= esc(lang('Parishes.sectionParishBanner')) ?></h5>
            <?php
            $hasParishBanner = trim((string) ($parish['banner'] ?? '')) !== '';
            $currentBannerUrl = $hasParishBanner ? base_url('media/parish-banner/' . (int) ($parish['id'] ?? 0)) : '';
            ?>
            <div class="row g-3 mb-4">
                <div class="col-md-12 text-center" id="parishBannerDisplay">
                    <img <?php if ($hasParishBanner): ?>src="<?= esc($currentBannerUrl, 'attr') ?>" <?php endif; ?>alt="<?= esc(lang('App.parishBanner'), 'attr') ?>"
                        class="img-thumbnail mb-2 w-100 ui-cover-220<?= $hasParishBanner ? '' : ' d-none' ?>"
                        id="currentParishBanner"
                        data-original-src="<?= esc($currentBannerUrl, 'attr') ?>"<?= $hasParishBanner ? ' data-img-fallback="next"' : '' ?>>
                    <div class="border bg-body-secondary rounded d-flex align-items-center justify-content-center mb-2 w-100 mx-auto ui-h-180px<?= $hasParishBanner ? ' d-none' : '' ?>"
                        id="parishBannerPlaceholder">
                        <i class="bi bi-image text-body-tertiary ui-icon-3r" aria-hidden="true"></i>
                    </div>
                    <small class="text-muted d-block mt-1 d-none" id="parishBannerPreviewBadge"><?= esc(lang('App.bannerPreview')) ?></small>
                </div>
                <div class="col-md-12">
                    <label for="banner_upload" class="form-label"><?= esc(lang('Parishes.labelUploadBanner')) ?></label>
                    <input type="file"
                        class="form-control<?= !empty($validationErrors['banner']) ? ' is-invalid' : '' ?>"
                        id="banner_upload"
                        name="banner"
                        accept="image/jpeg,image/jpg,image/png,image/gif,image/webp">
                    <?php if (!empty($validationErrors['banner'])): ?>
                        <div class="invalid-feedback d-block"><?= esc($validationErrors['banner']) ?></div>
                    <?php endif; ?>
                    <small class="text-muted d-block mt-2"><?= esc(lang('Parishes.bannerHelpText')) ?></small>
                    <?php if (!empty($parish['banner'])): ?>
                        <div class="form-check mt-2">
                            <input class="form-check-input" type="checkbox" value="1" id="remove_banner" name="remove_banner">
                            <label class="form-check-label" for="remove_banner">
                                <?= esc(lang('Parishes.removeCurrentBanner')) ?>
                            </label>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Congregation Identity — Name/UEID/Diocese read-only unless system admin; Tax ID diocesan-only -->
            <h5 class="mb-3"><?= lang('Parishes.sectionCongregationId') ?></h5>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label class="form-label"><?= lang('Parishes.labelParishName') ?><?= $canEditIdentity ? ' *' : '' ?></label>
                    <?php if ($canEditIdentity): ?>
                        <input type="text" class="form-control" id="name" name="name" value="<?= old('name', $parish['name']) ?>" required>
                    <?php else: ?>
                        <p class="border rounded p-2 bg-body-secondary mb-0 ui-min-h-2r375"><?= esc($parish['name']) ?></p>
                    <?php endif; ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label"><?= lang('App.colParishUeid') ?></label>
                    <p class="border rounded p-2 bg-body-secondary mb-0 ui-min-h-2r375"><?= esc($parish['parish_ueid'] ?? '—') ?></p>
                </div>
                <?php if ($canEditIdentity): ?>
                    <div class="col-md-6">
                        <label for="province_id" class="form-label"><?= lang('Parishes.labelProvince') ?> *</label>
                        <select class="form-select" id="province_id" name="province_id" required>
                            <option value=""><?= lang('Parishes.placeholderSelectProvince') ?></option>
                            <?php foreach (($provinces ?? []) as $province): ?>
                                <?php $selectedProvince = old('province_id', $parish['province_id'] ?? ''); ?>
                                <option value="<?= (int) $province['id'] ?>" <?= (string) $selectedProvince === (string) $province['id'] ? 'selected' : '' ?>>
                                    <?= esc($province['province_number'] . ' - ' . $province['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label for="diocese_id" class="form-label"><?= lang('Parishes.labelDiocese') ?> *</label>
                        <select class="form-select" id="diocese_id" name="diocese_id" required>
                            <option value=""><?= lang('Parishes.placeholderSelectDiocese') ?></option>
                        </select>
                    </div>
                <?php else: ?>
                    <div class="col-md-6">
                        <label class="form-label"><?= lang('Parishes.labelDiocese') ?></label>
                        <p class="border rounded p-2 bg-body-secondary mb-0 ui-min-h-2r375"><?= esc($parish['diocese_name'] ?? '—') ?></p>
                    </div>
                <?php endif; ?>
                <div class="col-md-6">
                    <label <?= $canEditTaxId ? 'for="tax_id"' : '' ?> class="form-label"><?= lang('Parishes.labelTaxId') ?></label>
                    <?php if ($canEditTaxId): ?>
                        <input type="text" class="form-control" id="tax_id" name="tax_id" value="<?= old('tax_id', $parish['tax_id'] ?? '') ?>" placeholder="<?= esc(lang('Parishes.placeholderTaxIdExample')) ?>">
                    <?php else: ?>
                        <p class="border rounded p-2 bg-body-secondary mb-0 ui-min-h-2r375"><?= esc($parish['tax_id'] ?? '') !== '' ? esc($parish['tax_id']) : '—' ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Physical Location — editable for all -->
            <h5 class="mb-3"><?= lang('Parishes.sectionLocation') ?></h5>
            <div class="row g-3 mb-4">
                <div class="col-12">
                    <label for="street" class="form-label"><?= lang('Parishes.labelStreetAddress') ?></label>
                    <input type="text" class="form-control" id="street" name="street" value="<?= old('street', $parish['street'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                    <label for="city" class="form-label"><?= lang('Parishes.labelCity') ?></label>
                    <input type="text" class="form-control" id="city" name="city" value="<?= old('city', $parish['city'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                    <label for="state" class="form-label"><?= lang('Parishes.labelState') ?></label>
                    <input type="text" class="form-control" id="state" name="state" value="<?= old('state', $parish['state'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                    <label for="zip" class="form-label"><?= lang('Parishes.labelZip') ?></label>
                    <input type="text" class="form-control" id="zip" name="zip" value="<?= old('zip', $parish['zip'] ?? '') ?>" placeholder="<?= esc(lang('Parishes.placeholderZipExample')) ?>">
                </div>
                <div class="col-md-6">
                    <label for="county" class="form-label"><?= lang('Parishes.labelCounty') ?></label>
                    <input type="text" class="form-control" id="county" name="county" value="<?= old('county', $parish['county'] ?? '') ?>">
                </div>
                <div class="col-md-6">
                    <label for="country" class="form-label"><?= lang('Parishes.labelCountry') ?></label>
                    <input type="text" class="form-control" id="country" name="country" value="<?= old('country', $parish['country'] ?? '') ?>">
                </div>
            </div>

            <!-- Mailing Address — editable for all -->
            <h5 class="mb-3"><?= lang('Parishes.sectionMailingLocation') ?></h5>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" id="same_address_toggle_edit">
                <label class="form-check-label" for="same_address_toggle_edit">
                    <?= lang('Parishes.labelSameBuildingMailingAddress') ?>
                </label>
            </div>
            <div class="row g-3 mb-4">
                <div class="col-12">
                    <label for="mailing_street" class="form-label"><?= lang('Parishes.labelMailingStreetAddress') ?></label>
                    <input type="text" class="form-control" id="mailing_street" name="mailing_street" value="<?= old('mailing_street', $parish['mailing_street'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                    <label for="mailing_city" class="form-label"><?= lang('Parishes.labelMailingCity') ?></label>
                    <input type="text" class="form-control" id="mailing_city" name="mailing_city" value="<?= old('mailing_city', $parish['mailing_city'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                    <label for="mailing_state" class="form-label"><?= lang('Parishes.labelMailingState') ?></label>
                    <input type="text" class="form-control" id="mailing_state" name="mailing_state" value="<?= old('mailing_state', $parish['mailing_state'] ?? '') ?>">
                </div>
                <div class="col-md-4">
                    <label for="mailing_zip" class="form-label"><?= lang('Parishes.labelMailingZip') ?></label>
                    <input type="text" class="form-control" id="mailing_zip" name="mailing_zip" value="<?= old('mailing_zip', $parish['mailing_zip'] ?? '') ?>" placeholder="<?= esc(lang('Parishes.placeholderZipExample')) ?>">
                </div>
                <div class="col-md-6">
                    <label for="mailing_county" class="form-label"><?= lang('Parishes.labelMailingCounty') ?></label>
                    <input type="text" class="form-control" id="mailing_county" name="mailing_county" value="<?= old('mailing_county', $parish['mailing_county'] ?? '') ?>">
                </div>
                <div class="col-md-6">
                    <label for="mailing_country" class="form-label"><?= lang('Parishes.labelMailingCountry') ?></label>
                    <input type="text" class="form-control" id="mailing_country" name="mailing_country" value="<?= old('mailing_country', $parish['mailing_country'] ?? '') ?>">
                </div>
            </div>

            <!-- Contact Info — editable for all -->
            <h5 class="mb-3"><?= lang('Parishes.sectionContactInfo') ?></h5>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label for="email" class="form-label"><?= lang('Parishes.labelEmail') ?></label>
                    <input type="email" class="form-control" id="email" name="email" value="<?= old('email', $parish['email'] ?? '') ?>">
                </div>
                <div class="col-md-6">
                    <label for="phone" class="form-label"><?= lang('Parishes.labelPhone') ?></label>
                    <input type="text" class="form-control" id="phone" name="phone" value="<?= old('phone', $parish['phone'] ?? '') ?>">
                </div>
                <div class="col-md-6">
                    <label for="website" class="form-label"><?= lang('Parishes.labelWebsite') ?></label>
                    <input type="url" class="form-control" id="website" name="website" value="<?= old('website', $parish['website'] ?? '') ?>">
                </div>
                <div class="col-12">
                    <label for="address" class="form-label"><?= lang('Parishes.labelAdditionalAddress') ?></label>
                    <textarea class="form-control" id="address" name="address" rows="2"><?= old('address', $parish['address'] ?? '') ?></textarea>
                    <small class="form-text text-muted"><?= lang('Parishes.labelAddressHelp') ?></small>
                </div>
            </div>

            <div class="d-flex gap-2 mt-4">
                <button type="submit" class="btn btn-primary"><?= lang('Parishes.btn_saveChanges') ?></button>
            </div>
        </form>
    </div>
</div>

<script {csp-script-nonce}>
    const diocesesByProvince = <?= json_encode($diocesesByProvince ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    function populateEditDioceses() {
        const provinceSelect = document.getElementById('province_id');
        const dioceseSelect = document.getElementById('diocese_id');
        if (!provinceSelect || !dioceseSelect) {
            return;
        }

        const selectedProvince = provinceSelect.value;
        const selectedDiocese = '<?= esc((string) old('diocese_id', $parish['diocese_id'] ?? '')) ?>';
        const items = diocesesByProvince[selectedProvince] || [];

        dioceseSelect.innerHTML = '<option value="">' + <?= json_encode(lang('Parishes.placeholderSelectDiocese')) ?> + '</option>';
        items.forEach(function(item) {
            const option = document.createElement('option');
            option.value = String(item.id);
            option.textContent = item.name;
            if (selectedDiocese !== '' && String(item.id) === selectedDiocese) {
                option.selected = true;
            }
            dioceseSelect.appendChild(option);
        });
    }

    document.addEventListener('DOMContentLoaded', function() {
        const provinceSelect = document.getElementById('province_id');
        if (provinceSelect) {
            populateEditDioceses();
            provinceSelect.addEventListener('change', populateEditDioceses);
        }

        const toggle = document.getElementById('same_address_toggle_edit');
        const keys = ['street', 'city', 'state', 'zip', 'county', 'country'];
        const buildingFields = keys.map((key) => document.getElementById(key)).filter(Boolean);
        const mailingFields = keys.map((key) => document.getElementById('mailing_' + key)).filter(Boolean);

        if (!toggle || buildingFields.length !== keys.length || mailingFields.length !== keys.length) {
            return;
        }

        const getFieldPair = function(id) {
            if (id.startsWith('mailing_')) {
                return {
                    current: document.getElementById(id),
                    mirror: document.getElementById(id.replace('mailing_', '')),
                };
            }

            return {
                current: document.getElementById(id),
                mirror: document.getElementById('mailing_' + id),
            };
        };

        const filledCount = function(fields) {
            return fields.reduce(function(total, field) {
                return total + (String(field.value || '').trim() !== '' ? 1 : 0);
            }, 0);
        };

        const copyAddress = function(sourcePrefix, targetPrefix) {
            keys.forEach(function(key) {
                const source = document.getElementById(sourcePrefix + key);
                const target = document.getElementById(targetPrefix + key);
                if (source && target) {
                    target.value = source.value;
                }
            });
        };

        toggle.addEventListener('change', function() {
            if (!toggle.checked) {
                return;
            }

            const buildingHasMore = filledCount(buildingFields) >= filledCount(mailingFields);
            if (buildingHasMore) {
                copyAddress('', 'mailing_');
            } else {
                copyAddress('mailing_', '');
            }
        });

        [...buildingFields, ...mailingFields].forEach(function(field) {
            field.addEventListener('input', function() {
                if (!toggle.checked) {
                    return;
                }

                const pair = getFieldPair(field.id);
                if (pair.current && pair.mirror && pair.mirror.value !== pair.current.value) {
                    pair.mirror.value = pair.current.value;
                }
            });
        });
    });

    function bindInPlaceImagePreview(config) {
        const input = document.getElementById(config.inputId);
        const img = document.getElementById(config.imgId);
        const placeholder = document.getElementById(config.placeholderId);
        const previewBadge = document.getElementById(config.badgeId);
        const clearCheckbox = config.clearCheckboxId ? document.getElementById(config.clearCheckboxId) : null;

        if (!input || !img) {
            return;
        }

        const showPlaceholder = function() {
            img.removeAttribute('src');
            img.classList.add('d-none');
            if (placeholder) placeholder.classList.remove('d-none');
            if (previewBadge) previewBadge.classList.add('d-none');
        };

        const restoreOriginal = function() {
            const originalSrc = img.dataset.originalSrc || '';
            if (previewBadge) previewBadge.classList.add('d-none');
            if (originalSrc !== '' && !(clearCheckbox && clearCheckbox.checked)) {
                img.src = originalSrc;
                img.classList.remove('d-none');
                if (placeholder) placeholder.classList.add('d-none');
            } else {
                showPlaceholder();
            }
        };

        input.addEventListener('change', function(event) {
            const file = event.target && event.target.files ? event.target.files[0] : null;
            if (file) {
                const reader = new FileReader();
                reader.onload = function(e) {
                    img.src = e.target.result;
                    img.classList.remove('d-none');
                    if (placeholder) placeholder.classList.add('d-none');
                    if (previewBadge) previewBadge.classList.remove('d-none');
                    if (clearCheckbox) clearCheckbox.checked = false;
                };
                reader.readAsDataURL(file);
            } else {
                restoreOriginal();
            }
        });

        if (clearCheckbox) {
            clearCheckbox.addEventListener('change', function() {
                if (clearCheckbox.checked) {
                    input.value = '';
                    showPlaceholder();
                } else {
                    restoreOriginal();
                }
            });
        }
    }

    bindInPlaceImagePreview({
        inputId: 'logo_upload',
        imgId: 'currentParishLogo',
        placeholderId: 'parishLogoPlaceholder',
        badgeId: 'parishLogoPreviewBadge',
    });

    bindInPlaceImagePreview({
        inputId: 'banner_upload',
        imgId: 'currentParishBanner',
        placeholderId: 'parishBannerPlaceholder',
        badgeId: 'parishBannerPreviewBadge',
        clearCheckboxId: 'remove_banner',
    });
</script>

<?= $this->endSection() ?>
