/**
 * Shared CSP-safe delegated UI event handlers.
 * Replaces inline onchange/onsubmit/onclick/onerror attributes across views so
 * Content-Security-Policy can enforce `script-src-attr 'none'`.
 */
(function () {
    'use strict';

    function applyImgFallback(img) {
        if (!img) {
            return;
        }
        var mode = img.dataset.imgFallback;
        var targetId = img.dataset.imgFallbackId;
        if (!mode && !targetId) {
            return;
        }

        img.classList.add('d-none');

        if (mode === 'next' && img.nextElementSibling) {
            img.nextElementSibling.classList.remove('d-none');
        } else if (targetId) {
            var fb = document.getElementById(targetId);
            if (fb) {
                fb.classList.remove('d-none');
            }
        }
    }

    document.addEventListener('error', function (e) {
        if (e.target && e.target.tagName === 'IMG') {
            applyImgFallback(e.target);
        }
    }, true);

    document.addEventListener('DOMContentLoaded', function () {
        var imgs = document.querySelectorAll('img[data-img-fallback], img[data-img-fallback-id]');
        for (var i = 0; i < imgs.length; i++) {
            var img = imgs[i];
            if (img.complete && img.naturalWidth === 0) {
                applyImgFallback(img);
            }
        }
    });

    document.addEventListener('change', function (e) {
        var autoEl = e.target && e.target.closest ? e.target.closest('[data-auto-submit]') : null;
        if (autoEl && autoEl.form) {
            autoEl.form.submit();
            return;
        }

        var checkAllEl = e.target && e.target.closest ? e.target.closest('[data-check-all-target]') : null;
        if (checkAllEl) {
            var selector = checkAllEl.getAttribute('data-check-all-target');
            if (selector) {
                var boxes = document.querySelectorAll(selector);
                for (var i = 0; i < boxes.length; i++) {
                    boxes[i].checked = !!checkAllEl.checked;
                }
            }
        }
    });

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.getAttribute) {
            return;
        }
        var msg = form.getAttribute('data-confirm');
        if (msg !== null && msg !== '') {
            if (!window.confirm(msg)) {
                e.preventDefault();
                e.stopImmediatePropagation();
            }
        }
    });

    document.addEventListener('click', function (e) {
        var confirmEl = e.target && e.target.closest ? e.target.closest('button[type="submit"][data-confirm]:not([data-modal])') : null;
        if (confirmEl) {
            var msg = confirmEl.getAttribute('data-confirm');
            if (msg !== null && msg !== '' && !window.confirm(msg)) {
                e.preventDefault();
                e.stopImmediatePropagation();
                return;
            }
        }

        var printEl = e.target && e.target.closest ? e.target.closest('[data-action="print"]') : null;
        if (printEl) {
            e.preventDefault();
            window.print();
        }
    });
}());
