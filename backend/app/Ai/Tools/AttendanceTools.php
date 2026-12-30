<?php

namespace App\Ai\Tools;

class AttendanceTools
{
    public static function definitions(): array
    {
        return [
            [
                'name' => 'get_attendance_summary',
                'description' => 'Get attendance statistics for a date or date range: total present, absent, late, the attendance rate, by class, by date, and which classes did not take a register. A late pupil counts as attending. Use when asked about attendance, absenteeism, trends, or whether registers were taken.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'from_date' => ['type' => 'string', 'description' => 'Start date YYYY-MM-DD. Defaults to today.'],
                        'to_date' => ['type' => 'string', 'description' => 'End date YYYY-MM-DD. Defaults to today.'],
                        'class_name' => ['type' => 'string', 'description' => 'Filter by class name (optional).'],
                    ],
                ],
            ],
            [
                'name' => 'get_attendance_absentees',
                'description' => 'List the pupils who were absent or late on one day, by class. Use when asked who was absent or late today, yesterday or on a given date.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'date' => ['type' => 'string', 'description' => 'Date YYYY-MM-DD. Defaults to today.'],
                        'class_name' => ['type' => 'string', 'description' => 'Filter by class name (optional).'],
                    ],
                ],
            ],
            [
                'name' => 'get_low_attendance_students',
                'description' => 'List the pupils whose attendance rate is below a limit over a period, weakest first. Use when asked about pupils with poor attendance, truancy or who needs a follow-up.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'from_date' => ['type' => 'string', 'description' => 'Start date YYYY-MM-DD. Defaults to today.'],
                        'to_date' => ['type' => 'string', 'description' => 'End date YYYY-MM-DD. Defaults to today.'],
                        'class_name' => ['type' => 'string', 'description' => 'Filter by class name (optional).'],
                        'below_percent' => ['type' => 'integer', 'description' => 'Attendance rate limit in percent. Default: 80.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max pupils. Default: 15.'],
                    ],
                ],
            ],
            [
                'name' => 'get_student_attendance',
                'description' => 'Get attendance record for a specific student by name search. Shows dates present, absent, late and overall attendance percentage.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'student_name' => ['type' => 'string', 'description' => 'Student name to search for (required).'],
                        'from_date' => ['type' => 'string', 'description' => 'Start date YYYY-MM-DD (optional).'],
                        'to_date' => ['type' => 'string', 'description' => 'End date YYYY-MM-DD (optional).'],
                    ],
                    'required' => ['student_name'],
                ],
            ],
        ];
    }
}
