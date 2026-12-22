<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\CustomerListPreferences;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CustomerController extends Controller
{
    /**
     * @var array<string, string>
     */
    public const STATUS_FILTERS = [
        'active' => 'Active',
        'suspended' => 'Suspended',
    ];

    /**
     * @var array<string, string>
     */
    public const SIGN_IN_FILTERS = [
        'google' => 'Google',
        'email' => 'Email & password',
    ];

    /**
     * @var array<string, string>
     */
    public const ORDER_FILTERS = [
        'with' => 'Has ordered',
        'without' => 'Never ordered',
    ];

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(array_keys(self::STATUS_FILTERS))],
            'sign_in' => ['nullable', Rule::in(array_keys(self::SIGN_IN_FILTERS))],
            'orders' => ['nullable', Rule::in(array_keys(self::ORDER_FILTERS))],
            'joined_from' => ['nullable', 'date'],
            'joined_to' => ['nullable', 'date'],
            'spend_min' => ['nullable', 'numeric', 'min:0'],
            'spend_max' => ['nullable', 'numeric', 'min:0'],
            'sort' => ['nullable', Rule::in(array_keys(CustomerListPreferences::COLUMNS))],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', Rule::in(CustomerListPreferences::PAGE_SIZES)],
        ]);

        $preferences = new CustomerListPreferences($request->user());
        $sortColumn = CustomerListPreferences::COLUMNS[$filters['sort'] ?? '']['sort'] ?? null;
        $direction = $filters['direction'] ?? 'desc';
        $paidSpend = '(select coalesce(sum(total), 0) from orders where orders.user_id = users.id and orders.status = ?)';

        $customers = $this->customerQuery()
            ->withCount(['orders', 'wishlists', 'orders as paid_orders_count' => fn ($query) => $query->where('status', 'paid')])
            ->withSum(['orders as lifetime_spend' => fn ($query) => $query->where('status', 'paid')], 'total')
            ->withMax('orders', 'created_at')
            ->when($filters['q'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $inner) => $inner
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
            ))
            ->when(($filters['status'] ?? null) === 'active', fn (Builder $query) => $query->whereNull('suspended_at'))
            ->when(($filters['status'] ?? null) === 'suspended', fn (Builder $query) => $query->whereNotNull('suspended_at'))
            ->when(($filters['sign_in'] ?? null) === 'google', fn (Builder $query) => $query->whereNotNull('google_id'))
            ->when(($filters['sign_in'] ?? null) === 'email', fn (Builder $query) => $query->whereNull('google_id'))
            ->when(($filters['orders'] ?? null) === 'with', fn (Builder $query) => $query->whereHas('orders'))
            ->when(($filters['orders'] ?? null) === 'without', fn (Builder $query) => $query->whereDoesntHave('orders'))
            ->when($filters['joined_from'] ?? null, fn (Builder $query, string $from) => $query->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['joined_to'] ?? null, fn (Builder $query, string $to) => $query->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
            ->when(filled($filters['spend_min'] ?? null), fn (Builder $query) => $query->whereRaw("{$paidSpend} >= cast(? as decimal(12, 2))", ['paid', $filters['spend_min']]))
            ->when(filled($filters['spend_max'] ?? null), fn (Builder $query) => $query->whereRaw("{$paidSpend} <= cast(? as decimal(12, 2))", ['paid', $filters['spend_max']]))
            ->when($sortColumn, fn (Builder $query) => $query->orderBy($sortColumn, $direction))
            ->orderBy('users.id', $sortColumn ? $direction : 'desc')
            ->paginate((int) ($filters['per_page'] ?? $preferences->pageSize()))
            ->withQueryString();

        return view('admin.customers.index', [
            'customers' => $customers,
            'columns' => $preferences->columns(),
            'allColumns' => $preferences->orderedAllColumns(),
            'pageSize' => $preferences->pageSize(),
            'sort' => $sortColumn ? $filters['sort'] : null,
            'direction' => $direction,
            'activeFilterCount' => collect(['sign_in', 'orders', 'joined_from', 'joined_to', 'spend_min', 'spend_max'])
                ->filter(fn (string $key) => filled($filters[$key] ?? null))->count(),
        ]);
    }

    /**
     * Saves which Customers columns this admin sees, their order and the
     * page size, or puts them back to the defaults.
     */
    public function updateListPreferences(Request $request): RedirectResponse
    {
        $preferences = new CustomerListPreferences($request->user());

        if ($request->boolean('reset')) {
            $preferences->reset();

            return back()->with('status', 'Customers layout reset to the default.');
        }

        $validated = $request->validate([
            'columns' => ['required', 'array', 'min:1'],
            'columns.*' => ['string', Rule::in(array_keys(CustomerListPreferences::COLUMNS))],
            'per_page' => ['required', 'integer', Rule::in(CustomerListPreferences::PAGE_SIZES)],
        ]);

        $preferences->save($validated['columns'], (int) $validated['per_page']);

        return back()->with('status', 'Customers layout saved.');
    }

    public function show(User $customer): View
    {
        $this->authorizeCustomer($customer);

        $customer->load(['orders' => fn ($query) => $query->latest(), 'wishlists.product']);

        $lifetimeSpend = $customer->orders->where('status', 'paid')->sum('total');

        return view('admin.customers.show', compact('customer', 'lifetimeSpend'));
    }

    public function suspend(User $customer): RedirectResponse
    {
        $this->authorizeCustomer($customer);

        $customer->update(['suspended_at' => now()]);

        AuditLog::record('Customer Suspended', "{$customer->name} ({$customer->email}) suspended");

        return back()->with('status', "{$customer->name}'s account was suspended.");
    }

    public function reactivate(User $customer): RedirectResponse
    {
        $this->authorizeCustomer($customer);

        $customer->update(['suspended_at' => null]);

        AuditLog::record('Customer Reactivated', "{$customer->name} ({$customer->email}) reactivated");

        return back()->with('status', "{$customer->name}'s account was reactivated.");
    }

    /**
     * Deletes the account. Their orders stay, as guest orders.
     */
    public function destroy(Request $request, User $customer): RedirectResponse
    {
        $this->authorizeCustomer($customer);

        $request->validate([
            'confirm_email' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($customer) {
                if (mb_strtolower(trim((string) $value)) !== mb_strtolower($customer->email)) {
                    $fail('Type the customer\'s email exactly to delete the account.');
                }
            }],
        ], [
            'confirm_email.required' => 'Type the customer\'s email to delete the account.',
        ]);

        $name = $customer->name;
        $email = $customer->email;
        $orderCount = $customer->orders()->count();

        $customer->delete();

        AuditLog::record('Customer Deleted', "{$name} ({$email}) deleted".($orderCount ? "; {$orderCount} order(s) kept as guest orders" : ''));

        return redirect()->route('admin.customers')->with('status', "{$name}'s account was deleted.");
    }

    /**
     * @return Builder<User>
     */
    private function customerQuery(): Builder
    {
        return User::role('customer')
            ->whereDoesntHave('roles', fn ($query) => $query->whereIn('name', ['admin', 'super-admin']));
    }

    private function authorizeCustomer(User $customer): void
    {
        abort_unless($customer->hasRole('customer') && ! $customer->hasAnyRole(['admin', 'super-admin']), 404);
    }
}
