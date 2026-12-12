{{-- Translated strings for resources/js/app-dialog.js --}}
@php
    $dialogLabels = [
        'title' => __('Please confirm'),
        'yes' => __('Yes, continue'),
        'cancel' => __('Cancel'),
        'ok' => __('OK'),
        'notice' => __('Notice'),
        'required' => __('This field is required.'),
    ];
@endphp
<script type="application/json" id="app-dialog-labels">@json($dialogLabels)</script>
