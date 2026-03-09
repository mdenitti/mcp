<?php

$llmBaseUrl = 'http://localhost:11434/v1';
$llmApiKey = '';
$model = 'gpt-oss:120b-cloud';
/**
 * Retrieves the user's question from command-line arguments.
 *
 * This variable captures the first command-line argument passed to the script,
 * or defaults to a predefined question if no argument is provided.
 *
 * @var string $userQuestion The user's input question or a default inquiry about product inventory.
 *                           Obtained from $argv[1] if available, otherwise defaults to
 *                           'What products do we have in stock?'
 */

$userQuestion = $argv[1] ?? 'What products do we have in stock?';

/**
* Breaking it down:
* proc_open() creates a new process and returns a resource handle. It takes three main arguments:
* 
* Command: 'php mcp_server.php' - Launches the MCP server script
* 
* Descriptor specification (the array):
*
* 0 => ['pipe', 'r'] - STDIN (standard input) - creates a readable pipe for sending data TO the server
* 1 => ['pipe', 'w'] - STDOUT (standard output) - creates a writable pipe for receiving data FROM the server
* 2 => STDERR - STDERR (standard error) - redirects error output to the parent process's error stream
* $pipes - An output variable that receives an array of file pointers corresponding to the pipes:

* $pipes[0] - Write to server's STDIN
* $pipes[1] - Read from server's STDOUT
*/
$process = proc_open(
    'php mcp_server.php',
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
    $pipes
);

if (!is_resource($process)) {
    // fwrite() writes data to a file stream. Here, it writes an error message to the standard error stream (STDERR) if the process could not be started.
    fwrite(STDERR, "Could not start MCP server\n");
    exit(1);
}

// ?int $id = null is a nullable type declaration in PHP (available since PHP 7.1).
// ?int - The parameter accepts an int OR null...
function mcpSend(array $pipes, string $method, array $params = [], ?int $id = null): ?array
{
    $message = ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params];
    if ($id !== null) {
        $message['id'] = $id;
    }

    fwrite($pipes[0], json_encode($message) . "\n");

    if ($id === null) {
        return null;
    }

    return json_decode(fgets($pipes[1]), true);
}

function llmChat(string $baseUrl, string $apiKey, string $model, array $messages, array $tools = []): array
{
    $url = $baseUrl . '/chat/completions';
    $payload = array_filter([
        'model' => $model,
        'messages' => $messages,
        'tools' => $tools ?: null,
    ]);

    $headers = ['Content-Type: application/json'];
    if ($apiKey !== '') {
        $headers[] = "Authorization: Bearer {$apiKey}";
    }

    // Transforms file_get_contents() from a simple HTTP GET request into a full-featured HTTP client...
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => $headers,
            'content' => json_encode($payload),
            'ignore_errors' => true,
        ],
    ]);

    $raw = file_get_contents($url, false, $context);
    $decoded = json_decode($raw ?: '[]', true);

    $normalized = $decoded;
    if (is_array($decoded) && isset($decoded[0]) && is_array($decoded[0])) {
        $normalized = $decoded[0];
    }

    if (!is_array($normalized) || !isset($normalized['choices'][0]['message'])) {
        $error = is_array($normalized)
            ? ($normalized['error']['message'] ?? 'Unexpected LLM response')
            : 'Unexpected LLM response';
        throw new RuntimeException($error);
    }

    return $normalized;
}

try {
    mcpSend($pipes, 'initialize', [
        'protocolVersion' => '2024-11-05',
        'capabilities' => (object)[],
        'clientInfo' => ['name' => 'php-client'],
    ], 1);
    mcpSend($pipes, 'notifications/initialized');

    $toolsResponse = mcpSend($pipes, 'tools/list', [], 2);
    $mcpTools = $toolsResponse['result']['tools'] ?? [];

    $llmTools = array_map(fn($tool) => [
        'type' => 'function',
        'function' => [
            'name' => $tool['name'],
            'description' => $tool['description'],
            'parameters' => $tool['inputSchema'],
        ],
    ], $mcpTools);

    $messages = [['role' => 'user', 'content' => $userQuestion]];
    $response = llmChat($llmBaseUrl, $llmApiKey, $model, $messages, $llmTools);
    $choice = $response['choices'][0]['message'];

    while (!empty($choice['tool_calls'])) {
        $messages[] = $choice;

        foreach ($choice['tool_calls'] as $call) {
            $toolName = $call['function']['name'];
            $toolArgs = json_decode($call['function']['arguments'], true) ?? [];

            $toolResult = mcpSend($pipes, 'tools/call', [
                'name' => $toolName,
                'arguments' => $toolArgs,
            ], 3);

            $content = $toolResult['result']['content'][0]['text'] ?? '[]';

            $messages[] = [
                'role' => 'tool',
                'tool_call_id' => $call['id'],
                'content' => $content,
            ];
        }

        $response = llmChat($llmBaseUrl, $llmApiKey, $model, $messages, $llmTools);
        $choice = $response['choices'][0]['message'];
    }

    echo "\nAnswer: " . ($choice['content'] ?? 'No answer content') . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Error: {$e->getMessage()}\n");
    exit(1);
} finally {
    fclose($pipes[0]);
    fclose($pipes[1]);
    proc_close($process);
}

// The Flow:

// 1MCP Server reads the config (likely in mcp_server.php)

// The server process reads the MCP configuration file
// It uses that config to know what tools/functions are available

// 2. Client requests tool list from MCP Server:

// <?php
// $toolsResponse = mcpSend($pipes, 'tools/list', [], 2);
// $mcpTools = $toolsResponse['result']['tools'] ?? [];

// 3. Client transforms MCP tools to LLM format:

//     <?php
// $llmTools = array_map(fn($tool) => [
//     'type' => 'function',
//     'function' => [
//         'name' => $tool['name'],
//         'description' => $tool['description'],
//         'parameters' => $tool['inputSchema'],
//     ],
// ], $mcpTools);

// 4. Client sends tools to LLM:
// <?php
// $response = llmChat($llmBaseUrl, $llmApiKey, $model, $messages, $llmTools);

// Key Points:

// The chatbot never sees the MCP config file directly
// The MCP server reads the config and exposes tools via JSON-RPC
// The client acts as a bridge, converting MCP tool definitions into the format the LLM expects
// The LLM receives tool descriptions (name, description, parameters) in its API call
// The config file is abstracted away by the MCP protocol - the chatbot only sees function schemas it can call.