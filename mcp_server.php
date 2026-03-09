#!/usr/bin/env php
<?php

$products = [
    ['id' => 1, 'name' => 'Espresso Blend', 'price' => 14.99, 'stock' => 42],
    ['id' => 2, 'name' => 'Cold Brew Concentrate', 'price' => 9.99, 'stock' => 5],
    ['id' => 3, 'name' => 'Single Origin Kenya', 'price' => 22.50, 'stock' => 0],
    ['id' => 4, 'name' => 'Decaf Colombia', 'price' => 16.00, 'stock' => 18],
];

$tools = [
    [
        'name' => 'get_products',
        'description' => 'Returns the product catalog. Can filter by availability.',
        'inputSchema' => [
            'type' => 'object',
            'properties' => [
                'in_stock_only' => [
                    'type' => 'boolean',
                    'description' => 'If true, only return products with stock > 0',
                ],
            ],
        ],
    ],
];

function handle_tool(string $name, array $args, array $products): array
{
    if ($name === 'get_products') {
        $list = $products;
        if (!empty($args['in_stock_only'])) {
            $list = array_filter($list, fn($p) => $p['stock'] > 0);
        }

        return [[
            'type' => 'text',
            'text' => json_encode(array_values($list)),
        ]];
    }

    return [['type' => 'text', 'text' => 'Unknown tool']];
}

function respond($id, array $result): void
{
    echo json_encode([
        'jsonrpc' => '2.0',
        'id' => $id,
        'result' => $result,
    ]) . "\n";
}

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') {
        continue;
    }

    $msg = json_decode($line, true);
    $id = $msg['id'] ?? null;

    switch ($msg['method'] ?? '') {
        case 'initialize':
            respond($id, [
                'protocolVersion' => '2024-11-05',
                'capabilities' => ['tools' => (object)[]],
                'serverInfo' => ['name' => 'products-server', 'version' => '1.0'],
            ]);
            break;

        case 'notifications/initialized':
            break;

        case 'tools/list':
            respond($id, ['tools' => $tools]);
            break;

        case 'tools/call':
            $name = $msg['params']['name'] ?? '';
            $args = $msg['params']['arguments'] ?? [];
            $result = handle_tool($name, $args, $products);
            respond($id, ['content' => $result]);
            break;

        default:
            echo json_encode([
                'jsonrpc' => '2.0',
                'id' => $id,
                'error' => ['code' => -32601, 'message' => 'Method not found'],
            ]) . "\n";
    }
}
