<?= $this->extend(config('Auth')->views['layout']) ?>

<?= $this->section('title') ?><?= esc(lang('Auth.useMagicLink')) ?><?= $this->endSection() ?>

<?= $this->section('main') ?>
<div class="py-4 my-auto w-100 d-flex justify-content-center">
    <article class="card auth-card-public auth-login-card w-100 mb-0">
        <!-- Signature Slate Brand Bar -->
        <div class="auth-brand-bar px-4 py-3 d-flex align-items-center justify-content-between gap-2">
            <div>
                <h1 class="h5 fw-semibold mb-1 text-white"><?= esc(lang('Auth.useMagicLink')) ?></h1>
                <p class="small auth-brand-bar-subtitle mb-0"><?= esc(lang('Auth.checkYourEmail')) ?></p>
            </div>
            <span class="badge rounded-pill border border-light text-white fw-normal flex-shrink-0"><?= esc(lang('Auth.magicLinkBadge')) ?></span>
        </div>

        <div class="card-body p-4">
            <div class="auth-info-callout rounded p-3 d-flex align-items-start gap-3">
                <i class="bi bi-envelope-check fs-4 text-primary flex-shrink-0" aria-hidden="true"></i>
                <div>
                    <div class="fw-semibold mb-1"><?= esc(lang('Auth.checkYourEmail')) ?></div>
                    <p class="small text-body-secondary mb-0"><?= esc(lang('Auth.magicLinkDetails', [(int) round(((int) setting('Auth.magicLinkLifetime')) / 60)])) ?></p>
                </div>
            </div>
        </div>

        <div class="auth-card-footer px-4 py-3 border-top text-center small text-body-secondary">
            <a href="<?= esc(url_to('login'), 'attr') ?>" class="link-primary fw-medium"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i><?= esc(lang('Auth.backToLogin')) ?></a>
        </div>
    </article>
</div>
<?= $this->endSection() ?>
