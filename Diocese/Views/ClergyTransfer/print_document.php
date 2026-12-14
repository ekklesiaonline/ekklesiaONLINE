<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= esc((string) ($document_title ?? 'Canonical Document')) ?></title>
    <style {csp-style-nonce}>
        body {
            font-family: Georgia, "Times New Roman", serif;
            color: #111827;
            margin: 2rem auto;
            max-width: 760px;
            padding: 0 1.25rem;
            line-height: 1.6;
        }
        .print-toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1.5rem;
            padding-bottom: 0.75rem;
            border-bottom: 1px solid #d1d5db;
            font-family: system-ui, -apple-system, sans-serif;
            font-size: 0.9rem;
        }
        .document-box {
            border: 1px solid #d1d5db;
            padding: 2rem;
            background: #ffffff;
        }
        .document-title {
            margin-top: 0;
            margin-bottom: 1rem;
            font-size: 1.25rem;
            border-bottom: 1px solid #e5e7eb;
            padding-bottom: 0.5rem;
        }
        .document-body {
            white-space: pre-wrap;
            font-family: inherit;
            font-size: 1rem;
            margin: 0;
        }
        @media print {
            body {
                margin: 0;
                max-width: none;
            }
            .print-toolbar {
                display: none !important;
            }
            .document-box {
                border: none;
                padding: 0;
            }
        }
    </style>
</head>
<body>
    <div class="print-toolbar">
        <a href="<?= base_url('diocese/clergy-transfers/' . (int) ($transfer['id'] ?? 0)) ?>">&larr; <?= lang('Clergy.transferBackToDossier') ?></a>
        <button type="button" data-action="print"><?= lang('Clergy.transferPrintDocument') ?></button>
    </div>
    <script {csp-script-nonce}>
        document.querySelectorAll('[data-action="print"]').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                window.print();
            });
        });
    </script>
    <div class="document-box">
        <h1 class="document-title"><?= esc((string) ($document_title ?? 'Canonical Document')) ?></h1>
        <pre class="document-body"><?= esc((string) ($document_text ?? '')) ?></pre>
    </div>
</body>
</html>
