<?= $this->extend(config('Auth')->views['layout']) ?>

<?= $this->section('title') ?><?= esc(lang('Auth.pendingTitle')) ?><?= $this->endSection() ?>

<?= $this->section('main') ?>
<div class="py-4 my-auto w-100 d-flex justify-content-center">
    <article class="card auth-card-public auth-login-card w-100 mb-0">
        <!-- Signature Slate Brand Bar -->
        <div class="auth-brand-bar px-4 py-3 d-flex align-items-center justify-content-between gap-2">
            <h1 class="h5 fw-semibold mb-0 text-white"><?= esc(lang('Auth.pendingHeading')) ?></h1>
            <span class="badge rounded-pill border border-light text-white fw-normal flex-shrink-0"><?= esc(lang('Auth.pendingBadge')) ?></span>
        </div>

        <div class="card-body p-4">
            <div class="auth-info-callout rounded p-3 d-flex align-items-start gap-3">
                <i class="bi bi-hourglass-split fs-4 text-primary flex-shrink-0" aria-hidden="true"></i>
                <p class="small text-body-secondary mb-0">
                    <?= esc(lang('Auth.pendingBody')) ?>
                </p>
            </div>
        </div>

        <div class="auth-card-footer px-4 py-3 border-top text-center">
            <form method="post" action="<?= base_url('logout') ?>" class="m-0">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-outline-secondary btn-sm"><?= esc(lang('Auth.pendingLogout')) ?></button>
            </form>
        </div>
    </article>
</div>
<?= $this->endSection() ?>
