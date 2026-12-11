/* Admin design studio — a full-screen Printful-style editor for a
 * print-on-demand variant's artwork (built on Fabric.js 7).
 *
 * Coordinate model (unchanged from the original canvas, so saved designs
 * keep loading): every object is positioned in real print-file pixels
 * (e.g. 1800×2400 for a tee front); the on-screen canvas is just zoomed.
 * Exporting at multiplier 1 / zoom therefore produces the print file at
 * exactly the placement's print size — that PNG is what Printful prints.
 *
 * Two modes share this editor: 'admin' (product artwork, each placement
 * saved to the server by "Save design") and 'customer' (the Custom Prints
 * page: "Done" just closes it, and the page exports every placement via
 * exportPlacements() when the shopper adds to cart).
 *
 * Nothing drawn outside the Fabric canvas (product photo, print-area
 * outline, centre guides) is ever part of the export.
 */
import * as fabric from 'fabric';
import '../css/design-studio.css';

const CUSTOM_PROPS = ['name', 'locked'];
const HISTORY_LIMIT = 60;
const LOW_DPI = 150;

const FONTS = [
    'Arial', 'Helvetica', 'Georgia', 'Times New Roman', 'Courier New', 'Verdana', 'Trebuchet MS', 'Impact',
    'Anton', 'Bebas Neue', 'Lobster', 'Montserrat', 'Oswald', 'Pacifico', 'Permanent Marker', 'Playfair Display', 'Roboto',
];

const SWATCHES = ['#000000', '#FFFFFF', '#EF4444', '#F97316', '#FACC15', '#22C55E', '#14B8A6', '#3B82F6', '#6366F1', '#A855F7', '#EC4899', '#64748B'];

const PANELS = [
    { id: 'uploads', icon: 'bi-cloud-arrow-up', label: 'Uploads' },
    { id: 'text', icon: 'bi-fonts', label: 'Text' },
    { id: 'fill', icon: 'bi-paint-bucket', label: 'Fill' },
    { id: 'layers', icon: 'bi-layers', label: 'Layers' },
];

function el(html) {
    const template = document.createElement('template');
    template.innerHTML = html.trim();
    return template.content.firstElementChild;
}

function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

/**
 * Composites a mockup the way Printful's own templates describe it: the
 * product photo (`image_url`), with the design fitted inside the
 * template's print area, drawn under the photo when the photo is meant to
 * sit on top (`is_template_on_front`, e.g. fabric folds and shading) and
 * over it otherwise. Positioned in percentages so it scales to any box.
 * Plain <img> layers rather than a canvas, so Printful-hosted images need
 * no CORS headers.
 *
 * @param {object} template  one entry of PrintfulService::getMockupTemplates()
 * @param {string|null} designUrl  the placement's design as an image URL
 * @param {number} designAspect  the design's width / height (its print file's)
 */
export function buildMockupElement(template, designUrl, designAspect) {
    const pct = (value, total) => `${(value / total) * 100}%`;
    const root = el(`<div class="ds-mockup" style="aspect-ratio:${template.template_width} / ${template.template_height};${template.background_color ? `background:${escapeHtml(template.background_color)}` : ''}"></div>`);

    if (template.background_url) {
        root.appendChild(el(`<img class="ds-mockup__layer" src="${escapeHtml(template.background_url)}" alt="">`));
    }

    const photo = el(`<img class="ds-mockup__layer" src="${escapeHtml(template.image_url)}" alt="">`);
    let design = null;
    if (designUrl) {
        // Fit the print file inside the print area, centred — the print
        // file is the whole print area, so its aspect normally matches.
        const areaAspect = template.print_area_width / template.print_area_height;
        let width = template.print_area_width;
        let height = template.print_area_height;
        if (designAspect > areaAspect) {
            height = width / designAspect;
        } else {
            width = height * designAspect;
        }
        const left = template.print_area_left + (template.print_area_width - width) / 2;
        const top = template.print_area_top + (template.print_area_height - height) / 2;
        design = el(`<img class="ds-mockup__design" alt="" src="${escapeHtml(designUrl)}" style="left:${pct(left, template.template_width)};top:${pct(top, template.template_height)};width:${pct(width, template.template_width)};height:${pct(height, template.template_height)}">`);
    }

    if (template.is_template_on_front) {
        if (design) { root.appendChild(design); }
        root.appendChild(photo);
    } else {
        root.appendChild(photo);
        if (design) { root.appendChild(design); }
    }

    return root;
}

export class DesignStudio {
    constructor(root, config, options) {
        this.root = root;
        this.placements = config.placements || {};
        this.existing = config.existingDesign || {};
        this.options = options;
        this.mode = options.mode === 'customer' ? 'customer' : 'admin';
        this.mockup = config.mockup || { templates: {}, variants: {} };
        this.placementKeys = Object.keys(this.placements);
        this.state = {}; // placement => { json, history: [], future: [], dirty }
        this.uploads = [];
        this.current = null;
        this.userZoom = 1;
        this.restoring = false;
        this.activePanel = 'uploads';

        this.render();
        this.createCanvas();

        this.placementKeys.forEach((key) => {
            const saved = this.existing[key]?.canvas_json ?? null;
            this.state[key] = { json: saved, history: [], future: [], dirty: false, savedUrl: this.existing[key]?.print_file_url ?? null };
            this.collectUploads(saved);
        });

        this.switchPlacement(this.placementKeys[0]);
        this.bindKeyboard();
        window.addEventListener('resize', () => this.fitZoom());
    }

    /* ---------- layout ---------- */

