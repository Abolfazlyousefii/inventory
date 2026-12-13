@push('styles')
<link rel="stylesheet" href="{{ asset('css/sales-activity.css') }}?v={{ filemtime(public_path('css/sales-activity.css')) }}">
@endpush
@push('scripts')
<script defer src="{{ asset('js/customer-followups.js') }}?v={{ filemtime(public_path('js/customer-followups.js')) }}"></script>
<script defer src="{{ asset('js/sales-activity.js') }}?v={{ filemtime(public_path('js/sales-activity.js')) }}"></script>
@endpush
