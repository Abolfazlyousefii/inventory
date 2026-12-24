@push('styles')
    @include('correspondence.styles')
@endpush
@push('scripts')
    <script defer src="{{ asset('js/correspondence.js') }}?v=5-conversation-editor"></script>
@endpush
