<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $entry->title }} ـ {{ $entry->id }}</title>
    <style>
        @font-face { font-family: Vazirmatn; src: url('{{ asset('fonts/vazirmatn/Vazirmatn-Regular.woff2') }}') format('woff2'); }
        @page { size: A4; margin: 22mm 20mm; }
        body { font: 14px/2.1 Vazirmatn,Tahoma,sans-serif; color: #17212a; margin: 32px auto; padding: 0 20px; max-width: 720px; }
        header { text-align: center; margin-bottom: 30px; }
        h1 { font-size: 19px; margin: 8px 0; }
        .meta { display: flex; flex-wrap: wrap; column-gap: 22px; border-bottom: 1px solid #687481; padding-bottom: 10px; }
        .purpose { white-space: pre-wrap; overflow-wrap: anywhere; }
        .signature { margin-top: 24px; }
        .print { margin-bottom: 18px; font: inherit; }
        @media print { body { margin: 0; padding: 0; max-width: none; } .print { display: none; } }
    </style>
</head>
<body>
    <button class="print" type="button" onclick="window.print()">چاپ / ذخیره PDF</button>
    <header>
        <div>بسمه تعالی</div>
        <h1>{{ $entry->title }}</h1>
    </header>
    <div class="meta">
        <span>شماره درخواست {{ $entry->id }}</span>
        <span>درخواست‌کننده {{ $entry->user?->name }}</span>
        <span>وضعیت {{ $entry->label() }}</span>
    </div>
    <p>مدیریت محترم</p>
    <p>به استحضار می‌رساند پرداخت مبلغ <strong>{{ number_format((int) $entry->payload['amount_rial']) }} ریال</strong> در تاریخ
        <strong>{{ \App\Services\Personnel\PersonnelDates::display($entry->start_date) }}</strong>
        بابت <strong class="purpose">{{ $entry->description }}</strong>
        در وجه <strong>{{ $entry->payload['beneficiary'] }}</strong> درخواست می‌شود.</p>
    <p>با تشکر</p>
    <div class="signature">
        @php($approver = $entry->steps->where('status', 'approved')->last())
        @if(in_array($entry->status, ['approved', 'awaiting_payment', 'paid'], true) && $approver)
            <strong>{{ \App\Services\Personnel\OrganizationHierarchy::LEVELS[$approver->stage] ?? 'مسئول تأیید' }}</strong>
            <div>{{ $approver->approver_name }}</div>
            <div>تأیید ثبت‌شده در سامانه در {{ \App\Services\Personnel\PersonnelDates::display($approver->decided_at, 'Y/m/d H:i') }}</div>
            @if($payer = $entry->steps->firstWhere('status', 'paid'))
                <div>ثبت واریز توسط {{ $payer->approver_name }} در {{ \App\Services\Personnel\PersonnelDates::display($payer->decided_at, 'Y/m/d H:i') }}</div>
            @endif
        @else
            <strong>تأیید مدیر مسئول</strong>
            <div>{{ $entry->label() }}</div>
        @endif
    </div>
</body>
</html>
