<link rel="stylesheet" href="{{ asset('assets/css/input-validation.css') }}?v={{ filemtime(public_path('assets/css/input-validation.css')) }}">
@php
    $fieldErrors = collect($errors->getBags())->flatMap(fn ($bag) => $bag->messages())
        ->map(fn ($messages) => $messages[0] ?? null)->filter();
@endphp
<script type="application/json" id="form-validation-errors">@json((object) $fieldErrors->all())</script>
