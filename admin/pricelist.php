<?php
require __DIR__ . '/../includes/crud.php';

crud_page($pdo, [
    'title' => 'Cottages & Entrance', 'singular' => 'Price item', 'active' => 'pricelist', 'scoped' => true, 'archive' => true,
    'table' => 'price_item', 'pk' => 'price_item_id', 'order' => 'category, sort_order, item_name',
    'before_panel' => fn(): string => facilities_subnav('pricelist'),
    'fields' => [
        ['name' => 'category',           'label' => 'Group',                        'type' => 'select',      'required' => true, 'options' => ['Entrance fee', 'Cottage (day use)']],
        ['name' => 'item_name',          'label' => 'Name',                         'type' => 'text',        'required' => true],
        ['name' => 'price',              'label' => 'Price',                        'type' => 'number',      'required' => true, 'step' => '0.01'],
        ['name' => 'unit',               'label' => 'Per',                          'type' => 'text',        'required' => true, 'default' => 'per cottage'],
        ['name' => 'max_guests',         'label' => 'Max guests (cottages)',        'type' => 'number',      'step' => '1', 'default' => 15],
        ['name' => 'quantity_available', 'label' => 'Units available (cottages)',   'type' => 'number',      'step' => '1', 'default' => 5],
        ['name' => 'status',             'label' => 'Status',                       'type' => 'select',      'required' => true, 'default' => 'Active', 'options' => ['Active', 'Maintenance']],
        ['name' => 'note',               'label' => 'Note',                         'type' => 'text'],
        ['name' => 'sort_order',         'label' => 'Order in list',                'type' => 'number',      'step' => '1', 'default' => 0],
        ['name' => 'cottage_photos',     'label' => 'Cottage photos (optional)',    'type' => 'room_photos', 'name_field' => 'item_name'],
    ],
    'columns' => [
        ['label' => 'Photo',      'key' => 'item_name', 'format' => 'room_photo'],
        ['label' => 'Group',      'key' => 'category'],
        ['label' => 'Name',       'key' => 'item_name'],
        ['label' => 'Price',      'key' => 'price', 'format' => 'money'],
        ['label' => 'Per',        'key' => 'unit'],
        ['label' => 'Max guests', 'key' => 'max_guests'],
        ['label' => 'Units',      'key' => 'quantity_available'],
        ['label' => 'Status',     'key' => 'status', 'format' => 'badge'],
        ['label' => 'Note',       'key' => 'note', 'muted' => true],
    ],
]);
