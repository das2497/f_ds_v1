/* Printful product design canvas (Admin) — place text/images on a print
 * placement and save the result as the artwork Printful prints when a
 * customer orders that variant. See
 * app/Http/Controllers/Admin/ProductDesignController.php for the save
 * endpoint and app/Services/Vendor/PrintfulService.php for how the saved
 * `print_file_url` later reaches Printful's order API.
 *
 * Each variant row gets its own modal with its own canvas instance, and a
 * product can have dozens of variants — canvases are only ever built the
 * first time their modal is opened (Bootstrap's `shown.bs.modal`), not
 * upfront for every row on page load.
 *
 * The canvas mechanics themselves (placements, toolbar, Fabric.js wiring,
 * export) live in design-canvas-core.js, shared with the customer-facing
 * canvas on the storefront (customer-design-canvas.js) — only this admin
 * save behavior (PUT straight to the variant/candidate, one placement at a
 * time) is specific to this file.
 */
import { buildCanvasApp, exportPlacement } from './design-canvas-core.js';

document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.js-design-canvas-modal').forEach(function (modal) {
        modal.addEventListener('shown.bs.modal', function () {
            if (modal.dataset.designInitialized) {
                return;
            }
            modal.dataset.designInitialized = '1';
            initDesignApp(modal.querySelector('.js-design-canvas-app'));
        });
    });
});

function initDesignApp(app) {
    var saveUrl = app.dataset.saveUrl;
    var uploadUrl = app.dataset.uploadUrl;
    var extraFields = {};
    try {
        extraFields = JSON.parse(app.dataset.extraFields || '{}');
    } catch (e) {
        extraFields = {};
    }
    var csrfToken = document.querySelector('meta[name="csrf-token"]').content;
    var entries = buildCanvasApp(app, uploadUrl, csrfToken);

    app.querySelectorAll('.js-design-panel').forEach(function (panel) {
        panel.querySelector('.js-design-save').addEventListener('click', function () {
            saveDesign(panel, entries[panel.dataset.placement], saveUrl, extraFields, csrfToken);
        });
    });
}

function saveDesign(panel, entry, saveUrl, extraFields, csrfToken) {
    var placement = panel.dataset.placement;
    var statusEl = panel.querySelector('.js-design-status');
    var thumbEl = panel.querySelector('.js-design-saved-thumb');
    var saveBtn = panel.querySelector('.js-design-save');

    statusEl.textContent = 'Saving…';
    statusEl.className = 'small text-muted-slate js-design-status';
    saveBtn.disabled = true;

    var exported;
    try {
        exported = exportPlacement(entry);
    } catch (error) {
        statusEl.textContent = 'Could not export the design — reload and try again.';
        statusEl.className = 'small text-danger js-design-status';
        saveBtn.disabled = false;
        return;
    }

    var body = Object.assign({}, extraFields, { placement: placement }, exported);

    fetch(saveUrl, {
        method: 'PUT',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrfToken,
        },
        body: JSON.stringify(body),
    })
        .then(function (response) {
            if (!response.ok) {
                return response
                    .json()
                    .catch(function () { return {}; })
                    .then(function (data) {
                        throw new Error((data && data.message) || ('HTTP ' + response.status));
                    });
            }
            return response.json();
        })
        .then(function (data) {
            statusEl.textContent = 'Saved';
            statusEl.className = 'small text-success js-design-status';
            if (thumbEl) {
                thumbEl.src = data.print_file_url;
                thumbEl.style.display = '';
            }
        })
        .catch(function (error) {
            statusEl.textContent = 'Could not save: ' + (error && error.message ? error.message : 'try again.');
            statusEl.className = 'small text-danger js-design-status';
        })
        .finally(function () {
            saveBtn.disabled = false;
        });
}
