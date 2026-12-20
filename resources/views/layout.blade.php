@extends('web::layouts.app')
@section('title', $heading)
@section('page_header'){{ $heading }}@endsection
@push('head')
<style>
    .cs-wrap { overflow-wrap: anywhere; }
    .cs-wrap .cs-icon { width: 4.5rem; flex: 0 0 4.5rem; font-size: 2.3rem; text-align: center; }
    .cs-wrap .cs-icon > i { font-size: inherit !important; }
    .cs-wrap .cs-status { font-size: .65rem; margin-right: .4rem; vertical-align: .1rem; }
    .cs-wrap .cs-action { min-width: 9rem; }
    .cs-wrap .card { border-radius: .5rem; }
    .cs-wrap .cs-summary { min-width: 0; }
    .cs-wrap .cs-summary h2 { font-weight: 600; letter-spacing: .015em; }
    .cs-wrap .cs-buttons > * { flex: 1 1 0; }
    .cs-wrap .cs-buttons > * + * { margin-left: .75rem; }
    .cs-wrap .cs-intro { font-size: 1rem; }
    .cs-wrap .btn.cs-secondary { color: inherit; border: 1px solid currentColor; background: transparent; }
    .cs-wrap .btn.cs-secondary:hover, .cs-wrap .btn.cs-secondary:focus { box-shadow: inset 0 0 0 1px currentColor; }
    .cs-wrap .cs-grid .card-body { padding: 1.5rem; }
    @media (max-width: 575px) {
        .cs-wrap .cs-action { width: 100%; }
        .cs-wrap .cs-icon { font-size: 1.8rem; flex-basis: 3.25rem; }
    }
</style>
@endpush
@section('content')
<div class="cs-wrap">
    @yield('communications')
</div>
@endsection
