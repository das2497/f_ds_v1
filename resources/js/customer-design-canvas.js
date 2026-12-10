/* Customer-facing print design studio — a shopper designs their own
 * artwork for a customizable product in the full-screen studio
 * (design-studio.js, 'customer' mode). "Add to Cart" then exports every
 * placement that has content, uploads each to
 * App\Http\Controllers\CustomerDesignController::saveDesign(), and bundles
 * the results into the `design_data` hidden field CartController::store()
 * reads. Nothing is persisted until the product is actually added to the
 * cart. The admin product editor (admin-design-canvas.js) uses the same
 * studio in 'admin' mode.
 *
 * Where Printful has mockup templates for the selected variant, the
 * studio shows a live preview of the design on the product, and the
 * summary tiles on the page show the same mockups.
 */
import { buildMockupElement, DesignStudio } from './design-studio.js';

document.addEventListener('DOMContentLoaded', function () {
    var app = document.querySelector('.js-customer-design-app');
    var modal = document.getElementById('customerDesignStudio');
    var form = document.getElementById('addToCartForm');
    var designInput = document.getElementById('designDataInput');
    if (!app || !modal || !form || !designInput) {
        return;
    }

    // The studio's inputs must not live inside the add-to-cart form (Enter
    // in one would submit it), so the modal is moved out to <body>.
    document.body.appendChild(modal);

    var saveUrl = app.dataset.saveUrl;
    var csrfToken = document.querySelector('meta[name="csrf-token"]').content;
    var statusEl = app.querySelector('.js-customer-design-status');
    var previewsEl = app.querySelector('.js-design-previews');
    var openLabel = app.querySelector('.js-design-open-label');
    var variantInput = document.getElementById('selectedVariantId');
    var studio = null;
    var ready = false;
    var lastPreviews = {};

    function selectedVariantId() {
        return variantInput ? variantInput.value : null;
    }

    // Colour/size changes swap the mockup template (e.g. black vs white tee).
    document.addEventListener('custom-print:variant-selected', function () {
        if (!studio) {
            return;
        }
        studio.refreshLivePreview();
        renderTiles();
    });

    modal.addEventListener('shown.bs.modal', function () {
        if (studio) {
            studio.fitZoom();
            return;
        }
        var root = modal.querySelector('.js-design-studio');
        var configEl = modal.querySelector('.js-design-config');
        studio = new DesignStudio(root, configEl ? JSON.parse(configEl.textContent) : {}, {
            mode: 'customer',
            title: root.dataset.title,
            uploadUrl: root.dataset.uploadUrl,
            referenceImage: root.dataset.referenceImage || null,
            csrfToken: csrfToken,
            getVariantId: selectedVariantId,
            onClose: closeStudio,
            onDone: closeStudio,
        });
    });

    modal.addEventListener('hidden.bs.modal', function () {
        if (studio) {
            refreshPreviews();
        }
    });

    function closeStudio() {
        window.bootstrap.Modal.getOrCreateInstance(modal).hide();
    }

    function refreshPreviews() {
        studio.previews(600).then(function (previews) {
            lastPreviews = previews;
            renderTiles();
        });
    }

    function renderTiles() {
        var keys = Object.keys(lastPreviews);
        previewsEl.innerHTML = '';
        keys.forEach(function (key) {
            var template = studio.templateFor(key, selectedVariantId());
            var spec = studio.placements[key] || { width: 1, height: 1 };
            var tile = document.createElement('div');
            if (template) {
                tile.className = 'ds-summary__preview ds-summary__preview--mockup';
                tile.appendChild(buildMockupElement(template, lastPreviews[key], spec.width / spec.height));
            } else {
                tile.className = 'ds-summary__preview';
                var art = document.createElement('img');
                art.src = lastPreviews[key];
                art.alt = key + ' design preview';
                tile.appendChild(art);
            }
            var label = document.createElement('span');
            label.textContent = studio.placementLabel(key);
            tile.appendChild(label);
            previewsEl.appendChild(tile);
        });
        previewsEl.style.display = keys.length ? '' : 'none';
        openLabel.textContent = keys.length ? 'Edit design' : 'Start designing';
        if (keys.length) {
            setStatus('', false);
        }
    }

    form.addEventListener('submit', function (event) {
        if (ready) {
            return;
        }
        event.preventDefault();

        if (!studio) {
            setStatus('Create your design first — tap “Start designing”.', true);
            return;
        }

        setStatus('Saving your design…', false);
        toggleSubmitButtons(true);

        studio.exportPlacements()
            .then(function (exported) {
                var placements = Object.keys(exported);
                if (placements.length === 0) {
                    throw new Error('Add some text or artwork to the design before adding it to your cart.');
                }
                return Promise.all(placements.map(function (placement) {
                    return saveOnePlacement(placement, exported[placement]);
                }));
            })
            .then(function (results) {
                var designData = {};
                results.forEach(function (result) {
                    designData[result.placement] = result.entry;
                });
                designInput.value = JSON.stringify(designData);
                ready = true;
                form.requestSubmit ? form.requestSubmit(event.submitter) : form.submit();
            })
            .catch(function (error) {
                setStatus(error && error.message ? error.message : 'Could not save your design — try again.', true);
                toggleSubmitButtons(false);
            });
    });

    function saveOnePlacement(placement, exported) {
        return fetch(saveUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify(Object.assign({ placement: placement }, exported)),
        })
            .then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (data) {
                    if (!response.ok) {
                        throw new Error('Could not save your design: ' + ((data && data.message) || ('HTTP ' + response.status)));
                    }
                    return data;
                });
            })
            .then(function (data) {
                return {
                    placement: placement,
                    entry: {
                        print_file_url: data.print_file_url,
                        canvas_json: JSON.parse(exported.canvas_json),
                        width: exported.width,
                        height: exported.height,
                    },
                };
            });
    }

    function toggleSubmitButtons(disabled) {
        form.querySelectorAll('button[type="submit"]').forEach(function (button) {
            button.disabled = disabled;
        });
        document.querySelectorAll('button[form="addToCartForm"][type="submit"]').forEach(function (button) {
            button.disabled = disabled;
        });
    }

    function setStatus(message, isError) {
        statusEl.textContent = message;
        statusEl.className = 'small mt-2 mb-0 js-customer-design-status ' + (isError ? 'text-danger' : 'text-muted-slate');
    }
});