    render() {
        const tabs = this.placementKeys.map((key) => `<button type="button" class="btn btn-sm js-ds-placement" data-placement="${key}">${escapeHtml(this.placementLabel(key))}</button>`).join('');
        const panels = this.options.mockupUrl ? [...PANELS, { id: 'mockup', icon: 'bi-image', label: 'Mockup' }] : PANELS;
        const rail = panels.map((p) => `<button type="button" class="ds-rail__btn js-ds-rail" data-panel="${p.id}"><i class="bi ${p.icon}"></i>${p.label}</button>`).join('');

        this.root.innerHTML = '';
        this.app = el(`
            <div class="ds-app">
                <div class="ds-header">
                    <i class="bi bi-brush text-accent"></i>
                    <div class="ds-header__title">${this.mode === 'customer' ? 'Design your own' : 'Design'} — ${escapeHtml(this.options.title)}</div>
                    <div class="btn-group ms-3">${tabs}</div>
                    <div class="ms-auto d-flex align-items-center gap-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary js-ds-undo" title="Undo (Ctrl+Z)"><i class="bi bi-arrow-counterclockwise"></i></button>
                        <button type="button" class="btn btn-sm btn-outline-secondary js-ds-redo" title="Redo (Ctrl+Y)"><i class="bi bi-arrow-clockwise"></i></button>
                        <span class="small js-ds-status ms-2"></span>
                        ${this.mode === 'customer' ? '<button type="button" class="btn btn-sm btn-accent js-ds-save"><i class="bi bi-check2"></i> Done</button>' : '<button type="button" class="btn btn-sm btn-accent js-ds-save"><i class="bi bi-cloud-check"></i> Save design</button>'}
                        <button type="button" class="btn-close ms-2 js-ds-close" aria-label="Close"></button>
                    </div>
                </div>
                <div class="ds-body">
                    <nav class="ds-rail">${rail}</nav>
                    <aside class="ds-panel js-ds-panel"></aside>
                    <section class="ds-main">
                        <div class="ds-toolbar js-ds-toolbar"></div>
                        <div class="ds-stage js-ds-stage">
                            <div class="ds-artboard js-ds-artboard">
                                ${this.options.referenceImage ? `<img class="ds-artboard__ref js-ds-ref js-design-reference" src="${escapeHtml(this.options.referenceImage)}" alt="" style="display:none">` : ''}
                                <canvas class="js-ds-canvas"></canvas>
                                <div class="ds-artboard__outline"></div>
                                <div class="ds-guide ds-guide--v js-ds-guide-v"></div>
                                <div class="ds-guide ds-guide--h js-ds-guide-h"></div>
                            </div>
                        </div>
                        <button type="button" class="ds-live-mini js-ds-live-mini" style="display:none" title="Preview on the product"></button>
                        <div class="ds-mockup-view js-ds-live-view" style="display:none">
                            <button type="button" class="btn btn-sm btn-light ds-mockup-view__close js-ds-live-close"><i class="bi bi-x-lg"></i> Back to editor</button>
                            <div class="ds-live-view__box js-ds-live-box"></div>
                        </div>
                        <div class="ds-mockup-view js-ds-mockup-view" style="display:none">
                            <button type="button" class="btn btn-sm btn-light ds-mockup-view__close js-ds-mockup-close"><i class="bi bi-x-lg"></i> Back to editor</button>
                            <img alt="Mockup" class="js-ds-mockup-img">
                        </div>
                        <div class="ds-footer">
                            <span class="js-ds-printarea text-muted-slate"></span>
                            <span class="js-ds-dpi"></span>
                            <div class="ms-auto d-flex align-items-center gap-2">
                                ${this.options.referenceImage ? '<label class="form-check form-switch mb-0 small" title="Show the product photo behind the print area (for reference only — it is not aligned to where Printful prints)"><input class="form-check-input js-ds-toggle-ref" type="checkbox"> Product photo</label>' : ''}
                                <button type="button" class="ds-icon-btn js-ds-zoom-out" title="Zoom out"><i class="bi bi-dash-lg"></i></button>
                                <input type="range" class="form-range js-ds-zoom" min="25" max="300" step="5" value="100">
                                <button type="button" class="ds-icon-btn js-ds-zoom-in" title="Zoom in"><i class="bi bi-plus-lg"></i></button>
                                <span class="js-ds-zoom-label" style="width:44px">100%</span>
                                <button type="button" class="btn btn-sm btn-outline-secondary js-ds-zoom-fit">Fit</button>
                            </div>
                        </div>
                    </section>
                </div>
            </div>`);
        this.root.appendChild(this.app);

        this.$ = (selector) => this.app.querySelector(selector);
        this.stage = this.$('.js-ds-stage');
        this.artboard = this.$('.js-ds-artboard');
        this.panelEl = this.$('.js-ds-panel');
        this.toolbarEl = this.$('.js-ds-toolbar');

        this.app.querySelectorAll('.js-ds-placement').forEach((btn) => btn.addEventListener('click', () => this.switchPlacement(btn.dataset.placement)));
        this.app.querySelectorAll('.js-ds-rail').forEach((btn) => btn.addEventListener('click', () => this.showPanel(btn.dataset.panel)));
        this.$('.js-ds-undo').addEventListener('click', () => this.undo());
        this.$('.js-ds-redo').addEventListener('click', () => this.redo());
        this.$('.js-ds-save').addEventListener('click', () => this.primaryAction());
        this.$('.js-ds-close').addEventListener('click', () => this.options.onClose?.());
        this.$('.js-ds-zoom').addEventListener('input', (e) => this.setZoom(e.target.value / 100));
        this.$('.js-ds-zoom-in').addEventListener('click', () => this.setZoom(this.userZoom + 0.1));
        this.$('.js-ds-zoom-out').addEventListener('click', () => this.setZoom(this.userZoom - 0.1));
        this.$('.js-ds-zoom-fit').addEventListener('click', () => this.setZoom(1));
        this.$('.js-ds-mockup-close').addEventListener('click', () => { this.$('.js-ds-mockup-view').style.display = 'none'; });
        this.$('.js-ds-live-mini').addEventListener('click', () => this.openLiveView());
        this.$('.js-ds-live-close').addEventListener('click', () => { this.$('.js-ds-live-view').style.display = 'none'; });
        this.$('.js-ds-toggle-ref')?.addEventListener('change', (e) => { this.$('.js-ds-ref').style.display = e.target.checked ? '' : 'none'; });

        // On phones the panel overlays the canvas, so start with it closed.
        if (window.innerWidth >= 576) {
            this.showPanel(this.activePanel);
        }
    }

    primaryAction() {
        if (this.mode === 'customer') {
            this.canvas.discardActiveObject();
            this.canvas.requestRenderAll();
            this.options.onDone?.();
            return;
        }
        this.save();
    }

    /** The Printful mockup template for the selected variant and a placement, if any. */
    templateFor(placement, variantId = this.options.getVariantId?.()) {
        const templateId = this.mockup.variants?.[variantId]?.[placement];
        return templateId ? this.mockup.templates?.[templateId] ?? null : null;
    }

    scheduleLivePreview() {
        if (this.restoring || !this.mockup.variants || !Object.keys(this.mockup.variants).length) {
            return;
        }
        clearTimeout(this.livePreviewTimer);
        this.livePreviewTimer = setTimeout(() => {
            // Rendering deselects everything, which would stop the user's
            // typing; leaving the text box schedules another refresh.
            if (!this.canvas.getActiveObject()?.isEditing) {
                this.renderLivePreview();
            }
        }, 250);
    }

    /** Current placement's design as a small transparent PNG, without selection handles. */
    currentDesignUrl(maxWidth = 600) {
        if (!this.hasContent()) {
            return null;
        }
        const active = this.canvas.getActiveObject();
        this.canvas.discardActiveObject();
        this.canvas.renderAll();
        const url = this.canvas.toDataURL({ format: 'png', multiplier: Math.min(maxWidth, this.spec.width) / this.canvas.getWidth() });
        if (active) {
            this.canvas.setActiveObject(active);
            this.canvas.requestRenderAll();
        }
        return url;
    }

    /** Refreshes the corner thumbnail (and the full preview, if open) for the current placement. */
    refreshLivePreview() {
        this.renderLivePreview();
    }

