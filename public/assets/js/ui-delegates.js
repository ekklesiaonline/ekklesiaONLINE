/**
 * Shared CSP-safe delegated UI event handlers and CSSOM style hydrator.
 * Replaces inline onchange/onsubmit/onclick/onerror and style="..." attributes
 * across views so Content-Security-Policy can enforce `script-src-attr 'none'`
 * and `style-src-attr 'none'`.
 */
(function () {
    'use strict';

    var HEX_COLOR_RE = /^#[0-9a-fA-F]{3,8}$/;

    function isValidHexColor(val) {
        return typeof val === 'string' && HEX_COLOR_RE.test(val.trim());
    }

    function hydrateDynamicStyles(root) {
        var scope = root && root.querySelectorAll ? root : document;
        if (!scope || !scope.querySelectorAll) {
            return;
        }

        var selector = '[data-progress-width],[data-bg-color],[data-text-color],[data-border-color],[data-css-var-event-color],[data-css-var-agenda-color]';
        var nodes = scope.querySelectorAll(selector);
        for (var i = 0; i < nodes.length; i++) {
            var el = nodes[i];
            if (!el || !el.style || !el.dataset) {
                continue;
            }

            if (el.dataset.progressWidth !== undefined) {
                var rawWidth = String(el.dataset.progressWidth);
                if (/^\s*\d+(?:\.\d+)?\s*$/.test(rawWidth)) {
                    var num = parseFloat(rawWidth);
                    if (Number.isFinite(num)) {
                        var clamped = Math.max(0, Math.min(100, num));
                        el.style.width = clamped + '%';
                    }
                }
            }

            if (isValidHexColor(el.dataset.bgColor)) {
                el.style.backgroundColor = el.dataset.bgColor.trim();
            }

            if (isValidHexColor(el.dataset.textColor)) {
                el.style.color = el.dataset.textColor.trim();
            }

            if (isValidHexColor(el.dataset.borderColor)) {
                var borderHex = el.dataset.borderColor.trim();
                if (el.dataset.borderImportant === '1' && typeof el.style.setProperty === 'function') {
                    el.style.setProperty('border-color', borderHex, 'important');
                } else {
                    el.style.borderColor = borderHex;
                }
            }

            if (isValidHexColor(el.dataset.cssVarEventColor) && typeof el.style.setProperty === 'function') {
                el.style.setProperty('--event-color', el.dataset.cssVarEventColor.trim());
            }

            if (isValidHexColor(el.dataset.cssVarAgendaColor) && typeof el.style.setProperty === 'function') {
                el.style.setProperty('--agenda-color', el.dataset.cssVarAgendaColor.trim());
            }
        }
    }

    if (typeof window !== 'undefined') {
        window.hydrateDynamicStyles = hydrateDynamicStyles;
    }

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
        hydrateDynamicStyles(document);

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
