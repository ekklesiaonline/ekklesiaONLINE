<?= $this->extend('auth/layout') ?>

<?= $this->section('title') ?><?= esc($title ?? lang('Auth.verifyDeviceTitle')) ?><?= $this->endSection() ?>

<?= $this->section('hideLegalLinks') ?>1<?= $this->endSection() ?>

<?= $this->section('main') ?>
<div class="py-4 my-auto w-100 d-flex justify-content-center">
    <article class="card auth-card-public auth-login-card w-100 mb-0">
        <!-- Signature Slate Brand Bar -->
        <div class="auth-brand-bar px-4 py-3 d-flex align-items-center justify-content-between gap-2">
            <div class="d-flex align-items-center gap-2">
                <i class="bi bi-shield-lock fs-5" aria-hidden="true"></i>
                <h1 class="h5 fw-semibold mb-0 text-white"><?= esc(lang('Auth.verifyNewDeviceHeading')) ?></h1>
            </div>
            <span class="badge rounded-pill border border-light text-white fw-normal flex-shrink-0"><?= esc(lang('Auth.securityBadge')) ?></span>
        </div>

        <div class="card-body p-4">
            <?php if (session()->has('error')): ?>
                <div class="alert alert-danger" role="alert"><?= esc((string) session('error')) ?></div>
            <?php endif; ?>

            <?php if (session()->has('success')): ?>
                <div class="alert alert-success" role="alert"><?= esc((string) session('success')) ?></div>
            <?php endif; ?>

            <?php if (!empty($mailFailed)): ?>
                <div class="alert alert-warning" role="alert">
                    <?= esc(lang('Auth.verifyEmailFailed')) ?>
                </div>
            <?php endif; ?>

            <p class="small text-body-secondary mb-3">
                <?= esc(lang('Auth.verifyCodeIntro')) ?>
            </p>

            <?php if (!empty($isExpired)): ?>
                <div class="alert alert-warning" role="alert">
                    <?= esc(lang('Auth.verifyCodeExpired')) ?>
                </div>
            <?php else: ?>
                <p class="text-body-secondary small mb-3">
                    <?= esc(lang('Auth.verifyCodeExpiresIn', [max(0, (int) ceil(($secondsRemaining ?? 0) / 60))])) ?>
                </p>
            <?php endif; ?>

            <form method="post" action="<?= base_url('session/device-verify') ?>" novalidate>
                <?= csrf_field() ?>
                <div class="form-floating mb-3">
                    <input
                        type="text"
                        id="verificationCode"
                        name="code"
                        class="form-control"
                        inputmode="numeric"
                        pattern="[0-9]{6}"
                        maxlength="6"
                        autocomplete="one-time-code"
                        placeholder="123456"
                        required>
                    <label for="verificationCode"><?= esc(lang('Auth.verificationCode')) ?></label>
                </div>

                <div class="d-grid">
                    <button type="submit" class="btn btn-outline-primary">
                        <?= esc(lang('Auth.verifyDeviceButton')) ?>
                    </button>
                </div>
            </form>

            <form method="post" action="<?= base_url('session/device-verify/resend') ?>" class="mt-2">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-outline-secondary w-100"><?= esc(lang('Auth.resendCode')) ?></button>
            </form>
        </div>

        <div class="auth-card-footer px-4 py-3 border-top text-center">
            <form method="post" action="<?= base_url('logout') ?>" class="m-0">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-link text-body-secondary small p-0"><?= esc(lang('Auth.logoutLink')) ?></button>
            </form>
        </div>
    </article>
</div>
<?= $this->endSection() ?>
