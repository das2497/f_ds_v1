/* Shared Fabric.js print-design canvas, used by both the admin design
 * canvas (admin-design-canvas.js — pre-made catalog designs) and the
 * customer-facing one (customer-design-canvas.js — a shopper's own
 * customization). Everything placement-agnostic lives here: building the
 * canvases, the tab switcher, and the text/image/delete/clear toolbar.
 * What differs between the two callers — when a canvas is initialized, and
 * what "Save"/"Add to Cart" actually does with the exported design — stays
 * in each caller's own file.
 */
import * as fabric from 'fabric';

export var DISPLAY_WIDTH = 420;

/**
 * Builds one Fabric canvas per `.js-design-panel` inside `app`, wires the
 * placement tabs, and wires each panel's add-text/add-image/delete/clear
 * buttons. Returns `{ placement: { canvas, spec, scale } }` so the caller
 * can wire its own "save" action per panel.
 */
export function buildCanvasApp(app, uploadUrl, csrfToken) {
    var configEl = app.querySelector('.js-design-config');
    var config = configEl ? JSON.parse(configEl.textContent) : { placements: {}, existingDesign: {} };
    var entries = {};

    // Measured off `app` itself (always on-screen) rather than a
    // `.js-design-panel`/`.design-canvas-wrap` — only the first placement
    // panel is visible at build time (the rest start `display:none` for the
    // tab switcher), so measuring any of them directly would read 0 for
    // every placement but the first. On the admin modal this comes out to
    // DISPLAY_WIDTH same as before (the modal is comfortably wider); on the
    // narrower storefront card it shrinks the canvas to fit instead of
    // overflowing the page on a phone.
    var displayWidth = Math.min(DISPLAY_WIDTH, Math.max(200, app.clientWidth - 32));

    app.querySelectorAll('.js-design-panel').forEach(function (panel) {
        var placement = panel.dataset.placement;
        var spec = config.placements[placement] || { width: 1800, height: 2400 };
        var scale = displayWidth / spec.width;
        var displayHeight = Math.round(spec.height * scale);

        var canvas = new fabric.Canvas(panel.querySelector('.js-design-canvas'), {
            width: displayWidth,
            height: displayHeight,
        });
        canvas.setZoom(scale);

        var existing = config.existingDesign[placement];
        if (existing && existing.canvas_json) {
            canvas.loadFromJSON(existing.canvas_json, function () {
                canvas.renderAll();
            });
        }

        entries[placement] = { canvas: canvas, spec: spec, scale: scale };
    });

    wireTabs(app);

    app.querySelectorAll('.js-design-panel').forEach(function (panel) {
        wirePanel(panel, entries[panel.dataset.placement], uploadUrl, csrfToken);
    });

    return entries;
}

function wireTabs(app) {
    var tabs = app.querySelectorAll('.js-design-tab');
    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
            var placement = tab.dataset.placement;
            tabs.forEach(function (t) { t.classList.toggle('active', t === tab); });
            app.querySelectorAll('.js-design-panel').forEach(function (panel) {
                panel.style.display = panel.dataset.placement === placement ? '' : 'none';
            });
        });
    });
}

