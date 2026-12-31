<?php

use CodeIgniter\Shield\Entities\User;

?>

<?= $this->extend(config('Auth')->views['layout']) ?>

<?= $this->section('title') ?><?= esc(lang('Auth.email2FATitle')) ?><?= $this->endSection() ?>

<?= $this->section('main') ?>
<div class="py-4 my-auto w-100 d-flex justify-content-center">
    <article class="card auth-card-public auth-login-card w-100 mb-0">
        <!-- Signature Slate Brand Bar -->
        <div class="auth-brand-bar px-4 py-3 d-flex align-items-center justify-content-between gap-2">
            <div>
                <h1 class="h5 fw-semibold mb-1 text-white"><?= esc(lang('Auth.email2FATitle')) ?></h1>
                <p class="small auth-brand-bar-subtitle mb-0"><?= esc(lang('Auth.confirmEmailAddress')) ?></p>
            </div>
            <span class="badge rounded-pill border border-light text-white fw-normal flex-shrink-0"><?= esc(lang('Auth.twoFactorBadge')) ?></span>
        </div>

        <div class="card-body p-4">
            <?php if (session('error')) : ?>
                <div class="alert alert-danger" role="alert"><?= esc((string) session('error')) ?></div>
            <?php endif ?>

            <form action="<?= esc(url_to('auth-action-handle'), 'attr') ?>" method="post">
                <?= csrf_field() ?>

                <div class="form-floating mb-3">
                    <input
                        type="email"
                        class="form-control"
                        id="email2faInput"
                        name="email"
                        inputmode="email"
                        autocomplete="email"
                        placeholder="<?= esc(lang('Auth.email'), 'attr') ?>"
                        <?php /** @var User $user */ ?>
                        value="<?= esc((string) old('email', $user->email ?? ''), 'attr') ?>"
                        required>
                    <label for="email2faInput"><?= esc(lang('Auth.email')) ?></label>
                </div>

                <div class="d-grid">
                    <button type="submit" class="btn btn-outline-primary"><?= esc(lang('Auth.send')) ?></button>
                </div>
            </form>
        </div>
    </article>
</div>
<?= $this->endSection() ?>
