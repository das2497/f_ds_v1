@props(['name', 'id' => null, 'rows' => 5, 'placeholder' => '', 'icons' => [], 'section' => null])

@php
    $id = $id ?? $name.'Field';
    $swatches = ['#111827', '#64748B', '#DC2626', '#EA580C', '#CA8A04', '#16A34A', '#0891B2', '#2563EB', '#7C3AED', '#DB2777'];
    $highlights = ['#FEF08A', '#BBF7D0', '#BFDBFE', '#FBCFE8', '#FED7AA', '#E2E8F0'];
@endphp

<div class="rich-text-editor" data-rich-text-editor data-upload-url="{{ route('admin.products.description-images') }}">
    <div class="rich-text-editor__toolbar" role="toolbar" aria-label="Text formatting">
        <button type="button" class="rich-text-editor__btn" data-rte-action="undo" title="Undo (Ctrl+Z)"><i class="bi bi-arrow-counterclockwise"></i></button>
        <button type="button" class="rich-text-editor__btn" data-rte-action="redo" title="Redo (Ctrl+Y)"><i class="bi bi-arrow-clockwise"></i></button>
        <span class="rich-text-editor__divider"></span>
        <select class="rich-text-editor__select" data-rte-block title="Text style" aria-label="Text style">
            <option value="p">Paragraph</option>
            <option value="h3">Heading</option>
            <option value="h4">Subheading</option>
            <option value="h5">Small heading</option>
            <option value="blockquote">Quote</option>
        </select>
        @if ($icons)
            <select class="rich-text-editor__select" data-rte-icon title="Icon of the heading you clicked" aria-label="Heading icon">
                <option value="">Icon</option>
                @foreach ($icons as $icon)
                    <option value="bi-{{ $icon }}">{{ Str::headline($icon) }}</option>
                @endforeach
            </select>
        @endif
        @if ($section)
            <button type="button" class="rich-text-editor__btn" data-rte-action="section" data-rte-section="{{ $section }}" title="Add a section"><i class="bi bi-plus-square"></i></button>
        @endif
        <span class="rich-text-editor__divider"></span>
        <button type="button" class="rich-text-editor__btn" data-rte-command="bold" title="Bold (Ctrl+B)"><i class="bi bi-type-bold"></i></button>
        <button type="button" class="rich-text-editor__btn" data-rte-command="italic" title="Italic (Ctrl+I)"><i class="bi bi-type-italic"></i></button>
        <button type="button" class="rich-text-editor__btn" data-rte-command="underline" title="Underline (Ctrl+U)"><i class="bi bi-type-underline"></i></button>
        <button type="button" class="rich-text-editor__btn" data-rte-command="strikeThrough" title="Strikethrough"><i class="bi bi-type-strikethrough"></i></button>
        <button type="button" class="rich-text-editor__btn" data-rte-panel-toggle="color" title="Text and highlight color"><i class="bi bi-palette"></i></button>
        <span class="rich-text-editor__divider"></span>
        <button type="button" class="rich-text-editor__btn" data-rte-align="left" title="Align left"><i class="bi bi-text-left"></i></button>
        <button type="button" class="rich-text-editor__btn" data-rte-align="center" title="Align center"><i class="bi bi-text-center"></i></button>
        <button type="button" class="rich-text-editor__btn" data-rte-align="right" title="Align right"><i class="bi bi-text-right"></i></button>
        <button type="button" class="rich-text-editor__btn" data-rte-align="justify" title="Justify"><i class="bi bi-justify"></i></button>
        <span class="rich-text-editor__divider"></span>
        <button type="button" class="rich-text-editor__btn" data-rte-command="insertUnorderedList" title="Bullet list"><i class="bi bi-list-ul"></i></button>
        <button type="button" class="rich-text-editor__btn" data-rte-command="insertOrderedList" title="Numbered list"><i class="bi bi-list-ol"></i></button>
        <select class="rich-text-editor__select" data-rte-line-spacing title="List line spacing" aria-label="List line spacing">
            <option value="" selected>List spacing</option>
            <option value="1.3|2">Compact</option>
            <option value="1.5|6">Normal</option>
            <option value="1.7|10">Relaxed</option>
            <option value="2|16">Loose</option>
        </select>
        <span class="rich-text-editor__divider"></span>
        <button type="button" class="rich-text-editor__btn" data-rte-panel-toggle="link" title="Link (Ctrl+K)"><i class="bi bi-link-45deg"></i></button>
        <button type="button" class="rich-text-editor__btn" data-rte-panel-toggle="image" title="Insert image"><i class="bi bi-image"></i></button>
        <button type="button" class="rich-text-editor__btn" data-rte-panel-toggle="table" title="Insert table"><i class="bi bi-table"></i></button>
        <button type="button" class="rich-text-editor__btn" data-rte-action="rule" title="Divider line"><i class="bi bi-hr"></i></button>
        <span class="rich-text-editor__divider"></span>
        <button type="button" class="rich-text-editor__btn" data-rte-command="removeFormat" title="Clear formatting"><i class="bi bi-eraser"></i></button>
        <button type="button" class="rich-text-editor__btn" data-rte-action="code" title="Edit HTML"><i class="bi bi-code-slash"></i></button>
        <button type="button" class="rich-text-editor__btn" data-rte-action="fullscreen" title="Full screen"><i class="bi bi-arrows-fullscreen"></i></button>
    </div>

    <div class="rich-text-editor__panel" data-rte-panel="color" hidden>
        <span>Text</span>
        @foreach ($swatches as $color)
            <button type="button" class="rich-text-editor__swatch" data-rte-color="{{ $color }}" style="background:{{ $color }}" title="{{ $color }}" aria-label="Text color {{ $color }}"></button>
        @endforeach
        <button type="button" class="rich-text-editor__text-btn" data-rte-color="">Default</button>
        <span class="rich-text-editor__divider"></span>
        <span>Highlight</span>
        @foreach ($highlights as $color)
            <button type="button" class="rich-text-editor__swatch" data-rte-highlight="{{ $color }}" style="background:{{ $color }}" title="{{ $color }}" aria-label="Highlight {{ $color }}"></button>
        @endforeach
        <button type="button" class="rich-text-editor__text-btn" data-rte-highlight="">None</button>
    </div>

    <div class="rich-text-editor__panel" data-rte-panel="link" hidden>
        <input type="text" class="form-control form-control-sm" data-rte-link-url placeholder="https://… or /products/…" aria-label="Link address">
        <label><input type="checkbox" data-rte-link-blank> Open in new tab</label>
        <button type="button" class="rich-text-editor__text-btn" data-rte-action="link-apply">Apply</button>
        <button type="button" class="rich-text-editor__text-btn" data-rte-action="link-remove">Remove link</button>
    </div>

    <div class="rich-text-editor__panel" data-rte-panel="image" hidden>
        <button type="button" class="rich-text-editor__text-btn" data-rte-action="image-browse"><i class="bi bi-upload"></i> Upload images</button>
        <input type="file" accept="image/jpeg,image/png,image/webp" multiple hidden data-rte-image-file>
        <span>or</span>
        <input type="text" class="form-control form-control-sm" data-rte-image-url placeholder="Image address (https://…)" aria-label="Image address">
        <button type="button" class="rich-text-editor__text-btn" data-rte-action="image-url">Insert</button>
        <span>You can also drop or paste images into the text. JPG, PNG or WebP, 5MB max.</span>
    </div>

    <div class="rich-text-editor__panel" data-rte-panel="table" hidden>
        <label>Rows <input type="number" class="form-control form-control-sm" min="1" max="50" value="4" data-rte-table-rows></label>
        <label>Columns <input type="number" class="form-control form-control-sm" min="1" max="10" value="2" data-rte-table-cols></label>
        <label><input type="checkbox" checked data-rte-table-header> Header row</label>
        <button type="button" class="rich-text-editor__text-btn" data-rte-action="table-insert">Insert table</button>
    </div>

    <div class="rich-text-editor__panel" data-rte-context="table" hidden>
        <strong>Table</strong>
        <button type="button" class="rich-text-editor__text-btn" data-rte-table="row-above">+ Row above</button>
        <button type="button" class="rich-text-editor__text-btn" data-rte-table="row-below">+ Row below</button>
        <button type="button" class="rich-text-editor__text-btn" data-rte-table="col-left">+ Column left</button>
        <button type="button" class="rich-text-editor__text-btn" data-rte-table="col-right">+ Column right</button>
        <span class="rich-text-editor__divider"></span>
        <button type="button" class="rich-text-editor__text-btn" data-rte-table="header">Header row</button>
        <button type="button" class="rich-text-editor__text-btn" data-rte-table="striped">Striped</button>
        <button type="button" class="rich-text-editor__text-btn" data-rte-table="plain">No borders</button>
        <span class="rich-text-editor__divider"></span>
        <button type="button" class="rich-text-editor__text-btn is-danger" data-rte-table="delete-row">Delete row</button>
        <button type="button" class="rich-text-editor__text-btn is-danger" data-rte-table="delete-col">Delete column</button>
        <button type="button" class="rich-text-editor__text-btn is-danger" data-rte-table="delete-table">Delete table</button>
    </div>

    <div class="rich-text-editor__panel" data-rte-context="image" hidden>
        <strong>Image</strong>
        <button type="button" class="rich-text-editor__text-btn" data-rte-image-align="left" title="Text wraps on the right">Left</button>
        <button type="button" class="rich-text-editor__text-btn" data-rte-image-align="center">Center</button>
        <button type="button" class="rich-text-editor__text-btn" data-rte-image-align="right" title="Text wraps on the left">Right</button>
        <span class="rich-text-editor__divider"></span>
        @foreach ([25, 33, 50, 75, 100] as $width)
            <button type="button" class="rich-text-editor__text-btn" data-rte-image-width="{{ $width }}">{{ $width }}%</button>
        @endforeach
        <button type="button" class="rich-text-editor__text-btn" data-rte-image-width="">Original</button>
        <span class="rich-text-editor__divider"></span>
        <input type="text" class="form-control form-control-sm" data-rte-image-alt maxlength="250" placeholder="Describe the image (alt text, helps SEO)" aria-label="Alt text">
        <button type="button" class="rich-text-editor__text-btn is-danger" data-rte-action="image-delete">Delete</button>
    </div>

    <div class="rich-text-editor__surface rich-content" contenteditable="true" role="textbox" aria-multiline="true" aria-label="{{ Str::headline($name) }}" data-rte-surface data-placeholder="{{ $placeholder }}" style="min-height:{{ max($rows, 10) * 1.6 }}rem"></div>
    <textarea class="rich-text-editor__code" data-rte-code spellcheck="false" aria-label="HTML" hidden></textarea>
    <div class="rich-text-editor__status"><span data-rte-message role="status"></span><span data-rte-count></span></div>
    <textarea name="{{ $name }}" id="{{ $id }}" data-rte-source {{ $attributes->merge(['class' => 'd-none']) }}>{{ $slot }}</textarea>
</div>
@error($name)
    <div class="text-danger small mt-1">{{ $message }}</div>
@enderror

@once
    @vite(['resources/js/rich-text-editor.js'])
@endonce
