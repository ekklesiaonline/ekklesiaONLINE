<?= $this->extend('Diocese\Views\layouts/main') ?>

<?= $this->section('content') ?>

<?php
$isSystemAdmin = (bool) ($isSystemAdmin ?? false);
$provinces = is_array($provinces ?? null) ? $provinces : [];
$diocesesByProvince = is_array($diocesesByProvince ?? null) ? $diocesesByProvince : [];
$scopedDiocese = is_array($scopedDiocese ?? null) ? $scopedDiocese : null;

$rawProvinceOld = trim((string) old('province_id', ''));
$rawDioceseOld = trim((string) old('diocese_id', ''));
$selectedProvinceId = ctype_digit($rawProvinceOld) ? $rawProvinceOld : '';
$selectedDioceseId = ctype_digit($rawDioceseOld) ? $rawDioceseOld : '';
if ($isSystemAdmin && $selectedProvinceId === '' && $selectedDioceseId !== '') {
    foreach ($diocesesByProvince as $provinceIdKey => $items) {
        foreach ($items as $item) {
            if ((string) ($item['id'] ?? '') === $selectedDioceseId) {
                $selectedProvinceId = (string) $provinceIdKey;
                break 2;
            }
        }
    }
}
?>

<div class="d-flex justify-content-start align-items-center mb-3">
    <a href="<?= base_url('parish_list') ?>" class="btn btn-outline-secondary"><?= lang('Parishes.btn_back') ?></a>
</div>

