<?= $this->extend('layouts/main') ?>

<?= $this->section('content') ?>
<?= view('MemberPortal\\Views\\Profile\\_tokens') ?>

<?= $this->include('MemberPortal\Views\partials/_personal_hub_nav') ?>

<div class="profile-page">

    <form method="post" action="<?= base_url('profile/update') ?>" class="needs-validation" novalidate enctype="multipart/form-data">
        <?= csrf_field() ?>
        <?php if (!empty($returnTo)): ?>
            <input type="hidden" name="return_to" value="<?= esc($returnTo, 'attr') ?>">
        <?php endif; ?>

        <div class="row g-3 mb-3">
            <div class="col-md-8">
                <div class="card h-100" id="profile-edit-personal">
                    <div class="card-header">
                        <h5 class="mb-0"><?= lang('Profile.sectionPersonal') ?></h5>
                    </div>
                    <div class="card-body">
                        <p class="small text-muted mb-2">
                            <i class="bi bi-info-circle" aria-hidden="true"></i> <?= lang('Profile.canonicalIdentityEditHint') ?>
                        </p>
                        <div class="row g-3">
                            <div class="col-md-4">
                                <div class="form-floating">
                                    <input type="text" class="form-control" id="first_name" name="first_name" placeholder="<?= esc(lang('Profile.firstName'), 'attr') ?>"
                                        value="<?= esc((string) old('first_name', $profile['first_name'] ?? '', false), 'attr') ?>" maxlength="255">
                                    <label for="first_name"><?= esc(lang('Profile.firstName')) ?></label>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-floating">
                                    <input type="text" class="form-control" id="middle_name" name="middle_name" placeholder="<?= esc(lang('Profile.middleName'), 'attr') ?>"
                                        value="<?= esc((string) old('middle_name', $profile['middle_name'] ?? '', false), 'attr') ?>" maxlength="255">
                                    <label for="middle_name"><?= esc(lang('Profile.middleName')) ?></label>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-floating">
                                    <input type="text" class="form-control" id="last_name" name="last_name" placeholder="<?= esc(lang('Profile.lastName'), 'attr') ?>"
                                        value="<?= esc((string) old('last_name', $profile['last_name'] ?? '', false), 'attr') ?>" maxlength="255">
                                    <label for="last_name"><?= esc(lang('Profile.lastName')) ?></label>
                                </div>
                            </div>

                            <div class="col-md-6">
                                <div class="form-floating">
                                    <input type="email" class="form-control" id="email" placeholder="<?= lang('Profile.emailReadOnly') ?>" value="<?= esc($user->email) ?>" disabled>
                                    <label for="email"><?= lang('Profile.emailReadOnly') ?></label>
                                </div>
                                <small class="text-muted"><?= lang('Profile.emailChangeContactAdmin') ?></small>
                            </div>
                            <div class="col-md-6">
                                <div class="form-floating">
                                    <input type="text" class="form-control" id="membership_status" placeholder="<?= lang('Profile.membershipStatusReadOnly') ?>"
                                        value="<?= esc(lang('Profile.status' . ucfirst($profile['membership_status'] ?? 'pending'))) ?>" disabled>
                                    <label for="membership_status"><?= lang('Profile.membershipStatusReadOnly') ?></label>
                                </div>
                                <small class="text-muted"><?= lang('Profile.membershipStatusChangeContactAdmin') ?></small>
                            </div>

                            <?php
                            $rawBirthDate = trim((string) ($profile['birth_date'] ?? ''));
                            $defaultBirthDate = ($rawBirthDate !== '' && $rawBirthDate !== '0000-00-00') ? $rawBirthDate : '';
                            $rawBaptismDate = trim((string) (($baptismRecordStatus['baptism_date'] ?? '') !== '' ? $baptismRecordStatus['baptism_date'] : ($profile['baptism_date'] ?? '')));
                            $editBaptismDate = ($rawBaptismDate !== '' && $rawBaptismDate !== '0000-00-00') ? $rawBaptismDate : '';
                            ?>
                            <div class="col-md-6">
                                <div class="form-floating">
                                    <input type="date" class="form-control" id="birth_date" name="birth_date"
                                        value="<?= esc((string) old('birth_date', $defaultBirthDate, false), 'attr') ?>">
                                    <label for="birth_date"><?= esc(lang('Profile.birthDate')) ?></label>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-floating">
                                    <input type="date" class="form-control" id="baptism_date"
                                        placeholder="<?= esc(lang('Profile.baptismDateReadOnly'), 'attr') ?>"
                                        value="<?= esc($editBaptismDate, 'attr') ?>" disabled>
                                    <label for="baptism_date"><?= esc(lang('Profile.baptismDateReadOnly')) ?></label>
                                </div>
                                <small class="text-muted"><?= esc(lang('Profile.baptismDateChangeContactAdmin')) ?></small>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-4">
                <div class="card h-100" id="profile-edit-picture">
                    <div class="card-header">
                        <h5 class="mb-0"><?= lang('Profile.profilePicture') ?></h5>
                    </div>
                    <div class="card-body text-center">
                        <?php
                        $hasProfilePicture = isset($hasProfilePicture)
                            ? (bool) $hasProfilePicture
                            : (trim((string) ($profile['profile_picture'] ?? '')) !== '');
                        $currentPictureUrl = $hasProfilePicture
                            ? base_url('media/profile-picture/' . (int) ($user->id ?? 0))
                            : '';
                        ?>
                        <div class="mb-3" id="profilePictureDisplay">
                            <img <?php if ($hasProfilePicture): ?>src="<?= esc($currentPictureUrl, 'attr') ?>" <?php endif; ?>alt="<?= esc(lang('Profile.profilePicture'), 'attr') ?>"
                                class="img-fluid mx-auto d-block profile-avatar<?= $hasProfilePicture ? '' : ' d-none' ?>"
                                id="currentPicture"
                                data-original-src="<?= esc($currentPictureUrl, 'attr') ?>"<?= $hasProfilePicture ? ' data-img-fallback="next"' : '' ?>>
                            <div class="mx-auto profile-avatar-wrap<?= $hasProfilePicture ? ' d-none' : '' ?>" id="profilePicturePlaceholder">
                                <i class="bi bi-person-circle profile-avatar-placeholder" aria-hidden="true"></i>
                            </div>
                            <small class="text-muted d-block mt-2 d-none" id="profilePicturePreviewBadge"><?= esc(lang('Profile.preview')) ?></small>
                        </div>

                        <?php if (!$hasProfilePicture): ?>
                            <small class="text-muted d-block mb-3" id="noPictureUploadedHint"><?= esc(lang('Profile.noPictureUploaded')) ?></small>
                        <?php endif; ?>

                        <div class="mb-3">
                            <button type="button"
                                class="btn btn-sm btn-outline-danger"
                                id="deleteProfilePictureBtn"
                                <?= $hasProfilePicture ? '' : 'disabled aria-disabled="true"' ?>>
                                <i class="bi bi-trash" aria-hidden="true"></i> <?= esc(lang('Profile.removePicture')) ?>
                            </button>
                        </div>

                        <label for="profile_picture" class="form-label"><?= lang('Profile.uploadNewPicture') ?></label>
                        <input type="file"
                            class="form-control"
                            id="profile_picture"
                            name="profile_picture"
                            accept="image/jpeg,image/jpg,image/png,image/gif">
                        <small class="text-muted d-block mt-2"><?= lang('Profile.acceptedFormats') ?></small>
                    </div>
                </div>
            </div>
        </div>

        <?php
        $callingCodeOptions = \App\Libraries\PhoneHelper::callingCodeOptions();
        $countryOptions = \App\Libraries\AddressHelper::countryOptions();

        [$storedCallingCode, $storedLocalPhone] = \App\Libraries\PhoneHelper::fromE164($profile['phone'] ?? '');
        $selectedCallingCode = old('phone_country_code', $profile['phone_country_code'] ?? $storedCallingCode ?? '+1');
        $localPhoneValue = (string) old('phone', $storedLocalPhone ?? '', false);
        $selectedCountry = (string) old('country', $profile['country'] ?? '', false);
        ?>

        <div class="row g-3" id="profile-edit-contact">
            <div class="col-md-4">
                <div class="card h-100">
                    <div class="card-header">
                        <h5 class="mb-0"><?= lang('Profile.phone') ?></h5>
                    </div>
                    <div class="card-body">
                        <div class="mb-3">
                            <label for="phone_country_code" class="form-label"><?= lang('Profile.phoneCountryCode') ?></label>
                            <select class="form-select" id="phone_country_code" name="phone_country_code">
                                <?php foreach ($callingCodeOptions as $code => $label): ?>
                                    <option value="<?= esc($code) ?>" <?= (string) $selectedCallingCode === $code ? 'selected' : '' ?>><?= esc($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-floating">
                            <input type="tel" class="form-control" id="phone" name="phone" placeholder="<?= esc(lang('Profile.phoneNumber'), 'attr') ?>"
                                value="<?= esc($localPhoneValue, 'attr') ?>">
                            <label for="phone"><?= esc(lang('Profile.phoneNumber')) ?></label>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-8">
                <div class="card h-100">
                    <div class="card-header">
                        <h5 class="mb-0"><?= lang('Profile.sectionContact') ?></h5>
                    </div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-12">
                                <label for="country" class="form-label"><?= lang('Profile.country') ?></label>
                                <select class="form-select" id="country" name="country">
                                    <option value="" <?= $selectedCountry === '' ? 'selected' : '' ?>><?= lang('Profile.selectCountry') ?></option>
                                    <?php foreach ($countryOptions as $code => $label): ?>
                                        <option value="<?= esc($code) ?>" <?= (string) $selectedCountry === $code ? 'selected' : '' ?>><?= esc($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12">
                                <div class="form-floating">
                                    <input type="text" class="form-control" id="address" name="address" placeholder="<?= esc(lang('Profile.address'), 'attr') ?>"
                                        value="<?= esc((string) old('address', $profile['address'] ?? '', false), 'attr') ?>">
                                    <label for="address"><?= esc(lang('Profile.address')) ?></label>
                                </div>
                            </div>
                            <div class="col-12">
                                <div class="form-floating">
                                    <input type="text" class="form-control" id="address_line_2" name="address_line_2" placeholder="<?= esc(lang('Profile.addressLine2'), 'attr') ?>"
                                        value="<?= esc((string) old('address_line_2', $profile['address_line_2'] ?? '', false), 'attr') ?>">
                                    <label for="address_line_2"><?= esc(lang('Profile.addressLine2')) ?></label>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-floating">
                                    <input type="text" class="form-control" id="city" name="city" placeholder="<?= esc(lang('Profile.city'), 'attr') ?>"
                                        value="<?= esc((string) old('city', $profile['city'] ?? '', false), 'attr') ?>" maxlength="255">
                                    <label for="city"><?= esc(lang('Profile.city')) ?></label>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-floating">
                                    <input type="text" class="form-control" id="state" name="state" placeholder="<?= esc(lang('Profile.state'), 'attr') ?>"
                                        value="<?= esc((string) old('state', $profile['state'] ?? '', false), 'attr') ?>" maxlength="50">
                                    <label for="state"><?= esc(lang('Profile.state')) ?></label>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-floating">
                                    <input type="text" class="form-control" id="zip" name="zip" placeholder="<?= esc(lang('Profile.zip'), 'attr') ?>"
                                        value="<?= esc((string) old('zip', $profile['zip'] ?? '', false), 'attr') ?>" maxlength="20">
                                    <label for="zip"><?= esc(lang('Profile.zip')) ?></label>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Spiritual Information Section -->
        <div class="card mb-3" id="profile-edit-spiritual">
            <div class="card-header">
                <h5 class="mb-0"><?= lang('Profile.spiritualInformation') ?></h5>
            </div>
            <div class="card-body">
                <div class="row mb-3">
                    <div class="col-12">
                        <label for="spiritual_gifts" class="form-label"><?= esc(lang('Profile.spiritualGifts')) ?></label>
                        <textarea class="form-control" id="spiritual_gifts" name="spiritual_gifts" rows="4"><?= esc((string) old('spiritual_gifts', $profile['spiritual_gifts'] ?? '', false)) ?></textarea>
                        <small class="text-muted"><?= lang('Profile.spiritualGiftsHint') ?></small>
                    </div>
                </div>
            </div>
        </div>

        <!-- Parish Affiliations Section -->
        <div class="card mb-3 form-section-card">
            <div class="card-header">
                <h5 class="mb-0"><i class="bi bi-buildings" aria-hidden="true"></i> <?= lang('Profile.parishAffiliation') ?></h5>
            </div>
            <div class="card-body">
                <?php
                $isElevatedAdmin = $isElevatedAdmin ?? false;
                $adminScope = $adminScope ?? null;
                $primaryParts = array_filter([
                    $parishAffiliation['province'] ?? '',
                    $parishAffiliation['diocese'] ?? '',
                    $parishAffiliation['parish'] ?? '',
                ]);
                // Elevated admins administer a diocese/province/system scope but
                // may also be personally affiliated with one or more parishes
                // (parish_affiliation rows) — show both instead of implying the
                // diocese/province itself is their "primary parish".
                $adminParishNames = ($isElevatedAdmin && $adminScope)
                    ? array_values(array_filter(array_unique(array_column($otherAffiliations ?? [], 'parish_name'))))
                    : [];
                $primaryLabel = $primaryParts
                    ? implode(' / ', $primaryParts)
                    : ($isElevatedAdmin && $adminScope
                        ? $adminScope['name'] . ($adminParishNames !== [] ? ' — ' . lang('Profile.parishesLabel') . ': ' . implode(', ', $adminParishNames) : '')
                        : lang('Profile.noAffiliation'));
                ?>
                <div class="mb-3">
                    <label class="form-label fw-semibold"><?= lang('Profile.primaryParish') ?></label>
                    <div class="d-flex justify-content-between align-items-center border rounded p-2 bg-body-tertiary">
                        <span><?= esc($primaryLabel) ?></span>
                    </div>
                    <small class="text-muted"><?= lang('Profile.primaryParishReadOnly') ?></small>
                    <?php if (empty($profile['parish_id']) && !$isElevatedAdmin): ?>
                        <div class="mt-2">
                            <?php if (($registrationStatus ?? '') === 'pending_review'): ?>
                                <button type="button" class="btn btn-outline-warning btn-sm" disabled>
                                    <i class="bi bi-hourglass-split" aria-hidden="true"></i> <?= lang('Profile.joinParishPendingApproval') ?>
                                </button>
                            <?php else: ?>
                                <a href="<?= base_url('profile/join-parish') ?>" class="btn btn-outline-success btn-sm">
                                    <i class="bi bi-building-add" aria-hidden="true"></i> <?= lang('Profile.joinParishTitle') ?>
                                </a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <label class="form-label fw-semibold"><?= lang('Profile.otherParishes') ?></label>
                <div id="affiliations-container" class="mb-2">
                    <?php
                    $affIndex = 0;
                    foreach ($otherAffiliations as $affiliation):
                        if (!empty($affiliation['is_primary'])) continue;
                        $affProvinceId = (int) ($affiliation['province_id'] ?? 0);
                        $affDioceseId  = (int) ($affiliation['diocese_id'] ?? 0);
                        $affParishId   = (int) ($affiliation['parish_id'] ?? 0);
                        $affStatus     = (string) ($affiliation['membership_status'] ?? 'regular_attender');
                    ?>
                    <div class="row g-2 align-items-end affiliation-row mb-2" data-index="<?= $affIndex ?>" data-selected-diocese="<?= $affDioceseId ?>" data-selected-parish="<?= $affParishId ?>">
                        <div class="col-md-3">
                            <label class="form-label"><?= lang('Profile.province') ?></label>
                            <select class="form-select province-select" data-index="<?= $affIndex ?>">
                                <option value=""><?= lang('Profile.selectProvince') ?></option>
                                <?php foreach ($provinces as $province): ?>
                                    <option value="<?= $province['id'] ?>" <?= (int) $province['id'] === $affProvinceId ? 'selected' : '' ?>><?= esc($province['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label"><?= lang('Profile.diocese') ?></label>
                            <select class="form-select diocese-select" data-index="<?= $affIndex ?>">
                                <option value=""><?= lang('Profile.selectDiocese') ?></option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label"><?= lang('Profile.parish') ?></label>
                            <select class="form-select parish-select" name="affiliations[<?= $affIndex ?>][parish_id]" data-index="<?= $affIndex ?>" required>
                                <option value=""><?= lang('Profile.selectParish') ?></option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label"><?= lang('Profile.affiliationStatus') ?></label>
                            <select class="form-select" name="affiliations[<?= $affIndex ?>][membership_status]">
                                <?php foreach ($membershipStatusOptions as $statusValue => $statusLabel): ?>
                                    <option value="<?= $statusValue ?>" <?= $statusValue === $affStatus ? 'selected' : '' ?>><?= esc($statusLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-1">
                            <button type="button" class="btn btn-outline-danger btn-sm remove-affiliation" aria-label="<?= esc(lang('App.delete')) ?>">
                                <i class="bi bi-trash" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>
                    <?php $affIndex++; endforeach; ?>
                </div>

                <button type="button" class="btn btn-outline-primary btn-sm" id="add-affiliation">
                    <i class="bi bi-plus-circle" aria-hidden="true"></i> <?= lang('Profile.addParish') ?>
                </button>

                <script {csp-script-nonce} type="text/template" id="affiliation-row-template">
                    <div class="row g-2 align-items-end affiliation-row mb-2" data-index="__IDX__">
                        <div class="col-md-3">
                            <label class="form-label"><?= lang('Profile.province') ?></label>
                            <select class="form-select province-select" data-index="__IDX__">
                                <option value=""><?= lang('Profile.selectProvince') ?></option>
                                <?php foreach ($provinces as $province): ?>
                                    <option value="<?= $province['id'] ?>"><?= esc($province['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label"><?= lang('Profile.diocese') ?></label>
                            <select class="form-select diocese-select" data-index="__IDX__">
                                <option value=""><?= lang('Profile.selectDiocese') ?></option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label"><?= lang('Profile.parish') ?></label>
                            <select class="form-select parish-select" name="affiliations[__IDX__][parish_id]" data-index="__IDX__" required>
                                <option value=""><?= lang('Profile.selectParish') ?></option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label"><?= lang('Profile.affiliationStatus') ?></label>
                            <select class="form-select" name="affiliations[__IDX__][membership_status]">
                                <?php foreach ($membershipStatusOptions as $statusValue => $statusLabel): ?>
                                    <option value="<?= $statusValue ?>" <?= $statusValue === 'regular_attender' ? 'selected' : '' ?>><?= esc($statusLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-1">
                            <button type="button" class="btn btn-outline-danger btn-sm remove-affiliation" aria-label="<?= esc(lang('App.delete')) ?>">
                                <i class="bi bi-trash" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>
                </script>
            </div>
        </div>

        <!-- Preferences Section -->
        <div class="card mb-3 form-section-card">
            <div class="card-header">
                <h5 class="mb-0"><i class="bi bi-sliders" aria-hidden="true"></i> <?= lang('Profile.sectionPreferences') ?></h5>
            </div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label for="locale" class="form-label"><?= lang('Profile.language') ?></label>
                        <select class="form-select" id="locale" name="locale">
                            <option value="en" <?= (old('locale') ?? ($profile['locale'] ?? 'en')) === 'en' ? 'selected' : '' ?>><?= lang('Profile.localeEn') ?></option>
                            <option value="es" <?= (old('locale') ?? ($profile['locale'] ?? 'en')) === 'es' ? 'selected' : '' ?>><?= lang('Profile.localeEs') ?></option>
                            <option value="fr" <?= (old('locale') ?? ($profile['locale'] ?? 'en')) === 'fr' ? 'selected' : '' ?>><?= lang('Profile.localeFr') ?></option>
                        </select>
                        <small class="text-muted"><?= lang('Profile.languageHint') ?></small>
                    </div>
                    <div class="col-md-6">
                        <label for="theme" class="form-label"><?= lang('Profile.theme') ?></label>
                        <select class="form-select" id="theme" name="theme" disabled>
                            <option value="light" selected><?= lang('Profile.themeLight') ?></option>
                            <option value="dark"><?= lang('Profile.themeDark') ?></option>
                            <option value="system"><?= lang('Profile.themeSystem') ?></option>
                        </select>
                        <small class="text-muted"><?= lang('Profile.themeHint') ?></small>
                    </div>
                </div>
            </div>
        </div>

        <!-- Form Actions -->
        <div class="card">
            <div class="card-body d-flex gap-2">
                <button type="submit" class="btn btn-outline-primary">
                    <i class="bi bi-check-circle" aria-hidden="true"></i> <?= lang('Profile.saveChanges') ?>
                </button>
                <a href="<?= esc($returnTo ?? base_url('profile'), 'attr') ?>" class="btn btn-outline-secondary">
                    <i class="bi bi-x-circle" aria-hidden="true"></i> <?= lang('App.cancel') ?>
                </a>
            </div>
        </div>
    </form>

</div>

<script {csp-script-nonce}>
    (function() {
        const form = document.querySelector('form.needs-validation');
        if (form) {
            form.addEventListener('submit', function(e) {
                if (!form.checkValidity()) {
                    e.preventDefault();
                    e.stopPropagation();
                }
                form.classList.add('was-validated');
            });
        }
    })();

    function contractErrorMessage(data, fallback) {
        if (!data || typeof data !== 'object') {
            return fallback;
        }

        const code = data.error && typeof data.error.code === 'string' ? data.error.code : '';
        const message =
            (data.error && typeof data.error.message === 'string' && data.error.message) ||
            (typeof data.message === 'string' && data.message) ||
            fallback;

        return code ? `${message} (${code})` : message;
    }

    function previewProfilePicture(event) {
        const file = event.target && event.target.files ? event.target.files[0] : null;
        const currentPicture = document.getElementById('currentPicture');
        const placeholder = document.getElementById('profilePicturePlaceholder');
        const previewBadge = document.getElementById('profilePicturePreviewBadge');
        const noPictureHint = document.getElementById('noPictureUploadedHint');

        if (!currentPicture) {
            return;
        }

        if (file) {
            const reader = new FileReader();
            reader.onload = function(e) {
                currentPicture.src = e.target.result;
                currentPicture.classList.remove('d-none');
                if (placeholder) placeholder.classList.add('d-none');
                if (noPictureHint) noPictureHint.classList.add('d-none');
                if (previewBadge) previewBadge.classList.remove('d-none');
            };
            reader.readAsDataURL(file);
        } else {
            const originalSrc = currentPicture.dataset.originalSrc || '';
            if (previewBadge) previewBadge.classList.add('d-none');
            if (originalSrc !== '') {
                currentPicture.src = originalSrc;
                currentPicture.classList.remove('d-none');
                if (placeholder) placeholder.classList.add('d-none');
            } else {
                currentPicture.removeAttribute('src');
                currentPicture.classList.add('d-none');
                if (placeholder) placeholder.classList.remove('d-none');
                if (noPictureHint) noPictureHint.classList.remove('d-none');
            }
        }
    }

    function deletePicture() {
        const deleteBtn = document.getElementById('deleteProfilePictureBtn');
        if (deleteBtn && deleteBtn.disabled) {
            return;
        }
        showAppConfirm(
            '<?= esc(lang('App.confirm'), 'js') ?>',
            '<?= esc(lang('Profile.deletePictureConfirm'), 'js') ?>',
            function() {
                const csrfMeta = document.querySelector('meta[name="csrf-token"]');
                const csrfHeader = document.querySelector('meta[name="csrf-header"]')?.content ?? 'X-CSRF-TOKEN';
                const headers = {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/x-www-form-urlencoded',
                };
                if (csrfMeta) {
                    headers[csrfHeader] = csrfMeta.content;
                }

                fetch('<?= base_url('profile/delete-picture') ?>', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers,
                        body: new URLSearchParams({
                            action: 'delete_picture'
                        }).toString(),
                    })
                    .then(response => {
                        const newToken = response.headers.get(csrfHeader);
                        if (newToken && csrfMeta) {
                            csrfMeta.content = newToken;
                        }
                        return response.json();
                    })
                    .then(data => {
                        if (data.success) {
                            location.reload();
                        } else {
                            showAppToast('<?= esc(lang('Profile.errorPrefix'), 'js') ?> ' + contractErrorMessage(data, '<?= esc(lang('Profile.errorDeletePicture'), 'js') ?>'), 'danger');
                        }
                    })
                    .catch(error => {
                        showAppToast('<?= esc(lang('Profile.errorDeletePicture'), 'js') ?>', 'danger');
                        console.error('Error:', error);
                    });
            }
        );
    }

    (function () {
        const container = document.getElementById('affiliations-container');
        const template = document.getElementById('affiliation-row-template');
        const addBtn = document.getElementById('add-affiliation');
        const diocesesByProvince = <?= json_encode($diocesesByProvince, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const parishesByDiocese = <?= json_encode($parishesByDiocese, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const selectDioceseText = <?= json_encode(lang('Profile.selectDiocese')) ?>;
        const selectParishText = <?= json_encode(lang('Profile.selectParish')) ?>;
        const excludedParishIds = <?= json_encode([(int) $primaryParishId, (int) $pendingParishId], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        function updateDioceseSelect(select, provinceId, selectedDioceseId) {
            select.options.length = 0;
            select.add(new Option(selectDioceseText, ''));
            if (!provinceId || !diocesesByProvince[provinceId]) return;
            diocesesByProvince[provinceId].forEach(function (d) {
                const option = new Option(d.name, d.id);
                if (String(selectedDioceseId) === String(d.id)) option.selected = true;
                select.add(option);
            });
        }

        function updateParishSelect(select, dioceseId, selectedParishId) {
            selectedParishId = selectedParishId || '';
            select.options.length = 0;
            select.add(new Option(selectParishText, ''));
            if (!dioceseId || !parishesByDiocese[dioceseId]) return;
            parishesByDiocese[dioceseId].forEach(function (p) {
                if (excludedParishIds.indexOf(parseInt(p.id, 10)) !== -1 && String(selectedParishId) !== String(p.id)) {
                    return;
                }
                const option = new Option((p.parish_ueid ? '[' + p.parish_ueid + '] ' : '') + p.name, p.id);
                if (String(selectedParishId) === String(p.id)) option.selected = true;
                select.add(option);
            });
        }

        function initRow(row) {
            const provinceSelect = row.querySelector('.province-select');
            const dioceseSelect = row.querySelector('.diocese-select');
            const parishSelect = row.querySelector('.parish-select');
            const selectedDiocese = row.dataset.selectedDiocese;
            const selectedParish = row.dataset.selectedParish;

            provinceSelect.addEventListener('change', function () {
                updateDioceseSelect(dioceseSelect, this.value);
                updateParishSelect(parishSelect, '');
            });
            dioceseSelect.addEventListener('change', function () {
                updateParishSelect(parishSelect, this.value);
            });

            if (provinceSelect.value) {
                updateDioceseSelect(dioceseSelect, provinceSelect.value, selectedDiocese);
                if (selectedDiocese) {
                    updateParishSelect(parishSelect, selectedDiocese, selectedParish);
                }
            }
        }

        if (container) {
            container.querySelectorAll('.affiliation-row').forEach(initRow);
        }

        let nextIndex = container ? container.children.length : 0;

        if (addBtn && container) {
            addBtn.addEventListener('click', function () {
                const html = template.innerHTML.replace(/__IDX__/g, nextIndex);
                container.insertAdjacentHTML('beforeend', html);
                const row = container.lastElementChild;
                initRow(row);
                nextIndex++;
            });
        }

        if (container) {
            container.addEventListener('click', function (e) {
                const btn = e.target.closest('.remove-affiliation');
                if (!btn) return;
                const row = btn.closest('.affiliation-row');
                if (row) row.remove();
            });
        }
    })();

    document.getElementById('deleteProfilePictureBtn')?.addEventListener('click', deletePicture);
    document.getElementById('profile_picture')?.addEventListener('change', previewProfilePicture);
</script>

<?= $this->endSection() ?>