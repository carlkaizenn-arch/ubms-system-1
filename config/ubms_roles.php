<?php

return [
    'assignable' => ['administrator', 'cashier', 'warehouse_staff', 'procurement_officer', 'hr_staff', 'finance_staff', 'manager'],
    'permissions' => [
        'inventory.transfer.approve' => ['inventory', 'Approve stock transfers'],
        'payroll.approve' => ['payroll', 'Approve payroll periods'],
    ],
    'roles' => [
        'administrator' => [
            'label' => 'Admin',
            'description' => 'Full access to business modules and system configuration.',
            'permissions' => '*',
        ],
        'cashier' => [
            'label' => 'Cashier',
            'description' => 'Point-of-sale, customer, and service intake access.',
            'permissions' => [
                'dashboard.view', 'inventory.view', 'sales.view', 'sales.create', 'sales.void', 'sales.return',
                'customers.manage', 'services.view', 'services.create', 'services.assign', 'services.update',
                'services.parts.record', 'services.bill', 'leave.request',
            ],
        ],
        'hr_staff' => [
            'label' => 'HR',
            'description' => 'Employee, attendance, leave, and payroll access.',
            'permissions' => [
                'dashboard.view', 'employees.view', 'employees.manage', 'attendance.view', 'attendance.manage',
                'leave.view', 'leave.request', 'leave.manage', 'payroll.view', 'payroll.manage', 'reports.view',
                'finance.view', 'cash_advances.view', 'cash_advances.request',
            ],
        ],
        'warehouse_staff' => [
            'label' => 'Inventory / Warehouse',
            'description' => 'View inventory and purchase orders, and receive purchased stock.',
            'permissions' => ['dashboard.view', 'inventory.view', 'purchasing.view', 'purchasing.receive'],
        ],
        'procurement_officer' => [
            'label' => 'Procurement officer',
            'description' => 'View inventory and create purchase orders.',
            'permissions' => ['dashboard.view', 'inventory.view', 'purchasing.view', 'purchasing.manage'],
        ],
        'finance_staff' => [
            'label' => 'Finance',
            'description' => 'Manage finance records, view sales reports, and review and approve payroll.',
            'permissions' => ['dashboard.view', 'finance.view', 'finance.manage', 'reports.view', 'payroll.view', 'payroll.approve'],
        ],
        'manager' => [
            'label' => 'Manager',
            'description' => 'View the dashboard and analytics, review assigned leave, and approve transfers and payroll.',
            'permissions' => ['dashboard.view', 'analytics.view', 'reports.view', 'inventory.view', 'inventory.transfer.approve', 'payroll.view', 'payroll.approve'],
        ],
    ],
];
