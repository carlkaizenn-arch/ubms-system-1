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
                    $item('Stock Management', '▤', 'inventory.stock-management.index', active: 'inventory.stock-management.*'),
                    $item('Stock Movement History', '↕', 'inventory.movements.index', active: 'inventory.movements.*'),
                    $item('Stock Locations', '⌂', 'inventory.locations.index', active: 'inventory.locations.*'),
                    $item('Warehouses', 'warehouse', 'inventory.warehouses.index', active: 'inventory.warehouses.*'),
                    $item('Inventory Settings', '⚙', 'inventory.settings.index', active: 'inventory.settings.*'),
                ],
            ],
            $item('Purchasing', '◇', permission: 'purchasing.view', active: 'purchasing.*') + [
                'key' => 'purchasing', 'children' => [
                    $item('Purchase Management', '◫', 'purchasing.orders.index', active: 'purchasing.orders.*'),
                    $item('Suppliers', '♜', 'purchasing.suppliers.index', active: 'purchasing.suppliers.*'),
                    $item('Purchase History', '▤', 'purchasing.history.index', active: 'purchasing.history.*'),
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