    renderLivePreview() {
        const mini = this.$('.js-ds-live-mini');
        const template = this.templateFor(this.current);
        if (!template) {
            mini.style.display = 'none';
            this.$('.js-ds-live-view').style.display = 'none';
            return;
        }
        const designUrl = this.currentDesignUrl();
        const aspect = this.spec.width / this.spec.height;
        mini.innerHTML = '<span class="ds-live-mini__label"><i class="bi bi-eye"></i> Preview</span>';
        mini.prepend(buildMockupElement(template, designUrl, aspect));
        mini.style.display = '';

        if (this.$('.js-ds-live-view').style.display !== 'none') {
            const box = this.$('.js-ds-live-box');
            box.innerHTML = '';
            box.appendChild(buildMockupElement(template, designUrl, aspect));
        }
    }

    openLiveView() {
        this.$('.js-ds-live-view').style.display = '';
        this.renderLivePreview();
    }

    placementLabel(key) {
        const label = key.replace(/_/g, ' ');
        return label.charAt(0).toUpperCase() + label.slice(1);
    }

    createCanvas() {
        this.canvas = new fabric.Canvas(this.$('.js-ds-canvas'), {
            preserveObjectStacking: true,
            selectionColor: 'rgba(37, 99, 235, .08)',
            selectionBorderColor: '#2563EB',
        });

        // Fabric types through a hidden <textarea> it adds to <body> by
        // default. The Bootstrap modal's focus trap pulls focus back out of
        // anything outside the modal, so keystrokes never reached the text —
        // keep the textarea inside the studio. Covers new and loaded text.
        this.canvas.on('object:added', ({ target }) => {
            if (target instanceof fabric.IText) {
                target.hiddenTextareaContainer = this.app;
            }
        });

        const onChange = () => this.recordHistory();
        this.canvas.on('object:modified', onChange);
        this.canvas.on('object:added', onChange);
        this.canvas.on('object:removed', onChange);
        this.canvas.on('text:changed', () => { this.refreshLayers(); });
        this.canvas.on('text:editing:exited', onChange);
        this.canvas.on('object:moving', (e) => this.snapToCenter(e.target));
        this.canvas.on('mouse:up', () => this.hideGuides());
        ['selection:created', 'selection:updated', 'selection:cleared'].forEach((evt) => this.canvas.on(evt, () => this.onSelection()));
        this.canvas.on('object:scaling', () => this.updateDpi());
    }

    /* ---------- placements & zoom ---------- */

    get spec() {
        return this.placements[this.current] || { width: 1800, height: 2400 };
    }

    async switchPlacement(key) {
        if (this.current) {
            this.state[this.current].json = this.serialize();
        }
        this.current = key;
        this.app.querySelectorAll('.js-ds-placement').forEach((btn) => {
            btn.classList.toggle('btn-accent', btn.dataset.placement === key);
            btn.classList.toggle('btn-outline-secondary', btn.dataset.placement !== key);
        });

        const spec = this.spec;
        const inches = spec.dpi ? ` (${(spec.width / spec.dpi).toFixed(2)}″ × ${(spec.height / spec.dpi).toFixed(2)}″)` : '';
        this.$('.js-ds-printarea').textContent = `Print area ${Number(spec.width).toLocaleString()} × ${Number(spec.height).toLocaleString()} px${spec.dpi ? ` @ ${spec.dpi} DPI` : ''}${inches}`;

        await this.load(this.state[key].json);
        this.fitZoom();
        this.scheduleLivePreview();
        this.updateHistoryButtons();
        this.updateStatus();
    }

    fitZoom() {
        if (!this.canvas || !this.current) {
            return;
        }
        const spec = this.spec;
        const availW = Math.max(200, this.stage.clientWidth - 64);
        const availH = Math.max(200, this.stage.clientHeight - 64);
        this.baseScale = Math.min(availW / spec.width, availH / spec.height);
        this.applyZoom();
    }

    setZoom(value) {
        this.userZoom = Math.min(3, Math.max(0.25, Math.round(value * 100) / 100));
        this.applyZoom();
    }

    applyZoom() {
        const spec = this.spec;
        const zoom = this.baseScale * this.userZoom;
        const width = Math.round(spec.width * zoom);
        const height = Math.round(spec.height * zoom);

        this.canvas.setDimensions({ width, height });
        this.canvas.setZoom(zoom);
        this.artboard.style.width = `${width}px`;
        this.artboard.style.height = `${height}px`;
        this.$('.js-ds-zoom').value = Math.round(this.userZoom * 100);
        this.$('.js-ds-zoom-label').textContent = `${Math.round(this.userZoom * 100)}%`;
        this.canvas.requestRenderAll();
    }

    /* ---------- serialization & history ---------- */

    serialize() {
        return this.canvas.toObject(CUSTOM_PROPS);
    }

    async load(json) {
        this.restoring = true;
        this.canvas.clear();
        this.canvas.backgroundColor = '';
        if (json) {
            await this.canvas.loadFromJSON(json);
            this.canvas.getObjects().forEach((object) => this.applyLock(object, !!object.locked));
        }
        this.restoring = false;
        this.canvas.requestRenderAll();
        this.refreshLayers();
        this.onSelection();
        this.syncFillPanel();
    }

    recordHistory() {
        if (this.restoring) {
            return;
        }
        const state = this.state[this.current];
        state.history.push(state.json);
        if (state.history.length > HISTORY_LIMIT) {
            state.history.shift();
        }
        state.future = [];
        state.json = this.serialize();
        state.dirty = true;
        this.scheduleLivePreview();
        this.refreshLayers();
        this.updateHistoryButtons();
        this.updateStatus();
    }

    async undo() {
        const state = this.state[this.current];
        if (!state.history.length) {
            return;
        }
        state.future.push(this.serialize());
        state.json = state.history.pop();
        state.dirty = true;
        await this.load(state.json);
        this.updateHistoryButtons();
        this.updateStatus();
    }

    async redo() {
        const state = this.state[this.current];
        if (!state.future.length) {
            return;
        }
        state.history.push(this.serialize());
        state.json = state.future.pop();
        state.dirty = true;
        await this.load(state.json);
        this.updateHistoryButtons();
        this.updateStatus();
    }

    updateHistoryButtons() {
        const state = this.state[this.current];
        this.$('.js-ds-undo').disabled = !state.history.length;
        this.$('.js-ds-redo').disabled = !state.future.length;
    }

    isDirty() {
        if (this.current) {
            this.state[this.current].json = this.serialize();
        }
        return Object.values(this.state).some((s) => s.dirty);
    }

    updateStatus(message, tone) {
        const status = this.$('.js-ds-status');
        if (message) {
            status.textContent = message;
            status.className = `small js-ds-status ms-2 ${tone || 'text-muted-slate'}`;
            return;
        }
        if (this.mode === 'customer') {
            status.textContent = '';
            return;
        }
        const dirty = Object.entries(this.state).filter(([, s]) => s.dirty).map(([k]) => k);
        status.textContent = dirty.length ? `Unsaved changes (${dirty.join(', ')})` : '';
        status.className = 'small js-ds-status ms-2 text-muted-slate';
    }

