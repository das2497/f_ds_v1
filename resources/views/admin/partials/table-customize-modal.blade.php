{{--
    The shared "Customize" dialog for admin tables: tick columns, drag or
    arrow them into order, pick a page size. Expects $title, $action,
    $preferences (a TableLayoutPreferences class name), $columns,
    $allColumns and $pageSize.
--}}
<div class="modal fade" id="customizeQueueModal" tabindex="-1" aria-labelledby="customizeQueueLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="{{ $action }}" class="modal-content" id="customizeQueueForm">
            @csrf
            @method('PUT')
            <div class="modal-header">
                <h5 class="modal-title" id="customizeQueueLabel"><i class="bi bi-layout-three-columns me-2 text-accent"></i>{{ $title }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted-slate mb-2">Tick the columns to show. Drag a row, or use the arrows, to change the order. Only your own view changes.</p>
                <ul class="list-group mb-3" id="queueColumnList">
                    @foreach ($allColumns as $column)
                        @php $required = $column === $preferences::REQUIRED_COLUMN; @endphp
                        <li class="list-group-item d-flex align-items-center gap-2 py-2" draggable="true" data-column="{{ $column }}">
                            <i class="bi bi-grip-vertical text-muted-slate queue-drag-handle" aria-hidden="true"></i>
                            <input class="form-check-input m-0" type="checkbox" name="columns[]" value="{{ $column }}" id="col-{{ $column }}"
                                   @checked(in_array($column, $columns, true)) @if ($required) checked onclick="return false" @endif>
                            <label class="form-check-label flex-grow-1 small" for="col-{{ $column }}">
                                {{ $preferences::COLUMNS[$column]['label'] }}
                                @if ($required)<span class="text-muted-slate">(always shown)</span>@endif
                            </label>
                            <button type="button" class="btn btn-sm btn-light py-0 px-1" data-move="up" aria-label="Move {{ $preferences::COLUMNS[$column]['label'] }} up"><i class="bi bi-arrow-up"></i></button>
                            <button type="button" class="btn btn-sm btn-light py-0 px-1" data-move="down" aria-label="Move {{ $preferences::COLUMNS[$column]['label'] }} down"><i class="bi bi-arrow-down"></i></button>
                        </li>
                    @endforeach
                </ul>
                <label for="defaultPageSize" class="form-label small">Rows per page (default)</label>
                <select name="per_page" id="defaultPageSize" class="form-select form-select-sm" style="width:auto">
                    @foreach ($preferences::PAGE_SIZES as $size)
                        <option value="{{ $size }}" @selected($pageSize === $size)>{{ $size }}</option>
                    @endforeach
                </select>
            </div>
            <div class="modal-footer justify-content-between">
                <button type="submit" name="reset" value="1" class="btn btn-sm btn-link text-decoration-none" formnovalidate>Reset to default</button>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-accent">Save layout</button>
                </div>
            </div>
        </form>
    </div>
</div>

<style>
    .table-sort-link { color: inherit; text-decoration: none; display: inline-flex; align-items: center; gap: 0.25rem; }
    .table-sort-link:hover, .table-sort-link.is-active { color: var(--color-accent); }
    #queueColumnList .list-group-item.is-dragging { opacity: 0.5; }
    .queue-drag-handle { cursor: grab; }
</style>

<script>
    (function () {
        var list = document.getElementById('queueColumnList');
        var dragged = null;

        list.addEventListener('click', function (event) {
            var button = event.target.closest('[data-move]');
            if (!button) {
                return;
            }
            var item = button.closest('li');
            if (button.dataset.move === 'up' && item.previousElementSibling) {
                list.insertBefore(item, item.previousElementSibling);
            } else if (button.dataset.move === 'down' && item.nextElementSibling) {
                list.insertBefore(item.nextElementSibling, item);
            }
            button.focus();
        });

        list.addEventListener('dragstart', function (event) {
            dragged = event.target.closest('li');
            dragged.classList.add('is-dragging');
            event.dataTransfer.effectAllowed = 'move';
        });
        list.addEventListener('dragend', function () {
            if (dragged) {
                dragged.classList.remove('is-dragging');
            }
            dragged = null;
        });
        list.addEventListener('dragover', function (event) {
            var over = event.target.closest('li');
            if (!dragged || !over || over === dragged) {
                return;
            }
            event.preventDefault();
            var rect = over.getBoundingClientRect();
            var after = event.clientY > rect.top + rect.height / 2;
            list.insertBefore(dragged, after ? over.nextSibling : over);
        });
    })();
</script>
