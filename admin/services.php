<?php
require __DIR__ . '/../includes/crud.php';

crud_page($pdo, [
    'title' => 'Add-ons', 'singular' => 'Add-on', 'active' => 'services', 'scoped' => true, 'archive' => true,
    'table' => 'service', 'pk' => 'service_id', 'order' => 'category, service_name',
    'before_panel' => fn(): string => facilities_subnav('services'),
    'fields' => [
        ['name' => 'service_name', 'label' => 'Name',       'type' => 'text',   'required' => true],
        ['name' => 'category',     'label' => 'Category',   'type' => 'text'],
        ['name' => 'unit_price',   'label' => 'Unit price', 'type' => 'number', 'required' => true, 'step' => '0.01'],
        ['name' => 'status',       'label' => 'Status',     'type' => 'select', 'required' => true, 'default' => 'Active', 'options' => ['Active', 'Maintenance']],
    ],
    'columns' => [
        ['label' => 'Name',       'key' => 'service_name'],
        ['label' => 'Category',   'key' => 'category'],
        ['label' => 'Unit price', 'key' => 'unit_price', 'format' => 'money'],
        ['label' => 'Status',     'key' => 'status',     'format' => 'badge'],
    ],
]);
