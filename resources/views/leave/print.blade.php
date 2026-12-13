<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('leave.print_doc_title') }} — #LV-{{ $leaveRequest->id }}</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 14mm 16mm;
        }

        * {
            box-sizing: border-box;
        }

        html,
        body {
            margin: 0;
            padding: 0;
            background: #f4f4f5;
            color: #111827;
            font-family: 'Figtree', 'Inter', ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            font-size: 13px;
            line-height: 1.5;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .no-print {
            max-width: 210mm;
            margin: 16px auto 0;
            padding: 0 12px;
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 8px;
        }

        .btn-action {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 14px;
            border-radius: 10px;
            border: 1px solid #d4d4d8;
            background: #ffffff;
            color: #18181b;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
        }

        .btn-action--primary {
            background: #1A5FB4;
            border-color: #1A5FB4;
            color: #ffffff;
        }

        html.in-iframe,
        html.in-iframe body {
            background: #ffffff;
        }

        html.in-iframe .no-print {
            display: none !important;
        }

        html.in-iframe .sheet {
            margin: 0 auto;
            border: 0;
            box-shadow: none;
        }

        .sheet {
            width: 210mm;
            min-height: 297mm;
            margin: 12px auto 24px;
            padding: 16mm 18mm;
            background: #ffffff;
            color: #111827;
            border: 1px solid #e4e4e7;
            box-shadow: 0 8px 30px rgba(0, 0, 0, 0.06);
        }

        .doc-header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 16px;
            padding-bottom: 14px;
            border-bottom: 2px solid #18181b;
        }

        .brand-block {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .company-logo {
            width: 48px;
            height: 48px;
            border-radius: 10px;
            object-fit: contain;
            border: 1px solid #e4e4e7;
            background: #ffffff;
            padding: 2px;
        }

        .company-name {
            margin: 0;
            font-size: 16px;
            font-weight: 700;
            letter-spacing: -0.01em;
            color: #111827;
        }

        .company-meta {
            margin: 2px 0 0;
            font-size: 11px;
            color: #52525b;
        }

        .doc-meta {
            text-align: right;
        }

        .doc-title {
            margin: 18px 0 14px;
            text-align: center;
            font-size: 16px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: #111827;
        }

        .status-pill {
            display: inline-block;
            padding: 3px 10px;
            border-radius: 9999px;
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            border: 1px solid #d4d4d8;
            background: #f4f4f5;
            color: #18181b;
        }

        .status-pill--approved {
            border-color: #16a34a;
            background: #f0fdf4;
            color: #166534;
        }

        .status-pill--rejected {
            border-color: #dc2626;
            background: #fef2f2;
            color: #991b1b;
        }

        .info-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
        }

        .info-table th,
        .info-table td {
            border: 1px solid #d4d4d8;
            padding: 8px 10px;
            text-align: left;
            vertical-align: top;
        }

        .info-table th {
            width: 24%;
            background: #f4f4f5;
            font-size: 11px;
            font-weight: 600;
            color: #3f3f46;
            text-transform: uppercase;
            letter-spacing: 0.03em;
        }

        .info-table td {
            width: 26%;
            font-size: 12.5px;
            font-weight: 500;
            color: #111827;
        }

        .balance-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 10px;
            margin-bottom: 16px;
        }

        .balance-card {
            border: 1px solid #d4d4d8;
            border-radius: 8px;
            padding: 10px 12px;
            background: #fafafa;
        }

        .balance-label {
            font-size: 10.5px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #52525b;
        }

        .balance-value {
            margin-top: 4px;
            font-size: 16px;
            font-weight: 700;
            color: #111827;
            font-variant-numeric: tabular-nums;
        }

        .reason-box {
            border: 1px solid #d4d4d8;
            border-radius: 8px;
            padding: 10px 12px;
            margin-bottom: 24px;
            background: #ffffff;
        }

        .reason-label {
            font-size: 10.5px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #52525b;
            margin-bottom: 4px;
        }

        .reason-text {
            margin: 0;
            font-size: 12.5px;
            color: #111827;
            white-space: pre-line;
        }

        .signature-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 16px;
            margin-top: 28px;
            break-inside: avoid;
            page-break-inside: avoid;
        }

        .signature-grid--two {
            grid-template-columns: repeat(2, 1fr);
        }

        .signature-col {
            text-align: center;
            border: 1px solid #e4e4e7;
            border-radius: 8px;
            padding: 12px 10px;
        }

        .signature-role {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            color: #3f3f46;
            margin-bottom: 8px;
        }

        .signature-box {
            height: 82px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: transparent;
            margin-bottom: 6px;
        }

        .signature-img {
            display: block;
            margin: 0 auto;
            max-height: 76px;
            max-width: 100%;
            width: auto;
            height: auto;
            object-fit: contain;
            background: transparent !important;
            border: 0;
        }

        .signature-line {
            border-top: 1px solid #3f3f46;
            padding-top: 6px;
        }

        .signature-name {
            font-size: 12px;
            font-weight: 700;
            color: #111827;
        }

        .signature-position {
            font-size: 10.5px;
            color: #52525b;
            margin-top: 2px;
        }

        .signature-date {
            font-size: 10px;
            color: #71717a;
            margin-top: 2px;
        }

        @media print {
            html,
            body {
                background: #ffffff !important;
            }

            .no-print {
                display: none !important;
            }

            .sheet {
                width: 100%;
                min-height: auto;
                margin: 0;
                padding: 0;
                border: 0;
                box-shadow: none;
            }
        }
    </style>
