{{-- Pass $aiUrl and $aiSource (the vendor's name) to offer the "Write with AI" button. --}}
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h6 class="mb-0"><i class="bi bi-card-text me-2 text-muted-slate"></i>Shop Listing Details</h6>
    @isset($aiUrl)
        <button type="button" class="btn btn-sm btn-outline-primary" id="aiListingBtn" data-url="{{ $aiUrl }}" data-source="{{ $aiSource }}"><i class="bi bi-stars"></i> Write with AI from {{ $aiSource }}</button>
    @endisset
</div>
@isset($aiUrl)
    <div class="small mb-3" id="aiListingStatus" role="status" hidden></div>
    <script>
        // Fills the listing fields for review. Nothing is saved until the
        // form itself is.
        (function () {
            var button = document.getElementById('aiListingBtn');
            var form = button.form;
            var status = document.getElementById('aiListingStatus');
            var fieldNames = ['title', 'short_description', 'slug', 'meta_title', 'meta_description'];
            var label = button.innerHTML;

            // Looked up on use: these inputs come after this script in the page.
            function highlightFields() {
                return Array.from(form.querySelectorAll('[name^="highlights["]'));
            }

            function storyFields(name) {
                return Array.from(form.querySelectorAll('[name^="story_sections["][name$="[' + name + ']"]'));
            }

            function read() {
                var values = {
                    description: form.elements.description.value,
                    highlights: highlightFields().map(function (field) { return field.value; }),
                    story_sections: storyFields('heading').map(function (field, i) {
                        return { icon: storyFields('icon')[i].value, heading: field.value, text: storyFields('text')[i].value };
                    }),
                };
                fieldNames.forEach(function (name) { values[name] = form.elements[name].value; });
                return values;
            }

            function fill(values) {
                fieldNames.forEach(function (name) {
                    form.elements[name].value = values[name];
                    form.elements[name].dispatchEvent(new Event('input', { bubbles: true }));
                });
                highlightFields().forEach(function (field, i) { field.value = values.highlights[i] || ''; });
                ['icon', 'heading', 'text'].forEach(function (name) {
                    storyFields(name).forEach(function (field, i) {
                        var section = values.story_sections[i];
                        field.value = section ? section[name] : (name === 'icon' ? field.options[0].value : '');
                    });
                });
                form.querySelector('[data-rich-text-editor]').dispatchEvent(new CustomEvent('rte:set-html', { detail: values.description }));
            }

            // What the unsaved form adds to the vendor's data: which product
            // it is, and the category and variants chosen so far.
            function formFacts() {
                var facts = new FormData();
                var values = new FormData(form);
                var rows = {};

                ['candidate_id', 'source_url', 'description'].forEach(function (name) {
                    if (values.get(name)) facts.append(name, values.get(name));
                });

                var category = ['category_id', 'subcategory_id'].map(function (name) {
                    var select = form.elements[name];
                    return select && select.value ? select.selectedOptions[0].textContent.trim() : '';
                }).filter(Boolean).join(' > ');
                facts.append('category', category);

                values.forEach(function (value, name) {
                    var match = name.match(/^variants\[(\w+)\]\[(list|option_label|color|size)\]$/);
                    if (match) (rows[match[1]] = rows[match[1]] || {})[match[2]] = String(value).trim();
                });
                // Where variants have a "list" tick box, only ticked ones are sold.
                var hasTicks = !! form.querySelector('[name^="variants["][name$="[list]"]');
                Object.values(rows).forEach(function (row) {
                    var label = [row.color, row.size].filter(Boolean).join(' / ') || row.option_label;
                    if (label && (! hasTicks || row.list)) facts.append('options[]', label.slice(0, 255));
                });

                return facts;
            }

            function show(message, className) {
                status.hidden = false;
                status.className = 'small mb-3 ' + className;
                status.textContent = message;
            }

            button.addEventListener('click', function () {
                button.disabled = true;
                button.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Writing…';
                show('Reading the ' + button.dataset.source + ' details and writing your listing. This can take up to a minute.', 'text-muted-slate');

                fetch(button.dataset.url, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                    body: formFacts(),
                }).then(function (response) {
                    return response.json().catch(function () { return {}; }).then(function (data) {
                        if (! response.ok || ! data.listing) {
                            throw new Error(data.message || 'Something went wrong. Please try again.');
                        }
                        return data;
                    });
                }).then(function (data) {
                    var previous = read();
                    fill(data.listing);

                    show('Filled in. Check it before you save. ', 'text-success');
                    var undo = document.createElement('button');
                    undo.type = 'button';
                    undo.className = 'btn btn-link btn-sm p-0 align-baseline';
                    undo.textContent = 'Put the old text back';
                    undo.addEventListener('click', function () {
                        fill(previous);
                        show('The old text is back.', 'text-muted-slate');
                    });
                    status.append(undo);

                    if (data.unverified_numbers.length) {
                        var warning = document.createElement('div');
                        warning.className = 'text-danger';
                        warning.textContent = 'Not found in the ' + button.dataset.source + ' details, so check before saving: ' + data.unverified_numbers.join(', ');
                        status.append(warning);
                    }
                }).catch(function (error) {
                    show(error.message, 'text-danger');
                }).finally(function () {
                    button.disabled = false;
                    button.innerHTML = label;
                });
            });
        })();
    </script>
@endisset
