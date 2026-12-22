<?php

namespace App\Services;

/**
 * Each admin's own layout of the Customers list: which columns show, in
 * what order, and how many customers a page holds.
 */
class CustomerListPreferences extends TableLayoutPreferences
{
    /**
     * @var array<string, array{label: string, sort: string|null}>
     */
    public const COLUMNS = [
        'name' => ['label' => 'Name', 'sort' => 'name'],
        'email' => ['label' => 'Email', 'sort' => 'email'],
        'joined' => ['label' => 'Joined', 'sort' => 'created_at'],
        'orders' => ['label' => 'Orders', 'sort' => 'orders_count'],
        'lifetime_spend' => ['label' => 'Lifetime Spend', 'sort' => 'lifetime_spend'],
        'average_order' => ['label' => 'Avg. Order', 'sort' => null],
        'last_order' => ['label' => 'Last Order', 'sort' => 'orders_max_created_at'],
        'wishlist' => ['label' => 'Wishlist', 'sort' => 'wishlists_count'],
        'sign_in' => ['label' => 'Sign-in', 'sort' => null],
        'verified' => ['label' => 'Email Verified', 'sort' => 'email_verified_at'],
        'status' => ['label' => 'Status', 'sort' => 'suspended_at'],
    ];

    public const REQUIRED_COLUMN = 'name';

    /**
     * @var array<int, string>
     */
    public const DEFAULT_COLUMNS = ['name', 'email', 'joined', 'orders', 'lifetime_spend', 'status'];

    protected const KEY = 'admin.customer_list';
}