</head>
<body>
    @php
        $statusLabel = match ($leaveRequest->status) {
            \App\Models\LeaveRequest::STATUS_APPROVED => __('leave.status_approved'),
            \App\Models\LeaveRequest::STATUS_PENDING_MANAGER => __('leave.status_pending_manager'),
            \App\Models\LeaveRequest::STATUS_PENDING_HR => __('leave.status_pending_hr'),
            \App\Models\LeaveRequest::STATUS_REJECTED => __('leave.status_rejected'),
            default => __('leave.status_cancelled'),
        };
        $statusClass = match ($leaveRequest->status) {
            \App\Models\LeaveRequest::STATUS_APPROVED => 'status-pill status-pill--approved',
            \App\Models\LeaveRequest::STATUS_REJECTED => 'status-pill status-pill--rejected',
            default => 'status-pill',
        };
        $signatureParties = [
            ['heading' => __('leave.print_sig_applicant'), 'data' => $applicantSignature],
        ];
        if ($requiresTier1Signature ?? true) {
            $signatureParties[] = ['heading' => __('leave.print_sig_tier1'), 'data' => $tier1Signature];
        }
        $signatureParties[] = ['heading' => __('leave.print_sig_tier2'), 'data' => $tier2Signature];
    @endphp

    <div class="no-print">
        <button type="button" onclick="window.print()" class="btn-action btn-action--primary">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0 1 10.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0 .229 2.523a1.125 1.125 0 0 1-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0 0 21 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 0 0-1.913-.247M6.34 18H5.25A2.25 2.25 0 0 1 3 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 0 1 1.913-.247m10.5 0a48.536 48.536 0 0 0-10.5 0m10.5 0V3.375c0-.621-.504-1.125-1.125-1.125h-8.25c-.621 0-1.125.504-1.125 1.125v3.659M18 10.5h.008v.008H18V10.5Z" />
            </svg>
            <span>{{ __('leave.print_btn_action') }}</span>
        </button>
        <button type="button" onclick="window.close()" class="btn-action">
            {{ __('leave.print_btn_close') }}
        </button>
    </div>

    <main class="sheet">
        <header class="doc-header">
            <div class="brand-block">
                <img src="{{ $company?->logo_src ?: asset('storage/oatcake_logo_min.png') }}"
                     alt="{{ $company?->name ?? config('app.name', 'OATCAKE') }}"
                     class="company-logo" />
                <div>
                    <h1 class="company-name">{{ $company?->name ?? config('app.name', 'OATCAKE') }}</h1>
                    @if (! empty($company?->address))
                        <p class="company-meta">{{ $company->address }}</p>
                    @endif
                </div>
            </div>

            <div class="doc-meta">
                <div><span class="{{ $statusClass }}">{{ $statusLabel }}</span></div>
                <p class="company-meta">
                    {{ __('leave.print_ref_no') }}: <strong>#LV-{{ $leaveRequest->id }}</strong>
                </p>
                <p class="company-meta">
                    {{ __('leave.print_printed_at') }}: {{ now('Asia/Jakarta')->format('d/m/Y H:i') }} WIB
                </p>
            </div>
        </header>

        <h2 class="doc-title">{{ __('leave.print_doc_title') }}</h2>

        <table class="info-table">
            <tbody>
                <tr>
                    <th>{{ __('leave.print_applicant_name') }}</th>
                    <td>{{ $applicantSignature['name'] }}</td>
                    <th>{{ __('leave.print_applicant_department') }}</th>
                    <td>{{ $employee?->department?->name ?? '—' }}</td>
                </tr>
                <tr>
                    <th>{{ __('leave.print_applicant_position') }}</th>
                    <td>{{ $employee?->position ?? '—' }}</td>
                    <th>{{ __('leave.print_applicant_join_date') }}</th>
                    <td>{{ $employee?->join_date?->format('d/m/Y') ?? '—' }}</td>
                </tr>
                <tr>
                    <th>{{ __('leave.print_leave_type') }}</th>
                    <td>
                        @if ($leaveType)
                            {{ $leaveType->code }} &mdash; {{ $leaveType->name }}
                        @else
                            —
                        @endif
                    </td>
                    <th>{{ __('leave.print_leave_period') }}</th>
                    <td>
                        {{ $leaveRequest->start_date?->format('d/m/Y') ?? '—' }}
                        &mdash;
                        {{ $leaveRequest->end_date?->format('d/m/Y') ?? '—' }}
                    </td>
                </tr>
            </tbody>
        </table>

        <section class="balance-grid">
            <div class="balance-card">
                <div class="balance-label">{{ __('leave.print_balance_initial') }}</div>
                <div class="balance-value">
                    {{ $startingBalance !== null ? $startingBalance . ' ' . __('leave.days_unit') : __('leave.print_non_quota') }}
                </div>
            </div>
            <div class="balance-card">
                <div class="balance-label">{{ __('leave.print_balance_requested') }}</div>
                <div class="balance-value">{{ $requestedDays }} {{ __('leave.days_unit') }}</div>
            </div>
            <div class="balance-card">
                <div class="balance-label">{{ __('leave.print_balance_final') }}</div>
                <div class="balance-value">
                    {{ $endingBalance !== null ? $endingBalance . ' ' . __('leave.days_unit') : __('leave.print_non_quota') }}
                </div>
            </div>
        </section>

        <section class="reason-box">
            <div class="reason-label">{{ __('leave.print_reason_label') }}</div>
            <p class="reason-text">{{ $leaveRequest->reason ?: '—' }}</p>
        </section>

        <section class="signature-grid {{ count($signatureParties) === 2 ? 'signature-grid--two' : '' }}">
            @foreach ($signatureParties as $party)
                @php
                    $sig = $party['data'];
                @endphp
                <div class="signature-col">
                    <div class="signature-role">{{ $party['heading'] }}</div>
                    <div class="signature-box">
                        @if (! empty($sig['signature_src']))
                            <img src="{{ $sig['signature_src'] }}"
                                 alt="{{ $sig['name'] ?? $party['heading'] }}"
                                 class="signature-img" />
                        @endif
                    </div>
                    <div class="signature-line">
                        <div class="signature-name">
                            {{ $sig['name'] ?? __('leave.print_sig_pending') }}
                        </div>
                        <div class="signature-position">
                            {{ $sig['position'] ?? '—' }}
                        </div>
                        @if (! empty($sig['signed_at']))
                            <div class="signature-date">
                                {{ $sig['signed_at']->timezone('Asia/Jakarta')->format('d/m/Y H:i') }}
                            </div>
                        @endif
                    </div>
                </div>
            @endforeach
        </section>
    </main>

    <script>
        if (window.self !== window.top) {
            document.documentElement.classList.add('in-iframe');
        }
    </script>
</body>
</html>