    /* ---------- side panels ---------- */

    showPanel(id) {
        const body = this.$('.ds-body');
        if (body.classList.contains('panel-open') && this.activePanel === id && this.panelEl.childElementCount) {
            // Clicking the open panel's rail button again closes it.
            this.closePanel();
            return;
        }
        this.activePanel = id;
        this.app.querySelectorAll('.js-ds-rail').forEach((btn) => btn.classList.toggle('active', btn.dataset.panel === id));
        this.$('.ds-body').classList.add('panel-open');

        const builders = { uploads: () => this.buildUploadsPanel(), text: () => this.buildTextPanel(), fill: () => this.buildFillPanel(), layers: () => this.buildLayersPanel(), mockup: () => this.buildMockupPanel() };
        this.panelEl.innerHTML = '';
        builders[id]();
        this.fitZoom();
    }

    buildMockupPanel() {
        const panel = el(`
            <div>
                <h6>Mockup</h6>
                <p class="small text-muted-slate">Printful renders this variant with your saved design on its own product photos — the most accurate preview of the printed product. Unsaved changes are saved first.</p>
                <button type="button" class="btn btn-sm btn-accent w-100 js-ds-mockup-generate"><i class="bi bi-magic"></i> Generate mockup</button>
                <p class="small mt-2 mb-2 js-ds-mockup-status"></p>
                <div class="d-grid gap-2 js-ds-mockup-list"></div>
            </div>`);
        this.panelEl.appendChild(panel);
        panel.querySelector('.js-ds-mockup-generate').addEventListener('click', () => this.generateMockup());
        this.renderMockups();
    }

    setMockupStatus(message, tone = 'text-muted-slate') {
        const status = this.panelEl.querySelector('.js-ds-mockup-status');
        if (status) {
            status.textContent = message;
            status.className = `small mt-2 mb-2 js-ds-mockup-status ${tone}`;
        }
    }

    async requestJson(url, options = {}) {
        const response = await fetch(url, {
            ...options,
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.options.csrfToken, ...(options.headers || {}) },
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            throw new Error(data?.message || `HTTP ${response.status}`);
        }
        return data;
    }

    async generateMockup() {
        const button = this.panelEl.querySelector('.js-ds-mockup-generate');
        if (this.mockupBusy) {
            return;
        }
        this.mockupBusy = true;
        if (button) { button.disabled = true; }

        try {
            if (Object.values(this.state).some((s) => s.dirty)) {
                this.setMockupStatus('Saving your design first…');
                if (!(await this.save())) {
                    throw new Error('the design could not be saved.');
                }
            }
            this.setMockupStatus('Asking Printful for a mockup…');
            const { task_key: taskKey } = await this.requestJson(this.options.mockupUrl, {
                method: 'POST',
                body: JSON.stringify({ ...this.options.extraFields }),
            });

            // Printful renders asynchronously — usually a few seconds.
            for (let attempt = 0; attempt < 30; attempt++) {
                await new Promise((resolve) => setTimeout(resolve, attempt === 0 ? 2500 : 3000));
                const task = await this.requestJson(`${this.options.mockupStatusUrl}?task_key=${encodeURIComponent(taskKey)}`);
                if (task.status === 'completed') {
                    this.mockups = { taskKey, items: task.mockups.map((m) => ({ ...m, added: false })) };
                    this.renderMockups();
                    this.setMockupStatus(task.mockups.length ? 'Done — click a mockup to view it large.' : 'Printful returned no mockups for this product.', task.mockups.length ? 'text-success' : 'text-danger');
                    return;
                }
                if (task.status === 'failed' || task.error) {
                    throw new Error(task.error || 'Printful could not render the mockup.');
                }
                this.setMockupStatus(`Printful is rendering… (${(attempt + 1) * 3}s)`);
            }
            throw new Error('Printful is taking too long — try again in a minute.');
        } catch (error) {
            this.setMockupStatus(`Mockup failed: ${error.message}`, 'text-danger');
        } finally {
            this.mockupBusy = false;
            const current = this.panelEl.querySelector('.js-ds-mockup-generate');
            if (current) { current.disabled = false; }
        }
    }

    renderMockups() {
        const list = this.panelEl.querySelector('.js-ds-mockup-list');
        if (!list || !this.mockups) {
            return;
        }
        list.innerHTML = '';
        this.mockups.items.forEach((mockup, index) => {
            const card = el(`
                <div class="ds-mockup-card">
                    <button type="button" class="ds-mockup-card__img js-view" title="View large"><img src="${escapeHtml(mockup.url)}" alt="${escapeHtml(mockup.title)}"></button>
                    <div class="d-flex align-items-center justify-content-between gap-2 mt-1">
                        <span class="small text-truncate">${escapeHtml(mockup.title)}</span>
                        ${this.options.mockupImageUrl ? `<button type="button" class="btn btn-sm ${mockup.added ? 'btn-outline-success' : 'btn-outline-secondary'} js-add" ${mockup.added ? 'disabled' : ''}>${mockup.added ? '<i class="bi bi-check2"></i> Added' : '<i class="bi bi-plus-lg"></i> Product photos'}</button>` : ''}
                    </div>
                </div>`);
            card.querySelector('.js-view').addEventListener('click', () => {
                this.$('.js-ds-mockup-img').src = mockup.url;
                this.$('.js-ds-mockup-view').style.display = '';
            });
            card.querySelector('.js-add')?.addEventListener('click', async (e) => {
                const btn = e.currentTarget;
                btn.disabled = true;
                try {
                    await this.requestJson(this.options.mockupImageUrl, { method: 'POST', body: JSON.stringify({ task_key: this.mockups.taskKey, index }) });
                    mockup.added = true;
                    this.renderMockups();
                    this.setMockupStatus('Added to the product photos. Reload the edit page to see it in the gallery.', 'text-success');
                } catch (error) {
                    btn.disabled = false;
                    this.setMockupStatus(`Could not add it: ${error.message}`, 'text-danger');
                }
            });
            list.appendChild(card);
        });
    }

    closePanel() {
        this.$('.ds-body').classList.remove('panel-open');
        this.app.querySelectorAll('.js-ds-rail').forEach((btn) => btn.classList.remove('active'));
        this.panelEl.innerHTML = '';
        this.fitZoom();
    }

