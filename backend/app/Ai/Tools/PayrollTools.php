<?php

namespace App\Ai\Tools;

class PayrollTools
{
    public static function definitions(): array
    {
        return [
            [
                'name' => 'get_payroll_summary',
                'description' => 'Get total payroll cost for a period: total gross salary, total deductions (PAYE/NSSF/NHIF), total net salary, number of employees paid. Use when asked about salary costs, payroll totals, staff salaries.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'month' => ['type' => 'string', 'description' => 'Month in YYYY-MM format. Default: current month.'],
                    ],
                ],
            ],
            [
                'name' => 'get_employee_list',
                'description' => 'List employees/staff with their department and employment type. Use when asked how many staff, who works at the school, employee count by department.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'department' => ['type' => 'string', 'description' => 'Filter by department (optional).'],
                        'limit' => ['type' => 'integer', 'description' => 'Max results. Default: 20.'],
                    ],
                ],
            ],
        ];
    }
}
