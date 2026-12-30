<?php

namespace App\Ai\Tools;

class SchoolTools
{
    public static function definitions(): array
    {
        return [
            [
                'name' => 'get_school_overview',
                'description' => 'Get a quick overview of the school: total students, number of classes, current academic year and term. Use when asked about the school in general, school summary, or current status.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => (object) [],
                ],
            ],
            [
                'name' => 'get_class_list',
                'description' => 'List all school classes with their capacity and current student enrollment count. Use when asked about classes, streams, or class capacities.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'academic_year_id' => ['type' => 'integer', 'description' => 'Filter enrollment count by academic year (optional).'],
                    ],
                ],
            ],
            [
                'name' => 'get_current_term',
                'description' => 'Get the current academic term and year details including start date, end date, and term number. Use when asked about the current term, what term we are in, or term dates.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => (object) [],
                ],
            ],
            [
                'name' => 'get_subject_list',
                'description' => 'List all active subjects taught in the school, optionally filtered by class. Use when asked about subjects, curriculum, or what is taught.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'class_name' => ['type' => 'string', 'description' => 'Filter subjects by class name (optional).'],
                    ],
                ],
            ],
        ];
    }
}