<div class="card">
    <?php if (!$isSystemAdmin && $scopedDiocese !== null): ?>
        <div class="card-header d-flex align-items-center gap-2">
            <i class="bi bi-building-check text-primary" aria-hidden="true"></i>
            <span>
                <span class="text-muted"><?= lang('Parishes.dioceseScopeLabel') ?></span>
                <strong class="ms-1"><?= esc((string) ($scopedDiocese['name'] ?? '')) ?></strong>
            </span>
        </div>
    <?php endif; ?>
    <div class="card-body">
        <form method="post" action="<?= base_url('parish_list/store') ?>">
            <?= csrf_field() ?>
            <?php if (!$isSystemAdmin && $scopedDiocese !== null): ?>
                <input type="hidden" name="diocese_id" value="<?= (int) ($scopedDiocese['id'] ?? 0) ?>">
            <?php endif; ?>

            <h5 class="mb-3"><?= lang('Parishes.sectionCongregationId') ?></h5>
            <div class="row g-3 mb-4">
                <?php if ($isSystemAdmin): ?>
                    <div class="col-lg-4 col-md-12">
                        <label for="name" class="form-label"><?= lang('Parishes.labelParishName') ?> *</label>
                        <input type="text" class="form-control" id="name" name="name" value="<?= old('name') ?>" minlength="3" maxlength="255" required>
                    </div>
                    <div class="col-lg-4 col-md-6">
                        <label for="province_id" class="form-label"><?= lang('Parishes.labelProvince') ?> *</label>
                        <select class="form-select" id="province_id" name="province_id" required>
                            <option value=""><?= lang('Parishes.placeholderSelectProvince') ?></option>
                            <?php foreach ($provinces as $province): ?>
                                <?php
                                $provinceId = (int) ($province['id'] ?? 0);
                                $provinceNumber = trim((string) ($province['province_number'] ?? ''));
                                $provinceName = trim((string) ($province['name'] ?? ''));
                                $provinceLabel = $provinceNumber !== '' ? ($provinceNumber . ' - ' . $provinceName) : $provinceName;
                                ?>
                                <option value="<?= $provinceId ?>" <?= $selectedProvinceId === (string) $provinceId ? 'selected' : '' ?>>
                                    <?= esc($provinceLabel) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-lg-4 col-md-6">
                        <label for="diocese_id" class="form-label"><?= lang('Parishes.labelDiocese') ?> *</label>
                        <select class="form-select" id="diocese_id" name="diocese_id" required <?= $selectedProvinceId === '' ? 'disabled' : '' ?>>
                            <option value=""><?= lang('Parishes.placeholderSelectProvinceFirst') ?></option>
                        </select>
                    </div>
                <?php else: ?>
                    <div class="col-12">
                        <label for="name" class="form-label"><?= lang('Parishes.labelParishName') ?> *</label>
                        <input type="text" class="form-control" id="name" name="name" value="<?= old('name') ?>" minlength="3" maxlength="255" required>
                    </div>
                <?php endif; ?>
            </div>

            <h5 class="mb-3"><?= lang('Parishes.sectionLocation') ?></h5>
            <div class="row g-3 mb-4">
                <div class="col-12">
                    <label for="street" class="form-label"><?= lang('Parishes.labelStreetAddress') ?></label>
                    <input type="text" class="form-control" id="street" name="street" value="<?= old('street') ?>">
                </div>
                <div class="col-md-4">
                    <label for="city" class="form-label"><?= lang('Parishes.labelCity') ?></label>
                    <input type="text" class="form-control" id="city" name="city" value="<?= old('city') ?>">
                </div>
                <div class="col-md-4">
                    <label for="state" class="form-label"><?= lang('Parishes.labelState') ?></label>
                    <input type="text" class="form-control" id="state" name="state" value="<?= old('state') ?>">
                </div>
                <div class="col-md-4">
                    <label for="zip" class="form-label"><?= lang('Parishes.labelZip') ?></label>
                    <input type="text" class="form-control" id="zip" name="zip" value="<?= old('zip') ?>" placeholder="<?= esc(lang('Parishes.placeholderZipExample')) ?>">
                </div>
                <div class="col-md-6">
                    <label for="county" class="form-label"><?= lang('Parishes.labelCounty') ?></label>
                    <input type="text" class="form-control" id="county" name="county" value="<?= old('county') ?>">
                </div>
                <div class="col-md-6">
                    <label for="country" class="form-label"><?= lang('Parishes.labelCountry') ?></label>
                    <input type="text" class="form-control" id="country" name="country" value="<?= old('country', 'United States') ?>">
                </div>
            </div>

            <h5 class="mb-3"><?= lang('Parishes.sectionMailingLocation') ?></h5>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" id="same_address_toggle_create">
                <label class="form-check-label" for="same_address_toggle_create">
                    <?= lang('Parishes.labelSameBuildingMailingAddress') ?>
                </label>
            </div>
            <div class="row g-3 mb-4">
                <div class="col-12">
                    <label for="mailing_street" class="form-label"><?= lang('Parishes.labelMailingStreetAddress') ?></label>
                    <input type="text" class="form-control" id="mailing_street" name="mailing_street" value="<?= old('mailing_street') ?>">
                </div>
                <div class="col-md-4">
                    <label for="mailing_city" class="form-label"><?= lang('Parishes.labelMailingCity') ?></label>
                    <input type="text" class="form-control" id="mailing_city" name="mailing_city" value="<?= old('mailing_city') ?>">
                </div>
                <div class="col-md-4">
                    <label for="mailing_state" class="form-label"><?= lang('Parishes.labelMailingState') ?></label>
                    <input type="text" class="form-control" id="mailing_state" name="mailing_state" value="<?= old('mailing_state') ?>">
                </div>
                <div class="col-md-4">
                    <label for="mailing_zip" class="form-label"><?= lang('Parishes.labelMailingZip') ?></label>
                    <input type="text" class="form-control" id="mailing_zip" name="mailing_zip" value="<?= old('mailing_zip') ?>" placeholder="<?= esc(lang('Parishes.placeholderZipExample')) ?>">
                </div>
                <div class="col-md-6">
                    <label for="mailing_county" class="form-label"><?= lang('Parishes.labelMailingCounty') ?></label>
                    <input type="text" class="form-control" id="mailing_county" name="mailing_county" value="<?= old('mailing_county') ?>">
                </div>
                <div class="col-md-6">
                    <label for="mailing_country" class="form-label"><?= lang('Parishes.labelMailingCountry') ?></label>
                    <input type="text" class="form-control" id="mailing_country" name="mailing_country" value="<?= old('mailing_country', 'United States') ?>">
                </div>
            </div>

            <h5 class="mb-3"><?= lang('Parishes.sectionContactInfo') ?></h5>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label for="email" class="form-label"><?= lang('Parishes.labelEmail') ?></label>
                    <input type="email" class="form-control" id="email" name="email" value="<?= old('email') ?>">
                </div>
                <div class="col-md-6">
                    <label for="phone" class="form-label"><?= lang('Parishes.labelPhone') ?></label>
                    <input type="text" class="form-control" id="phone" name="phone" value="<?= old('phone') ?>" maxlength="50">
                </div>
                <div class="col-md-6">
                    <label for="website" class="form-label"><?= lang('Parishes.labelWebsite') ?></label>
                    <input type="url" class="form-control" id="website" name="website" value="<?= old('website') ?>">
                </div>
                <div class="col-md-6">
                    <label for="address" class="form-label"><?= lang('Parishes.labelAddress') ?></label>
                    <input type="text" class="form-control" id="address" name="address" value="<?= old('address') ?>" maxlength="500">
                </div>
            </div>

            <div class="d-flex gap-2 mt-4">
                <button type="submit" class="btn btn-primary"><?= lang('Parishes.btn_createParish') ?></button>
                <a href="<?= base_url('parish_list') ?>" class="btn btn-outline-secondary"><?= lang('Parishes.btn_cancel') ?></a>
            </div>
        </form>
    </div>