    buildUploadsPanel() {
        const panel = el(`
            <div>
                <h6>Uploads</h6>
                <label class="ds-dropzone d-block js-ds-drop">
                    <i class="bi bi-cloud-arrow-up fs-3 d-block mb-1"></i>
                    <strong class="small d-block">Drop artwork here or click to upload</strong>
                    <span class="small text-muted-slate">PNG with a transparent background works best. JPG and WebP also accepted.</span>
                    <input type="file" accept="image/png,image/jpeg,image/webp" class="d-none js-ds-file" multiple>
                </label>
                <div class="ds-upload-grid js-ds-upload-grid"></div>
                <p class="small text-muted-slate mt-3 mb-0 js-ds-upload-empty">Uploaded files appear here so you can reuse them on other placements.</p>
            </div>`);
        this.panelEl.appendChild(panel);

        const input = panel.querySelector('.js-ds-file');
        const drop = panel.querySelector('.js-ds-drop');
        input.addEventListener('change', () => { this.uploadFiles([...input.files]); input.value = ''; });
        ['dragenter', 'dragover'].forEach((evt) => drop.addEventListener(evt, (e) => { e.preventDefault(); drop.classList.add('dragover'); }));
        ['dragleave', 'drop'].forEach((evt) => drop.addEventListener(evt, (e) => { e.preventDefault(); drop.classList.remove('dragover'); }));
        drop.addEventListener('drop', (e) => this.uploadFiles([...e.dataTransfer.files].filter((f) => f.type.startsWith('image/'))));

        this.renderUploadGrid();
    }

    renderUploadGrid() {
        const grid = this.panelEl.querySelector('.js-ds-upload-grid');
        if (!grid) {
            return;
        }
        grid.innerHTML = '';
        this.uploads.forEach((url) => {
            const btn = el(`<button type="button" title="Add to design"><img src="${escapeHtml(url)}" alt=""></button>`);
            btn.addEventListener('click', () => this.addImage(url));
            grid.appendChild(btn);
        });
        const empty = this.panelEl.querySelector('.js-ds-upload-empty');
        if (empty) {
            empty.style.display = this.uploads.length ? 'none' : '';
        }
    }

    collectUploads(json) {
        const parsed = typeof json === 'string' ? JSON.parse(json) : json;
        (parsed?.objects || []).forEach((object) => {
            if (object.type?.toLowerCase() === 'image' && object.src && !this.uploads.includes(object.src)) {
                this.uploads.push(object.src);
            }
        });
    }

    async uploadFiles(files) {
        for (const file of files) {
            this.updateStatus(`Uploading ${file.name}…`);
            try {
                const url = await this.uploadFile(file);
                if (!this.uploads.includes(url)) {
                    this.uploads.unshift(url);
                }
                this.renderUploadGrid();
                await this.addImage(url);
                this.updateStatus();
            } catch (error) {
                this.updateStatus(`Upload failed: ${error.message}`, 'text-danger');
            }
        }
    }

    async uploadFile(file) {
        // Uploaded first and referenced by URL — never embedded as a data
        // URI, which would bloat canvas_json by the whole file size.
        const formData = new FormData();
        formData.append('image', file);
        const response = await fetch(this.options.uploadUrl, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': this.options.csrfToken, Accept: 'application/json' },
            body: formData,
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            throw new Error(data?.errors?.image?.[0] || data?.message || `HTTP ${response.status}`);
        }
        return data.url;
    }

    buildTextPanel() {
        const presets = [
            { label: 'Add a heading', size: 0.14, weight: 'bold', font: 'Montserrat' },
            { label: 'Add a subheading', size: 0.09, weight: 'bold', font: 'Oswald' },
            { label: 'Add body text', size: 0.05, weight: 'normal', font: 'Roboto' },
        ];
        const panel = el('<div><h6>Text</h6></div>');
        presets.forEach((preset) => {
            const btn = el(`<button type="button" class="ds-text-preset" style="font-family:'${preset.font}';font-weight:${preset.weight};font-size:${preset.size > 0.1 ? 20 : preset.size > 0.06 ? 16 : 13}px">${preset.label}</button>`);
            btn.addEventListener('click', () => this.addText(preset.label.replace('Add a ', '').replace('Add ', ''), preset));
            panel.appendChild(btn);
        });
        panel.appendChild(el('<h6 class="mt-4">Fonts</h6>'));
        const list = el('<div class="d-grid gap-1"></div>');
        FONTS.forEach((font) => {
            const btn = el(`<button type="button" class="ds-text-preset py-2 mb-0" style="font-family:'${font}'">${font}</button>`);
            btn.addEventListener('click', () => {
                const active = this.canvas.getActiveObject();
                if (active && active.type?.toLowerCase().includes('text')) {
                    this.setTextProp('fontFamily', font);
                } else {
                    this.addText('Your text', { size: 0.1, weight: 'normal', font });
                }
            });
            list.appendChild(btn);
        });
        panel.appendChild(list);
        this.panelEl.appendChild(panel);
    }

    buildFillPanel() {
        const panel = el(`
            <div>
                <h6>Print area fill</h6>
                <p class="small text-muted-slate">Fills the whole print area behind your artwork. Leave it transparent to print only the artwork itself.</p>
                <div class="ds-swatches mb-3 js-ds-fill-swatches"></div>
                <div class="d-flex align-items-center gap-2">
                    <input type="color" class="form-control form-control-color js-ds-fill-color" value="#ffffff">
                    <button type="button" class="btn btn-sm btn-outline-secondary js-ds-fill-clear">Transparent</button>
                </div>
            </div>`);
        const swatches = panel.querySelector('.js-ds-fill-swatches');
        SWATCHES.forEach((color) => {
            const btn = el(`<button type="button" style="background:${color}" title="${color}"></button>`);
            btn.addEventListener('click', () => this.setFill(color));
            swatches.appendChild(btn);
        });
        panel.querySelector('.js-ds-fill-color').addEventListener('input', (e) => this.setFill(e.target.value, true));
        panel.querySelector('.js-ds-fill-color').addEventListener('change', () => this.recordHistory());
        panel.querySelector('.js-ds-fill-clear').addEventListener('click', () => this.setFill(''));
        this.panelEl.appendChild(panel);
        this.syncFillPanel();
    }

    syncFillPanel() {
        const input = this.panelEl.querySelector('.js-ds-fill-color');
        if (input && typeof this.canvas.backgroundColor === 'string' && this.canvas.backgroundColor.startsWith('#')) {
            input.value = this.canvas.backgroundColor;
        }
    }

    setFill(color, live = false) {
        this.canvas.backgroundColor = color;
        this.canvas.requestRenderAll();
        if (!live) {
            this.recordHistory();
        }
    }

    buildLayersPanel() {
        this.panelEl.appendChild(el('<div><h6>Layers</h6><div class="js-ds-layer-list"></div><p class="small text-muted-slate js-ds-layer-empty">Nothing on this placement yet — add an upload or text.</p></div>'));
        this.refreshLayers();
    }

