<?= $this->extend(config('Auth')->views['layout']) ?>

<?= $this->section('title') ?><?= esc($page_title) ?> | EkklesiaONLINE<?= $this->endSection() ?>

<?= $this->section('pageStyles') ?>
<style {csp-style-nonce}>
    .legal-document .card {
        border-radius: 1rem;
    }

    .legal-document h2 {
        scroll-margin-top: 1rem;
    }

    .legal-document li {
        margin-bottom: 0.45rem;
    }

    .legal-document .legal-meta {
        letter-spacing: 0.02em;
    }
</style>
<?= $this->endSection() ?>

<?= $this->section('main') ?>
<div class="legal-document py-4 py-lg-5">
    <div class="d-flex justify-content-start align-items-center flex-wrap gap-2 mb-3">
        <a href="<?= esc(base_url(), 'attr') ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-house" aria-hidden="true"></i> <?= esc(lang('Legal.backHome')) ?>
        </a>
        <a href="<?= esc(base_url('privacy-policy'), 'attr') ?>" class="btn btn-outline-primary btn-sm" <?= $document === 'privacy' ? 'aria-current="page"' : '' ?>>
            <?= esc(lang('Legal.privacyTitle')) ?>
        </a>
        <a href="<?= esc(base_url('terms-of-service'), 'attr') ?>" class="btn btn-outline-primary btn-sm" <?= $document === 'terms' ? 'aria-current="page"' : '' ?>>
            <?= esc(lang('Legal.termsTitle')) ?>
        </a>
    </div>

    <div class="card shadow-sm border-0">
        <div class="card-body p-4 p-lg-5">
            <div class="border-bottom pb-4 mb-4">
                <span class="badge border border-primary text-primary fw-normal legal-meta mb-3"><?= esc($last_updated) ?></span>
                <h1 class="h3 mb-3"><?= esc($page_title) ?></h1>
                <p class="text-body-secondary mb-0"><?= esc($intro) ?></p>
            </div>

            <?php foreach ($sections as $index => $section): ?>
                <section class="mb-4" id="legal-section-<?= (int) $index + 1 ?>">
                    <h2 class="h5 mb-3"><?= esc(lang('Legal.' . $section['heading'])) ?></h2>

                    <?php foreach ($section['paragraphs'] ?? [] as $paragraph): ?>
                        <p><?= esc(lang('Legal.' . $paragraph)) ?></p>
                    <?php endforeach; ?>

                    <?php if (!empty($section['list'])): ?>
                        <ul>
                            <?php foreach ($section['list'] as $item): ?>
                                <li><?= esc(lang('Legal.' . $item)) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>

                    <?php foreach ($section['paragraphsAfter'] ?? [] as $paragraph): ?>
                        <p><?= esc(lang('Legal.' . $paragraph)) ?></p>
                    <?php endforeach; ?>
                </section>
            <?php endforeach; ?>

            <div class="border-top pt-4 mt-4">
                <h2 class="h6"><?= esc(lang('Legal.contactTitle')) ?></h2>
                <p class="mb-0">
                    <?= esc(lang('Legal.contactBody')) ?>
                    <a href="mailto:<?= esc($contact_email, 'attr') ?>"><?= esc($contact_email) ?></a>
                </p>
            </div>
        </div>
    </div>
</div>
<?= $this->endSection() ?>
