/* Customer-facing print design canvas — a shopper places their own text/
 * images on a customizable product's print placements, then "Add to Cart"
 * exports every placement, uploads each to
 * App\Http\Controllers\CustomerDesignController::saveDesign(), and bundles
 * the results into the `design_data` hidden field CartController::store()
 * reads. Unlike the admin canvas (admin-design-canvas.js), there's no
 * per-placement "Save" button here and nothing is persisted to a row until
 * the whole product is actually added to the cart — see
 * design-canvas-core.js for the canvas mechanics shared with the admin
 * version.
 */
import { buildCanvasApp, exportPlacement, hasContent } from './design-canvas-core.js';

document.addEventListener('DOMContentLoaded', function () {
    var app = document.querySelector('.js-customer-design-app');
    if (!app) {
        return;
    }

    var saveUrl = app.dataset.saveUrl;
    var uploadUrl = app.dataset.uploadUrl;
    var csrfToken = document.querySelector('meta[name="csrf-token"]').content;
    var entries = buildCanvasApp(app, uploadUrl, csrfToken);

    var form = document.getElementById('addToCartForm');
    var designInput = document.getElementById('designDataInput');
    var statusEl = app.querySelector('.js-customer-design-status');
    if (!form || !designInput) {
        return;
    }

    var ready = false;

    form.addEventListener('submit', function (event) {
        if (ready) {
            return;
        }
        event.preventDefault();

        var placements = Object.keys(entries).filter(function (placement) {
            return hasContent(entries[placement]);
        });

        if (placements.length === 0) {
            setStatus('Add some text or artwork to the design before adding it to your cart.', true);
            return;
        }

        setStatus('Saving your design…', false);
        toggleSubmitButtons(true);

        Promise.all(placements.map(function (placement) {
            return saveOnePlacement(placement, entries[placement], saveUrl, csrfToken);
        }))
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
                setStatus('Could not save your design: ' + (error && error.message ? error.message : 'try again.'), true);
                toggleSubmitButtons(false);
            });
    });

    function toggleSubmitButtons(disabled) {
        document.querySelectorAll('button[form="addToCartForm"][type="submit"]').forEach(function (button) {
            button.disabled = disabled;
        });
    }

    function setStatus(message, isError) {
        if (!statusEl) {
            return;
        }
        statusEl.textContent = message;
        statusEl.className = 'small mt-2 js-customer-design-status ' + (isError ? 'text-danger' : 'text-muted-slate');
    }
});

function saveOnePlacement(placement, entry, saveUrl, csrfToken) {
    var exported;
    try {
        exported = exportPlacement(entry);
    } catch (error) {
        return Promise.reject(new Error('Could not export the "' + placement + '" design — reload and try again.'));
    }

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
