#!/usr/bin/env php
<?php

function get_products_from_db(bool $in_stock_only): array
{
    $conn = new mysqli('localhost', 'root', '', 'mcpdb', 3306);
    if ($conn->connect_error) {
        die("Connection failed: " . $conn->connect_error);
    }

    $sql = "SELECT id, name, price, stock FROM products";
    if ($in_stock_only) {
        $sql .= " WHERE stock > 0";
    }
    $result = $conn->query($sql);

    $products = [];
    if ($result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $products[] = $row;
        }
    }
    $conn->close();
    return $products;
}

function update_products_from_db(int $id, float $price, int $stock): bool
{
    $conn = new mysqli('localhost', 'root', '', 'mcpdb', 3306);
    if ($conn->connect_error) {
        die("Connection failed: " . $conn->connect_error);
    }

    $sql = "UPDATE products SET price = ?, stock = ? WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('dii', $price, $stock, $id);
    $stmt->execute();
    $affected = $stmt->affected_rows > 0;
    $stmt->close();
    $conn->close();
    return $affected;
}

$tools = [
    [
        'name' => 'get_products_from_db',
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
    [
        'name' => 'update_products_from_db',
        'description' => 'Updates the product catalog. Can only update the price and stock.',
        'inputSchema' => [
            'type' => 'object',
            'properties' => [
                'id'    => ['type' => 'integer', 'description' => 'Product ID to update'],
                'price' => ['type' => 'number',  'description' => 'New price'],
                'stock' => ['type' => 'integer', 'description' => 'New stock'],
            ],
            'required' => ['id'],
        ],
    ],
];

function handle_tool(string $name, array $args, array $products): array
{
    if ($name === 'get_products_from_db') {
        $list = $products;
        if (!empty($args['in_stock_only'])) {
            $list = array_filter($list, fn($p) => $p['stock'] > 0);
        }

        return [[
            'type' => 'text',
            'text' => json_encode(array_values($list)),
        ]];
    } else if ($name === 'update_products_from_db') {
        $id    = $args['id'] ?? null;
        $price = $args['price'] ?? null;
        $stock = $args['stock'] ?? null;

        if ($id === null || $price === null || $stock === null) {
            return [['type' => 'text', 'text' => 'Missing required arguments: id, price and stock are required']];
        }

        $updated = update_products_from_db((int)$id, (float)$price, (int)$stock);
        if ($updated) {
            return [['type' => 'text', 'text' => 'Product updated']];
        } else {
            return [['type' => 'text', 'text' => 'Product not found']];
        }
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
            $in_stock_only = !empty($args['in_stock_only']);
            $products = ($name === 'get_products_from_db') ? get_products_from_db($in_stock_only) : [];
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
