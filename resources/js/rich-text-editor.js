// Rich-text description editor (see components/rich-text-editor.blade.php).
// Backed by a hidden textarea, so the surrounding form posts plain HTML under
// the same field name. Anything kept here must also be allowed by
// DescriptionSanitizer::sanitizeRich(), which has the final say on save.

const BLOCK_SELECTOR = 'p,h3,h4,h5,blockquote,li,td,th';
const KEPT_ATTRIBUTES = {
    a: ['href', 'target'],
    img: ['src', 'alt', 'class'],
    table: ['class'],
    td: ['colspan', 'rowspan'],
    th: ['colspan', 'rowspan'],
};
const EFFECT_CLASSES = ['rte-fade-up', 'rte-zoom-in', 'rte-bounce', 'rte-wiggle', 'rte-card', 'rte-banner'];
// A page section's icon, kept on its heading.
const ICON_CLASS = /^bi-[\w-]+$/;
const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const MAX_IMAGE_BYTES = 5 * 1024 * 1024;
const SAFE_LINK = /^(https?:\/\/|mailto:|tel:|\/|#)/i;
const SAFE_IMAGE = /^(https?:\/\/|\/)/i;

/**
 * Parses HTML without running any of it and drops what the description can't
 * hold. Pasted content also loses its styling, so it takes on the shop's look.
 */
function cleanHtml(html, keepStyles) {
    const doc = new DOMParser().parseFromString(html, 'text/html');

    doc.querySelectorAll('script,style,meta,link,title,iframe,object,embed,form,input,button,svg,noscript').forEach((el) => el.remove());

    const walker = doc.createTreeWalker(doc.body, NodeFilter.SHOW_COMMENT);
    const comments = [];
    while (walker.nextNode()) {
        comments.push(walker.currentNode);
    }
    comments.forEach((comment) => comment.remove());

    doc.body.querySelectorAll('*').forEach((el) => {
        const tag = el.tagName.toLowerCase();

        if (tag === 'img' && !SAFE_IMAGE.test(el.getAttribute('src') || '')) {
            el.remove();
            return;
        }
        if (tag === 'a' && !SAFE_LINK.test(el.getAttribute('href') || '')) {
            el.removeAttribute('href');
        }

        const weight = el.style.fontWeight;
        const isBold = weight === 'bold' || parseInt(weight, 10) >= 600;
        const isItalic = el.style.fontStyle === 'italic';
        const effects = keepStyles ? EFFECT_CLASSES.filter((name) => el.classList.contains(name)) : [];
        if (keepStyles && /^h[123]$/.test(tag)) {
            effects.push(...Array.from(el.classList).filter((name) => ICON_CLASS.test(name)));
        }

        Array.from(el.attributes).forEach((attribute) => {
            const isKept = (KEPT_ATTRIBUTES[tag] || []).includes(attribute.name) || (keepStyles && attribute.name === 'style');
            if (!isKept) {
                el.removeAttribute(attribute.name);
            }
        });
        if (effects.length) {
            el.classList.add(...effects);
        }

        // Google Docs wraps everything in a <b> that isn't bold, and marks
        // real bold/italic with styled spans.
        if (!keepStyles && (tag === 'span' || ((tag === 'b' || tag === 'strong') && (weight === 'normal' || weight === '400')))) {
            const fragment = doc.createDocumentFragment();
            let target = fragment;
            if (tag === 'span' && isBold) {
                target = target.appendChild(doc.createElement('strong'));
            }
            if (tag === 'span' && isItalic) {
                target = target.appendChild(doc.createElement('em'));
            }
            target.append(...el.childNodes);
            el.replaceWith(fragment);
        }
    });

    // The same heading levels the server saves: h1 and h2 belong to the page.
    doc.body.querySelectorAll('h1,h2,h6').forEach((el) => {
        const heading = doc.createElement(el.tagName === 'H6' ? 'h5' : 'h3');
        heading.style.cssText = el.style.cssText;
        if (el.className) {
            heading.className = el.className;
        }
        heading.append(...el.childNodes);
        el.replaceWith(heading);
    });

    return doc.body.innerHTML.trim();
}

function setupEditor(wrap) {
    const find = (selector) => wrap.querySelector(selector);
    const surface = find('[data-rte-surface]');
    const source = find('[data-rte-source]');
    const code = find('[data-rte-code]');
    const message = find('[data-rte-message]');
    const count = find('[data-rte-count]');
    const blockSelect = find('[data-rte-block]');
    const iconSelect = find('[data-rte-icon]');
    const fileInput = find('[data-rte-image-file]');
    const altInput = find('[data-rte-image-alt]');
    const linkInput = find('[data-rte-link-url]');
    const linkBlank = find('[data-rte-link-blank]');

    let savedRange = null;
    let selectedImage = null;
    let uploads = 0;
    let historyTimer = null;

    /* ---------- Value & history ---------- */

    function serialize() {
        const clone = surface.cloneNode(true);
        clone.querySelectorAll('[data-rte-selected]').forEach((el) => el.removeAttribute('data-rte-selected'));
        const isEmpty = !clone.textContent.trim() && !clone.querySelector('img,table,hr');

        return isEmpty ? '' : clone.innerHTML;
    }

    surface.innerHTML = cleanHtml(source.value, true);
    let current = serialize();
    let history = [current];
    let historyIndex = 0;

    function refreshCount() {
        const text = surface.innerText.trim();
        const words = text ? text.split(/\s+/).length : 0;
        count.textContent = `${words} words · ${text.length} characters`;
        surface.classList.toggle('is-empty', serialize() === '' && !surface.querySelector('ul,ol'));
    }

    function sync() {
        const html = serialize();
        if (html === current) {
            return;
        }
        current = html;
        source.value = html;
        source.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function record() {
        clearTimeout(historyTimer);
        sync();
        if (history[historyIndex] === current) {
            return;
        }
        history = history.slice(Math.max(0, historyIndex - 98), historyIndex + 1);
        history.push(current);
        historyIndex = history.length - 1;
    }

    function travel(step) {
        record();
        if (history[historyIndex + step] === undefined) {
            return;
        }
        historyIndex += step;
        selectImage(null);
        surface.innerHTML = history[historyIndex];
        placeCaret(surface.lastElementChild || surface);
        sync();
    }

    /* ---------- Selection ---------- */

    function applyRange(range) {
        surface.focus({ preventScroll: true });
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        savedRange = range.cloneRange();
    }

    function placeCaret(node, atStart = false) {
        const range = document.createRange();
        range.selectNodeContents(node);
        range.collapse(atStart);
        applyRange(range);
    }

    function restoreSelection() {
        if (savedRange && surface.contains(savedRange.commonAncestorContainer)) {
            applyRange(savedRange);
        } else {
            placeCaret(surface);
        }
    }

    function closest(selector) {
        const container = savedRange && savedRange.startContainer;
        if (!container || !surface.contains(container)) {
            return null;
        }
        const element = container.nodeType === Node.ELEMENT_NODE ? container : container.parentElement;
        const match = element && element.closest(selector);

        return match && match !== surface && surface.contains(match) ? match : null;
    }

    function selectImage(image) {
        if (selectedImage) {
            selectedImage.removeAttribute('data-rte-selected');
        }
        selectedImage = image;
        if (image) {
            image.setAttribute('data-rte-selected', '');
            altInput.value = image.getAttribute('alt') || '';
        }
        refreshState();
    }

    function refreshState() {
        find('[data-rte-context="image"]').hidden = !selectedImage;
        find('[data-rte-context="table"]').hidden = !!selectedImage || !closest('td,th');

        wrap.querySelectorAll('[data-rte-command]').forEach((button) => {
            const command = button.dataset.rteCommand;
            button.classList.toggle('is-active', command !== 'removeFormat' && document.queryCommandState(command));
        });

        const block = closest('h3,h4,h5,blockquote');
        blockSelect.value = block ? block.tagName.toLowerCase() : 'p';
        if (iconSelect) {
            iconSelect.value = (block && Array.from(block.classList).find((name) => ICON_CLASS.test(name))) || '';
        }

        if (selectedImage) {
            wrap.querySelectorAll('[data-rte-image-align]').forEach((button) => {
                button.classList.toggle('is-active', selectedImage.classList.contains(`rte-img-${button.dataset.rteImageAlign}`));
            });
            wrap.querySelectorAll('[data-rte-image-width]').forEach((button) => {
                const width = button.dataset.rteImageWidth;
                button.classList.toggle('is-active', width ? selectedImage.classList.contains(`rte-w-${width}`) : !/rte-w-/.test(selectedImage.className));
            });
        }
    }

    document.addEventListener('selectionchange', () => {
        const selection = window.getSelection();
        if (selection.rangeCount && surface.contains(selection.getRangeAt(0).commonAncestorContainer)) {
            savedRange = selection.getRangeAt(0).cloneRange();
            refreshState();
        }
    });

    /* ---------- Formatting ---------- */

    function run(command, value, useStyles = false) {
        restoreSelection();
        document.execCommand('styleWithCSS', false, useStyles);
        document.execCommand(command, false, value);
    }

    function exec(command, value, useStyles = false) {
        record();
        run(command, value, useStyles);
        record();
        refreshState();
    }

    // There is no "remove color" command, so mark the selection with a color
    // nobody picks and then take that style off again.
    function applyColor(command, property, color) {
        if (color) {
            exec(command, color, true);
            return;
        }

        record();
        run(command, '#010203', true);
        surface.querySelectorAll('[style]').forEach((el) => {
            if (el.style.getPropertyValue(property) === 'rgb(1, 2, 3)') {
                el.style.removeProperty(property);
                if (!el.getAttribute('style')) {
                    el.removeAttribute('style');
                }
            }
        });
        record();
    }

    function applyListSpacing(value) {
        const [lineHeight, gap] = value.split('|');
        const list = closest('ul,ol');

        record();
        (list ? [list] : surface.querySelectorAll('ul,ol')).forEach((el) => {
            el.style.lineHeight = lineHeight;
            Array.from(el.children).forEach((item) => {
                if (item.tagName === 'LI') {
                    item.style.marginBottom = `${gap}px`;
                }
            });
        });
        record();
    }

    function applyIcon(icon) {
        const heading = closest('h3');
        if (!heading) {
            showMessage('Click a section\'s heading first, then pick its icon.', true);
            return;
        }

        showMessage('');
        record();
        heading.classList.remove(...Array.from(heading.classList).filter((name) => ICON_CLASS.test(name)));
        if (icon) {
            heading.classList.add(icon);
        }
        if (!heading.className) {
            heading.removeAttribute('class');
        }
        record();
        refreshState();
    }

    function addSection() {
        record();
        surface.insertAdjacentHTML('beforeend', find('[data-rte-section]').dataset.rteSection);
        const heading = surface.querySelector(':scope > h3:last-of-type');
        const range = document.createRange();
        range.selectNodeContents(heading);
        applyRange(range);
        heading.scrollIntoView({ block: 'nearest' });
        record();
    }

    /* ---------- Inserting blocks & images ---------- */

    function insertBlock(node) {
        record();
        restoreSelection();

        let block = savedRange.startContainer;
        while (block !== surface && block.parentNode !== surface) {
            block = block.parentNode;
        }

        if (block === surface) {
            surface.append(node);
        } else {
            block.after(node);
            if (block.nodeName === 'P' && !block.textContent.trim() && !block.querySelector('img')) {
                block.remove();
            }
        }

        // Always leave somewhere to keep typing.
        if (!node.nextElementSibling) {
            const paragraph = document.createElement('p');
            paragraph.append(document.createElement('br'));
            node.after(paragraph);
        }
        placeCaret(node.nextElementSibling, true);
    }

    function insertImage(url) {
        record();
        restoreSelection();

        const image = document.createElement('img');
        image.src = url;
        image.alt = '';
        image.className = 'rte-img-center';

        const range = savedRange;
        range.deleteContents();
        if (closest(BLOCK_SELECTOR)) {
            range.insertNode(image);
        } else {
            const paragraph = document.createElement('p');
            paragraph.append(image);
            range.insertNode(paragraph);
        }

        range.setStartAfter(image);
        range.collapse(true);
        applyRange(range);
        selectImage(image);
        record();
    }

    function showMessage(text, isError = false) {
        message.textContent = text;
        message.classList.toggle('is-error', isError);
    }

    async function uploadImages(files) {
        const errors = [];

        for (const file of files) {
            if (!IMAGE_TYPES.includes(file.type) || file.size > MAX_IMAGE_BYTES) {
                errors.push(`${file.name}: use a JPG, PNG or WebP up to 5MB.`);
                continue;
            }

            uploads++;
            showMessage(`Uploading ${file.name}…`);
            try {
                const body = new FormData();
                body.append('image', file);
                const response = await fetch(wrap.dataset.uploadUrl, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                    body,
                });
                const data = await response.json().catch(() => ({}));
                if (!response.ok || !data.url) {
                    throw new Error(data.message || 'the upload failed.');
                }
                insertImage(data.url);
            } catch (error) {
                errors.push(`${file.name}: ${error.message}`);
            } finally {
                uploads--;
            }
        }

        showMessage(errors.join(' '), true);
    }

    function insertImageFromUrl() {
        const input = find('[data-rte-image-url]');
        const url = input.value.trim();
        if (!SAFE_IMAGE.test(url)) {
            showMessage('Enter an image address starting with https://', true);
            return;
        }
        showMessage('');
        insertImage(url);
        input.value = '';
        togglePanel(null);
    }

    function deleteImage() {
        record();
        const image = selectedImage;
        selectImage(null);
        image.remove();
        record();
    }

    function styleImage(align, width) {
        record();
        const classes = selectedImage.classList;

        if (align) {
            classes.remove('rte-img-left', 'rte-img-center', 'rte-img-right');
            classes.add(`rte-img-${align}`);
            // Text only wraps beside an image that leaves room for it.
            if (align !== 'center' && !/rte-w-(25|33|50|75)/.test(selectedImage.className)) {
                classes.remove('rte-w-100');
                classes.add('rte-w-50');
            }
        } else {
            classes.remove('rte-w-25', 'rte-w-33', 'rte-w-50', 'rte-w-75', 'rte-w-100');
            if (width) {
                classes.add(`rte-w-${width}`);
            }
        }

        record();
        refreshState();
    }

    /* ---------- Tables ---------- */

    function newCell(tag) {
        const cell = document.createElement(tag);
        cell.append(document.createElement('br'));

        return cell;
    }

    function newRow(columns, tag = 'td') {
        const row = document.createElement('tr');
        for (let i = 0; i < columns; i++) {
            row.append(newCell(tag));
        }

        return row;
    }

    function insertTable() {
        const read = (selector, max) => Math.min(max, Math.max(1, parseInt(find(selector).value, 10) || 1));
        const rows = read('[data-rte-table-rows]', 50);
        const columns = read('[data-rte-table-cols]', 10);
        const hasHeader = find('[data-rte-table-header]').checked;

        const table = document.createElement('table');
        const body = document.createElement('tbody');
        for (let i = 0; i < rows; i++) {
            body.append(newRow(columns, hasHeader && i === 0 ? 'th' : 'td'));
        }
        table.append(body);

        togglePanel(null);
        insertBlock(table);
        placeCaret(table.rows[0].cells[0], true);
        record();
    }

    function toggleHeaderRow(table) {
        const first = table.rows[0];
        const tag = first.cells[0].tagName === 'TH' ? 'td' : 'th';

        Array.from(first.cells).forEach((old) => {
            const changed = document.createElement(tag);
            Array.from(old.attributes).forEach((attribute) => changed.setAttribute(attribute.name, attribute.value));
            changed.append(...old.childNodes);
            old.replaceWith(changed);
        });
    }

    function editTable(action) {
        const cell = closest('td,th');
        if (!cell) {
            return;
        }
        record();

        const row = cell.parentNode;
        const table = cell.closest('table');
        const index = cell.cellIndex;
        let focus = cell;

        const removeTable = () => {
            focus = table.nextElementSibling || table.previousElementSibling || surface;
            table.remove();
        };

        switch (action) {
            case 'row-above':
            case 'row-below': {
                const added = newRow(row.cells.length);
                row[action === 'row-above' ? 'before' : 'after'](added);
                focus = added.cells[index];
                break;
            }
            case 'col-left':
            case 'col-right':
                Array.from(table.rows).forEach((each) => {
                    const reference = each.cells[Math.min(index, each.cells.length - 1)];
                    reference[action === 'col-left' ? 'before' : 'after'](newCell(reference.tagName));
                });
                focus = row.cells[action === 'col-left' ? index : index + 1];
                break;
            case 'header':
                toggleHeaderRow(table);
                focus = row.cells[index];
                break;
            case 'striped':
            case 'plain':
                table.classList.toggle(`rte-table-${action}`);
                if (!table.className) {
                    table.removeAttribute('class');
                }
                break;
            case 'delete-row':
                if (table.rows.length === 1) {
                    removeTable();
                } else {
                    const next = table.rows[row.rowIndex + 1] || table.rows[row.rowIndex - 1];
                    row.remove();
                    focus = next.cells[Math.min(index, next.cells.length - 1)];
                }
                break;
            case 'delete-col':
                if (row.cells.length === 1) {
                    removeTable();
                } else {
                    Array.from(table.rows).forEach((each) => each.cells[index]?.remove());
                    focus = row.cells[Math.min(index, row.cells.length - 1)];
                }
                break;
            case 'delete-table':
                removeTable();
                break;
        }

        placeCaret(focus);
        record();
        refreshState();
    }

    function moveToNextCell(backwards) {
        const cell = closest('td,th');
        if (!cell) {
            return false;
        }
        const cells = Array.from(cell.closest('table').querySelectorAll('td,th'));
        const next = cells[cells.indexOf(cell) + (backwards ? -1 : 1)];
        if (next) {
            placeCaret(next);
        } else if (!backwards) {
            editTable('row-below');
            placeCaret(closest('tr').cells[0]);
        }

        return true;
    }

    /* ---------- Panels, links, HTML view, full screen ---------- */

    function togglePanel(name) {
        wrap.querySelectorAll('[data-rte-panel]').forEach((panel) => {
            panel.hidden = panel.dataset.rtePanel !== name || !panel.hidden;
        });
        wrap.querySelectorAll('[data-rte-panel-toggle]').forEach((button) => {
            button.classList.toggle('is-active', !find(`[data-rte-panel="${button.dataset.rtePanelToggle}"]`).hidden);
        });

        if (name === 'link' && !find('[data-rte-panel="link"]').hidden) {
            const link = closest('a');
            linkInput.value = link ? link.getAttribute('href') || '' : '';
            linkBlank.checked = !!link && link.target === '_blank';
            linkInput.focus();
        }
    }

    function applyLink() {
        let url = linkInput.value.trim();
        if (!url) {
            return;
        }
        if (!SAFE_LINK.test(url)) {
            url = url.includes('@') && !url.includes('/') ? `mailto:${url}` : `https://${url}`;
        }

        record();
        restoreSelection();
        let link = closest('a');

        if (!link && savedRange.collapsed) {
            link = document.createElement('a');
            link.textContent = url;
            savedRange.insertNode(link);
        } else if (!link) {
            // A throwaway address finds the links this creates, which may be
            // several when the selection spans paragraphs.
            document.execCommand('createLink', false, '#rte-new-link');
        }

        (link ? [link] : surface.querySelectorAll('a[href="#rte-new-link"]')).forEach((el) => {
            el.setAttribute('href', url);
            if (linkBlank.checked) {
                el.target = '_blank';
            } else {
                el.removeAttribute('target');
            }
        });

        record();
        togglePanel(null);
    }

    function removeLink() {
        const link = closest('a');
        if (link) {
            record();
            link.replaceWith(...link.childNodes);
            record();
        } else {
            exec('unlink');
        }
        togglePanel(null);
    }

    function toggleCodeView() {
        const isOpening = code.hidden;
        selectImage(null);
        togglePanel(null);

        if (isOpening) {
            record();
            code.value = current.replace(/(<\/(?:p|h[345]|ul|ol|li|table|tbody|thead|tr|td|th|blockquote)>|<hr>|<(?:ul|ol|table|tbody|thead|tr)\b[^>]*>)(?!\n)/g, '$1\n');
        } else {
            surface.innerHTML = cleanHtml(code.value, true);
            record();
        }

        code.hidden = !isOpening;
        surface.hidden = isOpening;
        wrap.classList.toggle('is-code', isOpening);
        find('[data-rte-context="table"]').hidden = true;
        (isOpening ? code : surface).focus();
    }

    function toggleFullscreen(force) {
        const isOn = wrap.classList.toggle('is-fullscreen', force);
        document.body.classList.toggle('rte-no-scroll', isOn);
    }

    const actions = {
        undo: () => travel(-1),
        redo: () => travel(1),
        rule: () => {
            insertBlock(document.createElement('hr'));
            record();
        },
        code: toggleCodeView,
        section: addSection,
        fullscreen: () => toggleFullscreen(),
        'link-apply': applyLink,
        'link-remove': removeLink,
        'image-browse': () => fileInput.click(),
        'image-url': insertImageFromUrl,
        'image-delete': deleteImage,
        'table-insert': insertTable,
    };

    /* ---------- Events ---------- */

    // Keeps the text selection while a toolbar button is pressed.
    wrap.addEventListener('mousedown', (event) => {
        if (event.target.closest('button')) {
            event.preventDefault();
        }
    });

    wrap.addEventListener('click', (event) => {
        const button = event.target.closest('button');
        if (!button) {
            return;
        }
        const data = button.dataset;

        if (data.rteAction) {
            actions[data.rteAction]();
        } else if (data.rteCommand) {
            exec(data.rteCommand);
        } else if (data.rtePanelToggle) {
            togglePanel(data.rtePanelToggle);
        } else if (data.rteAlign) {
            exec({ left: 'justifyLeft', center: 'justifyCenter', right: 'justifyRight', justify: 'justifyFull' }[data.rteAlign], undefined, true);
        } else if (data.rteColor !== undefined) {
            applyColor('foreColor', 'color', data.rteColor);
        } else if (data.rteHighlight !== undefined) {
            applyColor('hiliteColor', 'background-color', data.rteHighlight);
        } else if (data.rteTable) {
            editTable(data.rteTable);
        } else if (selectedImage && (data.rteImageAlign || data.rteImageWidth !== undefined)) {
            styleImage(data.rteImageAlign, data.rteImageWidth);
        }
    });

    blockSelect.addEventListener('change', () => exec('formatBlock', blockSelect.value));

    iconSelect?.addEventListener('change', () => applyIcon(iconSelect.value));

    find('[data-rte-line-spacing]').addEventListener('change', (event) => {
        if (event.target.value) {
            applyListSpacing(event.target.value);
            event.target.selectedIndex = 0;
        }
    });

    fileInput.addEventListener('change', () => {
        uploadImages(Array.from(fileInput.files));
        fileInput.value = '';
        togglePanel(null);
    });

    altInput.addEventListener('input', () => {
        if (selectedImage) {
            selectedImage.setAttribute('alt', altInput.value);
            sync();
        }
    });
    altInput.addEventListener('change', record);

    wrap.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && wrap.classList.contains('is-fullscreen')) {
            toggleFullscreen(false);
        }
        // Enter in one of the panels' own fields would submit the product form.
        if (event.key === 'Enter' && event.target.tagName === 'INPUT') {
            event.preventDefault();
            event.target.closest('[data-rte-panel]')
                ?.querySelector('[data-rte-action="link-apply"],[data-rte-action="image-url"],[data-rte-action="table-insert"]')
                ?.click();
        }
    });

    surface.addEventListener('keydown', (event) => {
        const key = event.key.toLowerCase();

        if (event.ctrlKey || event.metaKey) {
            if (key === 'z' || key === 'y') {
                event.preventDefault();
                travel(key === 'y' || event.shiftKey ? 1 : -1);
            } else if (key === 'k') {
                event.preventDefault();
                togglePanel('link');
            }
        } else if (key === 'tab' && moveToNextCell(event.shiftKey)) {
            event.preventDefault();
        } else if ((key === 'delete' || key === 'backspace') && selectedImage) {
            event.preventDefault();
            deleteImage();
        } else if (selectedImage && key !== 'shift') {
            selectImage(null);
        }
    });

    surface.addEventListener('focus', () => {
        if (!surface.firstChild) {
            surface.innerHTML = '<p><br></p>';
            placeCaret(surface.firstChild, true);
        }
    });

    surface.addEventListener('input', () => {
        if (selectedImage && !surface.contains(selectedImage)) {
            selectImage(null);
        }
        sync();
        clearTimeout(historyTimer);
        historyTimer = setTimeout(record, 400);
    });
    surface.addEventListener('blur', record);

    surface.addEventListener('click', (event) => {
        const image = event.target.closest('img');
        if (image) {
            const range = document.createRange();
            range.setStartAfter(image);
            applyRange(range);
        }
        selectImage(image);
        if (event.target.closest('a')) {
            event.preventDefault();
        }
    });

    surface.addEventListener('paste', (event) => {
        const html = event.clipboardData.getData('text/html');
        const images = Array.from(event.clipboardData.files).filter((file) => file.type.startsWith('image/'));
        const cleaned = html ? cleanHtml(html, false) : '';

        if (images.length && !cleaned.replace(/<[^>]*>/g, '').trim()) {
            event.preventDefault();
            uploadImages(images);
        } else if (cleaned) {
            event.preventDefault();
            exec('insertHTML', cleaned);
        }
    });

    surface.addEventListener('dragover', (event) => {
        if (event.dataTransfer.types.includes('Files')) {
            event.preventDefault();
            surface.classList.add('is-dropping');
        }
    });
    surface.addEventListener('dragleave', () => surface.classList.remove('is-dropping'));
    surface.addEventListener('drop', (event) => {
        surface.classList.remove('is-dropping');
        const files = Array.from(event.dataTransfer.files);
        if (!files.length) {
            return;
        }
        event.preventDefault();
        const range = document.caretRangeFromPoint?.(event.clientX, event.clientY);
        if (range && surface.contains(range.startContainer)) {
            applyRange(range);
        }
        uploadImages(files);
    });

    code.addEventListener('input', () => {
        source.value = code.value;
        source.dispatchEvent(new Event('input', { bubbles: true }));
    });

    source.form?.addEventListener('submit', (event) => {
        if (uploads > 0) {
            event.preventDefault();
            event.stopImmediatePropagation();
            showMessage('Wait for the image upload to finish, then save again.', true);
        } else if (code.hidden) {
            record();
        }
    });

    // Lets a script on the page replace the whole text as one undoable edit.
    wrap.addEventListener('rte:set-html', (event) => {
        if (!code.hidden) {
            toggleCodeView();
        }
        record();
        selectImage(null);
        surface.innerHTML = cleanHtml(event.detail, true);
        record();
    });

    // Also catches scripts on the page filling in the surface directly, such
    // as the AliExpress prefill.
    new MutationObserver(refreshCount).observe(surface, { childList: true, characterData: true, subtree: true });
    refreshCount();
}

// Enter starts a new <p> instead of the browser's default <div>.
document.execCommand('defaultParagraphSeparator', false, 'p');

document.querySelectorAll('[data-rich-text-editor]').forEach(setupEditor);
