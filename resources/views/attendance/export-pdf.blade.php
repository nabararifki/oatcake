<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('attendance.pdf_report_title') }}</title>
    <style>
        @page {
            size: A4 landscape;
            margin: 12mm;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 0;
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 8.5px;
            line-height: 1.35;
            color: #111827;
            background: #ffffff;
        }

        .header {
            border-bottom: 2px solid #18181b;
            padding-bottom: 8px;
            margin-bottom: 10px;
        }

        .header-table {
            width: 100%;
            border-collapse: collapse;
        }

        .header-table td {
            border: 0;
            padding: 0;
            vertical-align: top;
        }

        .company-name {
            font-size: 13px;
            font-weight: 700;
            color: #111827;
            margin: 0 0 2px 0;
        }

        .report-title {
            font-size: 10.5px;
            font-weight: 700;
            color: #374151;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            margin: 0;
        }

        .meta-right {
            text-align: right;
            font-size: 8px;
            color: #4b5563;
        }

        .summary-grid {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
            background: #f4f4f5;
            border: 1px solid #d4d4d8;
        }

        .summary-grid td {
            padding: 5px 8px;
            font-size: 8px;
            border-right: 1px solid #d4d4d8;
            vertical-align: top;
        }

        .summary-grid td:last-child {
            border-right: 0;
        }

        .summary-label {
            font-weight: 700;
            color: #52525b;
            text-transform: uppercase;
            font-size: 7px;
            display: block;
            margin-bottom: 1px;
        }

        .summary-value {
            color: #111827;
            font-weight: 600;
        }

        table.data-table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }

        table.data-table thead {
            display: table-header-group;
        }

        table.data-table tr {
            page-break-inside: avoid;
            break-inside: avoid;
        }

        table.data-table th {
            background: #18181b;
            color: #f9fafb;
            font-size: 7.5px;
            font-weight: 700;
            text-align: left;
            padding: 5px 4px;
            border: 1px solid #27272a;
            word-wrap: break-word;
        }

        table.data-table td {
            padding: 4px 4px;
            border: 1px solid #d4d4d8;
            font-size: 7.8px;
            color: #111827;
            vertical-align: top;
            word-wrap: break-word;
        }

        table.data-table tbody tr:nth-child(even) td {
            background: #fafafa;
        }

        table.data-table tbody tr.row-day-off td {
            background: #f4f4f5;
            color: #3f3f46;
        }

        table.data-table tbody tr.row-leave td {
            background: #fefce8;
            color: #713f12;
        }

        .text-center {
            text-align: center;
        }

        .text-right {
            text-align: right;
        }

        .mono {
            font-family: 'DejaVu Sans Mono', monospace;
        }

        .empty-state {
            text-align: center;
            padding: 18px 8px;
            color: #6b7280;
            font-style: italic;
        }
    </style>
</head>
<body>
    @php
        $periodText = ($dateFrom && $dateTo)
            ? "{$dateFrom} — {$dateTo}"
            : ($dateFrom
                ? ">= {$dateFrom}"
                : ($dateTo ? "<= {$dateTo}" : __('attendance.pdf_all_dates')));

        $includedOptions = [];
        if ($includeDayOff) {
            $includedOptions[] = __('roster.day_off_label');
        }
        if ($includeLeave) {
            $includedOptions[] = __('attendance.export_status_leave');
        }
        $includedOptionsText = $includedOptions !== []
            ? implode(', ', $includedOptions)
            : __('attendance.pdf_options_attendance_only');
    @endphp

    <div class="header">
        <table class="header-table">
            <tr>
                <td style="width: 65%;">
                    <p class="company-name">{{ $company?->name ?? config('app.name', 'OATCAKE') }}</p>
                    <p class="report-title">{{ __('attendance.pdf_report_title') }}</p>
                </td>
                <td class="meta-right" style="width: 35%;">
                    <div><strong>{{ __('attendance.pdf_printed_at') }}:</strong> {{ $printedAt->format('Y-m-d H:i') }} ({{ $timezone }})</div>
                    <div><strong>{{ __('attendance.pdf_total_rows') }}:</strong> {{ count($rows) }}</div>
                </td>
            </tr>
        </table>
    </div>

    <table class="summary-grid">
        <tr>
            <td style="width: 24%;">
                <span class="summary-label">{{ __('attendance.pdf_period_label') }}</span>
                <span class="summary-value mono">{{ $periodText }}</span>
            </td>
            <td style="width: 24%;">
                <span class="summary-label">{{ __('attendance.pdf_department_label') }}</span>
                <span class="summary-value">{{ $departmentLabel }}</span>
            </td>
            <td style="width: 20%;">
                <span class="summary-label">{{ __('attendance.pdf_status_label') }}</span>
                <span class="summary-value">{{ $statusLabel }}</span>
            </td>
            <td style="width: 32%;">
                <span class="summary-label">{{ __('attendance.pdf_options_label') }}</span>
                <span class="summary-value">{{ $includedOptionsText }}</span>
            </td>
        </tr>
    </table>

    <table class="data-table">
        <thead>
            <tr>
                <th style="width: 6%;">{{ $headers[0] }}</th>
                <th style="width: 12%;">{{ $headers[1] }}</th>
                <th style="width: 10%;">{{ $headers[2] }}</th>
                <th style="width: 8%;">{{ $headers[3] }}</th>
                <th style="width: 6%;">{{ $headers[4] }}</th>
                <th style="width: 7%;">{{ $headers[5] }}</th>
                <th style="width: 7%;">{{ $headers[6] }}</th>
                <th style="width: 5%;">{{ $headers[7] }}</th>
                <th style="width: 5%;">{{ $headers[8] }}</th>
                <th style="width: 10%;">{{ $headers[9] }}</th>
                <th style="width: 24%;">{{ $headers[10] }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                @php
                    $rowClass = match ($row['row_type'] ?? 'attendance') {
                        'day_off' => 'row-day-off',
                        'leave' => 'row-leave',
                        default => '',
                    };
                @endphp
                <tr class="{{ $rowClass }}">
                    <td class="mono">{{ $row['payroll_code'] }}</td>
                    <td>{{ $row['employee_name'] }}</td>
                    <td>{{ $row['department_name'] }}</td>
                    <td class="mono text-center">{{ $row['date'] }}</td>
                    <td class="mono text-center">{{ $row['shift_code'] }}</td>
                    <td class="mono text-center">{{ $row['clock_in'] }}</td>
                    <td class="mono text-center">{{ $row['clock_out'] }}</td>
                    <td class="mono text-right">{{ $row['late_minutes'] }}</td>
                    <td class="mono text-right">{{ $row['early_leave_minutes'] }}</td>
                    <td>{{ $row['status_label'] }}</td>
                    <td>{{ $row['notes'] }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="11" class="empty-state">{{ __('attendance.pdf_empty_rows') }}</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
