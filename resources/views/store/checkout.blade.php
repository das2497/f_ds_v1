@php
    $stateNames = [
        'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas', 'CA' => 'California',
        'CO' => 'Colorado', 'CT' => 'Connecticut', 'DE' => 'Delaware', 'DC' => 'District of Columbia',
        'FL' => 'Florida', 'GA' => 'Georgia', 'HI' => 'Hawaii', 'ID' => 'Idaho', 'IL' => 'Illinois',
        'IN' => 'Indiana', 'IA' => 'Iowa', 'KS' => 'Kansas', 'KY' => 'Kentucky', 'LA' => 'Louisiana',
        'ME' => 'Maine', 'MD' => 'Maryland', 'MA' => 'Massachusetts', 'MI' => 'Michigan', 'MN' => 'Minnesota',
        'MS' => 'Mississippi', 'MO' => 'Missouri', 'MT' => 'Montana', 'NE' => 'Nebraska', 'NV' => 'Nevada',
        'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NM' => 'New Mexico', 'NY' => 'New York',
        'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio', 'OK' => 'Oklahoma', 'OR' => 'Oregon',
        'PA' => 'Pennsylvania', 'RI' => 'Rhode Island', 'SC' => 'South Carolina', 'SD' => 'South Dakota',
        'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah', 'VT' => 'Vermont', 'VA' => 'Virginia',
        'WA' => 'Washington', 'WV' => 'West Virginia', 'WI' => 'Wisconsin', 'WY' => 'Wyoming',
    ];
    $states = collect(\App\Models\Order::US_STATES)
        ->mapWithKeys(fn (string $code) => [$code => $stateNames[$code] ?? $code])
        ->sort();

    $itemCount = (int) $cart->items->sum('quantity');
    $savings = round($cart->items->sum(fn ($item) => $item->lineSavings()), 2);
    $selectedMethod = old('shipping_method', 'standard');
    // Express only earns its place when it is actually faster or differently priced.
    $expressIsDistinct = $shippingRates['express'] != $shippingRates['standard']
        || ($shippingRates['express_days'] ?? null) !== ($shippingRates['standard_days'] ?? null)
        || ($shippingRates['standard_days'] ?? null) === null;
    if (! $expressIsDistinct) {
        $selectedMethod = 'standard';
    }
    $selectedShipping = $shippingRates[$selectedMethod] ?? $shippingRates['standard'];
    $showAddressLine2 = filled(old('shipping_address_line2'));
