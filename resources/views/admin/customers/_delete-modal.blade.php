{{-- One shared dialog; a [data-delete-customer] button fills it in. --}}
<div class="modal fade" id="deleteCustomerModal" tabindex="-1" aria-labelledby="deleteCustomerModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" class="modal-content" id="deleteCustomerForm" action="{{ old('delete_customer_url') }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="delete_customer_url" id="deleteCustomerUrl" value="{{ old('delete_customer_url') }}">
            <input type="hidden" name="delete_customer_email" id="deleteCustomerExpectedInput" value="{{ old('delete_customer_email') }}">
            <div class="modal-header">
                <h5 class="modal-title" id="deleteCustomerModalLabel"><i class="bi bi-trash3 text-danger me-2"></i>Delete <span id="deleteCustomerName">customer</span>'s account</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small mb-2">This permanently deletes the account, its saved items and sign-in. <strong>It cannot be undone.</strong></p>
                <div class="alert alert-info small py-2 d-none" id="deleteCustomerOrdersNote">
                    <i class="bi bi-info-circle me-1"></i>Their <span id="deleteCustomerOrderCount"></span> stay in the Order Queue as guest orders.
                </div>
                <label for="confirmCustomerEmail" class="form-label small">Type the email <strong id="deleteCustomerExpected">{{ old('delete_customer_email') }}</strong> to confirm</label>
                <input type="text" name="confirm_email" id="confirmCustomerEmail" class="form-control" autocomplete="off" required>
                @error('confirm_email')
                    <div class="text-danger small mt-1">{{ $message }}</div>
                @enderror
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger" id="deleteCustomerSubmit" disabled>Delete permanently</button>
            </div>
        </form>
    </div>
</div>

<script>
    (function () {
        var modalEl = document.getElementById('deleteCustomerModal');
        var form = document.getElementById('deleteCustomerForm');
        var input = document.getElementById('confirmCustomerEmail');
        var submit = document.getElementById('deleteCustomerSubmit');
        var expected = document.getElementById('deleteCustomerExpectedInput');

        function sync() {
            submit.disabled = input.value.trim().toLowerCase() !== expected.value.toLowerCase();
        }

        // Capture, so a clickable row underneath never sees the click.
        document.addEventListener('click', function (event) {
            var button = event.target.closest('[data-delete-customer]');
            if (!button) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();

            var orders = parseInt(button.dataset.orders || '0', 10);
            form.action = button.dataset.url;
            document.getElementById('deleteCustomerUrl').value = button.dataset.url;
            document.getElementById('deleteCustomerName').textContent = button.dataset.name;
            document.getElementById('deleteCustomerExpected').textContent = button.dataset.email;
            expected.value = button.dataset.email;
            document.getElementById('deleteCustomerOrderCount').textContent = orders + (orders === 1 ? ' order' : ' orders');
            document.getElementById('deleteCustomerOrdersNote').classList.toggle('d-none', orders === 0);
            input.value = '';
            sync();
            window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }, true);

        input.addEventListener('input', sync);
        modalEl.addEventListener('shown.bs.modal', function () { input.focus(); });

        @if ($errors->has('confirm_email') && old('delete_customer_url'))
            document.addEventListener('DOMContentLoaded', function () {
                window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
            });
        @endif
    })();
</script>