</div>

<script {csp-script-nonce}>
    document.addEventListener('DOMContentLoaded', function() {
        <?php if ($isSystemAdmin): ?>
            const diocesesByProvince = <?= json_encode($diocesesByProvince, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const provinceSelect = document.getElementById('province_id');
            const dioceseSelect = document.getElementById('diocese_id');
            const selectProvinceFirstLabel = <?= json_encode(lang('Parishes.placeholderSelectProvinceFirst'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const selectDioceseLabel = <?= json_encode(lang('Parishes.placeholderSelectDiocese'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            let initialDioceseId = <?= json_encode($selectedDioceseId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

            const populateCreateDioceses = function() {
                if (!provinceSelect || !dioceseSelect) {
                    return;
                }

                const selectedProvince = provinceSelect.value;
                const items = Object.prototype.hasOwnProperty.call(diocesesByProvince, selectedProvince)
                    ? diocesesByProvince[selectedProvince]
                    : [];

                dioceseSelect.replaceChildren();

                const placeholder = document.createElement('option');
                placeholder.value = '';
                placeholder.textContent = selectedProvince === '' ? selectProvinceFirstLabel : selectDioceseLabel;
                dioceseSelect.appendChild(placeholder);

                if (selectedProvince === '' || items.length === 0) {
                    dioceseSelect.disabled = true;
                    initialDioceseId = '';
                    return;
                }

                dioceseSelect.disabled = false;
                items.forEach(function(item) {
                    const option = document.createElement('option');
                    option.value = String(item.id);
                    option.textContent = String(item.name || '');
                    if (initialDioceseId !== '' && String(item.id) === String(initialDioceseId)) {
                        option.selected = true;
                    }
                    dioceseSelect.appendChild(option);
                });

                initialDioceseId = '';
            };

            if (provinceSelect && dioceseSelect) {
                populateCreateDioceses();
                provinceSelect.addEventListener('change', populateCreateDioceses);
            }
        <?php endif; ?>

        const toggle = document.getElementById('same_address_toggle_create');
        const keys = ['street', 'city', 'state', 'zip', 'county', 'country'];
        const buildingFields = keys.map(function(key) {
            return document.getElementById(key);
        }).filter(Boolean);
        const mailingFields = keys.map(function(key) {
            return document.getElementById('mailing_' + key);
        }).filter(Boolean);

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
</script>

<?= $this->endSection() ?>
