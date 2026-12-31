<?= $this->extend(config('Auth')->views['layout']) ?>

<?= $this->section('title') ?><?= esc(lang('Auth.useMagicLink')) ?><?= $this->endSection() ?>

<?= $this->section('main') ?>
<div class="py-4 my-auto w-100 d-flex justify-content-center">
    <article class="card auth-card-public auth-login-card w-100 mb-0">
        <!-- Signature Slate Brand Bar -->
        <div class="auth-brand-bar px-4 py-3 d-flex align-items-center justify-content-between gap-2">
            <div>
                <h1 class="h5 fw-semibold mb-1 text-white"><?= esc(lang('Auth.useMagicLink')) ?></h1>
                <p class="small auth-brand-bar-subtitle mb-0"><?= esc(lang('Auth.magicLinkSubheading')) ?></p>
            </div>
            <span class="badge rounded-pill border border-light text-white fw-normal flex-shrink-0"><?= esc(lang('Auth.magicLinkBadge')) ?></span>
        </div>

        <div class="card-body p-4">
            <?php if (session('error') !== null): ?>
                <div class="alert alert-danger" role="alert"><?= esc((string) session('error')) ?></div>
            <?php elseif (session('errors') !== null): ?>
                <div class="alert alert-danger" role="alert">
                    <?php if (is_array(session('errors'))): ?>
                        <?php foreach (session('errors') as $error): ?>
                            <?= esc((string) $error) ?><br>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <?= esc((string) session('errors')) ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if (session('message') !== null): ?>
                <div class="alert alert-success" role="alert"><?= esc((string) session('message')) ?></div>
            <?php endif; ?>

            <form action="<?= esc(url_to('magic-link'), 'attr') ?>" method="post">
                <?= csrf_field() ?>

                <div class="form-floating mb-3">
                    <input type="email" class="form-control" id="magicLinkEmail" name="email" inputmode="email" autocomplete="email" placeholder="<?= esc(lang('Auth.email'), 'attr') ?>" value="<?= esc((string) old('email', auth()->user()->email ?? ''), 'attr') ?>" required>
                    <label for="magicLinkEmail"><?= esc(lang('Auth.email')) ?></label>
                </div>

                <div class="d-grid">
                    <button type="submit" class="btn btn-outline-primary"><?= esc(lang('Auth.magicLinkSendButton')) ?></button>
                </div>
            </form>
        </div>

        <div class="auth-card-footer px-4 py-3 border-top text-center small text-body-secondary">
            <a href="<?= esc(url_to('login'), 'attr') ?>" class="link-primary fw-medium"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i><?= esc(lang('Auth.backToLogin')) ?></a>
        </div>
    </article>
</div>
<?= $this->endSection() ?>
