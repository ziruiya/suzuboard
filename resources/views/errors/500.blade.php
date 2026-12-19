@extends('errors::layout')

@section('title', __('Server Error'))
@section('code', '500')
{{--
    D-P1-08: never render the raw exception message to visitors in
    production (it can contain SQL fragments, paths, internal hosts, and
    reflected user input). The generic text is constant; exception detail
    is only shown when app.debug is on, rendered through {{ }} so it is
    escaped exactly once (the parent layout yields this section raw).
--}}
@if(config('app.debug') && isset($exception) && $exception->getMessage())
@section('message'){{ $exception->getMessage() }}@endsection
@else
@section('message', __('Server Error'))
@endif
