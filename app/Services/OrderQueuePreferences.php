<?php

namespace App\Services;

/**
 * Each admin's own layout of the Order Queue: which columns show, in what
 * order, and how many orders a page holds.
 */
class OrderQueuePreferences extends TableLayoutPreferences
{
    /**
     * Every column the queue can show. `sort` is the orders column a header
     * click sorts by; null means the column can't be sorted.
     *
     * @var array<string, array{label: string, sort: string|null}>
     */
    public const COLUMNS = [
        'order_ref' => ['label' => 'Order Ref', 'sort' => 'order_number'],
        'customer' => ['label' => 'Customer', 'sort' => 'shipping_name'],
        'email' => ['label' => 'Email', 'sort' => 'email'],
        'phone' => ['label' => 'Phone', 'sort' => null],
        'location' => ['label' => 'Ship To', 'sort' => 'shipping_state'],
        'items' => ['label' => 'Items', 'sort' => null],
        'subtotal' => ['label' => 'Subtotal', 'sort' => 'subtotal'],
        'shipping' => ['label' => 'Shipping', 'sort' => 'shipping_total'],
        'tax' => ['label' => 'Tax', 'sort' => 'tax_total'],
        'total' => ['label' => 'Total', 'sort' => 'total'],
        'profit' => ['label' => 'Net Profit', 'sort' => null],
        'vendor' => ['label' => 'Vendor', 'sort' => null],
        'status' => ['label' => 'Status', 'sort' => 'status'],
        'shipping_method' => ['label' => 'Shipping Method', 'sort' => 'shipping_method'],
        'date' => ['label' => 'Date', 'sort' => 'created_at'],
    ];

    /** The order reference links each row to its order, so it always shows. */
    public const REQUIRED_COLUMN = 'order_ref';

    /**
     * @var array<int, string>
     */
    public const DEFAULT_COLUMNS = ['order_ref', 'customer', 'total', 'vendor', 'status', 'date'];

    protected const KEY = 'admin.order_queue';
}