    refreshLayers() {
        const list = this.panelEl.querySelector('.js-ds-layer-list');
        if (!list) {
            return;
        }
        const objects = this.canvas.getObjects().slice().reverse();
        const active = this.canvas.getActiveObjects();
        list.innerHTML = '';
        this.panelEl.querySelector('.js-ds-layer-empty').style.display = objects.length ? 'none' : '';

        objects.forEach((object) => {
            const isImage = object.type?.toLowerCase() === 'image';
            const name = object.name || (isImage ? 'Image' : (object.text || 'Text').slice(0, 30));
            const thumb = isImage ? `<img class="ds-layer__thumb" src="${escapeHtml(object.getSrc())}" alt="">` : '<span class="ds-layer__thumb"><i class="bi bi-fonts"></i></span>';
            const row = el(`
                <div class="ds-layer ${active.includes(object) ? 'active' : ''}">
                    ${thumb}
                    <span class="ds-layer__name">${escapeHtml(name)}</span>
                    <button type="button" class="ds-icon-btn js-up" title="Bring forward"><i class="bi bi-chevron-up"></i></button>
                    <button type="button" class="ds-icon-btn js-down" title="Send backward"><i class="bi bi-chevron-down"></i></button>
                    <button type="button" class="ds-icon-btn js-visible" title="${object.visible ? 'Hide' : 'Show'}"><i class="bi ${object.visible ? 'bi-eye' : 'bi-eye-slash'}"></i></button>
                    <button type="button" class="ds-icon-btn js-lock" title="${object.locked ? 'Unlock' : 'Lock'}"><i class="bi ${object.locked ? 'bi-lock-fill' : 'bi-unlock'}"></i></button>
                </div>`);
            row.addEventListener('click', (e) => {
                if (e.target.closest('button')) {
                    return;
                }
                this.canvas.setActiveObject(object);
                this.canvas.requestRenderAll();
            });
            row.querySelector('.js-up').addEventListener('click', () => { this.canvas.bringObjectForward(object); this.recordHistory(); });
            row.querySelector('.js-down').addEventListener('click', () => { this.canvas.sendObjectBackwards(object); this.recordHistory(); });
            row.querySelector('.js-visible').addEventListener('click', () => { object.set('visible', !object.visible); this.canvas.discardActiveObject(); this.canvas.requestRenderAll(); this.recordHistory(); });
            row.querySelector('.js-lock').addEventListener('click', () => { this.applyLock(object, !object.locked); this.canvas.requestRenderAll(); this.recordHistory(); });
            list.appendChild(row);
        });
    }

    /* ---------- adding objects ---------- */

    centerInPrintArea(object) {
        this.canvas.add(object);
        object.setCoords();
        const rect = object.getBoundingRect();
        this.moveBy(object, this.spec.width / 2 - (rect.left + rect.width / 2), this.spec.height / 2 - (rect.top + rect.height / 2));
        this.canvas.setActiveObject(object);
        this.canvas.requestRenderAll();
        if (window.innerWidth < 576) {
            // On phones the panel covers the canvas — get it out of the way.
            this.closePanel();
        }
    }

    async addImage(url) {
        const image = await fabric.FabricImage.fromURL(url);
        const spec = this.spec;
        const fit = Math.min((spec.width * 0.8) / image.width, (spec.height * 0.8) / image.height, 1);
        image.scale(fit);
        image.set({ name: url.split('/').pop().replace(/^[\w-]{20,}\./, 'image.').slice(0, 40) });
        this.restoring = true;
        this.centerInPrintArea(image);
        this.restoring = false;
        this.recordHistory();
        this.updateDpi();
    }

    async addText(content, preset) {
        const font = preset.font || 'Arial';
        await document.fonts?.load(`48px "${font}"`).catch(() => null);
        const text = new fabric.IText(content.charAt(0).toUpperCase() + content.slice(1), {
            fontFamily: font,
            fontWeight: preset.weight || 'normal',
            fontSize: Math.max(12, Math.round(Math.min(this.spec.width, this.spec.height) * (preset.size || 0.1))),
            fill: '#111827',
            textAlign: 'center',
        });
        this.restoring = true;
        this.centerInPrintArea(text);
        this.restoring = false;
        this.recordHistory();
    }

    /* ---------- selection toolbar ---------- */

    onSelection() {
        this.refreshLayers();
        this.renderToolbar();
        this.updateDpi();
    }

    renderToolbar() {
        const active = this.canvas.getActiveObject();
        const bar = this.toolbarEl;
        bar.innerHTML = '';

        if (!active) {
            bar.appendChild(el('<span class="small text-muted-slate">Select an object to transform it, or add artwork from the left. Drag objects near the centre to snap to it.</span>'));
            return;
        }

        const isText = active.type?.toLowerCase().includes('text');
        const group = (html) => { const g = el(`<div class="btn-group btn-group-sm">${html}</div>`); bar.appendChild(g); return g; };
        const sep = () => bar.appendChild(el('<span class="vr mx-1"></span>'));
        const btn = (icon, title, action, extra = '') => `<button type="button" class="btn btn-outline-secondary js-act" data-action="${action}" title="${title}" ${extra}><i class="bi ${icon}"></i></button>`;

        if (isText) {
            const fontOptions = FONTS.map((f) => `<option value="${f}" ${active.fontFamily === f ? 'selected' : ''} style="font-family:'${f}'">${f}</option>`).join('');
            bar.appendChild(el(`<select class="form-select form-select-sm js-prop" data-prop="fontFamily" style="width:160px">${fontOptions}</select>`));
            bar.appendChild(el(`<input type="number" class="form-control form-control-sm js-prop" data-prop="fontSize" min="4" value="${Math.round(active.fontSize)}" style="width:80px" title="Font size (print px)">`));
            bar.appendChild(el(`<input type="color" class="form-control form-control-color form-control-sm js-prop" data-prop="fill" value="${typeof active.fill === 'string' && active.fill.startsWith('#') ? active.fill : '#111827'}" title="Text colour">`));
            group(
                btn('bi-type-bold', 'Bold', 'bold', active.fontWeight === 'bold' ? 'aria-pressed="true"' : '')
                + btn('bi-type-italic', 'Italic', 'italic')
                + btn('bi-type-underline', 'Underline', 'underline'),
            );
            group(btn('bi-text-left', 'Align left', 'text-left') + btn('bi-text-center', 'Align centre', 'text-center') + btn('bi-text-right', 'Align right', 'text-right'));
            bar.appendChild(el(`<label class="small d-flex align-items-center gap-1 mb-0" title="Outline">Outline <input type="color" class="form-control form-control-color form-control-sm js-prop" data-prop="stroke" value="${typeof active.stroke === 'string' && active.stroke.startsWith('#') ? active.stroke : '#000000'}"><input type="number" class="form-control form-control-sm js-prop" data-prop="strokeWidth" min="0" max="50" value="${active.stroke ? Math.round(active.strokeWidth) : 0}" style="width:64px"></label>`));
            bar.appendChild(el(`<label class="small d-flex align-items-center gap-1 mb-0" title="Letter spacing">Spacing <input type="number" class="form-control form-control-sm js-prop" data-prop="charSpacing" step="10" value="${Math.round(active.charSpacing || 0)}" style="width:70px"></label>`));
            sep();
        }

        // Position — relative to the print area, like Printful's Position menu.
        group(
            btn('bi-align-start', 'Align left edge', 'align-left')
            + btn('bi-align-center', 'Centre horizontally', 'align-hcenter')
            + btn('bi-align-end', 'Align right edge', 'align-right')
            + btn('bi-align-top', 'Align top edge', 'align-top')
            + btn('bi-align-middle', 'Centre vertically', 'align-vcenter')
            + btn('bi-align-bottom', 'Align bottom edge', 'align-bottom'),
        );
        group(
            `<button type="button" class="btn btn-outline-secondary js-act" data-action="fit-width" title="Stretch to print-area width">Fit width</button>`
            + `<button type="button" class="btn btn-outline-secondary js-act" data-action="fit-area" title="Largest size that fits the print area">Fit area</button>`,
        );
        sep();
        group(
            btn('bi-arrow-clockwise', 'Rotate 90°', 'rotate')
            + btn('bi-symmetry-vertical', 'Flip horizontally', 'flip-x')
            + btn('bi-symmetry-horizontal', 'Flip vertically', 'flip-y'),
        );
        group(
            btn('bi-front', 'Bring to front', 'front')
            + btn('bi-back', 'Send to back', 'back'),
        );
        group(
            btn('bi-copy', 'Duplicate (Ctrl+D)', 'duplicate')
            + btn(active.locked ? 'bi-lock-fill' : 'bi-unlock', active.locked ? 'Unlock' : 'Lock', 'lock')
            + btn('bi-trash3', 'Delete (Del)', 'delete'),
        );
        bar.appendChild(el(`<label class="small d-flex align-items-center gap-1 mb-0 ms-1" title="Opacity">Opacity <input type="range" class="form-range js-prop" data-prop="opacity" min="10" max="100" value="${Math.round((active.opacity ?? 1) * 100)}" style="width:90px"></label>`));

        bar.querySelectorAll('.js-act').forEach((b) => b.addEventListener('click', () => this.action(b.dataset.action)));
        bar.querySelectorAll('.js-prop').forEach((input) => {
            input.addEventListener('input', () => this.setTextProp(input.dataset.prop, input.value, true));
            input.addEventListener('change', () => this.setTextProp(input.dataset.prop, input.value));
        });
    }

