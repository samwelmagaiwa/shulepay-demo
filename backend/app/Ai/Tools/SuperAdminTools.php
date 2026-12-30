<?php

declare(strict_types=1);

namespace App\Ai\Tools;

class SuperAdminTools
{
    public static function definitions(): array
    {
        return [
            // ── Schools ──────────────────────────────────────────────────────────
            [
                'name' => 'get_all_schools',
                'description' => 'List all registered schools in the system with their status, subscription plan, and key details. Use when asked about schools, how many schools, school list, or all clients.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => ['type' => 'string', 'description' => 'Filter by subscription status: active, trial, grace, expired, suspended (optional).'],
                        'plan' => ['type' => 'string', 'description' => 'Filter by plan: basic, pro, enterprise (optional).'],
                    ],
                ],
            ],
            [
                'name' => 'get_school_detail',
                'description' => 'Get full details for a specific school: contact info, subscription, payment history, and system status. Use when asked about a specific school by name.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'school_name' => ['type' => 'string', 'description' => 'School name or partial name to search for (required).'],
                    ],
                    'required' => ['school_name'],
                ],
            ],

            // ── Subscriptions ────────────────────────────────────────────────────
            [
                'name' => 'get_subscription_overview',
                'description' => 'Get a system-wide subscription dashboard: counts by status (active, trial, grace, expired, suspended), counts by plan, total MRR, and overall health. Use when asked about subscription summary, how many active schools, subscription stats, or revenue overview.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => (object) [],
                ],
            ],
            [
                'name' => 'get_expiring_subscriptions',
                'description' => 'List schools whose subscription or trial is expiring soon. Use when asked about expiring soon, renewals due, schools about to expire, or upcoming expirations.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'days' => ['type' => 'integer', 'description' => 'How many days ahead to look. Default: 30.'],
                    ],
                ],
            ],
            [
                'name' => 'get_expired_subscriptions',
                'description' => 'List schools with expired or suspended subscriptions that need follow-up or renewal. Use when asked about expired schools, inactive clients, or churn.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => (object) [],
                ],
            ],
            [
                'name' => 'get_subscription_payments',
                'description' => 'Show subscription payment history across all schools — who paid, how much, which plan, and when. Use when asked about revenue, payments received, subscription income, or payment history.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'months' => ['type' => 'integer', 'description' => 'How many months back to show. Default: 6.'],
                        'school_name' => ['type' => 'string', 'description' => 'Filter to a specific school (optional).'],
                    ],
                ],
            ],
            [
                'name' => 'get_trial_schools',
                'description' => 'List all schools currently on trial, with days remaining. Use when asked about trials, trial schools, or schools not yet paying.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => (object) [],
                ],
            ],
            [
                'name' => 'get_subscription_revenue_trend',
                'description' => 'Show monthly subscription revenue totals for the last N months. Use when asked about subscription revenue trend, monthly income growth, or MRR over time.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'months' => ['type' => 'integer', 'description' => 'How many months back to show. Default: 12.'],
                    ],
                ],
            ],
        ];
    }
}
