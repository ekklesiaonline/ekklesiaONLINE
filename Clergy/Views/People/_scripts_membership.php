<?php /* Partial: membership details inline-edit script + canonical status transition modal script. Required: none (CSRF via meta/form token) */ ?>
<script {csp-script-nonce}>
(function() {
    // ── Canonical membership status transition modal ─────────────────────
    const statusModalEl = document.getElementById('statusTransitionModal');
    const statusSelect = document.getElementById('statusTransitionSelect');
    const statusReason = document.getElementById('statusTransitionReason');
    const statusReasonHint = document.getElementById('statusTransitionReasonHint');
    const confirmStatusBtn = document.getElementById('confirmStatusTransitionBtn');
    const currentStatus = <?= json_encode(strtolower(trim((string) ($person['membership_status'] ?? 'visitor')))) ?>;
    const terminalStatuses = ['transferred', 'deceased'];
    const reasonRequiredHint = <?= json_encode(lang('People.statusReasonRequiredHint')) ?>;
    const reasonOptionalHint = <?= json_encode(lang('People.statusReasonOptionalHint')) ?>;

    function refreshStatusReasonHint() {
        if (!statusSelect || !statusReasonHint) {
            return;
        }
        const target = (statusSelect.value || '').toLowerCase();
        const required = terminalStatuses.indexOf(target) !== -1 || terminalStatuses.indexOf(currentStatus) !== -1;
        statusReasonHint.textContent = required ? reasonRequiredHint : reasonOptionalHint;
    }

    if (statusSelect) {
        statusSelect.addEventListener('change', refreshStatusReasonHint);
        refreshStatusReasonHint();
    }

    if (confirmStatusBtn && statusModalEl) {
        confirmStatusBtn.addEventListener('click', function() {
            const target = (statusSelect.value || '').toLowerCase();
            const reason = (statusReason.value || '').trim();
            const reasonRequired = terminalStatuses.indexOf(target) !== -1 || terminalStatuses.indexOf(currentStatus) !== -1;

            if (reasonRequired && reason === '') {
                if (typeof showAppToast === 'function') {
                    showAppToast(<?= json_encode(lang('Members.statusReasonRequired')) ?>, 'danger');
                }
                statusReason.focus();
                return;
            }

            confirmStatusBtn.disabled = true;

            const csrfMeta = document.querySelector('meta[name="csrf-token"]');
            const csrfHeader = document.querySelector('meta[name="csrf-header"]')?.content ?? 'X-CSRF-TOKEN';

            const headers = {
                'X-Requested-With': 'XMLHttpRequest',
                'Content-Type': 'application/x-www-form-urlencoded',
            };
            if (csrfMeta) {
                headers[csrfHeader] = csrfMeta.content;
            }

            fetch(confirmStatusBtn.dataset.url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: headers,
                body: new URLSearchParams({
                    membership_status: statusSelect.value,
                    status_reason: reason,
                }).toString(),
            })
                .then(function(r) {
                    const newToken = r.headers.get(csrfHeader);
                    if (newToken && csrfMeta) {
                        csrfMeta.content = newToken;
                    }
                    return r.json().then(function(payload) {
                        return { ok: r.ok, payload: payload };
                    });
                })
                .then(function(result) {
                    confirmStatusBtn.disabled = false;
                    if (result.ok && result.payload && result.payload.success) {
                        if (typeof showAppToast === 'function') {
                            showAppToast(result.payload.message || <?= json_encode(lang('People.statusTransitionSuccess')) ?>, 'success');
                        }
                        window.location.reload();
                        return;
                    }
                    const message = (result.payload && result.payload.message)
                        ? result.payload.message
                        : <?= json_encode(lang('People.statusTransitionFailed')) ?>;
                    if (typeof showAppToast === 'function') {
                        showAppToast(message, 'danger');
                    }
                })
                .catch(function() {
                    confirmStatusBtn.disabled = false;
                    if (typeof showAppToast === 'function') {
                        showAppToast(<?= json_encode(lang('People.statusTransitionFailed')) ?>, 'danger');
                    }
                });
        });
    }
})();
</script>
<script {csp-script-nonce}>
(function() {
    const toggleBtn = document.getElementById('toggleMembershipDetailsEdit');
    const displayDiv = document.getElementById('membershipDetailsDisplay');
    const form = document.getElementById('membershipDetailsForm');
    const cancelBtn = document.getElementById('cancelMembershipDetailsEdit');

    function setEditMode(showForm) {
        if (!displayDiv || !form) return;
        displayDiv.classList.toggle('d-none', showForm);
        form.classList.toggle('d-none', !showForm);
        if (toggleBtn) {
            toggleBtn.classList.toggle('d-none', showForm);
        }
    }

    if (toggleBtn) {
        toggleBtn.addEventListener('click', function() {
            setEditMode(true);
        });
    }

    if (cancelBtn) {
        cancelBtn.addEventListener('click', function() {
            setEditMode(false);
        });
    }

    if (form) {
        form.addEventListener('submit', function(e) {
            e.preventDefault();
            const submitBtn = form.querySelector('button[type="submit"]');
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.dataset.originalText = submitBtn.innerHTML;
                submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> <?= esc(lang('App.loading'), 'js') ?>';
            }

            const formData = new FormData(form);
            const body = new URLSearchParams();
            for (const [key, value] of formData.entries()) {
                if (key === '<?= csrf_token() ?>') {
                    body.append(key, value);
                } else {
                    body.append(key, value);
                }
            }

            fetch(form.action, {
                method: 'POST',
                body: body,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                },
            })
            .then(function(response) {
                return response.json().then(function(payload) {
                    return { ok: response.ok, payload: payload };
                });
            })
            .then(function(result) {
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = submitBtn.dataset.originalText || '<?= esc(lang('App.save'), 'js') ?>';
                }
                if (result.ok && result.payload && result.payload.success) {
                    if (typeof showAppToast === 'function') {
                        showAppToast(result.payload.message || '<?= esc(lang('People.membershipDetailsSaved'), 'js') ?>', 'success');
                    }
                    window.location.reload();
                    return;
                }
                const message = (result.payload && result.payload.message) ? result.payload.message : '<?= esc(lang('People.membershipDetailsSaveFailed'), 'js') ?>';
                if (typeof showAppToast === 'function') {
                    showAppToast(message, 'danger');
                } else {
                    alert(message);
                }
            })
            .catch(function() {
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = submitBtn.dataset.originalText || '<?= esc(lang('App.save'), 'js') ?>';
                }
                if (typeof showAppToast === 'function') {
                    showAppToast('<?= esc(lang('People.membershipDetailsSaveFailed'), 'js') ?>', 'danger');
                } else {
                    alert('<?= esc(lang('People.membershipDetailsSaveFailed'), 'js') ?>');
                }
            });
        });
    }
})();
</script>
