/* Printful product design studio (Admin) — opens a full-screen editor for
 * one variant's print artwork and saves it as the file Printful prints.
 * See app/Http/Controllers/Admin/ProductDesignController.php for the save
 * endpoint and app/Services/Vendor/PrintfulService.php for how the saved
 * `print_file_url` reaches Printful's order API.
 *
 * Each variant row has its own (tiny) modal; the editor itself is only
 * built the first time that modal is opened, since a product can have
 * dozens of variants. The editor lives in design-studio.js. The customer
 * storefront canvas (customer-design-canvas.js) is separate and unchanged.
 */
import { DesignStudio } from './design-studio.js';

document.addEventListener('DOMContentLoaded', function () {
    var csrfToken = document.querySelector('meta[name="csrf-token"]').content;

    document.querySelectorAll('.js-design-canvas-modal').forEach(function (modal) {
        var studio = null;

        modal.addEventListener('shown.bs.modal', function () {
            if (studio) {
                studio.fitZoom();
                return;
            }

            var root = modal.querySelector('.js-design-studio');
            var configEl = modal.querySelector('.js-design-config');
            var extraFields = {};
            try {
                extraFields = JSON.parse(root.dataset.extraFields || '{}');
            } catch (e) {
                extraFields = {};
            }

            studio = new DesignStudio(root, configEl ? JSON.parse(configEl.textContent) : {}, {
                title: root.dataset.title,
                saveUrl: root.dataset.saveUrl,
                uploadUrl: root.dataset.uploadUrl,
                referenceImage: root.dataset.referenceImage || null,
                extraFields: extraFields,
                mockupUrl: root.dataset.mockupUrl || null,
                mockupStatusUrl: root.dataset.mockupStatusUrl || null,
                mockupImageUrl: root.dataset.mockupImageUrl || null,
                csrfToken: csrfToken,
                onClose: function () {
                    window.bootstrap.Modal.getOrCreateInstance(modal).hide();
                },
                onSaved: function () {
                    var trigger = document.querySelector('[data-bs-target="#' + modal.id + '"]');
                    if (trigger) {
                        trigger.classList.remove('btn-outline-secondary');
                        trigger.classList.add('btn-outline-success');
                        trigger.innerHTML = '<i class="bi bi-check2-circle"></i> Design';
                    }
                },
            });
        });

        // The studio keeps unsaved edits per placement; closing would lose them.
        modal.addEventListener('hide.bs.modal', function (event) {
            if (studio && studio.isDirty() && !confirm('You have unsaved design changes. Close without saving?')) {
                event.preventDefault();
            }
        });
    });
});
