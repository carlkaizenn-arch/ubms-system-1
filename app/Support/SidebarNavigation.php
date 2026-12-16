<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

class SidebarNavigation
{
    public function sections(User $user, Request $request): array
    {
        $user->loadMissing('roles.permissions');
        $roles = $user->roles->pluck('name')->all();
        $admin = in_array('administrator', $roles, true);
        $sections = [];
        foreach (config('sidebar') as $key => $section) {
            if (! $admin && ! array_intersect($roles, $section['roles'])) {
                continue;
            }

            $items = $this->items($section['items'], $user, $request, $roles, $admin);
            if ($items !== []) {
                $sections[$key] = [
                    'label' => $section['label'], 'items' => $items,
                    'active' => in_array(true, array_column($items, 'selected'), true),
                ];
            }
        }

        return $sections;
    }

    private function items(array $items, User $user, Request $request, array $roles, bool $admin): array
    {
        $visible = [];
        foreach ($items as $item) {
            if (($item['permission'] && ! $user->hasPermission($item['permission']))
                || (! $admin && isset($item['roles']) && ! array_intersect($roles, $item['roles']))) {
                continue;
            }

            $children = isset($item['children']) ? $this->items($item['children'], $user, $request, $roles, $admin) : [];
            if (isset($item['children']) && $children === []) {
                continue;
            }

            $selected = in_array(true, array_column($children, 'selected'), true)
                || (($item['active'] || $item['route']) && $request->routeIs($item['active'] ?? $item['route']));
            foreach ($item['query'] as $name => $value) {
                $selected = $selected && $request->query($name) === $value;
            }
            if ($item['route'] === 'inventory.products.index' && $item['query'] === [] && $request->query('stock') === 'low') {
                $selected = false;
            }
            if ($item['route'] === 'purchasing.orders.index' && $item['query'] === []
                && in_array($request->query('status'), ['awaiting_delivery', 'with_receipts'], true)) {
                $selected = false;
            }

            $visible[] = $item + ['selected' => $selected, 'visibleChildren' => $children];
        }

        return $visible;
    }
}
