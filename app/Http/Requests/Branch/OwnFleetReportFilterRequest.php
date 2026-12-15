<?php

declare(strict_types=1);

namespace App\Http\Requests\Branch;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OwnFleetReportFilterRequest extends FormRequest
{
    public const REPORTS = [
        'trip_profitability',
        'truck_wise_trips',
        'driver_wise_trips',
        'trip_expense_summary',
        'route_profitability',
        'fuel_performance',
        'vehicle_utilization',
        'fleet_monthly',
    ];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'report' => ['nullable', 'string', Rule::in(self::REPORTS)],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'month' => ['nullable', 'date_format:Y-m'],
            'vehicle_id' => ['nullable', 'uuid'],
            'driver_id' => ['nullable', 'uuid'],
            'expense_category_id' => ['nullable', 'uuid'],
            'status' => ['nullable', 'string', Rule::in([
                'all',
                'pending',
                'in_progress',
                'completed',
                'on_trip',
                'available',
                'idle',
                'maintenance',
                'inactive',
            ])],
            'dimension' => ['nullable', 'string', Rule::in(['vehicle', 'trip', 'driver', 'route'])],
            'search' => ['nullable', 'string', 'max:100'],
            'sort_by' => ['nullable', 'string', Rule::in([
                'start_at',
                'expense_date',
                'freight',
                'expenses',
                'profit',
                'trip_count',
                'total_km',
                'utilization_rate',
                'idle_days',
            ])],
            'sort_dir' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
            'format' => ['nullable', 'string', Rule::in(['excel'])],
        ];
    }
}