    async setTextProp(prop, raw, live = false) {
        const active = this.canvas.getActiveObject();
        if (!active) {
            return;
        }
        let value = raw;
        if (['fontSize', 'strokeWidth', 'charSpacing'].includes(prop)) {
            value = Number(raw) || 0;
        }
        if (prop === 'opacity') {
            value = Math.max(0.1, Number(raw) / 100);
        }
        if (prop === 'fontFamily') {
            await document.fonts?.load(`48px "${value}"`).catch(() => null);
        }
        if (prop === 'strokeWidth') {
            active.set({ strokeWidth: value, stroke: value > 0 ? (active.stroke || '#000000') : null, paintFirst: 'stroke' });
        } else if (prop === 'stroke') {
            active.set({ stroke: value, strokeWidth: active.strokeWidth || 4, paintFirst: 'stroke' });
        } else {
            active.set(prop, value);
        }
        active.setCoords();
        this.canvas.requestRenderAll();
        if (!live) {
            this.recordHistory();
        }
    }

    moveBy(object, dx, dy) {
        object.set({ left: object.left + dx, top: object.top + dy });
        object.setCoords();
    }

    async action(name) {
        const active = this.canvas.getActiveObject();
        if (!active) {
            return;
        }
        const spec = this.spec;
        const rect = active.getBoundingRect();

        switch (name) {
            case 'align-left': this.moveBy(active, -rect.left, 0); break;
            case 'align-right': this.moveBy(active, spec.width - (rect.left + rect.width), 0); break;
            case 'align-hcenter': this.moveBy(active, spec.width / 2 - (rect.left + rect.width / 2), 0); break;
            case 'align-top': this.moveBy(active, 0, -rect.top); break;
            case 'align-bottom': this.moveBy(active, 0, spec.height - (rect.top + rect.height)); break;
            case 'align-vcenter': this.moveBy(active, 0, spec.height / 2 - (rect.top + rect.height / 2)); break;
            case 'fit-width':
            case 'fit-area': {
                const factor = name === 'fit-width' ? spec.width / rect.width : Math.min(spec.width / rect.width, spec.height / rect.height);
                active.set({ scaleX: active.scaleX * factor, scaleY: active.scaleY * factor });
                active.setCoords();
                const fitted = active.getBoundingRect();
                this.moveBy(active, spec.width / 2 - (fitted.left + fitted.width / 2), spec.height / 2 - (fitted.top + fitted.height / 2));
                break;
            }
            case 'rotate': active.rotate(((active.angle || 0) + 90) % 360); active.setCoords(); break;
            case 'flip-x': active.set('flipX', !active.flipX); break;
            case 'flip-y': active.set('flipY', !active.flipY); break;
            case 'front': this.canvas.bringObjectToFront(active); break;
            case 'back': this.canvas.sendObjectToBack(active); break;
            case 'bold': active.set('fontWeight', active.fontWeight === 'bold' ? 'normal' : 'bold'); break;
            case 'italic': active.set('fontStyle', active.fontStyle === 'italic' ? 'normal' : 'italic'); break;
            case 'underline': active.set('underline', !active.underline); break;
            case 'text-left': active.set('textAlign', 'left'); break;
            case 'text-center': active.set('textAlign', 'center'); break;
            case 'text-right': active.set('textAlign', 'right'); break;
            case 'lock': this.applyLock(active, !active.locked); break;
            case 'duplicate': await this.duplicate(); return;
            case 'delete': this.deleteSelected(); return;
            default: return;
        }

        this.canvas.requestRenderAll();
        this.recordHistory();
        this.renderToolbar();
        this.updateDpi();
    }

    applyLock(object, locked) {
        object.set({
            locked,
            lockMovementX: locked,
            lockMovementY: locked,
            lockScalingX: locked,
            lockScalingY: locked,
            lockRotation: locked,
            hasControls: !locked,
        });
    }

    async duplicate() {
        const active = this.canvas.getActiveObject();
        if (!active || active.type?.toLowerCase() === 'activeselection') {
            return;
        }
        const copy = await active.clone(CUSTOM_PROPS);
        const offset = Math.round(Math.min(this.spec.width, this.spec.height) * 0.03);
        this.restoring = true;
        this.canvas.add(copy);
        this.moveBy(copy, offset, offset);
        this.canvas.setActiveObject(copy);
        this.restoring = false;
        this.canvas.requestRenderAll();
        this.recordHistory();
    }

    deleteSelected() {
        const objects = this.canvas.getActiveObjects().filter((o) => !o.locked);
        if (!objects.length) {
            return;
        }
        this.restoring = true;
        objects.forEach((o) => this.canvas.remove(o));
        this.canvas.discardActiveObject();
        this.restoring = false;
        this.canvas.requestRenderAll();
        this.recordHistory();
        this.onSelection();
    }

    /* ---------- guides, DPI, keyboard ---------- */

