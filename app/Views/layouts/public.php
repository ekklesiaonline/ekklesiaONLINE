<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= csrf_hash() ?>">
    <title><?= esc($title ?? 'Connection Card') ?></title>
    <link rel="icon" type="image/png" href="<?= esc(base_url('assets/images/brand/eo-mark-dark.png'), 'attr') ?>">

    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= base_url('assets/css/ui-utilities.css') ?>">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <!-- SweetAlert2 -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <script {csp-script-nonce} src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.js"></script>

    <style {csp-style-nonce}>
        body {
            background: #f1f5f9;
            min-height: 100vh;
        }

        .card-public {
            border: none;
            border-radius: 1rem;
            box-shadow: 0 0.5rem 1.5rem rgba(0, 0, 0, .10);
        }

        .brand-bar {
            background: linear-gradient(135deg, #2c3e50 0%, #3d6482 100%);
            color: #fff;
            border-radius: 1rem 1rem 0 0;
            padding: 1.5rem 2rem;
        }
    </style>
    <script {csp-script-nonce} src="<?= base_url('assets/js/ui-delegates.js') ?>"></script>
</head>

<body class="d-flex flex-column align-items-center justify-content-start py-5 px-3">

    <div class="w-100 ui-max-w-520px">

        <div class="d-flex align-items-center justify-content-center gap-2 mb-3 text-body fw-semibold">
            <img src="<?= esc(base_url('assets/images/brand/eo-mark-dark.png'), 'attr') ?>" alt="" width="28" height="28" class="rounded flex-shrink-0">
            <span class="fs-5">ekklesiaONLINE</span>
        </div>

        <?= $this->renderSection('content') ?>

    </div>

    <!-- Toast container -->
    <div class="toast-container position-fixed top-0 end-0 p-3 ui-z-toast" id="appToastContainer"></div>

    <!-- Bootstrap 5 JS -->
    <script {csp-script-nonce} src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

    <script {csp-script-nonce}>
        function showAppToast(msg, level) {
            level = level || 'primary';
            var colorMap = {
                primary: '#0d6efd',
                warning: '#ffc107',
                danger: '#dc3545'
            };
            var container = document.getElementById('appToastContainer');
            if (!container) return;
            var el = document.createElement('div');
            el.className = 'toast align-items-center border-0 show';
            el.style.borderLeft = '4px solid ' + (colorMap[level] || colorMap.primary);
            el.setAttribute('role', 'alert');
            el.innerHTML = '<div class="d-flex"><div class="toast-body"></div>' +
                '<button type="button" class="btn-close me-2 m-auto" data-bs-dismiss="toast"></button></div>';
            // msg is caller-controlled — set as text so markup is never
            // interpreted (DOM XSS sink).
            el.querySelector('.toast-body').textContent = msg;
            container.appendChild(el);
            setTimeout(function() {
                el.remove();
            }, 4000);
        }
    </script>

</body>

</html>