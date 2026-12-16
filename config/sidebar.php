<?php

$item = static fn (string $label, string $icon, ?string $route = null, ?string $permission = null, ?string $active = null, array $query = []): array => compact(
    'label', 'icon', 'route', 'permission', 'active', 'query',
);

return [
    'overview' => [
        'label' => 'Overview', 'roles' => ['cashier', 'warehouse_staff', 'manager'],
        'items' => [$item('Dashboard', '▦', 'dashboard', 'dashboard.view')],
    ],
    'sales' => [
        'label' => 'Sales & Customers', 'roles' => ['cashier'],
        'items' => [
            $item('Sales & POS', '▰', 'sales.index', 'sales.view', 'sales.*'),
            $item('Service Job Orders', '⚙︎', 'services.index', 'services.view', 'services.*'),
            $item('Customers', '♧', 'customers.index', 'customers.manage', 'customers.*'),
        ],
    ],
    'inventory' => [
        'label' => 'Inventory & Procurement', 'roles' => ['warehouse_staff', 'procurement_officer'],
        'items' => [
            $item('Inventory', '⬡', permission: 'inventory.view', active: 'inventory.*') + [
                'key' => 'inventory', 'children' => [
                    $item('Stock list', '▤', 'inventory.products.index', active: 'inventory.products.*'),
                    $item('Stock-in / Receiving', '⇣', 'purchasing.orders.index', 'purchasing.receive', query: ['status' => 'awaiting_delivery']),
                    $item('Stock adjustments', '±', 'inventory.adjustments.index', active: 'inventory.adjustments.*'),
                    $item('Cycle count', '⌗'),
                    $item('Reorder points', '⌁', 'inventory.products.index', query: ['stock' => 'low']),
                    $item('Stock transfers', '⇄', 'inventory.transfers.index', active: 'inventory.transfers.*'),
                    $item('Stock movement history', '↕', 'inventory.movements.index'),
                    $item('Warehouses', '▥', 'inventory.warehouses.index', active: 'inventory.warehouses.*'),
                    $item('Warehouse inventory', '▣', 'inventory.warehouse-inventory.index'),
                    $item('Store inventory', '⌂', 'inventory.store-inventory.index'),
                    $item('Categories', '☷', 'inventory.categories.index', active: 'inventory.categories.*'),
                    $item('Units of measurement', '↔', 'inventory.units.index', active: 'inventory.units.*'),
                ],
            ],
            $item('Purchasing', '◇', permission: 'purchasing.view', active: 'purchasing.*') + [
                'key' => 'purchasing', 'children' => [
                    $item('Purchase requests', '✚', permission: 'purchasing.manage'),
                    $item('Purchase orders', '◫', 'purchasing.orders.index', active: 'purchasing.orders.*'),
                    $item('Goods receipts', '✓', 'purchasing.orders.index', query: ['status' => 'with_receipts']),
                    $item('Suppliers', '♜', 'purchasing.suppliers.index', active: 'purchasing.suppliers.*'),
                ],
            ],
        ],
    ],
    'hr' => [
        'label' => 'Human Resources', 'roles' => ['hr_staff', 'finance_staff'],
        'items' => [
            $item('Employees & HR', '♙', 'employees.index', 'employees.view', 'employees.*'),
            $item('Attendance', '◷', 'attendance.index', 'attendance.view', 'attendance.*'),
            $item('Leave', 'calendar', 'leave.index', 'leave.manage', 'leave.*'),
            $item('Payroll', '₱', 'payroll.index', 'payroll.view', 'payroll.*'),
        ],
    ],
    'finance' => [
        'label' => 'Finance', 'roles' => ['finance_staff'],
        'items' => [
            $item('Finance', 'book', permission: 'finance.view', active: 'finance.*') + [
                'key' => 'finance', 'children' => [
                    $item('Receivables', '◈', 'finance.overview', active: 'finance.overview*'),
                    $item('Payables', '◀', 'finance.purchases-payables'),
                    $item('Expenses', '−', 'finance.expenses', active: 'finance.expenses*'),
                    $item('Ledger', '≡'),
                    $item('Daily reconciliation', '∑'),
                    $item('Month-end close', '⊣'),
                    $item('Sales revenue', '↗', 'finance.sales-revenue'),
                    $item('Payments', '⇆', 'finance.payments'),
                    $item('Refunds', '↩', 'finance.refunds'),
                    $item('Cash advances', '◒', 'finance.cash-advances.index', 'cash_advances.view', 'finance.cash-advances.*'),
                    $item('Finance reports', '▧', 'finance.reports'),
                ],
            ],
        ],
    ],
    'analytics' => [
        'label' => 'Analytics', 'roles' => ['finance_staff', 'manager'],
        'items' => [
            $item('Sales report', '▩', 'reports.sales', 'reports.view', 'reports.*'),
            $item('Predictive Analytics', '⌇', 'analytics.index', 'analytics.view', 'analytics.*') + ['roles' => ['manager']],
        ],
    ],
    'administration' => [
        'label' => 'Administration', 'roles' => [],
        'items' => [
            $item('User administration', '♟', 'admin.users.index', 'users.manage', 'admin.users.*'),
            $item('System settings', '⊙', 'admin.settings.index', 'settings.manage', 'admin.settings.*'),
        ],
    ],
];