@endphp
<x-checkout-layout title="Checkout" step="shipping" heading="Checkout: shipping details">

    @if ($errors->any())
        <div class="alert alert-danger checkout-error" role="alert" tabindex="-1" id="checkoutErrors">
            <i class="bi bi-exclamation-circle-fill me-1" aria-hidden="true"></i>
            <strong>Please check the highlighted {{ Str::plural('field', $errors->count()) }} below.</strong>
        </div>
    @endif

    {{-- Phones: a short, collapsible summary so the total is visible before filling the form. --}}
    <details class="checkout-mobile-summary d-lg-none mb-3">
        <summary>
            <span><i class="bi bi-bag me-2" aria-hidden="true"></i>Show order summary ({{ $itemCount }} {{ Str::plural('item', $itemCount) }})</span>
            <strong data-checkout-total>${{ number_format($subtotal + $selectedShipping, 2) }}</strong>
        </summary>
        <div class="pt-3">
            @include('store._checkout-summary-items')
        </div>
    </details>

    <form action="{{ route('checkout.store') }}" method="POST" id="checkoutForm" novalidate>
        @csrf
        <div class="row g-4">
            <div class="col-lg-7">

                <section class="card-surface checkout-section" aria-labelledby="checkoutContactHeading">
                    <h2 class="checkout-section__title" id="checkoutContactHeading"><span class="checkout-section__num" aria-hidden="true">1</span>Contact information</h2>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="checkoutEmail">Email address</label>
                            <input type="email" name="email" id="checkoutEmail" class="form-control @error('email') is-invalid @enderror"
                                   value="{{ old('email', auth()->user()?->email) }}" placeholder="you@example.com"
                                   autocomplete="email" inputmode="email" maxlength="255" required aria-describedby="checkoutEmailHelp"
                                   data-error="Please enter a valid email address, like you@example.com.">
                            @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-text" id="checkoutEmailHelp">Your receipt and tracking updates go here.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="checkoutPhone">Phone number @unless ($phoneRequired)<span class="text-muted-slate fw-normal">(optional)</span>@endunless</label>
                            <input type="tel" name="phone" id="checkoutPhone" class="form-control @error('phone') is-invalid @enderror"
                                   value="{{ old('phone') }}" placeholder="(555) 123-4567" maxlength="30" autocomplete="tel" inputmode="tel"
                                   @required($phoneRequired) aria-describedby="checkoutPhoneHelp" data-error="Please enter a phone number we can reach you on.">
                            @error('phone')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-text" id="checkoutPhoneHelp">{{ $phoneRequired ? 'Our delivery partner needs it to contact you about this order.' : 'Only used if the courier needs to reach you.' }}</div>
                        </div>
                    </div>
                </section>

                <section class="card-surface checkout-section" aria-labelledby="checkoutAddressHeading">
                    <h2 class="checkout-section__title" id="checkoutAddressHeading"><span class="checkout-section__num" aria-hidden="true">2</span>Shipping address</h2>
                    <div class="checkout-country mb-3">
                        <i class="bi bi-geo-alt-fill" aria-hidden="true"></i>
                        <span><strong>United States</strong> — we currently deliver to US addresses only.</span>
                    </div>
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label" for="checkoutName">Full name</label>
                            <input type="text" name="shipping_name" id="checkoutName" class="form-control @error('shipping_name') is-invalid @enderror"
                                   value="{{ old('shipping_name', auth()->user()?->name) }}" placeholder="First and last name" maxlength="32" autocomplete="name"
                                   pattern="\s*\S{2,}(\s+\S+)*\s+\S{2,}\s*" required
                                   data-error="Please enter your first and last name (at least 2 letters each).">
                            @error('shipping_name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="checkoutLine1">Street address</label>
                            <input type="text" name="shipping_address_line1" id="checkoutLine1" class="form-control @error('shipping_address_line1') is-invalid @enderror"
                                   value="{{ old('shipping_address_line1') }}" placeholder="House number and street name" minlength="5" maxlength="255"
                                   autocomplete="address-line1" required data-error="Please enter your street address (at least 5 characters).">
                            @error('shipping_address_line1')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <button type="button" class="checkout-link-btn mt-2 @if ($showAddressLine2) d-none @endif" id="addLine2Btn" aria-controls="line2Field" aria-expanded="{{ $showAddressLine2 ? 'true' : 'false' }}">
                                <i class="bi bi-plus-lg" aria-hidden="true"></i> Add apartment, suite, unit, etc.
                            </button>
                        </div>
                        <div class="col-12 @unless ($showAddressLine2) d-none @endunless" id="line2Field">
                            <label class="form-label" for="checkoutLine2">Apartment, suite, etc. <span class="text-muted-slate fw-normal">(optional)</span></label>
                            <input type="text" name="shipping_address_line2" id="checkoutLine2" class="form-control @error('shipping_address_line2') is-invalid @enderror"
                                   value="{{ old('shipping_address_line2') }}" maxlength="255" autocomplete="address-line2">
                            @error('shipping_address_line2')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-5">
                            <label class="form-label" for="checkoutCity">City</label>
                            <input type="text" name="shipping_city" id="checkoutCity" class="form-control @error('shipping_city') is-invalid @enderror"
                                   value="{{ old('shipping_city') }}" maxlength="100" autocomplete="address-level2" required data-error="Please enter your city.">
                            @error('shipping_city')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="checkoutState">State</label>
                            <select name="shipping_state" id="checkoutState" class="form-select @error('shipping_state') is-invalid @enderror"
                                    autocomplete="address-level1" required data-error="Please choose your state.">
                                <option value="" disabled @selected(! old('shipping_state'))>Select state</option>
                                @foreach ($states as $code => $name)
                                    <option value="{{ $code }}" @selected(old('shipping_state') === $code)>{{ $name }}</option>
                                @endforeach
                            </select>
                            @error('shipping_state')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="checkoutZip">ZIP code</label>
                            <input type="text" name="shipping_zip" id="checkoutZip" class="form-control @error('shipping_zip') is-invalid @enderror"
                                   value="{{ old('shipping_zip') }}" placeholder="90001" maxlength="10" inputmode="numeric" autocomplete="postal-code"
                                   pattern="\d{5}(-\d{4})?" required data-error="Please enter a 5-digit ZIP code.">
                            @error('shipping_zip')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>
                </section>

                <section class="card-surface checkout-section" aria-labelledby="checkoutMethodHeading">
                    <h2 class="checkout-section__title" id="checkoutMethodHeading"><span class="checkout-section__num" aria-hidden="true">3</span>Delivery method</h2>
                    <div class="checkout-methods" role="radiogroup" aria-labelledby="checkoutMethodHeading">
                        <label class="checkout-method" for="shipStandard">
                            <input type="radio" name="shipping_method" value="standard" id="shipStandard" @checked($selectedMethod === 'standard')>
                            <span class="checkout-method__info">
                                <strong>Standard shipping</strong>
                                <span class="checkout-method__days" data-shipping-days="standard" data-default-days="5–7 business days">{{ $shippingRates['standard_days'] ?? '5–7 business days' }}</span>
                            </span>
                            <span class="checkout-method__price" data-shipping-price="standard" data-amount="{{ $shippingRates['standard'] }}">${{ number_format($shippingRates['standard'], 2) }}</span>
                        </label>
                        <label class="checkout-method @unless ($expressIsDistinct) d-none @endunless" for="shipExpress" data-express-option>
                            <input type="radio" name="shipping_method" value="express" id="shipExpress" @checked($selectedMethod === 'express')>
                            <span class="checkout-method__info">
                                <strong>Express shipping</strong>
                                <span class="checkout-method__days" data-shipping-days="express" data-default-days="2–3 business days">{{ $shippingRates['express_days'] ?? '2–3 business days' }}</span>
                            </span>
                            <span class="checkout-method__price" data-shipping-price="express" data-amount="{{ $shippingRates['express'] }}">${{ number_format($shippingRates['express'], 2) }}</span>
                        </label>
                    </div>
                    <p class="form-text mb-0 mt-2" id="shippingQuoteNote" aria-live="polite">Prices update for your ZIP code. Delivery times start once your order ships.</p>
                </section>
            </div>

            <div class="col-lg-5">
                <aside class="cart-summary checkout-summary" aria-labelledby="checkoutSummaryHeading">
                    <div class="d-flex justify-content-between align-items-baseline mb-3">
                        <h2 class="h5 mb-0" id="checkoutSummaryHeading">Order summary</h2>
                        <a href="{{ route('cart.index') }}" class="small text-accent text-decoration-none">Edit cart</a>
                    </div>

                    <div class="d-none d-lg-block">
                        @include('store._checkout-summary-items')
                    </div>

                    <div class="checkout-totals">
                        <div class="row-line"><span class="text-muted-slate">Subtotal ({{ $itemCount }} {{ Str::plural('item', $itemCount) }})</span><span>${{ number_format($subtotal, 2) }}</span></div>
                        @if ($savings > 0)
                            <div class="row-line text-success fw-semibold"><span>You save</span><span>&minus;${{ number_format($savings, 2) }}</span></div>
                        @endif
                        <div class="row-line"><span class="text-muted-slate">Shipping (<span data-shipping-label>{{ $selectedMethod === 'express' ? 'Express' : 'Standard' }}</span>)</span><span data-shipping-total>${{ number_format($selectedShipping, 2) }}</span></div>
                        <div class="row-line"><span class="text-muted-slate">Sales tax</span><span class="text-muted-slate">Calculated next step</span></div>
                        <div class="row-line total"><span>Estimated total</span><span data-checkout-total>${{ number_format($subtotal + $selectedShipping, 2) }}</span></div>
                    </div>

                    <button type="submit" class="btn btn-accent w-100 btn-lg mt-2 checkout-submit" id="checkoutSubmit">
                        <span class="checkout-submit__idle"><i class="bi bi-lock-fill me-1" aria-hidden="true"></i> Continue to Payment</span>
                        <span class="checkout-submit__busy"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Saving your details…</span>
                    </button>
                    <p class="small text-muted-slate text-center mt-2 mb-0">You'll review the final total before paying.</p>
                    <x-payment-icons class="d-flex justify-content-center flex-wrap mt-3" />

                    <ul class="cart-trust list-unstyled mb-0">
                        <li><i class="bi bi-shield-lock" aria-hidden="true"></i> Payments processed securely by Stripe</li>
                        <li><i class="bi bi-clock-history" aria-hidden="true"></i> Cancel free within 2 hours of ordering</li>
                        <li><i class="bi bi-headset" aria-hidden="true"></i> Questions? <a href="{{ route('contact') }}">Contact support</a></li>
                    </ul>

                    <div class="small text-muted-slate mt-3">
                        By placing your order, you agree to our <a href="{{ route('policies.terms') }}" class="text-accent">Terms of Service</a> and acknowledge the <a href="{{ route('policies.shipping-refund') }}" class="text-accent">2-hour cancellation policy</a>.
                    </div>
                </aside>
            </div>
        </div>
    </form>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const form = document.getElementById('checkoutForm');
            const zipInput = document.getElementById('checkoutZip');
            const token = form.querySelector('input[name="_token"]').value;
            const subtotal = {{ json_encode((float) $subtotal) }};
            const expressOption = document.querySelector('[data-express-option]');
            const note = document.getElementById('shippingQuoteNote');
            let lastZip = null;

            const money = (amount) => '$' + amount.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

            const updateTotals = () => {
                const method = form.querySelector('input[name="shipping_method"]:checked')?.value || 'standard';
                const amount = parseFloat(document.querySelector(`[data-shipping-price="${method}"]`).dataset.amount) || 0;
                document.querySelectorAll('[data-shipping-total]').forEach((el) => { el.textContent = money(amount); });
                document.querySelectorAll('[data-shipping-label]').forEach((el) => { el.textContent = method === 'express' ? 'Express' : 'Standard'; });
                document.querySelectorAll('[data-checkout-total]').forEach((el) => { el.textContent = money(subtotal + amount); });
            };

            form.querySelectorAll('input[name="shipping_method"]').forEach((radio) => radio.addEventListener('change', updateTotals));

            const refreshShipping = async () => {
                const zip = zipInput.value.trim();
                if (!/^\d{5}(-\d{4})?$/.test(zip) || zip === lastZip) {
                    return;
                }
                lastZip = zip;
                note.textContent = 'Checking delivery options for ' + zip + '…';

                try {
                    const response = await fetch(@json(route('checkout.shipping-quote')), {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
                        body: JSON.stringify({ shipping_zip: zip }),
                    });
                    if (!response.ok) {
                        throw new Error('quote failed');
                    }
                    const rates = await response.json();
                    for (const method of ['standard', 'express']) {
                        const price = document.querySelector(`[data-shipping-price="${method}"]`);
                        if (price && typeof rates[method] === 'number') {
                            price.dataset.amount = rates[method];
                            price.textContent = money(rates[method]);
                        }
                        const days = document.querySelector(`[data-shipping-days="${method}"]`);
                        if (days) {
                            days.textContent = rates[method + '_days'] || days.dataset.defaultDays;
                        }
                    }
                    const distinct = rates.express !== rates.standard || rates.express_days !== rates.standard_days || !rates.standard_days;
                    expressOption.classList.toggle('d-none', !distinct);
                    if (!distinct) {
                        document.getElementById('shipStandard').checked = true;
                    }
                    note.textContent = 'Delivery prices updated for ZIP ' + zip + '.';
                } catch (e) {
                    // Keep the prices already shown; the server recalculates on submit anyway.
                    note.textContent = 'Prices update for your ZIP code. Delivery times start once your order ships.';
                }
                updateTotals();
            };

            zipInput.addEventListener('change', refreshShipping);
            zipInput.addEventListener('blur', refreshShipping);
            zipInput.addEventListener('input', () => {
                if (/^\d{5}$/.test(zipInput.value.trim())) {
                    refreshShipping();
                }
            });

            document.getElementById('addLine2Btn').addEventListener('click', (e) => {
                document.getElementById('line2Field').classList.remove('d-none');
                e.currentTarget.classList.add('d-none');
                e.currentTarget.setAttribute('aria-expanded', 'true');
                document.getElementById('checkoutLine2').focus();
            });

            // Friendly inline messages instead of the browser's own bubbles.
            const showFieldError = (field) => {
                let feedback = field.parentElement.querySelector('.invalid-feedback');
                if (!feedback) {
                    feedback = document.createElement('div');
                    feedback.className = 'invalid-feedback';
                    field.insertAdjacentElement('afterend', feedback);
                }
                feedback.textContent = field.dataset.error || field.validationMessage;
                field.classList.add('is-invalid');
            };

            form.querySelectorAll('input, select').forEach((field) => {
                field.addEventListener('blur', () => {
                    if (field.value !== '' && !field.checkValidity()) {
                        showFieldError(field);
                    }
                });
                field.addEventListener('input', () => {
                    if (field.classList.contains('is-invalid') && field.checkValidity()) {
                        field.classList.remove('is-invalid');
                    }
                });
                field.addEventListener('change', () => {
                    if (field.classList.contains('is-invalid') && field.checkValidity()) {
                        field.classList.remove('is-invalid');
                    }
                });
            });

            form.addEventListener('submit', (e) => {
                const invalid = [...form.querySelectorAll('input, select')].filter((field) => !field.checkValidity());
                if (invalid.length) {
                    e.preventDefault();
                    invalid.forEach(showFieldError);
                    invalid[0].focus();
                    invalid[0].scrollIntoView({ block: 'center', behavior: 'smooth' });
                    return;
                }
                const submit = document.getElementById('checkoutSubmit');
                submit.disabled = true;
                submit.classList.add('is-busy');
            });

            document.getElementById('checkoutErrors')?.focus();
            updateTotals();
        });
    </script>

</x-checkout-layout>
