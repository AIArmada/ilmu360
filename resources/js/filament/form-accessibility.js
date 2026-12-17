(() => {
    let generatedFieldIndex = 0;
    const fieldWrapperSelector = '.fi-fo-field-wrp, [data-field-wrapper], .fi-fo-field, .fi-sc-component, .filepond--root';
    const standardControlSelector = 'input:not([type="hidden"]), select, textarea, button.fi-select-input-btn, button[aria-haspopup], [contenteditable="true"]';
    const relaxedControlSelector = `${standardControlSelector}, button, [role="textbox"], [role="combobox"]`;

    const slugify = (value, fallback = 'field') => {
        const slug = String(value ?? '')
            .toLowerCase()
            .trim()
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '');

        return slug || fallback;
    };

    const nextGeneratedValue = (seed, fallback = 'field') => {
        generatedFieldIndex += 1;

        return `${slugify(seed, fallback)}-${generatedFieldIndex}`;
    };

    const ensureControlIdentity = (root) => {
        root.querySelectorAll('input, select, textarea').forEach((control) => {
            if (control instanceof HTMLInputElement && control.type === 'hidden') {
                return;
            }

            if (!control.name) {
                control.name = nextGeneratedValue(
                    control.id || control.getAttribute('aria-label') || control.getAttribute('placeholder') || control.tagName,
                    'control',
                );
            }

            if (!control.id) {
                control.id = nextGeneratedValue(control.name || control.getAttribute('aria-label'), 'control');
            }
        });
    };

    const getFieldWrapper = (label) => label.closest(fieldWrapperSelector);

    const getPreferredCandidate = (label, fieldWrapper, includeButtons = false) => {
        const nestedCandidate = label.querySelector(includeButtons ? relaxedControlSelector : standardControlSelector);

        if (nestedCandidate instanceof HTMLElement) {
            return nestedCandidate;
        }

        if (label.closest('.filepond--drop-label')) {
            const fileUploadRoot = label.closest('.fi-fo-file-upload, .filepond--root') ?? fieldWrapper?.querySelector('.fi-fo-file-upload, .filepond--root');
            const fileInput = fileUploadRoot?.querySelector('.filepond--browser');

            if (fileInput instanceof HTMLElement) {
                return fileInput;
            }
        }

        return fieldWrapper?.querySelector(includeButtons ? relaxedControlSelector : standardControlSelector) ?? null;
    };

    const repairLabels = (root) => {
        root.querySelectorAll('label[for]').forEach((label) => {
            const targetId = label.getAttribute('for');
            const fieldWrapper = getFieldWrapper(label);
            const candidate = getPreferredCandidate(label, fieldWrapper);
            const target = targetId ? document.getElementById(targetId) : null;

            if (!targetId) {
                return;
            }

            if (candidate instanceof HTMLInputElement && candidate.type === 'file' && target !== candidate) {
                if (!candidate.id) {
                    candidate.id = targetId || nextGeneratedValue(label.textContent, 'control');
                }

                label.setAttribute('for', candidate.id);
                label.id ||= nextGeneratedValue(label.textContent, 'label');
                candidate.setAttribute('aria-labelledby', label.id);

                return;
            }

            if (target) {
                return;
            }

            if (!candidate) {
                label.removeAttribute('for');

                return;
            }

            if (!candidate.id) {
                candidate.id = targetId || nextGeneratedValue(label.textContent, 'control');
            }

            label.setAttribute('for', candidate.id);
        });

        root.querySelectorAll('label:not([for])').forEach((label) => {
            const fieldWrapper = getFieldWrapper(label);
            const candidate = getPreferredCandidate(label, fieldWrapper, true);

            if (!candidate) {
                return;
            }

            if (!candidate.id) {
                candidate.id = nextGeneratedValue(label.textContent, 'control');
            }

            if (!label.id) {
                label.id = nextGeneratedValue(label.textContent, 'label');
            }

            label.setAttribute('for', candidate.id);
            candidate.setAttribute('aria-labelledby', label.id);
        });
    };

    const localizeFilamentAccessibilityLabels = (root) => {
        if (!document.documentElement.lang.toLowerCase().startsWith('ms')) {
            return;
        }

        root.querySelectorAll('[aria-label="Clear selection"]').forEach((control) => {
            control.setAttribute('aria-label', 'Kosongkan pilihan');
        });

        root.querySelectorAll('[aria-label="Search"]').forEach((control) => {
            control.setAttribute('aria-label', 'Cari');
        });
    };

    const pendingRoots = new Set();
    let frame = null;

    const enqueueRoot = (root) => {
        if (!(root instanceof HTMLElement)) {
            return;
        }

        const wrapper = root.closest(fieldWrapperSelector);
        if (wrapper) {
            pendingRoots.add(wrapper);
        }

        root.querySelectorAll(fieldWrapperSelector).forEach((field) => pendingRoots.add(field));

        if (pendingRoots.size === 0 || frame !== null) {
            return;
        }

        frame = window.requestAnimationFrame(() => {
            frame = null;
            const roots = [...pendingRoots].filter((field) => field.isConnected);
            pendingRoots.clear();

            for (const field of roots) {
                if (roots.some((parent) => parent !== field && parent.contains(field))) {
                    continue;
                }

                ensureControlIdentity(field);
                repairLabels(field);
                localizeFilamentAccessibilityLabels(field);
            }
        });
    };

    const scheduleEnhancements = () => enqueueRoot(document.body);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', scheduleEnhancements, { once: true });
    } else {
        scheduleEnhancements();
    }

    document.addEventListener('livewire:navigated', scheduleEnhancements);

    const observer = new MutationObserver((mutations) => {
        for (const mutation of mutations) {
            if (mutation.target instanceof HTMLElement && mutation.target.closest(fieldWrapperSelector)) {
                enqueueRoot(mutation.target);
            }

            for (const node of mutation.addedNodes) {
                enqueueRoot(node);
            }
        }
    });

    observer.observe(document.documentElement, {
        childList: true,
        subtree: true,
    });
})();
