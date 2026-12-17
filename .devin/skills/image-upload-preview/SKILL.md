---
name: image-upload-preview
description: Implement or normalize in-place image upload previews in Bootstrap 5 forms using a single display container, d-none toggling, data-original-src restoration, and data-img-fallback="next".
triggers:
  - user
  - model
---

# Image Upload & In-Place Preview

Use this skill whenever adding, reviewing, or normalizing an image upload input (profile avatar, parish logo/banner, member photo, etc.) so the selected image previews **in-place** inside the primary image container instead of a duplicate preview box below the file input.

## 1. HTML Container Contract

Render both the `<img>` and the fallback placeholder `<div>` inside one display container, plus a `d-none` preview badge:

```php
<?php
$hasImage = trim((string) ($record['image'] ?? '')) !== '';
$currentImageUrl = $hasImage ? base_url('media/example/' . (int) ($record['id'] ?? 0)) : '';
?>
<div id="exampleImageDisplay">
    <img <?php if ($hasImage): ?>src="<?= esc($currentImageUrl, 'attr') ?>" <?php endif; ?>alt="<?= esc(lang('App.preview'), 'attr') ?>"
        class="img-thumbnail mb-2<?= $hasImage ? '' : ' d-none' ?>"
        id="currentExampleImage"
        data-original-src="<?= esc($currentImageUrl, 'attr') ?>"<?= $hasImage ? ' data-img-fallback="next"' : '' ?>>
    <div class="border bg-body-secondary rounded d-flex align-items-center justify-content-center mb-2 mx-auto<?= $hasImage ? ' d-none' : '' ?>"
        id="exampleImagePlaceholder">
        <i class="bi bi-image text-body-tertiary" aria-hidden="true"></i>
    </div>
    <small class="text-muted d-block mt-1 d-none" id="exampleImagePreviewBadge"><?= esc(lang('App.preview')) ?></small>
</div>
```

### Required Invariants
- **No bottom preview box:** Do not add `*_preview_box` or `*_preview_img` containers below `<input type="file">`.
- **Omit empty `src`:** When no existing image is stored, omit the `src` attribute completely (never `src=""`) and keep `d-none` on the `<img>`.
- **Conditional `data-img-fallback="next"`:** Only emit `data-img-fallback="next"` when `src` is present (handled by `public/assets/js/ui-delegates.js`).
- **Bootstrap `d-none` only:** Toggle visibility via `classList.add('d-none')` / `classList.remove('d-none')` — never `style.display` or `ui-hidden`.

## 2. CSP-Safe JavaScript Pattern

Place inside `<script {csp-script-nonce}>`:

```javascript
function bindInPlaceImagePreview(config) {
    const input = document.getElementById(config.inputId);
    const img = document.getElementById(config.imgId);
    const placeholder = document.getElementById(config.placeholderId);
    const previewBadge = document.getElementById(config.badgeId);
    const clearCheckbox = config.clearCheckboxId ? document.getElementById(config.clearCheckboxId) : null;

    if (!input || !img) {
        return;
    }

    const showPlaceholder = function() {
        img.removeAttribute('src');
        img.classList.add('d-none');
        if (placeholder) placeholder.classList.remove('d-none');
        if (previewBadge) previewBadge.classList.add('d-none');
    };

    const restoreOriginal = function() {
        const originalSrc = img.dataset.originalSrc || '';
        if (previewBadge) previewBadge.classList.add('d-none');
        if (originalSrc !== '' && !(clearCheckbox && clearCheckbox.checked)) {
            img.src = originalSrc;
            img.classList.remove('d-none');
            if (placeholder) placeholder.classList.add('d-none');
        } else {
            showPlaceholder();
        }
    };

    input.addEventListener('change', function(event) {
        const file = event.target && event.target.files ? event.target.files[0] : null;
        if (file) {
            const reader = new FileReader();
            reader.onload = function(e) {
                img.src = e.target.result;
                img.classList.remove('d-none');
                if (placeholder) placeholder.classList.add('d-none');
                if (previewBadge) previewBadge.classList.remove('d-none');
                if (clearCheckbox) clearCheckbox.checked = false;
            };
            reader.readAsDataURL(file);
        } else {
            restoreOriginal();
        }
    });

    if (clearCheckbox) {
        clearCheckbox.addEventListener('change', function() {
            if (clearCheckbox.checked) {
                input.value = '';
                showPlaceholder();
            } else {
                restoreOriginal();
            }
        });
    }
}
```

## 3. Canonical Implementations & Legacy Views

- **Canonical:**
  - `MemberPortal/Views/Profile/edit.php` (`#profilePictureDisplay`, `#currentPicture`, `#profilePicturePlaceholder`, `#profilePicturePreviewBadge`)
  - `Diocese/Views/Parishes/edit.php` (`#parishLogoDisplay` + `#parishBannerDisplay`)
- **Legacy views to normalize when touched:**
  - `Clergy/Views/Members/create.php`
  - `Clergy/Views/Members/edit.php`

## 4. Verification Checklist

1. Empty-image state: `<img>` has `d-none`, no `src=`, no `data-img-fallback="next"`; placeholder is visible; preview badge has `d-none`.
2. Populated-image state: `<img>` has `src`, `data-original-src`, `data-img-fallback="next"`, and no `d-none`; placeholder has `d-none`.
3. No secondary `*_preview_box` / `*_preview_img` elements and no `style.display` toggles.
4. See `tests/unit/ProfileEditUiTest.php` and `tests/unit/ParishEditImagePreviewUiTest.php` for reference assertions.