    snapToCenter(object) {
        const rect = object.getBoundingRect();
        const zoom = this.canvas.getZoom();
        const threshold = 8 / zoom;
        const cx = rect.left + rect.width / 2;
        const cy = rect.top + rect.height / 2;
        const midX = this.spec.width / 2;
        const midY = this.spec.height / 2;

        const snapX = Math.abs(cx - midX) < threshold;
        const snapY = Math.abs(cy - midY) < threshold;
        if (snapX) {
            this.moveBy(object, midX - cx, 0);
        }
        if (snapY) {
            this.moveBy(object, 0, midY - cy);
        }
        this.$('.js-ds-guide-v').style.display = snapX ? 'block' : 'none';
        this.$('.js-ds-guide-h').style.display = snapY ? 'block' : 'none';
    }

    hideGuides() {
        this.$('.js-ds-guide-v').style.display = 'none';
        this.$('.js-ds-guide-h').style.display = 'none';
    }

    updateDpi() {
        const target = this.$('.js-ds-dpi');
        const active = this.canvas.getActiveObject();
        const dpi = this.spec.dpi;
        if (!active || active.type?.toLowerCase() !== 'image' || !dpi) {
            target.textContent = '';
            return;
        }
        // Objects live in print pixels, so a scale of 1 prints the image's
        // own pixels at the placement's DPI; enlarging it lowers that.
        const effective = Math.round(dpi / Math.max(active.scaleX, active.scaleY));
        const low = effective < LOW_DPI;
        target.className = `js-ds-dpi ${low ? 'ds-dpi-warn' : 'text-muted-slate'}`;
        target.innerHTML = low
            ? `<i class="bi bi-exclamation-triangle"></i> Image prints at ~${effective} DPI — may look blurry. Use a larger file or make it smaller.`
            : `Image quality: ~${Math.min(effective, 9999)} DPI`;
    }

    bindKeyboard() {
        document.addEventListener('keydown', (e) => {
            if (!this.root.closest('.modal.show')) {
                return;
            }
            const active = this.canvas.getActiveObject();
            const typing = active?.isEditing || ['INPUT', 'SELECT', 'TEXTAREA'].includes(document.activeElement?.tagName);
            const mod = e.ctrlKey || e.metaKey;

            if (mod && e.key.toLowerCase() === 'z' && !typing) { e.preventDefault(); e.shiftKey ? this.redo() : this.undo(); return; }
            if (mod && e.key.toLowerCase() === 'y' && !typing) { e.preventDefault(); this.redo(); return; }
            if (mod && e.key.toLowerCase() === 'd' && !typing) { e.preventDefault(); this.duplicate(); return; }
            if (mod && e.key.toLowerCase() === 's') { e.preventDefault(); this.primaryAction(); return; }
            if (typing || !active) { return; }

            if (e.key === 'Delete' || e.key === 'Backspace') { e.preventDefault(); this.deleteSelected(); return; }
            const arrows = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] };
            if (arrows[e.key] && !active.locked) {
                e.preventDefault();
                const step = (e.shiftKey ? 10 : 1) / this.canvas.getZoom();
                this.moveBy(active, arrows[e.key][0] * step, arrows[e.key][1] * step);
                this.canvas.requestRenderAll();
                clearTimeout(this.nudgeTimer);
                this.nudgeTimer = setTimeout(() => this.recordHistory(), 300);
            }
        });
    }

    /* ---------- export & save ---------- */

    /**
     * Same payload shape the original canvas posted (canvas_json,
     * print_file_data, width, height), so the save endpoints and Printful
     * fulfillment are unchanged.
     */
    exportCurrent() {
        this.canvas.discardActiveObject();

        // Rendered at zoom 1 on a canvas exactly the print size: exporting
        // the zoomed canvas with multiplier 1/zoom drifts by a pixel or two
        // (the on-screen size is rounded), and Printful wants the exact
        // print-file dimensions.
        const spec = this.spec;
        this.canvas.setDimensions({ width: spec.width, height: spec.height });
        this.canvas.setZoom(1);
        try {
            return {
                canvas_json: JSON.stringify(this.serialize()),
                print_file_data: this.canvas.toDataURL({ format: 'png', multiplier: 1 }),
                width: spec.width,
                height: spec.height,
            };
        } finally {
            this.applyZoom();
        }
    }

    hasContent() {
        return this.canvas.getObjects().some((o) => o.visible !== false) || !!this.canvas.backgroundColor;
    }

    /**
     * Runs fn(key) with each listed placement loaded onto the canvas, then
     * returns to the placement that was showing.
     */
    async withEachPlacement(keys, fn) {
        const startedOn = this.current;
        try {
            for (const key of keys) {
                if (key !== this.current) {
                    await this.switchPlacement(key);
                }
                await fn(key);
            }
        } finally {
            if (this.current !== startedOn) {
                await this.switchPlacement(startedOn);
            }
        }
    }

    /** Placements that have something to print. */
    async placementsWithContent() {
        const keys = [];
        await this.withEachPlacement(this.placementKeys, (key) => { if (this.hasContent()) { keys.push(key); } });
        return keys;
    }

    /** Print-ready export of every placement with content (customer add-to-cart). */
    async exportPlacements() {
        const result = {};
        const keys = await this.placementsWithContent();
        await this.withEachPlacement(keys, (key) => { result[key] = this.exportCurrent(); });
        return result;
    }

    /** Small PNG previews of every placement with content, for the page's summary card. */
    async previews(maxWidth = 240) {
        const result = {};
        await this.withEachPlacement(this.placementKeys, (key) => {
            if (this.hasContent()) {
                this.canvas.discardActiveObject();
                this.canvas.renderAll();
                result[key] = this.canvas.toDataURL({ format: 'png', multiplier: maxWidth / this.canvas.getWidth() });
            }
        });
        return result;
    }

    async save() {
        const dirtyKeys = Object.entries(this.state).filter(([, s]) => s.dirty).map(([k]) => k);
        const keys = dirtyKeys.length ? dirtyKeys : [this.current];
        const saveBtn = this.$('.js-ds-save');
        saveBtn.disabled = true;

        try {
            await this.withEachPlacement(keys, async (key) => {
                if (!this.hasContent()) {
                    // An empty placement is simply not printed — nothing to upload.
                    this.state[key].dirty = false;
                    return;
                }
                this.updateStatus(`Saving ${key}…`);
                let exported;
                try {
                    exported = this.exportCurrent();
                } catch (error) {
                    throw new Error('the design could not be exported — reload and try again.');
                }
                const response = await fetch(this.options.saveUrl, {
                    method: 'PUT',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': this.options.csrfToken },
                    body: JSON.stringify({ ...this.options.extraFields, placement: key, ...exported }),
                });
                const data = await response.json().catch(() => ({}));
                if (!response.ok) {
                    throw new Error(data?.message || `HTTP ${response.status}`);
                }
                this.state[key].dirty = false;
                this.state[key].savedUrl = data.print_file_url;
            });
            this.updateStatus('Saved', 'text-success');
            this.options.onSaved?.(this.state);
            return true;
        } catch (error) {
            this.updateStatus(`Could not save: ${error.message}`, 'text-danger');
            return false;
        } finally {
            saveBtn.disabled = false;
        }
    }
}
