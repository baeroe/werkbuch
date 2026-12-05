<?php

namespace Database\Factories;

use App\Models\McpServer;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An active HTTP server of a fictive analytics service with one header, created by a new org admin; `local()` makes it
 * a local one with `npx`. No events.
 *
 * @extends Factory<McpServer>
 */
class McpServerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Analytics',
            'slug' => 'analytics-'.fake()->unique()->numberBetween(1, 999_999),
            'kind' => McpServer::HTTP,
            'url' => 'https://mcp.analytics.example.com/mcp',
            'host' => 'mcp.analytics.example.com',
            'headers' => [['name' => 'Authorization', 'value' => 'Bearer demo-key-1234567890']],
            'command' => null,
            'args' => null,
            'env' => null,
            'value_names' => ['Authorization'],
            'active' => true,
            'created_by' => User::factory()->admin(),
        ];
    }

    public function local(): static
    {
        return $this->state(fn () => [
            'kind' => McpServer::LOCAL,
            'url' => null,
            'host' => null,
            'headers' => null,
            'command' => 'npx',
            'args' => ['-y', '@example/mcp-server@1.2.3'],
            'env' => [['name' => 'EXAMPLE_API_KEY', 'value' => 'demo-key-1234567890']],
            'value_names' => ['EXAMPLE_API_KEY'],
        ]);
    }
}
