<?php /* Partial: pending-registrations bulk action modal script. Required: none */ ?>
<script {csp-script-nonce}>
    (function() {
        const modalEl = document.getElementById('pendingActionModal');
        const modalTitle = document.getElementById('pendingActionModalLabel');
        const modalText = document.getElementById('pendingActionText');
        const modalConfirm = document.getElementById('pendingActionConfirm');
        const bulkForm = document.getElementById('bulkActionForm');
        const bulkActionInput = document.getElementById('pendingBulkAction');
        const banReasonGroup = document.getElementById('pendingBanReasonGroup');
        const banReasonInput = document.getElementById('pendingBanReason');
        const consultNotesGroup = document.getElementById('pendingConsultNotesGroup');
        const consultNotesInput = document.getElementById('pendingConsultNotes');
        const banReasonRequiredMsg = '<?= esc(lang('Diocesan.banReasonRequired'), 'js') ?>';
        if (!modalEl || !modalTitle || !modalText || !modalConfirm || !bulkForm || !bulkActionInput) {
            return;
        }

        const modal = (typeof getModalInstance === 'function')
            ? getModalInstance(modalEl)
            : (typeof window.bootstrap !== 'undefined' && typeof window.bootstrap.Modal === 'function')
                ? new window.bootstrap.Modal(modalEl)
                : null;

        function resetActionInputs() {
            if (banReasonGroup) {
                banReasonGroup.classList.add('d-none');
            }
            if (banReasonInput) {
                banReasonInput.value = '';
                banReasonInput.required = false;
                banReasonInput.disabled = true;
                banReasonInput.setCustomValidity('');
            }
            if (consultNotesGroup) {
                consultNotesGroup.classList.add('d-none');
            }
            if (consultNotesInput) {
                consultNotesInput.value = '';
                consultNotesInput.required = false;
                consultNotesInput.disabled = true;
            }
        }

        if (banReasonInput) {
            banReasonInput.addEventListener('input', function() {
                banReasonInput.setCustomValidity('');
            });
        }

        bulkForm.addEventListener('submit', function(event) {
            if (bulkActionInput.value === 'ban' && banReasonInput) {
                if (banReasonInput.value.trim() === '') {
                    event.preventDefault();
                    banReasonInput.setCustomValidity(banReasonRequiredMsg);
                    banReasonInput.reportValidity();
                    banReasonInput.focus();
                } else {
                    banReasonInput.setCustomValidity('');
                }
            }
        });

        document.querySelectorAll('.pending-action-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                const pane = btn.closest('.tab-pane') || document.getElementById('pendingRegistrationsCard');
                document.querySelectorAll('#pendingRegistrationsCard .tab-pane').forEach(function(otherPane) {
                    if (otherPane !== pane) {
                        otherPane.querySelectorAll('.pending-reg-check').forEach(function(c) { c.checked = false; });
                    }
                });

                const count = pane ? pane.querySelectorAll('.pending-reg-check:checked').length : document.querySelectorAll('.pending-reg-check:checked').length;
                if (count === 0) {
                    alert('<?= esc(lang('Dashboard.pleaseSelectAtLeastOne'), 'js') ?>');
                    return;
                }

                const action = btn.dataset.action || '';
                const title = btn.dataset.title || '';
                const template = btn.dataset.template || '';
                const colorMap = { approve: 'success', dismiss: 'secondary', ban: 'warning', delete: 'danger', escalate: 'info' };
                const color = colorMap[action] || 'secondary';

                resetActionInputs();

                if (action === 'ban' && banReasonGroup && banReasonInput) {
                    banReasonGroup.classList.remove('d-none');
                    banReasonInput.disabled = false;
                    banReasonInput.required = true;
                } else if (action === 'escalate' && consultNotesGroup && consultNotesInput) {
                    consultNotesGroup.classList.remove('d-none');
                    consultNotesInput.disabled = false;
                    consultNotesInput.required = false;
                }

                if (modalTitle) {
                    modalTitle.textContent = title;
                }
                if (modalText) {
                    modalText.textContent = template.replace('{0}', String(count));
                }
                if (bulkActionInput) {
                    bulkActionInput.value = action;
                }

                // Match the confirm button color to the action
                modalConfirm.className = 'btn btn-' + color;
                if (modal) {
                    modal.show();
                } else if (typeof Swal !== 'undefined') {
                    const swalOpts = {
                        title: title,
                        text: template.replace('{0}', String(count)),
                        icon: 'question',
                        showCancelButton: true,
                        confirmButtonText: title,
                        cancelButtonText: '<?= esc(lang('App.cancel'), 'js') ?>',
                        confirmButtonColor: getSwalColor(color)
                    };
                    if (action === 'ban') {
                        swalOpts.input = 'textarea';
                        swalOpts.inputLabel = '<?= esc(lang('Dashboard.banReasonLabel'), 'js') ?>';
                        swalOpts.inputValidator = function(value) {
                            return (!value || value.trim() === '') ? banReasonRequiredMsg : null;
                        };
                    } else if (action === 'escalate') {
                        swalOpts.input = 'textarea';
                        swalOpts.inputLabel = '<?= esc(lang('Dashboard.consultNotesLabel'), 'js') ?>';
                    }
                    Swal.fire(swalOpts).then(function(result) {
                        if (result.isConfirmed) {
                            if (action === 'ban' && banReasonInput) {
                                banReasonInput.disabled = false;
                                banReasonInput.value = (result.value || '').trim();
                            } else if (action === 'escalate' && consultNotesInput) {
                                consultNotesInput.disabled = false;
                                consultNotesInput.value = (result.value || '').trim();
                            }
                            bulkForm.submit();
                        }
                    });
                } else if (action === 'ban') {
                    const reason = window.prompt(banReasonRequiredMsg);
                    if (reason !== null && reason.trim() !== '') {
                        if (banReasonInput) {
                            banReasonInput.disabled = false;
                            banReasonInput.value = reason.trim();
                        }
                        bulkForm.submit();
                    }
                } else if (confirm(template.replace('{0}', String(count)))) {
                    bulkForm.submit();
                }
            });
        });

        function getSwalColor(color) {
            const colors = {
                success: '#198754',
                warning: '#ffc107',
                danger: '#dc3545',
                info: '#0dcaf0',
                secondary: '#6c757d'
            };
            return colors[color] || '#6c757d';
        }
    })();
</script>
