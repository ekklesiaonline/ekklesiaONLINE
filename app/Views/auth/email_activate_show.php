<?= $this->extend(config('Auth')->views['layout']) ?>

<?= $this->section('title') ?><?= esc(lang('Auth.emailActivateTitle')) ?><?= $this->endSection() ?>

<?= $this->section('main') ?>
<div class="py-4 my-auto w-100 d-flex justify-content-center">
    <article class="card auth-card-public auth-login-card w-100 mb-0">
        <!-- Signature Slate Brand Bar -->
        <div class="auth-brand-bar px-4 py-3 d-flex align-items-center justify-content-between gap-2">
            <div>
                <h1 class="h5 fw-semibold mb-1 text-white"><?= esc(lang('Auth.emailActivateTitle')) ?></h1>
                <p class="small auth-brand-bar-subtitle mb-0"><?= esc(lang('Auth.verifyHeading')) ?></p>
            </div>
            <span class="badge rounded-pill border border-light text-white fw-normal flex-shrink-0"><?= esc(lang('Auth.verifyBadge')) ?></span>
        </div>

        <div class="card-body p-4">
            <?php if (session('error')) : ?>
                <div class="alert alert-danger" role="alert"><?= esc((string) session('error')) ?></div>
            <?php endif ?>

            <div class="auth-info-callout rounded p-3 d-flex align-items-start gap-3 mb-3">
                <i class="bi bi-envelope-check fs-4 text-primary flex-shrink-0" aria-hidden="true"></i>
                <p class="small text-body-secondary mb-0"><?= esc(lang('Auth.emailActivateBody')) ?></p>
            </div>

            <form action="<?= esc(url_to('auth-action-verify'), 'attr') ?>" method="post">
                <?= csrf_field() ?>

                <div class="form-floating mb-3">
                    <input
                        type="text"
                        class="form-control"
                        id="floatingTokenInput"
                        name="token"
                        placeholder="000000"
                        inputmode="numeric"
                        pattern="[0-9]*"
                        autocomplete="one-time-code"
                        value="<?= esc((string) old('token'), 'attr') ?>"
                        required>
                    <label for="floatingTokenInput"><?= esc(lang('Auth.token')) ?></label>
                </div>

                <div class="d-grid">
                    <button type="submit" class="btn btn-outline-primary"><?= esc(lang('Auth.send')) ?></button>
                </div>
            </form>
        </div>
    </article>
</div>
<?= $this->endSection() ?>
