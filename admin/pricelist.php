<?php
require __DIR__ . '/../includes/crud.php';

crud_page($pdo, [
    'title' => 'Entrance fees', 'singular' => 'Entrance fee', 'active' => 'pricelist', 'scoped' => true, 'archive' => true,
    'table' => 'price_item', 'pk' => 'price_item_id', 'order' => 'sort_order, item_name',
    'before_panel' => fn(): string => facilities_subnav('pricelist'),
    'before_save' => function (array $data): array {
        $data['category'] = 'Entrance fee';
        return $data;
    },
    'fields' => [
        ['name' => 'item_name',  'label' => 'Name',          'type' => 'text',   'required' => true],
        ['name' => 'price',      'label' => 'Price',         'type' => 'number', 'required' => true, 'step' => '0.01'],
        ['name' => 'unit',       'label' => 'Per',           'type' => 'text',   'required' => true, 'default' => 'per person'],
        ['name' => 'status',     'label' => 'Status',        'type' => 'select', 'required' => true, 'default' => 'Active', 'options' => ['Active', 'Maintenance']],
        ['name' => 'note',       'label' => 'Note',          'type' => 'text'],
        ['name' => 'sort_order', 'label' => 'Order in list', 'type' => 'number', 'step' => '1', 'default' => 0],
    ],
    'list_sql' => "SELECT * FROM price_item WHERE resort_id = :rid AND category = 'Entrance fee' AND {archived} ORDER BY sort_order, item_name",
    'columns' => [
        ['label' => 'Name',   'key' => 'item_name'],
        ['label' => 'Price',  'key' => 'price', 'format' => 'money'],
        ['label' => 'Per',    'key' => 'unit'],
        ['label' => 'Status', 'key' => 'status', 'format' => 'badge'],
        ['label' => 'Note',   'key' => 'note', 'muted' => true],
    ],
]);
