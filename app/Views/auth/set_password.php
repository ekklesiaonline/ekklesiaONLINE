<?= $this->extend('auth/layout') ?>

<?= $this->section('title') ?><?= lang('Auth.setPasswordTitle') ?><?= $this->endSection() ?>

<?php
$minLength = (int) ($passwordPolicy['min_length'] ?? 12);
$requireUppercase = (bool) ($passwordPolicy['require_uppercase'] ?? true);
$requireLowercase = (bool) ($passwordPolicy['require_lowercase'] ?? true);
$requireDigit = (bool) ($passwordPolicy['require_digit'] ?? true);
$requireSpecial = (bool) ($passwordPolicy['require_special'] ?? true);
$specialChars = esc((string) ($passwordPolicy['special_chars'] ?? '@$!%*?&#^_-'));

$parts = [];
if ($requireUppercase) {
    $parts[] = lang('System.passwordRequiresUppercase');
}
if ($requireLowercase) {
    $parts[] = lang('System.passwordRequiresLowercase');
}
if ($requireDigit) {
    $parts[] = lang('System.passwordRequiresDigit');
}
if ($requireSpecial) {
    $parts[] = lang('System.passwordRequiresSpecial');
}
?>

<?= $this->section('main') ?>
<div class="py-4 my-auto w-100 d-flex justify-content-center">
    <article class="card auth-card-public auth-login-card w-100 mb-0">
        <!-- Signature Slate Brand Bar -->
        <div class="auth-brand-bar px-4 py-3 d-flex align-items-start justify-content-between gap-2">
            <div>
                <h1 class="h5 fw-semibold mb-1 text-white"><?= esc(lang('Auth.setPasswordTitle')) ?></h1>
                <p class="small auth-brand-bar-subtitle mb-0"><?= esc(lang('Auth.setPasswordDescription')) ?></p>
            </div>
            <span class="badge rounded-pill border border-light text-white fw-normal flex-shrink-0"><?= esc(lang('Auth.securityBadge')) ?></span>
        </div>

        <div class="card-body p-4">
            <?php if (session()->has('errors')) : ?>
                <div class="alert alert-danger py-2" role="alert">
                    <ul class="mb-0 ps-3">
                        <?php foreach (session('errors') as $error) : ?>
                            <li><?= esc($error) ?></li>
                        <?php endforeach ?>
                    </ul>
                </div>
            <?php endif ?>

            <form action="<?= esc(site_url('auth/set-password'), 'attr') ?>" method="post" id="setPasswordForm">
                <?= csrf_field() ?>

                <div class="mb-3">
                    <label for="new_password" class="form-label"><?= esc(lang('Auth.resetNewPassword')) ?></label>
                    <div class="input-group">
                        <input
                            type="password"
                            id="new_password"
                            name="new_password"
                            class="form-control"
                            autocomplete="new-password"
                            required
                            minlength="<?= (int) $minLength ?>">
                        <button
                            type="button"
                            class="btn btn-outline-secondary password-toggle-btn"
                            data-target="new_password"
                            aria-label="<?= esc(lang('Auth.showPassword'), 'attr') ?>"
                            aria-pressed="false">
                            <i class="bi bi-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div class="form-text">
                        <ul class="list-unstyled small mb-0" id="passwordRequirements">
                            <li id="req-length" class="text-danger"><?= esc(lang('System.passwordTooShort', [$minLength])) ?></li>
                            <?php if ($requireUppercase): ?><li id="req-uppercase" class="text-danger"><?= esc(lang('System.passwordRequiresUppercase')) ?></li><?php endif; ?>
                            <?php if ($requireLowercase): ?><li id="req-lowercase" class="text-danger"><?= esc(lang('System.passwordRequiresLowercase')) ?></li><?php endif; ?>
                            <?php if ($requireDigit): ?><li id="req-digit" class="text-danger"><?= esc(lang('System.passwordRequiresDigit')) ?></li><?php endif; ?>
                            <?php if ($requireSpecial): ?><li id="req-special" class="text-danger"><?= esc(lang('System.passwordRequiresSpecial')) ?></li><?php endif; ?>
                        </ul>
                    </div>
                </div>

                <div class="mb-4">
                    <label for="new_password_confirm" class="form-label"><?= esc(lang('Auth.resetConfirmPass')) ?></label>
                    <div class="input-group has-validation">
                        <input
                            type="password"
                            id="new_password_confirm"
                            name="new_password_confirm"
                            class="form-control"
                            autocomplete="new-password"
                            required
                            minlength="<?= (int) $minLength ?>">
                        <button
                            type="button"
                            class="btn btn-outline-secondary password-toggle-btn"
                            data-target="new_password_confirm"
                            aria-label="<?= esc(lang('Auth.showPassword'), 'attr') ?>"
                            aria-pressed="false">
                            <i class="bi bi-eye" aria-hidden="true"></i>
                        </button>
                        <div class="invalid-feedback" id="confirmMismatch">
                            <?= lang('System.passwordsDoNotMatch') ?>
                        </div>
                    </div>
                </div>

                <div class="d-grid">
                    <button type="submit" class="btn btn-outline-primary" id="submitBtn" disabled><?= esc(lang('Auth.setPasswordButton')) ?></button>
                </div>
            </form>
        </div>
    </article>