function wirePanel(panel, entry, uploadUrl, csrfToken) {
    var canvas = entry.canvas;

    panel.querySelector('.js-design-add-text').addEventListener('click', function () {
        var fontFamily = panel.querySelector('.js-design-font').value;
        var fontSize = parseInt(panel.querySelector('.js-design-font-size').value, 10) || 48;
        var color = panel.querySelector('.js-design-color').value;

        var text = new fabric.IText('Your text', {
            left: Math.round(entry.spec.width * 0.25),
            top: Math.round(entry.spec.height * 0.25),
            fontFamily: fontFamily,
            fontSize: fontSize,
            fill: color,
        });

        canvas.add(text);
        canvas.setActiveObject(text);
        canvas.renderAll();
    });

    panel.querySelector('.js-design-add-image').addEventListener('change', function (event) {
        var input = event.target;
        var file = input.files[0];
        if (!file) {
            return;
        }

        // Uploaded first and added to the canvas by URL — never as a data
        // URI. Fabric serializes an image layer's `src` verbatim into
        // canvas_json on every save; embedding the raw file there bloats
        // the saved design by the image's full size for no reason (it's
        // already captured separately in the flattened print file export).
        var label = input.closest('label');
        input.disabled = true;
        if (label) {
            label.classList.add('disabled');
        }

        var formData = new FormData();
        formData.append('image', file);

        fetch(uploadUrl, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': csrfToken, Accept: 'application/json' },
            body: formData,
        })
            .then(function (response) {
                if (!response.ok) {
                    // Surface the server's actual reason (e.g. Laravel's
                    // validation message for an oversized or wrong-type
                    // file) instead of a generic failure — "try again"
                    // alone told nothing when the real cause was "max
                    // 10MB" or an unsupported format.
                    return response
                        .json()
                        .catch(function () { return {}; })
                        .then(function (data) {
                            var detail = (data && data.errors && data.errors.image && data.errors.image[0])
                                || (data && data.message)
                                || ('HTTP ' + response.status);
                            throw new Error(detail);
                        });
                }
                return response.json();
            })
            .then(function (data) {
                // No crossOrigin option — these assets are always served by
                // this same app (never a separate CDN/S3 origin), and
                // setting crossOrigin without the server actually sending
                // CORS headers makes the browser refuse to load the image
                // at all. It also breaks the moment the page's own host
                // doesn't byte-for-byte match APP_URL's host (e.g. opened
                // via 127.0.0.1 while APP_URL is "localhost" — same
                // machine, different origin as far as the browser is
                // concerned).
                return fabric.FabricImage.fromURL(data.url);
            })
            .then(function (image) {
                var maxWidth = entry.spec.width * 0.8;
                if (image.width > maxWidth) {
                    image.scale(maxWidth / image.width);
                }

                image.set({
                    left: Math.round(entry.spec.width * 0.25),
                    top: Math.round(entry.spec.height * 0.25),
                });

                canvas.add(image);
                canvas.setActiveObject(image);
                canvas.renderAll();
            })
            .catch(function (error) {
                alert('Could not upload that image: ' + (error && error.message ? error.message : 'try again.'));
            })
            .finally(function () {
                input.disabled = false;
                if (label) {
                    label.classList.remove('disabled');
                }
                input.value = '';
            });
    });

    panel.querySelector('.js-design-delete').addEventListener('click', function () {
        canvas.getActiveObjects().forEach(function (object) { canvas.remove(object); });
        canvas.discardActiveObject();
        canvas.renderAll();
    });

    panel.querySelector('.js-design-clear').addEventListener('click', function () {
        if (canvas.getObjects().length && !confirm("Clear this placement's design?")) {
            return;
        }
        canvas.clear();
    });
}

/**
 * Flattens one placement's canvas into the shape every save endpoint
 * (Admin\ProductDesignController, CustomerDesignController) expects.
 * Throws synchronously if the canvas was ever tainted by a cross-origin
 * image — callers should catch this and show a real error instead of
 * hanging.
 */
export function exportPlacement(entry) {
    // Objects are positioned in full print-resolution coordinates (zoom
    // only shrinks how they're displayed on screen), so exporting with
    // multiplier = 1 / zoom renders back out at the real print-area size
    // instead of the small on-screen canvas size.
    var dataUrl = entry.canvas.toDataURL({ format: 'png', multiplier: 1 / entry.canvas.getZoom() });

    return {
        canvas_json: JSON.stringify(entry.canvas.toJSON()),
        print_file_data: dataUrl,
        width: entry.spec.width,
        height: entry.spec.height,
    };
}

export function hasContent(entry) {
    return entry.canvas.getObjects().length > 0;
}
