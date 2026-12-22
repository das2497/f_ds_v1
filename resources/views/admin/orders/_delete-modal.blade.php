{{-- One shared dialog; a [data-delete-order] button fills it in. --}}
<div class="modal fade" id="deleteOrderModal" tabindex="-1" aria-labelledby="deleteOrderModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" class="modal-content" id="deleteOrderForm" action="{{ old('delete_order_url') }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="delete_order_url" id="deleteOrderUrl" value="{{ old('delete_order_url') }}">
            <div class="modal-header">
                <h5 class="modal-title" id="deleteOrderModalLabel"><i class="bi bi-trash3 text-danger me-2"></i>Delete order <span id="deleteOrderNumber">#{{ old('confirm_order_number_expected') }}</span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small mb-2">This permanently deletes the order with its items, payment record, vendor orders, shipments, refunds and notes. <strong>It cannot be undone.</strong></p>
                <div class="alert alert-warning small py-2 d-none" id="deleteOrderVendorWarning">
                    <i class="bi bi-exclamation-triangle me-1"></i>This order was already sent to a vendor. Deleting it here does <strong>not</strong> cancel it with the vendor — cancel it there first if it shouldn't ship.
                </div>
                <div class="alert alert-warning small py-2 d-none" id="deleteOrderPaidWarning">
                    <i class="bi bi-exclamation-triangle me-1"></i>The customer paid for this order. Deleting it does <strong>not</strong> refund them — refund it first if needed.
                </div>
                <label for="confirmOrderNumber" class="form-label small">Type the order number <strong id="deleteOrderExpected">{{ old('confirm_order_number_expected') }}</strong> to confirm</label>
                <input type="hidden" name="confirm_order_number_expected" id="deleteOrderExpectedInput" value="{{ old('confirm_order_number_expected') }}">
                <input type="text" name="confirm_order_number" id="confirmOrderNumber" class="form-control" autocomplete="off" required>
                @error('confirm_order_number')
                    <div class="text-danger small mt-1">{{ $message }}</div>
                @enderror
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger" id="deleteOrderSubmit" disabled>Delete permanently</button>
            </div>
        </form>
    </div>
</div>

<script>
    (function () {
        var modalEl = document.getElementById('deleteOrderModal');
        var form = document.getElementById('deleteOrderForm');
        var input = document.getElementById('confirmOrderNumber');
        var submit = document.getElementById('deleteOrderSubmit');
        var expected = document.getElementById('deleteOrderExpectedInput');

        function sync() {
            submit.disabled = input.value.trim() !== expected.value;
        }

        document.addEventListener('click', function (event) {
            var button = event.target.closest('[data-delete-order]');
            if (!button) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();

            var number = button.dataset.orderNumber;
            form.action = button.dataset.url;
            document.getElementById('deleteOrderUrl').value = button.dataset.url;
            document.getElementById('deleteOrderNumber').textContent = '#' + number;
            document.getElementById('deleteOrderExpected').textContent = number;
            expected.value = number;
            document.getElementById('deleteOrderVendorWarning').classList.toggle('d-none', button.dataset.sentToVendor !== '1');
            document.getElementById('deleteOrderPaidWarning').classList.toggle('d-none', button.dataset.paid !== '1');
            input.value = '';
            sync();
            window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }, true); // capture: runs before the order row's own click handler

        input.addEventListener('input', sync);
        modalEl.addEventListener('shown.bs.modal', function () { input.focus(); });

        @if ($errors->has('confirm_order_number') && old('delete_order_url'))
            document.addEventListener('DOMContentLoaded', function () {
                window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
            });
        @endif
    })();
</script>