</div>
<?= $this->endSection() ?>

<?php $this->section('pageScripts') ?>
<script {csp-script-nonce}>
    const passwordPolicy = <?= json_encode($passwordPolicy, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const passwordInput = document.getElementById('new_password');
    const confirmInput = document.getElementById('new_password_confirm');
    const submitBtn = document.getElementById('submitBtn');
    const form = document.getElementById('setPasswordForm');

    const requirements = {
        length: { el: document.getElementById('req-length'), test: v => v.length >= (passwordPolicy.min_length ?? 12) },
        uppercase: { el: document.getElementById('req-uppercase'), test: v => /[A-Z]/.test(v) },
        lowercase: { el: document.getElementById('req-lowercase'), test: v => /[a-z]/.test(v) },
        digit: { el: document.getElementById('req-digit'), test: v => /\d/.test(v) },
        special: { el: document.getElementById('req-special'), test: v => {
            if (!passwordPolicy.require_special) return true;
            const chars = passwordPolicy.special_chars ?? '@$!%*?&#^_';
            return new RegExp('[' + chars.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ']').test(v);
        }},
    };

    function updateValidation() {
        const value = passwordInput.value;
        let allMet = true;
        for (const key in requirements) {
            const item = requirements[key];
            if (!item.el) continue;
            const met = item.test(value);
            item.el.classList.toggle('text-success', met);
            item.el.classList.toggle('text-danger', !met);
            if (!met) allMet = false;
        }

        const confirmValue = confirmInput.value;
        const match = value !== '' && confirmValue !== '' && value === confirmValue;
        if (confirmValue !== '' && value !== confirmValue) {
            confirmInput.classList.add('is-invalid');
            allMet = false;
        } else {
            confirmInput.classList.remove('is-invalid');
        }

        submitBtn.disabled = !(allMet && match);
    }

    passwordInput.addEventListener('input', updateValidation);
    confirmInput.addEventListener('input', updateValidation);
    form.addEventListener('submit', (e) => {
        updateValidation();
        if (submitBtn.disabled) {
            e.preventDefault();
        }
    });

    const showLabel = <?= json_encode((string) lang('Auth.showPassword'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const hideLabel = <?= json_encode((string) lang('Auth.hidePassword'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    document.querySelectorAll('.password-toggle-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            const target = document.getElementById(btn.dataset.target);
            if (!target) return;
            const showing = target.type === 'text';
            target.type = showing ? 'password' : 'text';
            const icon = btn.querySelector('i');
            if (icon) {
                icon.className = showing ? 'bi bi-eye' : 'bi bi-eye-slash';
            }
            btn.setAttribute('aria-label', showing ? showLabel : hideLabel);
            btn.setAttribute('aria-pressed', showing ? 'false' : 'true');
            target.focus();
        });
    });
</script>
<?php $this->endSection() ?>
